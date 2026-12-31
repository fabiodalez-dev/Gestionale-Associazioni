<?php

namespace App\Http\Controllers\DocumentiVerbaliScadenze;

use App\Http\Controllers\Controller;
use App\Http\Requests\DocumentiVerbaliScadenze\StoreDocumentoRequest;
use App\Models\Documento;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\PulisciFoto;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documenti dell'associazione (spec §1).
 *
 * Correzioni rispetto al legacy (spec §6):
 * - storage privato (medialibrary, disk 'local'), niente file accessibili per URL;
 * - download via rotta autenticata con Policy oppure link firmato temporaneo;
 * - caricato_da finalmente valorizzato con l'utente corrente;
 * - rollback compensativo in transazione;
 * - filtri ricerca+categoria unificati in un'unica query string;
 * - soft delete + cestino (miglioramento 11) e paginazione server-side.
 */
class DocumentoController extends Controller
{
    use AuthorizesRequests;

    /** Minuti di validità del link di download firmato temporaneo. */
    public const MINUTI_LINK_TEMPORANEO = 60;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Documento::class);

        $search = trim((string) $request->query('search', ''));
        $category = (string) $request->query('category', 'all');

        $query = Documento::query()
            ->with('caricatoDa')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($q) use ($search) {
                    $q->where('nome_file', 'like', "%{$search}%")
                        ->orWhere('descrizione', 'like', "%{$search}%");
                });
            })
            ->when($category !== '' && $category !== 'all', fn ($q) => $q->where('categoria', $category))
            ->orderByDesc('created_at');

        $documenti = $query->paginate(25)->withQueryString();

        // Folksonomy: solo le categorie effettivamente usate dal tenant
        $categorie = Documento::query()
            ->whereNotNull('categoria')
            ->where('categoria', '!=', '')
            ->distinct()
            ->orderBy('categoria')
            ->pluck('categoria');

        return view('documenti-verbali-scadenze.documenti.index', [
            'documenti' => $documenti,
            'categorie' => $categorie,
            'search' => $search,
            'category' => $category,
        ]);
    }

    public function store(StoreDocumentoRequest $request): RedirectResponse
    {
        $file = $request->file('document_file');
        try {
            DB::transaction(function () use ($request, $file) {
                $documento = Documento::create([
                    'nome_file' => $file->getClientOriginalName(),
                    'percorso_file' => '', // valorizzato dopo l'aggiunta del media
                    'descrizione' => $request->validated('descrizione'),
                    'categoria' => $request->validated('categoria'),
                    'dimensione_kb' => (int) ceil($file->getSize() / 1024),
                    'caricato_da' => $request->user()->id,
                ]);

                // Nome fisico random (mai il nome utente): previene path traversal e collisioni
                $media = $documento
                    ->addMedia($file)
                    ->usingFileName(NomeFileSicuro::per($file, '', Documento::ESTENSIONI_PERMESSE))
                    ->toMediaCollection(Documento::COLLEZIONE_FILE);

                $documento->update(['percorso_file' => $media->getPathRelativeToRoot()]);
            });
        } catch (\Throwable $e) {
            // Rollback compensativo: la transazione annulla il record; medialibrary
            // rimuove i file del media cancellato. Mai esporre l'errore all'utente.
            report($e);

            return back()->with('error', 'Errore durante il salvataggio. Riprova più tardi.');
        }

        return redirect()->route('documenti.index')->with('success', 'Documento caricato con successo!');
    }

    public function download(Request $request, Documento $documento): BinaryFileResponse|StreamedResponse
    {
        $this->authorize('view', $documento);

        return $documento->scarica();
    }

    /**
     * Toggle Trasparenza (addendum "Convocazioni assemblee + Trasparenza"):
     * pubblica il documento sulla pagina /a/{slug}/trasparenza con la
     * categoria scelta, oppure lo rimuove se è già pubblico.
     */
    public function trasparenza(Request $request, Documento $documento): RedirectResponse
    {
        $this->authorize('update', $documento);

        if ($documento->pubblico) {
            $documento->update(['pubblico' => false, 'categoria_pubblica' => null]);

            return back()->with('success', 'Documento rimosso dalla pagina Trasparenza.');
        }

        $validated = $request->validate([
            'categoria_pubblica' => ['required', 'string', Rule::in(Documento::CATEGORIE_PUBBLICHE)],
        ], [], ['categoria_pubblica' => 'categoria pubblica']);

        if (! PulisciFoto::documento($documento)) {
            return back()->with('error', self::FOTO_CON_DATI);
        }

        $documento->update([
            'pubblico' => true,
            'categoria_pubblica' => $validated['categoria_pubblica'],
        ]);

        return back()->with('success', 'Documento pubblicato sulla pagina Trasparenza.');
    }

    private const FOTO_CON_DATI = 'Questa foto contiene dati nascosti, come il luogo dello scatto, che non si riescono a togliere: resta interna. Salvala più piccola e caricala di nuovo.';

    /** Mostra il documento ai soci nella loro area, o lo riporta interno. */
    public function visibilita(Request $request, Documento $documento): RedirectResponse
    {
        $this->authorize('update', $documento);
        $perSoci = (bool) $request->validate(['visibile_ai_soci' => ['required', 'boolean']])['visibile_ai_soci'];

        if ($documento->pubblico) {
            return back()->with('warning', 'Il documento è pubblico: lo vedono già tutti, anche i soci. Per riservarlo ai soci toglilo prima dalla Trasparenza.');
        }
        if ($perSoci && ! PulisciFoto::documento($documento)) {
            return back()->with('error', self::FOTO_CON_DATI);
        }
        $documento->update(['visibile_ai_soci' => $perSoci]);

        return back()->with('success', $perSoci ? 'I soci vedono il documento nella loro area.' : 'Il documento è di nuovo interno.');
    }

    /**
     * Genera un link di download firmato temporaneo condivisibile
     * (miglioramento 16: URL temporanei al posto dei file pubblici legacy).
     */
    public function linkTemporaneo(Request $request, Documento $documento): RedirectResponse
    {
        $this->authorize('view', $documento);

        if ($documento->visibile_ai_soci) {
            return back()->with('error', 'Questo documento è per i soci: un link lo aprirebbe a chiunque. I soci lo trovano nella loro area.');
        }

        if (! PulisciFoto::documento($documento)) {
            return back()->with('error', self::FOTO_CON_DATI);
        }

        $url = URL::temporarySignedRoute(
            'documenti.download-pubblico',
            now()->addMinutes(self::MINUTI_LINK_TEMPORANEO),
            ['id' => $documento->id]
        );

        return back()->with('link_temporaneo', $url)
            ->with('link_temporaneo_nome', $documento->nome_file);
    }

    /**
     * Download pubblico via URL firmato temporaneo (rotta senza auth, middleware 'signed').
     */
    public function downloadPubblico(string $id): BinaryFileResponse|StreamedResponse
    {
        /** @var Documento $documento */
        $documento = Documento::allTenants()->findOrFail($id);
        // Un link creato prima che il documento diventasse «per i soci» non vale più
        abort_if($documento->visibile_ai_soci, 404);

        return $documento->scarica();
    }

    /**
     * Sposta il documento nel cestino (soft delete, miglioramento 11):
     * il file fisico resta finché non viene eliminato definitivamente.
     */
    public function destroy(Documento $documento): RedirectResponse
    {
        $this->authorize('delete', $documento);

        $documento->delete();

        return redirect()->route('documenti.index')->with('success', 'Documento spostato nel cestino.');
    }

    /**
     * Più documenti nel cestino (#214): il permesso si controlla su ognuno e
     * si elimina uno per volta, così ogni riga finisce nel registro modifiche.
     */
    public function cestina(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Documento::class);
        $dati = $request->validate([
            'documenti' => ['required', 'array', 'max:500'],
            'documenti.*' => ['required', 'uuid', 'distinct'],
        ], ['documenti.required' => 'Scegli almeno un documento.']);

        $spostati = DB::transaction(fn (): int => Documento::query()->whereKey($dati['documenti'])->get()
            ->filter(fn (Documento $documento): bool => $request->user()->can('delete', $documento))
            ->each(fn (Documento $documento) => $documento->delete())
            ->count());

        // Dalla prima pagina: quella in cui si era può essere rimasta vuota
        $filtri = array_filter($request->only(['search', 'category']), fn (mixed $valore): bool => is_string($valore) && $valore !== '');
        $risposta = redirect()->route('documenti.index', $filtri);

        return match ($spostati) {
            0 => $risposta->with('error', 'Nessun documento spostato: sono già nel cestino o non hai il permesso di eliminarli.'),
            1 => $risposta->with('success', 'Un documento spostato nel cestino.'),
            default => $risposta->with('success', "{$spostati} documenti spostati nel cestino."),
        };
    }

    public function cestino(): View
    {
        $this->authorize('viewAny', Documento::class);

        $documenti = Documento::onlyTrashed()
            ->orderByDesc('deleted_at')
            ->paginate(25);

        return view('documenti-verbali-scadenze.documenti.cestino', [
            'documenti' => $documenti,
        ]);
    }

    public function ripristina(string $id): RedirectResponse
    {
        /** @var Documento $documento */
        $documento = Documento::onlyTrashed()->findOrFail($id);

        $this->authorize('restore', $documento);

        $documento->restore();

        return redirect()->route('documenti.index')->with('success', 'Documento ripristinato con successo!');
    }

    public function eliminaDefinitivamente(string $id): RedirectResponse
    {
        /** @var Documento $documento */
        $documento = Documento::onlyTrashed()->findOrFail($id);

        $this->authorize('forceDelete', $documento);

        // Prima il DB, poi i file (medialibrary li rimuove al forceDelete);
        // un file già assente su disco non è un errore (comportamento legacy F2).
        $documento->forceDelete();

        return redirect()->route('documenti.cestino')->with('success', 'Documento eliminato definitivamente.');
    }
}
