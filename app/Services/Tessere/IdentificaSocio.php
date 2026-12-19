<?php

namespace App\Services\Tessere;

use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Tessera;

/**
 * Identificazione del socio per i check-in (eventi, kiosk delle presenze in
 * sede): dalla tessera letta (QR) o dagli identificativi digitati, con le
 * verifiche comuni (socio attivo, tessera valida).
 *
 * Estratto da Tessere\CheckinController (issue #49): stessi codici e stessi
 * messaggi di errore per tutti gli scanner.
 */
class IdentificaSocio
{
    /**
     * Socio ammesso al check-in.
     *
     * Ordine di ricerca: socio_id (scelto dalla ricerca per nome, issue #50)
     * → tessera_id (dal QR) → numero_tessera → numero_socio.
     * Il socio è cercato con Socio::query(): valgono il tenant e il perimetro
     * di sede dell'operatore, quindi un socio_id fuori perimetro è "non trovato".
     *
     * @param  array{socio_id?: string|null, tessera_id?: string|null, numero_tessera?: string|null, numero_socio?: string|null}  $dati
     *
     * @throws SocioNonAmmessoException
     */
    public function identifica(array $dati): Socio
    {
        if (! empty($dati['socio_id'])) {
            return $this->ammesso(Socio::query()->whereKey($dati['socio_id'])->first());
        }

        $socioId = $this->socioIdDaIdentificativi($dati);

        if ($socioId === null) {
            throw new SocioNonAmmessoException(
                'Socio non identificato. Fornisci tessera, numero tessera o numero socio.',
                SocioNonAmmessoException::NON_TROVATO,
                404,
            );
        }

        return $this->ammesso(Socio::query()->find($socioId));
    }

    /**
     * Verifica un socio già risolto (o null se non trovato nel perimetro).
     *
     * @throws SocioNonAmmessoException
     */
    public function ammesso(?Socio $socio): Socio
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

        // Socio con tessere ma nessuna valida (scadute, annullate, sospese):
        // il tesseramento non è stato rinnovato, il check-in va rifiutato con
        // lo stesso criterio della verifica pubblica (Tessera::isValida).
        // Un socio senza alcuna tessera emessa resta identificabile per numero socio.
        // Tutte le tessere del socio, anche fuori dal perimetro di sede
        // dell'operatore: una tessera valida emessa altrove vale comunque
        $tessereSocio = Tessera::withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id);

        if ((clone $tessereSocio)->exists() && ! (clone $tessereSocio)->valide()->exists()) {
            throw new SocioNonAmmessoException(
                'Tessera scaduta o non rinnovata: il socio non ha una tessera valida.',
                SocioNonAmmessoException::TESSERA_NON_VALIDA,
                400,
                $socio,
            );
        }

        // ASD e SSD (#83): con il controllo attivo serve un certificato
        // medico sportivo non scaduto. Il motivo resta nascosto a chi non
        // può vedere il socio (rifiutoPer), come per la tessera.
        $this->verificaCertificato($socio);

        return $socio;
    }

    /**
     * Con il controllo dei certificati attivo, il socio senza un certificato
     * medico valido non è ammesso. Usato anche dal check-in dei biglietti,
     * che rifiuta il solo posto del socio e non gli ospiti. Il socio che non
     * ha ancora compiuto 6 anni è in regola se l'esenzione è attiva (#101).
     * Senza la modalità ASD/SSD (#116) non si controlla.
     *
     * @throws SocioNonAmmessoException
     */
    public function verificaCertificato(Socio $socio): void
    {
        // Solo con la modalità ASD/SSD (#116): spenta, il controllo non c'è
        $associazione = $socio->associazione()->withoutGlobalScopes()->first();
        if ($associazione === null || ! $associazione->isSportiva()) {
            return;
        }

        $impostazioni = $associazione->certificatiMedici();
        if (! $impostazioni->obbligatorio_checkin || $impostazioni->esente($socio)) {
            return;
        }

        if (! $this->haCertificatoValido($socio)) {
            throw new SocioNonAmmessoException(
                'Certificato medico mancante o scaduto.',
                SocioNonAmmessoException::CERTIFICATO_NON_VALIDO,
                400,
                $socio,
            );
        }
    }

    /**
     * Un certificato medico (agonistico o non agonistico) con scadenza
     * indicata e non ancora passata. Senza data di scadenza non vale: il
     * certificato sportivo scade sempre. Come per le tessere, vale anche un
     * certificato caricato fuori dal perimetro di sede dell'operatore.
     */
    private function haCertificatoValido(Socio $socio): bool
    {
        return DocumentoSocio::withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->whereNull('deleted_at')
            ->whereIn('tipo_documento', DocumentoSocio::TIPI_CERTIFICATO_MEDICO)
            ->whereDate('data_scadenza', '>=', now()->toDateString())
            ->exists();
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
