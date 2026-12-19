<?php

namespace App\Http\Controllers\Corsi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Corsi\CorsoRequest;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Settings\TesseramentoSettings;
use App\Support\CellaSicura;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Corsi sportivi (#111, parte della #83): elenco, scheda con piani
 * tariffari e iscritti, creazione, modifica, eliminazione ed export CSV
 * degli iscritti. Autorizzazione: CorsoPolicy (permessi corsi.*).
 */
class CorsoController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Corso::class);

        $cerca = trim((string) $request->query('cerca', ''));
        $stato = (string) $request->query('stato', 'attivi');
        $stagione = trim((string) $request->query('stagione', ''));

        $corsi = Corso::query()
            ->with('istruttore:id,nome,cognome')
            ->withCount('iscrizioniAttive')
            ->when($stato === 'attivi', fn ($q) => $q->where('attivo', true))
            ->when($stato === 'non_attivi', fn ($q) => $q->where('attivo', false))
            ->when($stagione !== '', fn ($q) => $q->where('stagione', $stagione))
            ->when($cerca !== '', function ($q) use ($cerca) {
                foreach (preg_split('/\s+/', $cerca) ?: [] as $token) {
                    $q->where(fn ($w) => $w->where('nome', 'like', "%{$token}%")->orWhere('disciplina', 'like', "%{$token}%"));
                }
            })
            ->orderByDesc('stagione')
            ->orderBy('nome')
            ->paginate(25)
            ->withQueryString();

        return view('corsi.index', [
            'corsi' => $corsi,
            'cerca' => $cerca,
            'stato' => $stato,
            'stagione' => $stagione,
            'stagioni' => Corso::query()->distinct()->orderByDesc('stagione')->pluck('stagione'),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Corso::class);

        // Stagione e periodo proposti dal mese di inizio configurato per
        // l'associazione (Configurazioni › Tesseramento)
        $mese = Associazione::query()->find(Corso::currentAssociazioneId())?->tesseramento()->mese_inizio_stagione
            ?? TesseramentoSettings::MESE_INIZIO_STAGIONE_DEFAULT;
        $stagione = TesseramentoSportivo::stagioneCorrente(null, $mese);
        $anno = (int) substr($stagione, 0, 4);

        return view('corsi.create', [
            'corso' => new Corso([
                'stagione' => $stagione,
                'data_inizio' => Carbon::create($anno, $mese, 1),
                'data_fine' => TesseramentoSettings::fineStagione($anno, $mese),
                'attivo' => true,
            ]),
            ...$this->opzioniForm(null),
        ]);
    }

    public function store(CorsoRequest $request): RedirectResponse
    {
        $this->authorize('create', Corso::class);

        $corso = Corso::query()->create($request->datiCorso());

        return redirect()
            ->route('corsi.show', $corso)
            ->with('success', 'Corso creato: aggiungi ora almeno un piano tariffario per iscrivere i soci.');
    }

    public function show(Corso $corso): View
    {
        $this->authorize('view', $corso);

        $iscrizioni = $this->iscrizioni($corso);

        return view('corsi.show', [
            'corso' => $corso->load('istruttore'),
            'piani' => $corso->piani()->withCount('iscrizioni')->orderBy('created_at')->get(),
            'iscrizioni' => $iscrizioni,
            'iscrittiAttivi' => $corso->iscrizioniAttive()->count(),
            'serie' => $corso->serie_id !== null ? ($this->serieEventi($corso->serie_id)[$corso->serie_id] ?? null) : null,
        ]);
    }

    public function edit(Corso $corso): View
    {
        $this->authorize('update', $corso);

        return view('corsi.edit', ['corso' => $corso, ...$this->opzioniForm($corso)]);
    }

    public function update(CorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('update', $corso);

        $corso->update($request->datiCorso());

        return redirect()
            ->route('corsi.show', $corso)
            ->with('success', 'Corso aggiornato. Le quote già generate per gli iscritti non cambiano.');
    }

    public function destroy(Corso $corso): RedirectResponse
    {
        $this->authorize('delete', $corso);

        // Con iscrizioni (anche ritirate) il corso è la storia delle quote
        // generate: si disattiva. Controllo ed eliminazione con il corso
        // bloccato, come l'iscrizione (IscrizioneCorsoService::iscrivi)
        $eliminato = DB::transaction(function () use ($corso): bool {
            $bloccato = Corso::query()->whereKey($corso->getKey())->lockForUpdate()->first();
            if ($bloccato === null) {
                return true;
            }
            if ($bloccato->iscrizioni()->withoutGlobalScope('sede')->exists()) {
                return false;
            }

            return (bool) $bloccato->delete();
        });

        if (! $eliminato) {
            return redirect()
                ->route('corsi.show', $corso)
                ->with('error', 'Il corso ha iscrizioni: disattivalo invece di eliminarlo.');
        }

        return redirect()
            ->route('corsi.index')
            ->with('success', 'Corso eliminato.');
    }

    /**
     * Elenco degli iscritti (attivi e ritirati) in CSV, per le presenze
     * dell'istruttore o la segreteria.
     */
    public function esportaIscritti(Corso $corso): StreamedResponse
    {
        $this->authorize('view', $corso);

        $iscrizioni = $this->iscrizioni($corso);
        $importo = fn (float $valore) => number_format($valore, 2, ',', '');

        return response()->streamDownload(function () use ($iscrizioni, $importo) {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per compatibilità Excel
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga([
                'Cognome', 'Nome', 'Email', 'Telefono', 'Piano', 'Iscrizione', 'Ritiro', 'Quote pagate', 'Quote totali', 'Da pagare',
            ]), separator: ';', escape: '');

            foreach ($iscrizioni as $iscrizione) {
                fputcsv($out, CellaSicura::riga([
                    (string) $iscrizione->socio?->cognome,
                    (string) $iscrizione->socio?->nome,
                    (string) $iscrizione->socio?->email,
                    (string) $iscrizione->socio?->telefono,
                    $iscrizione->piano->etichetta(),
                    $iscrizione->data_iscrizione->format('d/m/Y'),
                    $iscrizione->data_ritiro?->format('d/m/Y') ?? '',
                    (string) $iscrizione->quote_pagate_count,
                    (string) $iscrizione->quote_count,
                    $importo((float) $iscrizione->da_pagare),
                ]), separator: ';', escape: '');
            }

            fclose($out);
        }, 'iscritti-'.Str::slug($corso->nome).'-'.Str::slug($corso->stagione).'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Ricerca dei soci da iscrivere: separata da soci.search, così basta il
     * permesso sui corsi. Soci attivi nel perimetro dell'operatore.
     */
    public function cercaSoci(Request $request): JsonResponse
    {
        // corsi.update, oppure il super_admin (che passa dalla policy)
        abort_unless($request->user()?->can('corsi.update') || $request->user()?->isSuperAdmin(), 403);

        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json([]);
        }

        $query = Socio::query()->where('stato', Socio::STATO_ATTIVO);
        foreach (preg_split('/\s+/', $q) ?: [] as $token) {
            $query->where(fn ($w) => $w->where('nome', 'like', "%{$token}%")->orWhere('cognome', 'like', "%{$token}%"));
        }

        return response()->json(
            $query->orderBy('cognome')->orderBy('nome')->limit(20)->get(['id', 'nome', 'cognome'])
                ->map(fn (Socio $s) => ['id' => $s->id, 'nome_completo' => trim($s->cognome.' '.$s->nome)])
        );
    }

    /**
     * Iscrizioni del corso visibili all'operatore, prima quelle attive, con
     * il conteggio delle quote pagate e l'importo ancora da pagare.
     *
     * @return Collection<int, IscrizioneCorso>
     */
    private function iscrizioni(Corso $corso): Collection
    {
        return $corso->iscrizioni()
            ->with(['socio' => fn ($q) => $q->withTrashed(), 'piano'])
            ->withCount([
                'quote',
                'quote as quote_pagate_count' => fn ($q) => $q->whereNotNull('data_pagamento'),
            ])
            ->withSum(['quote as da_pagare' => fn ($q) => $q->whereNull('data_pagamento')], 'importo')
            ->get()
            ->sortBy(fn (IscrizioneCorso $i) => [
                $i->isRitirata() ? 1 : 0,
                mb_strtolower(($i->socio->cognome ?? '').' '.($i->socio->nome ?? '')),
            ])
            ->values();
    }

    /**
     * @return array{istruttori: Collection<int, Istruttore>, serie: array<string, string>}
     */
    private function opzioniForm(?Corso $corso): array
    {
        return [
            // Istruttori attivi, più quello già del corso anche se disattivato
            'istruttori' => Istruttore::query()
                ->where(fn ($q) => $q->where('attivo', true)->when($corso?->istruttore_id, fn ($w, $id) => $w->orWhere('id', $id)))
                ->orderBy('cognome')
                ->orderBy('nome')
                ->get(['id', 'nome', 'cognome', 'disciplina']),
            'serie' => $this->serieEventi(),
        ];
    }

    /**
     * Serie di eventi ricorrenti del tenant, dalla più recente, o la sola
     * serie indicata: serie_id → "Titolo (dal … al …)".
     *
     * @return array<string, string>
     */
    private function serieEventi(?string $soloSerie = null): array
    {
        return Evento::query()
            ->whereNotNull('serie_id')
            ->when($soloSerie !== null, fn ($q) => $q->where('serie_id', $soloSerie))
            ->selectRaw('serie_id, MIN(titolo) as titolo, MIN(data_evento) as inizio, MAX(data_evento) as fine')
            ->groupBy('serie_id')
            ->orderByDesc('inizio')
            ->limit(200)
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $serie): array => [
                (string) $serie->serie_id => $serie->titolo
                    .' (dal '.Carbon::parse($serie->inizio)->format('d/m/Y')
                    .' al '.Carbon::parse($serie->fine)->format('d/m/Y').')',
            ])
            ->all();
    }
}
