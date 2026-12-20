<?php

namespace App\Services\Asd;

use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Settings\AsdSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Stato del certificato medico dei soci (modalità ASD/SSD, issue #83).
 *
 * Il certificato corrente è il documento "certificato_medico" non
 * eliminato con la scadenza più lontana: un certificato rinnovato prende
 * il posto del precedente anche se quello non è ancora scaduto. I
 * documenti senza data di scadenza non contano (per la modalità ASD la
 * scadenza è obbligatoria in caricamento).
 *
 * L'esenzione per età si calcola dalla data di nascita rispetto all'età
 * configurata, senza bisogno di caricare nulla; la dichiarazione di
 * esenzione caricata (sottotipo esenzione_under6) vale fino alla sua
 * scadenza.
 *
 * Fase 5: un certificato caricato dal modulo pubblico nasce "da verificare"
 * (verificato_at null) e non vale per il controllo al check-in finché la
 * segreteria non lo verifica. Un certificato verificato e non scaduto resta
 * il corrente anche se ne arriva uno più recente da verificare; senza un
 * verificato valido il corrente è quello da verificare.
 */
class CertificatiMedici
{
    public const STATO_VALIDO = 'valido';

    public const STATO_IN_SCADENZA = 'in_scadenza';

    public const STATO_SCADUTO = 'scaduto';

    public const STATO_MANCANTE = 'mancante';

    public const STATO_ESENTE = 'esente';

    /** Caricato dal modulo pubblico, non ancora verificato dalla segreteria. */
    public const STATO_DA_VERIFICARE = 'da_verificare';

    /** @var array<string, string> */
    public const ETICHETTE = [
        self::STATO_VALIDO => 'Valido',
        self::STATO_IN_SCADENZA => 'In scadenza',
        self::STATO_SCADUTO => 'Scaduto',
        self::STATO_MANCANTE => 'Mancante',
        self::STATO_DA_VERIFICARE => 'Da verificare',
        self::STATO_ESENTE => 'Esente',
    ];

    /** Classi dei badge (subtle, DESIGN.md). */
    public const BADGE = [
        self::STATO_VALIDO => 'bg-success',
        self::STATO_IN_SCADENZA => 'bg-warning',
        self::STATO_SCADUTO => 'bg-danger',
        self::STATO_MANCANTE => 'bg-danger',
        self::STATO_DA_VERIFICARE => 'bg-info',
        self::STATO_ESENTE => 'bg-secondary',
    ];

    /** Stati che non permettono l'attività sportiva (blocco o avviso al check-in). */
    public const STATI_NON_VALIDI = [self::STATO_SCADUTO, self::STATO_MANCANTE, self::STATO_DA_VERIFICARE];

    /**
     * Certificato corrente del socio, fuori dagli scope di tenant e sede
     * (al check-in l'operatore può avere un perimetro di sede più stretto).
     */
    public function documentoCorrente(Socio $socio, ?Carbon $oggi = null): ?DocumentoSocio
    {
        $documenti = DocumentoSocio::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)
            ->whereNotNull('data_scadenza')
            ->orderByDesc('data_scadenza')
            ->orderByDesc('created_at')
            // Spareggio univoco, lo stesso dell'elenco
            ->orderByDesc('id')
            ->get();

        return $this->scegli($documenti, $oggi);
    }

    /**
     * Il corrente tra i certificati di un socio, in ordine di scadenza
     * decrescente: il verificato più lontano se non è scaduto, altrimenti
     * quello da verificare non scaduto più lontano, altrimenti il
     * verificato (scaduto) o il primo.
     *
     * @param  Collection<int, DocumentoSocio>  $documenti
     */
    private function scegli(Collection $documenti, ?Carbon $oggi = null): ?DocumentoSocio
    {
        $oggi = ($oggi ?? now())->copy()->startOfDay();

        $verificato = $documenti->first(fn (DocumentoSocio $d) => $d->verificato_at !== null);
        if ($verificato !== null && $verificato->data_scadenza?->copy()->startOfDay()->gte($oggi)) {
            return $verificato;
        }

        $daVerificare = $documenti->first(fn (DocumentoSocio $d) => $d->verificato_at === null
            && $d->data_scadenza?->copy()->startOfDay()->gte($oggi));

        return $daVerificare ?? $verificato ?? $documenti->first();
    }

    /** Stato dato il certificato corrente già caricato. */
    public function valuta(Socio $socio, ?DocumentoSocio $documento, AsdSettings $asd, ?Carbon $oggi = null): string
    {
        $oggi = ($oggi ?? now())->copy()->startOfDay();

        if ($this->esentePerEta($socio, $asd, $oggi)) {
            return self::STATO_ESENTE;
        }

        if ($documento === null || $documento->data_scadenza === null) {
            return self::STATO_MANCANTE;
        }

        $scadenza = $documento->data_scadenza->copy()->startOfDay();

        if ($scadenza->lt($oggi)) {
            return self::STATO_SCADUTO;
        }

        if ($documento->verificato_at === null) {
            return self::STATO_DA_VERIFICARE;
        }

        if ($documento->sottotipo === DocumentoSocio::SOTTOTIPO_ESENZIONE) {
            return self::STATO_ESENTE;
        }

        return $scadenza->lte($oggi->copy()->addDays($asd->giorniInScadenza()))
            ? self::STATO_IN_SCADENZA
            : self::STATO_VALIDO;
    }

    /** Il socio ha meno anni dell'età di esenzione configurata (0 = nessuna esenzione). */
    public function esentePerEta(Socio $socio, AsdSettings $asd, ?Carbon $oggi = null): bool
    {
        if ($asd->certificato_eta_esenzione <= 0 || $socio->data_nascita === null) {
            return false;
        }

        return $socio->data_nascita->copy()->startOfDay()->addYears($asd->certificato_eta_esenzione)
            ->gt(($oggi ?? now())->copy()->startOfDay());
    }

    /**
     * Frase per operatori e soci: "Certificato medico scaduto il 10/03/2026".
     */
    public function descrizione(string $stato, ?DocumentoSocio $documento): string
    {
        $data = $documento?->data_scadenza?->format('d/m/Y');

        return match ($stato) {
            self::STATO_SCADUTO => 'Certificato medico scaduto il '.$data.'.',
            self::STATO_MANCANTE => 'Certificato medico mancante.',
            self::STATO_IN_SCADENZA => 'Certificato medico in scadenza il '.$data.'.',
            self::STATO_ESENTE => 'Esente dal certificato medico.',
            self::STATO_DA_VERIFICARE => 'Certificato medico caricato dal modulo pubblico, da verificare.',
            default => 'Certificato medico valido fino al '.$data.'.',
        };
    }

    /**
     * Soci attivi del perimetro dell'utente con certificato corrente e
     * stato, in ordine alfabetico. Due query in tutto: lo stato dipende
     * dalla data di nascita e dalle impostazioni, quindi si calcola qui e
     * non in SQL.
     *
     * @return Collection<int, CertificatoSocio>
     */
    public function elenco(AsdSettings $asd, ?Carbon $oggi = null): Collection
    {
        $documenti = DocumentoSocio::query()
            ->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)
            ->whereNotNull('data_scadenza')
            ->orderByDesc('data_scadenza')
            ->orderByDesc('created_at')
            // Stesso spareggio di documentoCorrente()
            ->orderByDesc('id')
            ->get()
            ->groupBy('socio_id');

        return Socio::query()
            ->where('stato', Socio::STATO_ATTIVO)
            ->orderBy('cognome')
            ->orderBy('nome')
            ->get(['id', 'associazione_id', 'sede_id', 'nome', 'cognome', 'numero_socio', 'data_nascita', 'stato'])
            ->map(function (Socio $socio) use ($documenti, $asd, $oggi): CertificatoSocio {
                $documento = $this->scegli($documenti->get($socio->id, new Collection), $oggi);

                return new CertificatoSocio($socio, $documento, $this->valuta($socio, $documento, $asd, $oggi));
            })
            ->values();
    }

    /**
     * Numero di soci per stato (tutti gli stati, anche a zero).
     *
     * @param  Collection<int, CertificatoSocio>  $elenco
     * @return array<string, int>
     */
    public function conteggi(Collection $elenco): array
    {
        $conteggi = array_fill_keys(array_keys(self::ETICHETTE), 0);
        foreach ($elenco as $riga) {
            $conteggi[$riga->stato]++;
        }

        return $conteggi;
    }
}
