<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\RegistroAttivita\Annota;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Solleciti quote non pagate (f.16 del piano "Gestione 2"): lista delle
 * quote da pagare con conteggio solleciti e data ultimo invio, invio
 * singolo e in blocco dell'email di sollecito col link di pagamento.
 * Autorizzazione: QuotaPolicy (quote.view per la lista, quote.update
 * per l'invio).
 */
class SollecitoQuoteController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected SollecitoQuoteService $solleciti) {}

    /**
     * Quote non pagate sollecitabili: esclude i soci cessati e quelli nel
     * cestino.
     */
    public function index(Request $request): View
    {
        $this->authorize('viewAny', Quota::class);

        // Le quote dei soci cessati non sono sollecitabili, e nemmeno quelle
        // dei soci nel cestino: whereHas applica lo scope SoftDeletes, mentre
        // whereDoesntHave lascerebbe passare i soci cessati già eliminati
        $query = Quota::query()
            ->with('socio')
            ->whereNull('data_pagamento')
            ->whereHas('socio', fn ($q) => $q->whereNotIn('stato', Socio::STATI_FUORI))
            ->orderBy('data_scadenza')
            ->orderBy('created_at');

        if (filled($request->query('anno')) && $request->query('anno') !== 'Tutti') {
            $query->where('anno', (int) $request->query('anno'));
        }

        $categoria = $request->query('categoria');
        $categoria = is_string($categoria) && array_key_exists($categoria, Quota::CATEGORIE) ? $categoria : null;
        $query->when($categoria !== null, fn ($q) => $q->where('categoria', $categoria));

        $quote = $query->paginate(25)->withQueryString();

        return view('economia.solleciti.index', [
            'quote' => $quote,
            'solleciti' => $this->solleciti->statoSolleciti($quote->items()),
            'filtroCategoria' => $categoria,
            'categorie' => Quota::query()->senzaCestinati()->whereNull('data_pagamento')->distinct()->pluck('categoria'),
            'anni' => Quota::query()->senzaCestinati()->whereNull('data_pagamento')
                ->select('anno')->distinct()->orderByDesc('anno')->pluck('anno'),
            'filtroAnno' => $request->query('anno', 'Tutti'),
            'annoSociale' => AnnoSociale::delTenant(),
        ]);
    }

    /**
     * Sollecito singolo.
     */
    public function invia(Quota $quota): RedirectResponse
    {
        $this->authorize('update', $quota);

        $inviato = $this->solleciti->invia($quota);
        Annota::invio($quota, 'Sollecito della quota', $inviato ? 1 : 0);

        return redirect()->route('solleciti-quote.index')
            ->with(
                $inviato ? 'success' : 'error',
                $inviato
                    ? 'Sollecito inviato.'
                    : 'Sollecito non inviato: quota già pagata oppure socio senza email (o con opt-out).'
            );
    }

    /**
     * Sollecito in blocco sulle quote selezionate.
     */
    public function inviaBulk(Request $request): RedirectResponse
    {
        $this->authorize('viewAny', Quota::class);
        $validated = $request->validate([
            'quota_ids' => ['required', 'array', 'min:1'],
            'quota_ids.*' => ['uuid'],
        ], [
            'quota_ids.required' => 'Seleziona almeno una quota da sollecitare.',
        ]);

        // Lookup tenant-scoped: gli id di altri tenant semplicemente non esistono
        $quote = Quota::query()
            ->with('socio')
            ->whereIn('id', $validated['quota_ids'])
            ->whereNull('data_pagamento')
            ->whereHas('socio', fn ($q) => $q->whereNotIn('stato', Socio::STATI_FUORI))
            ->get();

        foreach ($quote as $quota) {
            $this->authorize('update', $quota);
        }

        if ($quote->isEmpty()) {
            return redirect()->route('solleciti-quote.index')
                ->with('error', 'Nessuna quota sollecitabile tra quelle selezionate.');
        }

        [$inviati, $saltati] = $this->solleciti->inviaBulk($quote);
        Annota::invio(Quota::class, 'Sollecito delle quote', $inviati);

        return redirect()->route('solleciti-quote.index')
            ->with('success', "Solleciti inviati: {$inviati}".($saltati > 0 ? " — saltati: {$saltati} (senza email o con opt-out)." : '.'));
    }
}
