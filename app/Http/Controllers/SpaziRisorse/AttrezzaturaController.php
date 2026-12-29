<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Quote\RegistraPagamentoRequest;
use App\Http\Requests\SpaziRisorse\AttrezzaturaRequest;
use App\Models\Attrezzatura;
use App\Models\Spazio;
use App\Services\SpaziRisorse\CodiceAttrezzatura;
use App\Services\SpaziRisorse\EtichetteAttrezzatureService;
use App\Services\Stampa\FoglioEtichette;
use App\Services\Tessere\TesseraQrService;
use App\Support\Code128;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Inventario attrezzature (f.9 piano "Organizzazione 3"): CRUD con ricerca
 * (nome/descrizione/ubicazione/codice/categoria) e filtri per stato e categoria. La disponibilità per i
 * prestiti (f.10) è calcolata sul modello (quantita - prestiti attivi).
 *
 * Isolamento tenant garantito dal global scope BelongsToAssociazione.
 */
class AttrezzaturaController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Attrezzatura::class);

        $search = trim((string) $request->query('search', ''));
        $stato = (string) $request->query('stato', '');
        $stato = in_array($stato, Attrezzatura::STATI, true) ? $stato : '';
        $categoria = trim((string) $request->query('categoria', ''));

        $attrezzature = Attrezzatura::query()
            ->with('spazio')
            ->withMin('controlli as prossimo_controllo', 'prossima_data')
            ->withExists('viaggioAperto as in_viaggio')
            ->withSum(['prestiti as quantita_in_prestito' => fn ($q) => $q->whereNull('restituito_at')], 'quantita')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('nome', 'like', "%{$search}%")
                        ->orWhere('descrizione', 'like', "%{$search}%")
                        ->orWhere('ubicazione', 'like', "%{$search}%")
                        ->orWhere('codice_inventario', 'like', "%{$search}%")
                        ->orWhere('categoria', 'like', "%{$search}%");
                });
            })
            ->when($stato !== '', fn ($query) => $query->where('stato', $stato))
            ->when($categoria !== '', fn ($query) => $query->where('categoria', $categoria))
            ->orderBy('nome')
            ->paginate(25)
            ->withQueryString();

        $editAttrezzatura = null;
        if ($request->filled('edit')) {
            $editAttrezzatura = Attrezzatura::query()->find($request->query('edit'));
        }

        return view('spazi-risorse.attrezzature.index', [
            'attrezzature' => $attrezzature,
            'editAttrezzatura' => $editAttrezzatura,
            'spazi' => Spazio::query()->orderBy('nome')->get(),
            'search' => $search,
            'statoAttivo' => $stato,
            'categoriaAttiva' => $categoria,
            'categorie' => Attrezzatura::categorieUsate(),
            'formatiEtichette' => FoglioEtichette::elenco(),
            'stati' => Attrezzatura::STATI,
        ]);
    }

    /**
     * Scheda dell'attrezzatura: è la pagina aperta dal QR dell'etichetta (#65).
     */
    public function show(Attrezzatura $attrezzatura, CodiceAttrezzatura $codici, TesseraQrService $qr): View
    {
        $this->authorize('view', $attrezzatura);

        $codice = (string) $attrezzatura->codice_inventario;

        return view('spazi-risorse.attrezzature.show', [
            'attrezzatura' => $attrezzatura->load('spazio'),
            'inPrestito' => $attrezzatura->quantitaInPrestito(),
            'disponibili' => $attrezzatura->quantitaDisponibile(),
            'controlli' => $attrezzatura->controlli()->orderByRaw('prossima_data IS NULL')->orderBy('prossima_data')->orderBy('tipo')->get(),
            'interventi' => $attrezzatura->interventi()->with(['media', 'movimento'])->orderByDesc('data')->orderByDesc('created_at')->get(),
            'metodi' => RegistraPagamentoRequest::METODI_OFFLINE,
            'barcodeSvg' => $codice !== '' && preg_match('/^[\x20-\x7E]+$/', $codice) === 1 ? Code128::svg($codice) : null,
            'qrSvg' => $qr->generateSvg($codici->urlQr($attrezzatura), 4),
            'formati' => FoglioEtichette::elenco(),
        ]);
    }

    /**
     * PDF delle etichette adesive delle attrezzature selezionate (#65).
     */
    public function etichette(Request $request, EtichetteAttrezzatureService $etichette): Response
    {
        $this->authorize('viewAny', Attrezzatura::class);

        $dati = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'uuid'],
            'formato' => ['required', Rule::in(FoglioEtichette::codici())],
        ]);

        // Global scope del tenant: gli id di altre associazioni restano fuori
        $attrezzature = Attrezzatura::query()
            ->whereIn('id', array_unique($dati['ids']))
            ->orderBy('codice_inventario')
            ->get();

        if ($attrezzature->isEmpty()) {
            return redirect()->route('attrezzature.index')->with('error', 'Nessuna attrezzatura selezionata.');
        }

        return $etichette->render($attrezzature, FoglioEtichette::formato($dati['formato']));
    }

    public function store(AttrezzaturaRequest $request): RedirectResponse
    {
        $this->authorize('create', Attrezzatura::class);

        // Transazione: CodiceAttrezzatura blocca la riga dell'associazione
        // mentre calcola il prossimo codice ATT- libero
        DB::transaction(fn () => Attrezzatura::create($request->validated()));

        return redirect()
            ->route('attrezzature.index')
            ->with('success', 'Attrezzatura aggiunta all\'inventario.');
    }

    public function update(AttrezzaturaRequest $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('update', $attrezzatura);

        $validated = $request->validated();

        // Codice lasciato vuoto in modifica: resta quello già assegnato
        if (($validated['codice_inventario'] ?? null) === null) {
            unset($validated['codice_inventario']);
        }

        // Check (quantità non sotto i pezzi in prestito) + save DENTRO una
        // transazione con lock applicativo sulla riga attrezzatura: un prestito
        // concorrente non può aumentare i pezzi in prestito tra check e save
        // lasciando quantita < pezzi in prestito (variante della race sui prestiti).
        $inPrestito = DB::transaction(function () use ($attrezzatura, $validated): int {
            $bloccata = Attrezzatura::query()
                ->whereKey($attrezzatura->id)
                ->when(
                    DB::connection()->getDriverName() !== 'sqlite',
                    fn ($q) => $q->lockForUpdate()
                )
                ->first() ?? $attrezzatura;

            $inPrestito = $bloccata->quantitaInPrestito();

            // Sopra il totale in prestito: aborta senza scrivere, l'esito è
            // segnalato dal valore ritornato (mantiene la UX withErrors).
            if ((int) $validated['quantita'] < $inPrestito) {
                return $inPrestito;
            }

            $attrezzatura->update($validated);

            return -1; // sentinella: aggiornamento avvenuto
        });

        if ($inPrestito >= 0) {
            return redirect()
                ->back()
                ->withInput()
                ->withErrors([
                    'quantita' => "Non puoi ridurre la quantità a {$validated['quantita']}: "
                        ."ci sono {$inPrestito} pezzi attualmente in prestito.",
                ]);
        }

        $risposta = redirect()
            ->route('attrezzature.index')
            ->with('success', 'Attrezzatura aggiornata con successo.');
        $fuori = $attrezzatura->wasChanged('stato') && $attrezzatura->fermo() ? $attrezzatura->quantitaInPrestito() : 0;

        return $fuori === 0 ? $risposta
            : $risposta->with('warning', "Il bene è fermo, ma {$fuori} pezzi sono ancora in prestito: il rientro si registra come sempre.");
    }

    /** Una foto per bene: la vedono anche i soci, se possono chiederlo in prestito. */
    public function salvaFoto(Request $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('update', $attrezzatura);
        $request->validate(['foto' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240', function (string $campo, mixed $valore, \Closure $rifiuta): void {
            if ($valore instanceof UploadedFile && ! RiduciImmagine::ripulisci($valore)) {
                $rifiuta('Questa foto non si riesce a preparare: salvala più piccola, come JPEG o PNG, e riprova.');
            }
        }]]);
        /** @var UploadedFile $foto */
        $foto = $request->file('foto');
        $attrezzatura->addMedia($foto)->usingName('Foto')->usingFileName(NomeFileSicuro::per($foto, 'foto-', NomeFileSicuro::IMMAGINI, 'jpg'))->toMediaCollection(Attrezzatura::COLLEZIONE_FOTO);

        return redirect()->route('attrezzature.show', $attrezzatura)->with('success', 'Foto salvata.');
    }

    public function togliFoto(Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('update', $attrezzatura);
        $attrezzatura->clearMediaCollection(Attrezzatura::COLLEZIONE_FOTO);

        return redirect()->route('attrezzature.show', $attrezzatura)->with('success', 'Foto tolta.');
    }

    public function foto(Attrezzatura $attrezzatura): StreamedResponse
    {
        $this->authorize('view', $attrezzatura);
        $foto = $attrezzatura->getFirstMedia(Attrezzatura::COLLEZIONE_FOTO) ?? abort(404);

        return Storage::disk($foto->disk)->response($foto->getPathRelativeToRoot(), $foto->file_name, ['Content-Type' => $foto->mime_type]);
    }

    public function destroy(Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('delete', $attrezzatura);

        // Blocco: non eliminare attrezzature con prestiti ancora attivi
        if ($attrezzatura->quantitaInPrestito() > 0) {
            return redirect()
                ->route('attrezzature.index')
                ->with('error', 'Impossibile eliminare: ci sono prestiti ancora attivi per questa attrezzatura.');
        }

        // L'uscita resterebbe in prima nota senza il suo intervento
        if ($attrezzatura->interventi()->has('movimento')->exists()) {
            return redirect()
                ->route('attrezzature.index')
                ->with('error', 'Impossibile eliminare: ha interventi registrati in prima nota. Puoi segnarla fuori uso.');
        }

        if ($attrezzatura->viaggi()->exists()) {
            return redirect()
                ->route('attrezzature.index')
                ->with('error', 'Impossibile eliminare: ha fogli di viaggio. Puoi segnarla fuori uso.');
        }

        DB::transaction(function () use ($attrezzatura): void {
            // Uno per uno, così si eliminano anche i file
            $attrezzatura->interventi()->get()->each->delete();
            $attrezzatura->delete();
        });

        return redirect()
            ->route('attrezzature.index')
            ->with('success', 'Attrezzatura eliminata con successo.');
    }
}
