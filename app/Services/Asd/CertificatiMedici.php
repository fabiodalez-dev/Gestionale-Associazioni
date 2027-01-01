<?php

namespace App\Services\Asd;

use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
 * configurata, senza bisogno di caricare nulla, e non vale per chi ha un
 * certificato corrente agonistico verificato e valido; la dichiarazione
 * di esenzione caricata (sottotipo esenzione_under6) vale fino alla sua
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
        $oggi = ($oggi ?? OraItaliana::giorno())->copy()->startOfDay();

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
        $oggi = ($oggi ?? OraItaliana::giorno())->copy()->startOfDay();

        if ($this->esentePerEta($socio, $asd, $oggi, $documento)) {
            return self::STATO_ESENTE;
        }

        return $this->statoDocumento($documento, $asd, $oggi);
    }

    /**
     * Stato dato dal solo certificato, senza l'esenzione per età: mancante,
     * scaduto, da verificare, esente (dichiarazione di esenzione), in
     * scadenza o valido.
     */
    public function statoDocumento(?DocumentoSocio $documento, AsdSettings $asd, ?Carbon $oggi = null): string
    {
        $oggi = ($oggi ?? OraItaliana::giorno())->copy()->startOfDay();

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

    /**
     * Il socio alla data indicata (default oggi) ha meno anni dell'età di
     * esenzione configurata (0 = nessuna esenzione). Con un certificato
     * corrente agonistico verificato e valido a quella data non è esente:
     * fa attività agonistica, per cui l'esenzione non vale. Un agonistico
     * scaduto (es. della stagione passata) o da verificare non la toglie.
     */
    public function esentePerEta(Socio $socio, AsdSettings $asd, ?Carbon $oggi = null, ?DocumentoSocio $documento = null): bool
    {
        $oggi = ($oggi ?? OraItaliana::giorno())->copy()->startOfDay();

        if ($asd->certificato_eta_esenzione <= 0 || $socio->data_nascita === null
            || $this->agonisticoValido($documento, $oggi)) {
            return false;
        }

        return $socio->data_nascita->copy()->startOfDay()->addYears($asd->certificato_eta_esenzione)
            ->gt($oggi);
    }

    /** Certificato agonistico verificato e non scaduto alla data. */
    private function agonisticoValido(?DocumentoSocio $documento, Carbon $oggi): bool
    {
        return $documento !== null
            && $documento->sottotipo === DocumentoSocio::SOTTOTIPO_AGONISTICO
            && $documento->verificato_at !== null
            && $documento->data_scadenza !== null
            && $documento->data_scadenza->copy()->startOfDay()->gte($oggi);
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
     * Numero di soci attivi del perimetro per stato (tutti gli stati, anche
     * a zero), con una query aggregata: per la dashboard, senza caricare
     * soci e certificati. Stesso risultato di conteggi(elenco()).
     *
     * @return array<string, int>
     */
    public function conteggiAggregati(AsdSettings $asd, ?Carbon $oggi = null): array
    {
        $conteggi = array_fill_keys(array_keys(self::ETICHETTE), 0);

        $righe = DB::query()
            ->fromSub($this->queryStati($asd, $oggi), 'stati')
            ->selectRaw('stato, count(*) as numero')
            ->groupBy('stato')
            ->pluck('numero', 'stato');

        foreach ($righe as $stato => $numero) {
            $conteggi[(string) $stato] = (int) $numero;
        }

        return $conteggi;
    }

    /**
     * I primi $limite soci attivi del perimetro con il certificato scaduto
     * o in scadenza, per data di scadenza (poi cognome e nome): query
     * aggregata, poi si caricano solo i soci e i certificati mostrati.
     *
     * @return Collection<int, CertificatoSocio>
     */
    public function daSistemare(AsdSettings $asd, int $limite, ?Carbon $oggi = null): Collection
    {
        $righe = DB::query()
            ->fromSub($this->queryStati($asd, $oggi), 'stati')
            ->whereIn('stato', [self::STATO_SCADUTO, self::STATO_IN_SCADENZA])
            ->orderBy('data_scadenza')
            ->orderBy('cognome')
            ->orderBy('nome')
            ->orderBy('socio_id')
            ->limit($limite)
            ->get(['socio_id', 'documento_id', 'stato']);

        if ($righe->isEmpty()) {
            return new Collection;
        }

        $soci = Socio::query()->withoutGlobalScopes()->whereKey($righe->pluck('socio_id')->all())
            ->get(['id', 'associazione_id', 'sede_id', 'nome', 'cognome', 'numero_socio', 'data_nascita', 'stato'])
            ->keyBy('id');
        $documenti = DocumentoSocio::query()->withoutGlobalScopes()->whereKey($righe->pluck('documento_id')->all())->get()->keyBy('id');

        return $righe
            ->filter(fn (object $riga) => $soci->has($riga->socio_id) && $documenti->has($riga->documento_id))
            ->map(fn (object $riga) => new CertificatoSocio($soci->get($riga->socio_id), $documenti->get($riga->documento_id), (string) $riga->stato))
            ->values();
    }

    /**
     * Una riga per socio attivo del perimetro (scope di tenant e di sede di
     * Socio): socio_id, cognome, nome, documento_id e data_scadenza del
     * certificato corrente, stato. Il corrente si sceglie come in scegli()
     * e lo stato si calcola come in valuta(), in SQL.
     *
     * Le date si confrontano con stringhe Y-m-d e il giorno dopo al posto
     * di <= e >: le colonne date possono contenere anche l'ora (SQLite).
     */
    private function queryStati(AsdSettings $asd, ?Carbon $oggi = null): QueryBuilder
    {
        $oggi = ($oggi ?? OraItaliana::giorno())->copy()->startOfDay();
        $giorno = $oggi->toDateString();

        // Certificato con scadenza del socio, ordinato come documentoCorrente()
        $candidato = fn (callable $filtro): QueryBuilder => tap(
            DB::table('documenti_socio as d')
                ->select('d.id')
                ->whereColumn('d.socio_id', 'soci.id')
                ->whereNull('d.deleted_at')
                ->where('d.tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)
                ->whereNotNull('d.data_scadenza')
                ->orderByDesc('d.data_scadenza')
                ->orderByDesc('d.created_at')
                ->orderByDesc('d.id')
                ->limit(1),
            $filtro,
        );

        // scegli(): il verificato non scaduto, poi quello da verificare non
        // scaduto, poi il verificato (scaduto), poi il primo
        $scelte = [
            $candidato(fn (QueryBuilder $q) => $q->whereNotNull('d.verificato_at')->where('d.data_scadenza', '>=', $giorno)),
            $candidato(fn (QueryBuilder $q) => $q->whereNull('d.verificato_at')->where('d.data_scadenza', '>=', $giorno)),
            $candidato(fn (QueryBuilder $q) => $q->whereNotNull('d.verificato_at')),
            $candidato(fn (QueryBuilder $q) => $q),
        ];
        $sql = 'coalesce('.implode(', ', array_map(fn (QueryBuilder $q) => '('.$q->toSql().')', $scelte)).')';
        $legami = array_merge(...array_map(fn (QueryBuilder $q) => $q->getBindings(), $scelte));

        $correnti = Socio::query()
            ->where('soci.stato', Socio::STATO_ATTIVO)
            ->select(['soci.id as socio_id', 'soci.cognome', 'soci.nome', 'soci.data_nascita'])
            ->selectRaw($sql.' as documento_id', $legami);

        // valuta(): esenzione per età (non con un certificato agonistico
        // verificato e valido), poi lo stato dato dal documento
        $casi = [];
        $legamiStato = [];
        if ($asd->certificato_eta_esenzione > 0) {
            // Nato dal giorno dopo questa data: a oggi ha meno anni dell'età
            // di esenzione (senza overflow: stesso esito di esentePerEta()
            // anche per i nati il 29 febbraio)
            $casi[] = 'when c.data_nascita is not null and c.data_nascita >= ?'
                .' and (d.id is null or d.sottotipo is null or d.sottotipo <> ? or d.verificato_at is null or d.data_scadenza < ?)'
                ." then '".self::STATO_ESENTE."'";
            $legamiStato[] = $oggi->copy()->subYearsNoOverflow($asd->certificato_eta_esenzione)->addDay()->toDateString();
            $legamiStato[] = DocumentoSocio::SOTTOTIPO_AGONISTICO;
            $legamiStato[] = $giorno;
        }
        $casi[] = "when d.id is null then '".self::STATO_MANCANTE."'";
        $casi[] = "when d.data_scadenza < ? then '".self::STATO_SCADUTO."'";
        $legamiStato[] = $giorno;
        $casi[] = "when d.verificato_at is null then '".self::STATO_DA_VERIFICARE."'";
        $casi[] = "when d.sottotipo = ? then '".self::STATO_ESENTE."'";
        $legamiStato[] = DocumentoSocio::SOTTOTIPO_ESENZIONE;
        $casi[] = "when d.data_scadenza < ? then '".self::STATO_IN_SCADENZA."'";
        $legamiStato[] = $oggi->copy()->addDays($asd->giorniInScadenza() + 1)->toDateString();

        return DB::query()
            ->fromSub($correnti, 'c')
            ->leftJoin('documenti_socio as d', 'd.id', '=', 'c.documento_id')
            ->select(['c.socio_id', 'c.cognome', 'c.nome', 'c.documento_id', 'd.data_scadenza'])
            ->selectRaw('case '.implode(' ', $casi)." else '".self::STATO_VALIDO."' end as stato", $legamiStato);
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
