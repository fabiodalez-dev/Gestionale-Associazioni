<?php

namespace App\Services\Tessere;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Asd\CertificatiMedici;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Identificazione del socio per i check-in (eventi, kiosk delle presenze in
 * sede): dalla tessera letta (QR) o dagli identificativi digitati, con le
 * verifiche comuni (socio attivo, tessera valida).
 *
 * Estratto da Tessere\CheckinController (issue #49): stessi codici e stessi
 * messaggi di errore per tutti gli scanner.
 *
 * Modalità ASD/SSD (issue #83): per le attività sportive conta anche il
 * certificato medico, secondo l'impostazione dell'associazione: nessun
 * controllo, avviso (avvisi()) o blocco del check-in con certificato
 * scaduto o mancante. Con l'ambito "solo lezioni" i chiamanti passano
 * $attivitaSportiva = false per eventi non legati a un corso e per le
 * presenze in sede (vedi AsdSettings::certificatoPerCheckin).
 */
class IdentificaSocio
{
    public function __construct(private readonly CertificatiMedici $certificati) {}

    /**
     * Socio ammesso al check-in.
     *
     * Ordine di ricerca: socio_id (scelto dalla ricerca per nome, issue #50)
     * → tessera_id (dal QR) → numero_tessera → numero_socio.
     * Il socio è cercato con Socio::query(): valgono il tenant e il perimetro
     * di sede dell'operatore, quindi un socio_id fuori perimetro è "non trovato".
     *
     * @param  array{socio_id?: string|null, tessera_id?: string|null, numero_tessera?: string|null, numero_socio?: string|null}  $dati
     * @param  bool  $attivitaSportiva  il check-in è per un'attività per cui vale il certificato medico
     *
     * @throws SocioNonAmmessoException
     */
    public function identifica(array $dati, bool $attivitaSportiva = true): Socio
    {
        if (! empty($dati['socio_id'])) {
            return $this->ammesso(Socio::query()->whereKey($dati['socio_id'])->first(), $attivitaSportiva);
        }

        $socioId = $this->socioIdDaIdentificativi($dati);

        if ($socioId === null) {
            throw new SocioNonAmmessoException(
                'Socio non identificato. Fornisci tessera, numero tessera o numero socio.',
                SocioNonAmmessoException::NON_TROVATO,
                404,
            );
        }

        return $this->ammesso(Socio::query()->find($socioId), $attivitaSportiva);
    }

    /**
     * Verifica un socio già risolto (o null se non trovato nel perimetro).
     *
     * @param  bool  $attivitaSportiva  controlla anche il certificato medico (modalità ASD in blocco)
     *
     * @throws SocioNonAmmessoException
     */
    public function ammesso(?Socio $socio, bool $attivitaSportiva = true): Socio
    {
        if ($socio === null) {
            throw new SocioNonAmmessoException(
                'Socio non trovato nell\'associazione.',
                SocioNonAmmessoException::NON_TROVATO,
                404,
            );
        }

        if (! $socio->isAttivo()) {
            throw new SocioNonAmmessoException(
                'Il socio non è attivo (stato: '.$socio->stato.').',
                SocioNonAmmessoException::NON_ATTIVO,
                400,
                $socio,
            );
        }

        $this->controllaTessera($socio);

        if ($attivitaSportiva) {
            $this->controllaCertificato($socio);
        }

        return $socio;
    }

    /**
     * Socio con tessere ma nessuna valida (scadute, annullate, sospese): il
     * tesseramento non è stato rinnovato, il check-in va rifiutato con lo
     * stesso criterio della verifica pubblica (Tessera::isValida). Un socio
     * senza alcuna tessera emessa resta identificabile per numero socio.
     * Contano tutte le tessere, anche fuori dal perimetro di sede
     * dell'operatore: una tessera valida emessa altrove vale comunque.
     *
     * @param  CarbonInterface|null  $lettaIl  lettura fatta prima, senza rete: vale la tessera di quel giorno, anche se nel frattempo è scaduta
     *
     * @throws SocioNonAmmessoException
     */
    public function controllaTessera(Socio $socio, ?CarbonInterface $lettaIl = null): void
    {
        $tessere = Tessera::withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id);
        $valide = $lettaIl === null
            ? (clone $tessere)->valide()
            : (clone $tessere)->whereIn('stato', [Tessera::STATO_ATTIVA, Tessera::STATO_SCADUTA])->whereDate('data_scadenza', '>=', $lettaIl->toDateString());

        if ((clone $tessere)->exists() && ! $valide->exists()) {
            throw new SocioNonAmmessoException(
                'Tessera scaduta o non rinnovata: il socio non ha una tessera valida.',
                SocioNonAmmessoException::TESSERA_NON_VALIDA,
                400,
                $socio,
            );
        }
    }

    /**
     * Lettura fatta senza rete e mandata dopo: tessera e certificato devono
     * valere quel giorno, non quello dell'invio. L'ora arriva dal telefono e
     * non basta: conta almeno il giorno dell'evento, o adesso (null) se
     * l'evento deve ancora venire.
     */
    public static function giornoLettura(Evento $evento, ?CarbonInterface $lettaIl): ?CarbonInterface
    {
        $giorno = CarbonImmutable::parse($evento->data_evento->toDateString());

        return $lettaIl === null || $giorno->gt(OraItaliana::oggi()) ? null : $lettaIl->max($giorno);
    }

    /**
     * Certificato medico (modalità ASD in blocco): scaduto o mancante non
     * entra. Il socio va nell'eccezione perché chi non può vederlo riceva il
     * rifiuto generico: il certificato è un dato sanitario.
     *
     * @param  CarbonInterface|null  $giorno  il giorno a cui deve valere (vedi giornoLettura), null per oggi
     *
     * @throws SocioNonAmmessoException
     */
    public function controllaCertificato(Socio $socio, ?CarbonInterface $giorno = null): void
    {
        $asd = $this->impostazioniAsd($socio);
        if ($asd === null || $asd->certificato_blocco_checkin !== AsdSettings::CHECKIN_BLOCCO) {
            return;
        }

        $oggi = $giorno === null ? null : Carbon::parse($giorno->toDateString());
        $documento = $this->certificati->documentoCorrente($socio, $oggi);
        $stato = $this->certificati->valuta($socio, $documento, $asd, $oggi);
        if (in_array($stato, CertificatiMedici::STATI_NON_VALIDI, true)) {
            throw new SocioNonAmmessoException(
                $this->certificati->descrizione($stato, $documento).' Check-in non consentito.',
                SocioNonAmmessoException::CERTIFICATO_NON_VALIDO,
                400,
                $socio,
            );
        }
    }

    /**
     * Avvisi sul certificato medico per un socio ammesso (modalità ASD in
     * avviso o in blocco): certificato scaduto o mancante (solo in avviso,
     * in blocco il check-in è già rifiutato) e in scadenza. Da mostrare solo
     * a chi può vedere il socio.
     *
     * @param  bool  $attivitaSportiva  il check-in è per un'attività per cui vale il certificato medico
     * @return list<string>
     */
    public function avvisi(Socio $socio, bool $attivitaSportiva = true, ?CarbonInterface $giorno = null): array
    {
        $asd = $this->impostazioniAsd($socio);
        if (! $attivitaSportiva || $asd === null || $asd->certificato_blocco_checkin === AsdSettings::CHECKIN_NESSUNO) {
            return [];
        }

        $oggi = $giorno === null ? null : Carbon::parse($giorno->toDateString());
        $documento = $this->certificati->documentoCorrente($socio, $oggi);
        $stato = $this->certificati->valuta($socio, $documento, $asd, $oggi);

        if ($stato === CertificatiMedici::STATO_IN_SCADENZA || in_array($stato, CertificatiMedici::STATI_NON_VALIDI, true)) {
            return [$this->certificati->descrizione($stato, $documento)];
        }

        return [];
    }

    /** Impostazioni ASD dell'associazione del socio, null se la modalità è spenta. */
    private function impostazioniAsd(Socio $socio): ?AsdSettings
    {
        $associazione = $socio->relationLoaded('associazione') && $socio->associazione !== null
            ? $socio->associazione
            : Associazione::query()->find($socio->associazione_id);

        $asd = $associazione?->asd();

        return $asd !== null && $asd->attiva ? $asd : null;
    }

    /**
     * @param  array{tessera_id?: string|null, numero_tessera?: string|null, numero_socio?: string|null}  $dati
     */
    private function socioIdDaIdentificativi(array $dati): ?string
    {
        $socioId = null;

        if (! empty($dati['tessera_id'])) {
            $socioId = Tessera::query()
                ->whereKey($dati['tessera_id'])
                ->value('socio_id');
        }

        if ($socioId === null && ! empty($dati['numero_tessera'])) {
            $socioId = Tessera::query()
                ->where('numero_tessera', $dati['numero_tessera'])
                ->orderByDesc('anno_validita')
                ->value('socio_id');
        }

        if ($socioId === null && ! empty($dati['numero_socio'])) {
            $socioId = Socio::query()
                ->where('numero_socio', $dati['numero_socio'])
                ->value('id');
        }

        return $socioId !== null ? (string) $socioId : null;
    }
}
