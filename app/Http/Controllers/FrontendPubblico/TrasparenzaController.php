<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Documento;
use App\Models\ElencoTrasparenza;
use App\Models\VoceTrasparenza;
use App\Support\CellaSicura;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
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

        foreach ($this->righe($associazione) as $riga) {
            $gruppi[$riga['categoria']]->push($riga);
        }

        return view('pubblico.trasparenza', [
            'associazione' => $associazione,
            'gruppi' => $gruppi->filter(fn ($righe) => $righe->isNotEmpty()),
            'elenchi' => $this->elenchi($associazione),
        ]);
    }

    /**
     * Gli stessi dati della pagina come file (#76): CSV in UTF-8 con BOM e
     * separatore ";" (si apre bene in Excel, celle neutralizzate contro la
     * formula injection), oppure JSON con date ISO e descrizione dei campi.
     */
    public function esporta(Associazione $associazione, string $formato): StreamedResponse|JsonResponse
    {
        $righe = $this->righe($associazione);
        $nome = ($formato === 'elenchi' ? 'contributi-compensi-' : 'trasparenza-').$associazione->slug;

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
     * Documenti pubblici del tenant, dal più recente, già nella forma
     * esportata: una riga per documento con le chiavi di CAMPI.
     *
     * @return list<array{categoria: 'bilancio'|'statuto'|'regolamento'|'verbale'|'altro', titolo: string, descrizione: string, pubblicato_il: string|null, dimensione_kb: int|null, url: string}>
     */
    private function righe(Associazione $associazione): array
    {
        return Documento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblici()
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Documento $documento) => [
                'categoria' => in_array($documento->categoria_pubblica, Documento::CATEGORIE_PUBBLICHE, true)
                    ? $documento->categoria_pubblica
                    : 'altro',
                'titolo' => (string) $documento->nome_file,
                'descrizione' => (string) $documento->descrizione,
                'pubblicato_il' => $documento->created_at?->toDateString(),
                'dimensione_kb' => $documento->dimensione_kb,
                'url' => route('pubblico.trasparenza.download', [$associazione->slug, $documento->id]),
            ])
            ->values()
            ->all();
    }

    /**
     * Download anonimo di un documento pubblico del tenant.
     * 404 uniforme se il documento non esiste, non è pubblico
     * o appartiene a un altro tenant.
     */
    public function download(Associazione $associazione, string $documento): BinaryFileResponse|StreamedResponse
    {
        /** @var Documento $doc */
        $doc = Documento::allTenants()
            ->where('associazione_id', $associazione->id)
            ->pubblici()
            ->findOrFail($documento);

        $media = $doc->getFirstMedia(Documento::COLLEZIONE_FILE);

        if ($media !== null) {
            return response()->download($media->getPath(), $doc->nome_file);
        }

        if ($doc->percorso_file !== '' && Storage::disk('local')->exists($doc->percorso_file)) {
            return Storage::disk('local')->download($doc->percorso_file, $doc->nome_file);
        }

        abort(404, 'File non trovato.');
    }
}
