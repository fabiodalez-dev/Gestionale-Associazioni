<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RaccoltaFondi;
use App\Services\Struttura\LogoAssociazione;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\View\View;

/**
 * Rendiconto delle singole raccolte pubbliche di fondi occasionali: si
 * collegano i movimenti di prima nota e si scrive la relazione.
 */
class RaccoltaFondiController extends Controller
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', RaccoltaFondi::class);

        return view('economia.raccolte.index', [
            'raccolte' => RaccoltaFondi::query()
                ->withSum(['movimenti as entrate' => fn ($q) => $q->where('tipo', Movimento::TIPO_ENTRATA)], 'importo')
                ->withSum(['movimenti as uscite' => fn ($q) => $q->where('tipo', Movimento::TIPO_USCITA)], 'importo')
                ->orderByDesc('dal')->paginate(25),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', RaccoltaFondi::class);

        $raccolta = RaccoltaFondi::create($this->valida($request));

        return redirect()->route('raccolte.show', $raccolta)->with('success', 'Raccolta creata: collega i movimenti di prima nota.');
    }

    public function show(RaccoltaFondi $raccolta): View
    {
        $this->authorize('view', $raccolta);

        return view('economia.raccolte.show', [
            'raccolta' => $raccolta,
            'associazione' => Associazione::query()->findOrFail($raccolta->associazione_id),
            'raccolto' => $raccolta->raccolto(),
            'movimenti' => $raccolta->movimenti()->orderBy('data')->get(),
            // Le spese possono precedere la raccolta e gli incassi arrivare dopo
            'candidati' => Movimento::query()->whereNull('raccolta_id')
                ->whereBetween('data', [$raccolta->dal->copy()->subMonths(3), $raccolta->al->copy()->addMonths(3)])
                ->orderByDesc('data')->limit(300)->get(),
        ]);
    }

    public function update(Request $request, RaccoltaFondi $raccolta): RedirectResponse
    {
        $this->authorize('update', $raccolta);

        $raccolta->update($this->valida($request));

        return redirect()->route('raccolte.show', $raccolta)->with('success', 'Raccolta salvata.');
    }

    /** Pagina sul sito: testo, obiettivo e foto. */
    public function pagina(Request $request, RaccoltaFondi $raccolta): RedirectResponse
    {
        $this->authorize('update', $raccolta);

        $dati = $request->validate([
            'pubblica' => ['boolean'],
            'testo' => ['nullable', 'string', 'max:5000', 'required_if_accepted:pubblica'],
            'obiettivo' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999'],
            'foto' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:10240', function (string $campo, mixed $valore, \Closure $rifiuta): void {
                // La vedono tutti: se non si riesce a togliere dove è stata scattata, non si pubblica
                if ($valore instanceof UploadedFile && ! RiduciImmagine::ripulisci($valore)) {
                    $rifiuta('Questa foto non si riesce a preparare per il sito: salvala più piccola, come JPEG o PNG, e riprova.');
                }
            }],
            'togli_foto' => ['boolean'],
        ], ['testo.required_if_accepted' => 'Scrivi a che cosa servono i soldi: è la prima cosa che chi dona vuole sapere.']);
        $raccolta->update(['pubblica' => $request->boolean('pubblica'), 'testo' => $dati['testo'] ?? null, 'obiettivo' => $dati['obiettivo'] ?? null]);

        $foto = $request->file('foto');
        if ($foto instanceof UploadedFile) {
            $raccolta->addMedia($foto)->usingName('Foto della raccolta')
                ->usingFileName(NomeFileSicuro::per($foto, 'foto-', NomeFileSicuro::IMMAGINI, 'jpg'))->toMediaCollection(RaccoltaFondi::COLLEZIONE_FOTO);
        } elseif ($request->boolean('togli_foto')) {
            $raccolta->clearMediaCollection(RaccoltaFondi::COLLEZIONE_FOTO);
        }

        return redirect()->route('raccolte.show', $raccolta)->with('success', $raccolta->pubblica ? 'La pagina è sul sito.' : 'Pagina salvata: non è sul sito.');
    }

    public function destroy(RaccoltaFondi $raccolta): RedirectResponse
    {
        $this->authorize('delete', $raccolta);

        $raccolta->delete();

        return redirect()->route('raccolte.index')->with('success', 'Raccolta eliminata. I movimenti restano in prima nota.');
    }

    public function collega(Request $request, RaccoltaFondi $raccolta): RedirectResponse
    {
        $this->authorize('update', $raccolta);

        $dati = $request->validate(['movimenti' => ['required', 'array', 'max:300'], 'movimenti.*' => ['uuid']], ['movimenti.required' => 'Scegli almeno un movimento.']);
        Movimento::query()->whereNull('raccolta_id')->whereKey($dati['movimenti'])->get()->each->update(['raccolta_id' => $raccolta->id]);

        return redirect()->route('raccolte.show', $raccolta)->with('success', 'Movimenti collegati.');
    }

    public function scollega(RaccoltaFondi $raccolta, Movimento $movimento): RedirectResponse
    {
        $this->authorize('update', $raccolta);
        abort_unless($movimento->raccolta_id === $raccolta->id, 404);

        $movimento->update(['raccolta_id' => null]);

        return redirect()->route('raccolte.show', $raccolta)->with('success', 'Movimento tolto dal rendiconto.');
    }

    public function pdf(RaccoltaFondi $raccolta): Response
    {
        $this->authorize('view', $raccolta);

        $associazione = Associazione::query()->findOrFail($raccolta->associazione_id);

        return Pdf::loadView('economia.raccolte.pdf', [
            'raccolta' => $raccolta,
            'movimenti' => $raccolta->movimenti()->orderBy('data')->get(),
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:60px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->download('raccolta-fondi-'.$raccolta->dal->toDateString().'.pdf');
    }

    /**
     * @return array<string, mixed>
     */
    private function valida(Request $request): array
    {
        return $request->validate([
            'nome' => ['required', 'string', 'max:150'],
            'dal' => ['required', 'date_format:Y-m-d'],
            'al' => ['required', 'date_format:Y-m-d', 'after_or_equal:dal'],
            'luogo' => ['nullable', 'string', 'max:150'],
            'relazione' => ['nullable', 'string', 'max:10000'],
            'depositata_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:al', 'before_or_equal:today'],
        ], [], ['depositata_il' => 'data di deposito']);
    }
}
