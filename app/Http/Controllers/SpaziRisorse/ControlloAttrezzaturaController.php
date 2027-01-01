<?php

namespace App\Http\Controllers\SpaziRisorse;

use App\Http\Controllers\Controller;
use App\Http\Requests\Quote\RegistraPagamentoRequest;
use App\Http\Requests\SpaziRisorse\ControlloAttrezzaturaRequest;
use App\Http\Requests\SpaziRisorse\InterventoAttrezzaturaRequest;
use App\Models\Attrezzatura;
use App\Models\ControlloAttrezzatura;
use App\Models\InterventoAttrezzatura;
use App\Models\Movimento;
use App\Models\Utente;
use App\Services\SpaziRisorse\ControlliAttrezzatura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Controlli periodici e interventi, dalla scheda dell'attrezzatura. */
class ControlloAttrezzaturaController extends Controller
{
    use AuthorizesRequests;

    public function __construct(private readonly ControlliAttrezzatura $controlli) {}

    public function store(ControlloAttrezzaturaRequest $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('create', ControlloAttrezzatura::class);
        $attrezzatura->controlli()->create(['associazione_id' => $attrezzatura->associazione_id] + $request->validated());

        return $this->scheda($attrezzatura->id, 'Controllo aggiunto. La data è nello scadenzario.');
    }

    public function update(ControlloAttrezzaturaRequest $request, ControlloAttrezzatura $controllo): RedirectResponse
    {
        $this->authorize('update', $controllo);
        $controllo->update($request->validated());

        return $this->scheda($controllo->attrezzatura_id, 'Controllo aggiornato.');
    }

    public function destroy(ControlloAttrezzatura $controllo): RedirectResponse
    {
        $this->authorize('delete', $controllo);
        $controllo->delete();

        return $this->scheda($controllo->attrezzatura_id, 'Controllo eliminato. Gli interventi già fatti restano.');
    }

    public function registra(InterventoAttrezzaturaRequest $request, Attrezzatura $attrezzatura): RedirectResponse
    {
        $this->authorize('create', InterventoAttrezzatura::class);
        $dati = $request->safe()->except('file');
        if (! empty($dati['metodo'])) {
            $this->authorize('create', Movimento::class);
        }
        /** @var Utente $utente */
        $utente = $request->user();
        $intervento = $this->controlli->registra($attrezzatura, $dati, $request->file('file'), $utente);

        return $this->scheda($attrezzatura->id, 'Intervento registrato'.(empty($dati['metodo']) ? '' : ', anche in prima nota').'.'
            .($intervento->prossima_data === null ? '' : ' Prossima data: '.$intervento->prossima_data->format('d/m/Y').'.'));
    }

    public function uscita(Request $request, InterventoAttrezzatura $intervento): RedirectResponse
    {
        $this->authorize('update', $intervento);
        $this->authorize('create', Movimento::class);
        $dati = $request->validate([
            'metodo' => ['required', Rule::in(RegistraPagamentoRequest::METODI_OFFLINE)],
            'pagato_il' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
        ], attributes: ['pagato_il' => 'data del pagamento']);
        /** @var Utente $utente */
        $utente = $request->user();

        return $this->scheda($intervento->attrezzatura_id, $this->controlli->registraUscita($intervento, $dati['metodo'], $dati['pagato_il'], $utente)
            ? 'Uscita registrata in prima nota.' : 'L\'uscita era già in prima nota.');
    }

    public function elimina(InterventoAttrezzatura $intervento): RedirectResponse
    {
        $this->authorize('delete', $intervento);
        if ($intervento->movimento !== null) {
            $this->authorize('delete', $intervento->movimento);
        }
        $this->controlli->elimina($intervento);

        return $this->scheda($intervento->attrezzatura_id, 'Intervento eliminato.');
    }

    private function scheda(string $attrezzaturaId, string $messaggio): RedirectResponse
    {
        return redirect()->route('attrezzature.show', $attrezzaturaId)->with('success', $messaggio);
    }
}
