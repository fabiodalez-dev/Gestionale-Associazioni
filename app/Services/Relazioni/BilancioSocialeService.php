<?php

namespace App\Services\Relazioni;

use App\Models\Associazione;
use App\Models\BilancioSociale;
use App\Models\Carica;
use App\Models\Evento;
use App\Models\IndicatoreProgetto;
use App\Models\Movimento;
use App\Models\Progetto;
use App\Models\Proposta;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\TurnoAssegnazione;
use App\Models\VotazioneRiunione;
use App\Services\Beneficiari\ServiziErogati;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Struttura\LogoAssociazione;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Support\OraItaliana;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Documento;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Dati del bilancio sociale (issue #15) calcolati dal gestionale per le
 * sezioni delle linee guida: ente, governo e partecipazione, persone,
 * attività, situazione economica, con il confronto con l'anno precedente
 * (dalle Statistiche annuali). Il risultato è salvato come snapshot nel
 * bilancio: rigenerarlo aggiorna i numeri senza toccare i testi né le
 * immagini scelte dalla galleria degli eventi dell'anno.
 */
class BilancioSocialeService
{
    /** Immagini della galleria eventi per sezione del bilancio. */
    public const MAX_IMMAGINI_SEZIONE = 4;

    public function __construct(
        private readonly StatisticheAnnualiService $statistiche,
        private readonly ServiziErogati $servizi,
        private readonly ValoreVolontariato $volontariato,
        private readonly LogoAssociazione $logo,
    ) {}

    public function pdf(BilancioSociale $bilancio, Associazione $associazione): Documento
    {
        // Stesso brand degli altri PDF: logo e colore dei moduli
        return Pdf::loadView('relazioni.bilancio-sociale.pdf', [
            'bilancio' => $bilancio->load('verbale'),
            'associazione' => $associazione,
            'logoImg' => $this->logo->imgPdf($associazione, 'height:90px; width:auto;'),
            'colore' => $associazione->moduli()->colore_primario,
            'immagini' => $this->immaginiPdf($bilancio),
        ])->setOption('isRemoteEnabled', false);
    }

    public function genera(Associazione $associazione, int $anno): BilancioSociale
    {
        $bilancio = BilancioSociale::query()->firstOrNew(
            ['anno' => $anno],
            ['associazione_id' => $associazione->id],
        );

        $bilancio->fill(['dati' => $this->calcola($associazione, $anno), 'generato_at' => now()])->save();

        return $bilancio;
    }

    /**
     * @return array<string, mixed>
     */
    public function calcola(Associazione $associazione, int $anno): array
    {
        $calendario = CalendarioEsercizi::per($associazione);
        [$inizio, $fine] = $calendario->giorni($anno);
        $confronto = $this->statistiche->confronto($anno);

        return [
            'anno' => $anno,
            'etichetta' => $calendario->etichetta($anno),
            'al' => $calendario->al($anno)->format('d/m/Y'),
            'ente' => [
                'nome' => $associazione->nome,
                'codice_fiscale' => $associazione->codice_fiscale,
                'indirizzo' => trim(implode(' ', array_filter([$associazione->indirizzo, $associazione->cap, $associazione->citta, $associazione->provincia ? "({$associazione->provincia})" : null]))),
                // Missione: la descrizione pubblica configurata per il mini-sito
                'missione' => filled($associazione->descrizione_pubblica) ? trim((string) $associazione->descrizione_pubblica) : null,
                'sedi' => Sede::query()->orderBy('nome')->pluck('nome')->all(),
            ],
            'governo' => $this->governo($inizio, $fine),
            'persone' => $this->persone($inizio, $fine, $confronto),
            'attivita' => $this->attivita($inizio, $fine, $confronto),
            'economia' => $this->economia($inizio, $fine, $confronto),
            'confronto' => [
                'anno_precedente' => $confronto['anno_precedente'],
                'etichetta_precedente' => $confronto['etichetta_precedente'],
                'precedente' => $confronto['precedente'],
                'variazioni' => $confronto['variazioni'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function governo(string $inizio, string $fine): array
    {
        $cariche = Carica::query()
            ->whereDate('inizio', '<=', $fine)
            ->where(fn ($q) => $q->whereNull('fine')->orWhereDate('fine', '>=', $fine))
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->orderBy('ruolo')
            ->get()
            ->map(fn (Carica $c) => ['ruolo' => $c->ruolo, 'nome' => $c->socio?->nome_completo])
            ->values()
            ->all();

        $riunioni = Riunione::query()
            ->tap($this->tra('data_ora', $inizio, $fine))
            ->where('stato', Riunione::STATO_SVOLTA)
            ->get(['id', 'organo']);

        $assemblee = $riunioni->filter(fn (Riunione $r) => $r->isAssemblea());

        // Partecipazione media alle assemblee: presenti su aventi diritto al voto
        $partecipazione = $assemblee->map(function (Riunione $r) {
            $aventi = RiunionePartecipante::query()->where('riunione_id', $r->id)->where('avente_diritto_voto', true)->count();
            $presenti = RiunionePartecipante::query()->where('riunione_id', $r->id)->where('avente_diritto_voto', true)
                ->where('stato', RiunionePartecipante::STATO_CONFERMATO)->count();

            return $aventi > 0 ? $presenti / $aventi * 100 : null;
        })->filter(fn ($v) => $v !== null);

        return [
            'cariche' => $cariche,
            'riunioni_direttivo' => $riunioni->where('organo', Riunione::ORGANO_DIRETTIVO)->count(),
            'assemblee' => $assemblee->count(),
            'partecipazione_assemblee' => $partecipazione->isEmpty() ? null : round($partecipazione->avg(), 1),
            'decisioni' => VotazioneRiunione::query()->approvate()->whereHas('riunione', $this->tra('data_ora', $inizio, $fine))->count(),
            'proposte_presentate' => Proposta::query()->whereBetween('created_at', OraItaliana::periodo($inizio, $fine))->count(),
            'proposte_accolte' => Proposta::query()->where('stato', Proposta::STATO_ACCOLTA)->whereBetween('esito_at', OraItaliana::periodo($inizio, $fine))->count(),
        ];
    }

    /**
     * @param  array<string, mixed>  $confronto
     * @return array<string, mixed>
     */
    private function persone(string $inizio, string $fine, array $confronto): array
    {
        $soci = Socio::query()
            ->withoutGlobalScope('sede')
            ->ammessi()
            ->whereDate('data_iscrizione', '<=', $fine)
            ->whereDoesntHave('cessazioni', fn ($q) => $q->whereDate('data', '<=', $fine));

        $elenco = (clone $soci)
            ->with(['tipoSocio:id,nome', 'sede' => fn ($q) => $q->withoutGlobalScopes()->select(['id', 'nome'])])
            ->get(['id', 'tipo_socio_id', 'sede_id']);

        $perTipo = $elenco
            ->groupBy(fn (Socio $s) => $s->tipoSocio->nome ?? 'Senza tipo')
            ->map->count()
            ->sortDesc()
            ->all();

        $perSede = $elenco
            ->groupBy(fn (Socio $s) => $s->sede->nome ?? 'Senza sede')
            ->map->count()
            ->sortDesc()
            ->all();

        $volontari = TurnoAssegnazione::query()
            ->whereHas('turno', $this->tra('data', $inizio, $fine))
            ->whereNotNull('ore_effettive')
            ->distinct()
            ->count('socio_id');

        // Mansioni svolte dai volontari nei turni dell'anno (dalla mansione del turno)
        $mansioni = TurnoAssegnazione::query()
            ->whereHas('turno', $this->tra('data', $inizio, $fine))
            ->whereNotNull('ore_effettive')
            ->with(['turno' => fn ($q) => $q->select(['id', 'mansione_id']), 'turno.mansione:id,nome'])
            ->get(['id', 'turno_id', 'socio_id', 'ore_effettive'])
            ->groupBy(fn (TurnoAssegnazione $a) => $a->turno?->mansione->nome ?? 'Senza mansione')
            ->map(fn (Collection $assegnazioni) => [
                'volontari' => $assegnazioni->pluck('socio_id')->unique()->count(),
                'ore' => round((float) $assegnazioni->sum('ore_effettive'), 1),
            ])
            ->sortByDesc('ore')
            ->all();

        $ore = $this->volontariato->totali($inizio, $fine);

        return [
            'soci_fine_anno' => (clone $soci)->count(),
            'soci_per_tipo' => $perTipo,
            'soci_per_sede' => $perSede,
            'nuovi_soci' => $confronto['corrente']['nuovi_soci'],
            'cessazioni' => $confronto['corrente']['cessazioni'],
            'volontari' => $volontari,
            'ore_volontariato' => $confronto['corrente']['ore_volontariato'],
            'mansioni_volontari' => $mansioni,
            'valore_volontariato' => $ore['valore'],
            'ore_senza_tariffa' => $ore['senza_tariffa'],
        ];
    }

    /**
     * @param  array<string, mixed>  $confronto
     * @return array<string, mixed>
     */
    private function attivita(string $inizio, string $fine, array $confronto): array
    {
        // Il documento è pubblico: un progetto in bozza non si racconta ancora
        $progetti = Progetto::query()
            ->where('stato', '!=', Progetto::STATO_BOZZA)
            ->whereDate('dal', '<=', $fine)
            ->where(fn ($q) => $q->whereNull('al')->orWhereDate('al', '>=', $inizio))
            ->withCount(['milestones', 'milestones as milestones_completate_count' => fn ($q) => $q->whereNotNull('completata_at')])
            ->orderBy('nome')
            ->get()
            ->map(fn (Progetto $p) => ['nome' => $p->nome, 'stato' => $p->stato, 'avanzamento' => $p->percentualeAvanzamento()])
            ->values()
            ->all();

        $eventi = Evento::query()->nonAnnullati()
            ->tap($this->tra('data_evento', $inizio, $fine))
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)
            ->get(['id', 'solo_soci', 'prezzo', 'serie_id']);

        // Gli eventi non hanno una tipologia: si ripartiscono per pubblico e
        // costo, che è quello che il bilancio sociale chiede di raccontare
        $perTipo = $eventi
            ->groupBy(fn (Evento $e) => ($e->solo_soci ? 'Riservati ai soci' : 'Aperti al pubblico').', '.((float) $e->prezzo > 0 ? 'a pagamento' : 'gratuiti'))
            ->map->count()
            ->sortDesc()
            ->all();

        return [
            'eventi' => $eventi->count(),
            'eventi_per_tipo' => $perTipo,
            'eventi_in_serie' => $eventi->whereNotNull('serie_id')->count(),
            'partecipazioni' => $confronto['corrente']['partecipazioni'],
            'progetti' => $progetti,
            'indicatori' => $this->indicatori($inizio, $fine),
            // Il documento è pubblico: i servizi con pochissimi beneficiari non si contano
            'servizi' => $this->servizi->riepilogo($inizio, $fine, minimo: ServiziErogati::SOGLIA),
        ];
    }

    /**
     * I risultati pubblici, con i soli valori rilevati nell'esercizio.
     *
     * @return list<array{progetto: string, nome: string, unita: string, valore: float}>
     */
    private function indicatori(string $inizio, string $fine): array
    {
        return IndicatoreProgetto::query()->pubblicati()->with(['progetto', 'rilevazioni' => $this->tra('data', $inizio, $fine)])->get()
            ->filter(fn (IndicatoreProgetto $i): bool => $i->rilevazioni->isNotEmpty())
            ->sortBy(fn (IndicatoreProgetto $i): array => [mb_strtolower($i->progetto->nome), $i->ordine])
            ->map(fn (IndicatoreProgetto $i): array => ['progetto' => $i->progetto->nome, 'nome' => $i->nome, 'unita' => $i->unita, 'valore' => $i->raggiunto()])
            ->values()->all();
    }

    /**
     * @param  array<string, mixed>  $confronto
     * @return array<string, mixed>
     */
    private function economia(string $inizio, string $fine, array $confronto): array
    {
        $perCategoria = fn (string $tipo) => Movimento::query()
            ->where('tipo', $tipo)
            ->tap($this->tra('data', $inizio, $fine))
            ->with('categoria:id,nome')
            ->get(['id', 'categoria_id', 'importo'])
            ->groupBy(fn (Movimento $m) => $m->categoria->nome ?? 'Senza categoria')
            ->map(fn ($movimenti) => round((float) $movimenti->sum('importo'), 2))
            ->sortDesc()
            ->all();

        return [
            'entrate' => $confronto['corrente']['entrate'],
            'uscite' => $confronto['corrente']['uscite'],
            'saldo' => $confronto['corrente']['saldo'],
            'donazioni' => $confronto['corrente']['donazioni'],
            'entrate_per_categoria' => $perCategoria(Movimento::TIPO_ENTRATA),
            'uscite_per_categoria' => $perCategoria(Movimento::TIPO_USCITA),
        ];
    }

    /** Condizione: il campo cade fra i due giorni, compresi. */
    private function tra(string $campo, string $dal, string $al): \Closure
    {
        return fn (Builder|Relation $q) => $q->whereDate($campo, '>=', $dal)->whereDate($campo, '<=', $al);
    }

    /**
     * Foto delle gallerie degli eventi dell'anno, tra cui scegliere le
     * immagini delle sezioni. Il bilancio è di tutta l'associazione: le foto
     * non dipendono dal perimetro di sede di chi lo consulta, altrimenti il
     * PDF scaricato da uno staff limitato perderebbe le foto delle altre sedi.
     *
     * Il PDF finisce pubblico in Trasparenza: valgono le stesse regole del
     * sito pubblico, quindi solo eventi non in bozza, aperti al pubblico e con
     * la galleria resa pubblica. Le bozze sono escluse anche dai conteggi.
     *
     * @return Collection<int, Media>
     */
    public function fotoDisponibili(int $anno): Collection
    {
        $eventi = Evento::query()
            ->withoutGlobalScope('sede')
            ->tap($this->tra('data_evento', ...CalendarioEsercizi::delTenant()->giorni($anno)))
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)
            ->where('solo_soci', false)
            ->where('galleria_pubblica', true)
            ->orderBy('data_evento')
            ->get(['id', 'titolo', 'data_evento'])
            ->keyBy('id');

        if ($eventi->isEmpty()) {
            return collect();
        }

        return Media::query()
            ->where('model_type', Evento::class)
            ->where('collection_name', Evento::COLLEZIONE_GALLERIA)
            ->whereIn('model_id', $eventi->keys())
            ->orderBy('model_id')
            ->orderBy('order_column')
            ->get()
            ->each(fn (Media $m) => $m->setRelation('model', $eventi->get($m->model_id)))
            ->sortBy(fn (Media $m) => $eventi->keys()->search($m->model_id))
            ->values();
    }

    /**
     * Normalizza la scelta delle immagini: solo sezioni note, solo foto
     * della galleria eventi dell'anno, al massimo MAX_IMMAGINI_SEZIONE.
     *
     * @param  array<string, mixed>  $scelta
     * @return array<string, list<int>>
     */
    public function immaginiValide(BilancioSociale $bilancio, array $scelta): array
    {
        $disponibili = $this->fotoDisponibili($bilancio->anno)->map(fn (Media $m) => (int) $m->getKey())->all();
        $immagini = [];

        foreach (array_keys(BilancioSociale::SEZIONI) as $sezione) {
            $ids = array_values(array_unique(array_map('intval', array_filter((array) ($scelta[$sezione] ?? []), 'is_numeric'))));
            $ids = array_slice(array_values(array_intersect($ids, $disponibili)), 0, self::MAX_IMMAGINI_SEZIONE);

            if ($ids !== []) {
                $immagini[$sezione] = $ids;
            }
        }

        return $immagini;
    }

    /**
     * Tag <img> (data URI) delle immagini scelte, per sezione, per dompdf.
     * Si usa la miniatura (400 px) quando c'è: basta per la stampa e tiene
     * leggero il PDF.
     *
     * @return array<string, list<string>>
     */
    public function immaginiPdf(BilancioSociale $bilancio): array
    {
        $scelte = $this->immaginiValide($bilancio, (array) $bilancio->immagini);

        if ($scelte === []) {
            return [];
        }

        $media = Media::query()->whereKey(array_merge(...array_values($scelte)))->get()->keyBy('id');
        $immagini = [];

        foreach ($scelte as $sezione => $ids) {
            foreach ($ids as $id) {
                $foto = $media->get($id);
                $percorso = $foto === null ? null : ($foto->hasGeneratedConversion('thumb') ? $foto->getPath('thumb') : $foto->getPath());

                if ($percorso === null || ! is_file($percorso)) {
                    continue;
                }

                $mime = mime_content_type($percorso) ?: 'image/jpeg';
                $immagini[$sezione][] = '<img src="data:'.e($mime).';base64,'.base64_encode((string) file_get_contents($percorso)).'" alt="">';
            }
        }

        return $immagini;
    }
}
