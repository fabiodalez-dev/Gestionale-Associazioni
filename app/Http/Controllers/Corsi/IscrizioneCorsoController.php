<?php

namespace App\Http\Controllers\Corsi;

use App\Http\Controllers\Controller;
use App\Http\Requests\Corsi\IscrizioneCorsoRequest;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Services\Corsi\IscrizioneCorsoException;
use App\Services\Corsi\IscrizioneCorsoService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;

/**
 * Iscrizione e ritiro dei soci da un corso (#111), con la generazione e
 * l'eliminazione delle quote: la logica sta in IscrizioneCorsoService.
 */
class IscrizioneCorsoController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly IscrizioneCorsoService $servizio) {}

    public function store(IscrizioneCorsoRequest $request, Corso $corso): RedirectResponse
    {
        $this->authorize('gestisciIscrizioni', $corso);

        try {
            $iscrizione = $this->servizio->iscrivi(
                $corso,
                $request->socio(),
                $request->piano(),
                Carbon::parse((string) $request->validated('data_iscrizione')),
                filled($request->validated('note')) ? trim((string) $request->validated('note')) : null,
            );
        } catch (IscrizioneCorsoException $e) {
            return redirect()
                ->to(route('corsi.show', $corso).'#iscritti')
                ->withInput()
                ->with('error', $e->getMessage());
        }

        $quote = $iscrizione->quote()->count();

        return redirect()
            ->to(route('corsi.show', $corso).'#iscritti')
            ->with('success', "{$request->socio()->nome_completo} iscritto al corso: ".($quote === 1 ? 'generata 1 quota da pagare.' : "generate {$quote} quote da pagare."));
    }

    public function ritiro(Corso $corso, IscrizioneCorso $iscrizione): RedirectResponse
    {
        $this->authorize('gestisciIscrizioni', $corso);
        abort_unless($iscrizione->corso_id === $corso->id, 404);

        if ($iscrizione->isRitirata()) {
            return redirect()
                ->to(route('corsi.show', $corso).'#iscritti')
                ->with('warning', 'L\'iscrizione era già ritirata.');
        }

        $eliminate = $this->servizio->ritira($iscrizione);

        return redirect()
            ->to(route('corsi.show', $corso).'#iscritti')
            ->with('success', 'Socio ritirato dal corso. '.match ($eliminate) {
                0 => 'Nessuna quota non pagata da eliminare.',
                1 => 'Eliminata 1 quota non pagata non ancora scaduta.',
                default => "Eliminate {$eliminate} quote non pagate non ancora scadute.",
            }.' Le quote pagate restano.');
    }
}
