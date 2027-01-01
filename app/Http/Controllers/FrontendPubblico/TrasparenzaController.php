<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Documento;
use App\Models\ElencoTrasparenza;
use App\Models\IndicatoreProgetto;
use App\Models\VoceTrasparenza;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagina "Trasparenza" del mini-sito pubblico (addendum "Convocazioni
 * assemblee + Trasparenza"): elenco dei documenti marcati come pubblici
 * dall'admin, raggruppati per categoria ('bilancio' per prima), con
 * download anonimo SOLO per i documenti pubblici del tenant (404 uniforme
 * negli altri casi — niente link firmati: la pubblicazione è esplicita).
 *
 * Lo stesso elenco è scaricabile in CSV e JSON (#76): pagina ed export
 * leggono le stesse righe (righe()), così non possono divergere.
 */
class TrasparenzaController extends Controller
{
    /**
     * Campi di ogni riga, nell'ordine delle colonne del CSV, con la
     * descrizione riportata nel JSON (chiave 'campi').
     */
    private const CAMPI = [
        'categoria' => 'Categoria del documento (bilancio, statuto, verbale, …; "altro" se non riconosciuta).',
        'titolo' => 'Nome del file pubblicato.',
        'descrizione' => 'Descrizione inserita dall\'associazione (vuota se assente).',
        'pubblicato_il' => 'Data di caricamento, formato ISO 8601 (AAAA-MM-GG).',
        'dimensione_kb' => 'Dimensione del file in kilobyte (null se non nota).',
        'url' => 'Indirizzo per scaricare il documento.',
    ];

    public function index(Associazione $associazione): View
    {
        // Raggruppa per categoria nell'ordine di CATEGORIE_PUBBLICHE (bilancio prima);
        // categorie non riconosciute finiscono in coda sotto 'altro'.
        $gruppi = collect(Documento::CATEGORIE_PUBBLICHE)
            ->mapWithKeys(fn (string $categoria) => [$categoria => collect()]);

        foreach ($this->righe($associazione) as $id => $riga) {
            // Dal nome, per non leggere ogni file: se poi il contenuto è altro, si scarica
            $apribile = in_array(strtolower(pathinfo($riga['titolo'], PATHINFO_EXTENSION)), ['pdf', 'jpg', 'jpeg', 'png'], true);
            $gruppi[$riga['categoria']]->push($riga + ['apri' => $apribile ? route('pubblico.trasparenza.apri', [$associazione->slug, $id]) : null]);
        }

        return view('pubblico.trasparenza', [
            'associazione' => $associazione,
            'gruppi' => $gruppi->filter(fn ($righe) => $righe->isNotEmpty()),
            'elenchi' => $this->elenchi($associazione),
            'indicatori' => $this->indicatori($associazione),
        ]);
    }

    /**
     * Gli stessi dati della pagina come file (#76): CSV in UTF-8 con BOM e
     * separatore ";" (si apre bene in Excel, celle neutralizzate contro la
     * formula injection), oppure JSON con date ISO e descrizione dei campi.
     */
    public function esporta(Associazione $associazione, string $formato): StreamedResponse|JsonResponse
    {
        $righe = array_values($this->righe($associazione));
        $nome = match ($formato) {
            'elenchi' => 'contributi-compensi-', 'indicatori' => 'risultati-progetti-', default => 'trasparenza-'
        }.$associazione->slug;

        if ($formato === 'json') {
            return response()->json([
                'associazione' => $associazione->nome,
                'generato_il' => now()->toIso8601String(),
                'campi' => self::CAMPI,
                'documenti' => $righe,
                'elenchi' => $this->elenchi($associazione)->map(fn (ElencoTrasparenza $e) => [
                    'tipo' => $e->tipo,
                    'anno' => $e->anno,
                    'ente' => $associazione->nome,
                    'codice_fiscale_ente' => $associazione->codice_fiscale,
                    'voci' => $e->voci->map(fn (VoceTrasparenza $v) => [
                        'soggetto' => $v->soggetto,
                        // Solo dell'ente che ha dato il contributo, mai di chi riceve un compenso
                        'codice_fiscale' => $e->tipo === ElencoTrasparenza::CONTRIBUTI ? $v->codice_fiscale : null,
                        'importo' => (float) $v->importo,
                        'incassato_il' => $v->incassato_il?->toDateString(),
                        'causale' => $v->causale,
                    ])->all(),
                ])->values()->all(),
                'indicatori' => $this->indicatori($associazione),
            ], 200, ['Content-Disposition' => 'attachment; filename="'.$nome.'.json"'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $intestazione = array_keys(self::CAMPI);
        if ($formato === 'elenchi') {
            // Contributi e compensi hanno colonne loro: un file a parte
            $intestazione = ['tipo', 'anno', 'soggetto', 'codice_fiscale', 'importo', 'incassato_il', 'causale'];
            $righe = $this->elenchi($associazione)->toBase()->flatMap(fn (ElencoTrasparenza $e) => $e->voci->toBase()->map(fn (VoceTrasparenza $v) => [
                $e->tipo, $e->anno, $v->soggetto, $e->tipo === ElencoTrasparenza::CONTRIBUTI ? $v->codice_fiscale : null, $v->importo, $v->incassato_il?->toDateString(), $v->causale,
            ]))->all();
        }

        if ($formato === 'indicatori') {
            $intestazione = ['progetto', 'risultato', 'unita', 'raggiunto', 'previsto', 'aggiornato_al'];
            $righe = $this->indicatori($associazione);
        }

        return response()->streamDownload(function () use ($righe, $intestazione): void {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per compatibilità Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga($intestazione), ';');
            foreach ($righe as $riga) {
                fputcsv($out, CellaSicura::riga(array_values($riga)), ';');
            }
            fclose($out);
        }, $nome.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Elenchi di contributi e compensi pubblicati, dal più recente.
     *
     * @return Collection<int, ElencoTrasparenza>
     */
    private function elenchi(Associazione $associazione): Collection
    {
        return ElencoTrasparenza::allTenants()->where('associazione_id', $associazione->id)->whereNotNull('pubblicato_il')->whereNull('indirizzo_esterno')
            ->with(['voci' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderByDesc('anno')->orderByDesc('tipo')->get();
    }

    /**
     * Risultati dei progetti che l'associazione ha scelto di mostrare. Le note
     * delle rilevazioni restano fuori: sono testo libero e possono fare nomi.
     *
     * @return list<array{progetto: string, risultato: string, unita: string, raggiunto: float, previsto: float|null, aggiornato_al: string|null}>
     */
    private function indicatori(Associazione $associazione): array
    {
        return IndicatoreProgetto::allTenants()->where('associazione_id', $associazione->id)->pubblicati()
            ->with(['progetto' => fn ($q) => $q->withoutGlobalScopes(), 'rilevazioni' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->sortBy(fn (IndicatoreProgetto $i): array => [mb_strtolower($i->progetto->nome), $i->ordine])
            ->map(fn (IndicatoreProgetto $i): array => [
                'progetto' => $i->progetto->nome,
                'risultato' => $i->nome,
                'unita' => $i->unita,
                'raggiunto' => $i->raggiunto(),
                'previsto' => $i->valore_previsto === null ? null : (float) $i->valore_previsto,
                'aggiornato_al' => $i->rilevazioni->first()?->data->toDateString(),
            ])->values()->all();
    }

    /**
     * Documenti pubblici del tenant, dal più recente, già nella forma
     * esportata: una riga per documento (per id) con le chiavi di CAMPI.
     *
     * @return array<string, array{categoria: 'bilancio'|'statuto'|'regolamento'|'verbale'|'altro', titolo: string, descrizione: string, pubblicato_il: string|null, dimensione_kb: int|null, url: string}>
     */
    private function righe(Associazione $associazione): array
    {
        return Documento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblici()
            ->orderByDesc('created_at')
            ->get()
            ->mapWithKeys(fn (Documento $documento) => [$documento->id => [
                'categoria' => in_array($documento->categoria_pubblica, Documento::CATEGORIE_PUBBLICHE, true)
                    ? $documento->categoria_pubblica
                    : 'altro',
                'titolo' => (string) $documento->nome_file,
                'descrizione' => (string) $documento->descrizione,
                'pubblicato_il' => OraItaliana::di($documento->created_at)?->toDateString(),
                'dimensione_kb' => $documento->dimensione_kb,
                'url' => route('pubblico.trasparenza.download', [$associazione->slug, $documento->id]),
            ]])
            ->all();
    }

    /**
     * Download anonimo di un documento pubblico del tenant.
     * 404 uniforme se il documento non esiste, non è pubblico
     * o appartiene a un altro tenant.
     */
    public function download(Associazione $associazione, string $documento): BinaryFileResponse
    {
        return $this->file($this->pubblico($associazione, $documento));
    }

    /**
     * Lo stesso documento nel browser, se è un PDF o un'immagine; gli altri
     * formati si scaricano. Il tipo viene dal contenuto, non dal nome.
     */
    public function apri(Associazione $associazione, string $documento): BinaryFileResponse
    {
        $doc = $this->pubblico($associazione, $documento);
        $tipo = $doc->tipoApribile();
        $risposta = $this->file($doc);
        if ($tipo === null) {
            return $risposta;
        }

        $risposta->headers->set('Content-Type', $tipo);
        $risposta->headers->set('X-Content-Type-Options', 'nosniff');
        // Niente script. Il visore dei PDF di Chrome non parte con «sandbox»
        $risposta->headers->set('Content-Security-Policy', $tipo === 'application/pdf'
            ? "script-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'"
            : "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox");
        $risposta->headers->set('Content-Disposition', preg_replace('/^attachment/', 'inline', (string) $risposta->headers->get('Content-Disposition')));

        return $risposta;
    }

    private function file(Documento $documento): BinaryFileResponse
    {
        return response()->download($documento->percorsoAssoluto() ?? abort(404, 'File non trovato.'), $documento->nome_file);
    }

    private function pubblico(Associazione $associazione, string $documento): Documento
    {
        return Documento::allTenants()
            ->where('associazione_id', $associazione->id)
            ->pubblici()
            ->findOrFail($documento);
    }
}
