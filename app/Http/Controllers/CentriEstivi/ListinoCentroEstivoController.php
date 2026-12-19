<?php

namespace App\Http\Controllers\CentriEstivi;

use App\Http\Controllers\Controller;
use App\Http\Requests\CentriEstivi\PeriodoCentroEstivoRequest;
use App\Http\Requests\CentriEstivi\ServizioCentroEstivoRequest;
use App\Models\CentroEstivo;
use App\Models\PeriodoCentroEstivo;
use App\Models\ServizioCentroEstivo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Periodi e servizi di un centro estivo (#112). Cambiare un prezzo non
 * riscrive le iscrizioni già fatte, che conservano il prezzo applicato.
 * Un periodo o un servizio scelto da almeno un'iscrizione, anche annullata,
 * non si elimina. Autorizzazione: CentroEstivoPolicy (update, delete).
 */
class ListinoCentroEstivoController extends Controller
{
    use AuthorizesRequests;

    public function storePeriodo(PeriodoCentroEstivoRequest $request, CentroEstivo $centro): RedirectResponse
    {
        $this->authorize('update', $centro);

        $centro->periodi()->create([...$request->validated(), 'associazione_id' => $centro->associazione_id]);

        return $this->allaScheda($centro, 'Periodo aggiunto.');
    }

    public function updatePeriodo(PeriodoCentroEstivoRequest $request, CentroEstivo $centro, PeriodoCentroEstivo $periodo): RedirectResponse
    {
        $this->authorize('update', $centro);
        $this->delCentro($centro, $periodo);

        // Con il centro bloccato, come le iscrizioni: i posti non scendono
        // sotto un'iscrizione arrivata dopo la validazione
        $esito = DB::transaction(function () use ($request, $centro, $periodo): ?string {
            CentroEstivo::query()->whereKey($centro->getKey())->lockForUpdate()->first();
            $occupati = $periodo->postiOccupati();
            if ((int) $request->validated('posti') < $occupati) {
                return "Il periodo ha già {$occupati} iscritti: i posti non possono essere meno.";
            }
            $periodo->update($request->validated());

            return null;
        });

        if ($esito !== null) {
            return back()->withInput()->withErrors(['posti' => $esito]);
        }

        return $this->allaScheda($centro, 'Periodo aggiornato.');
    }

    public function destroyPeriodo(CentroEstivo $centro, PeriodoCentroEstivo $periodo): RedirectResponse
    {
        $this->authorize('delete', $centro);
        $this->delCentro($centro, $periodo);

        if (! $this->eliminaSeLibero($centro, $periodo, 'iscrizioni_centri_estivi_periodi', 'periodo_id')) {
            return $this->allaScheda($centro, null, 'Il periodo è stato scelto da almeno un\'iscrizione, anche annullata: non si può eliminare.');
        }

        return $this->allaScheda($centro, 'Periodo eliminato.');
    }

    public function storeServizio(ServizioCentroEstivoRequest $request, CentroEstivo $centro): RedirectResponse
    {
        $this->authorize('update', $centro);

        $centro->servizi()->create([...$request->datiServizio(), 'associazione_id' => $centro->associazione_id]);

        return $this->allaScheda($centro, 'Servizio aggiunto.');
    }

    public function updateServizio(ServizioCentroEstivoRequest $request, CentroEstivo $centro, ServizioCentroEstivo $servizio): RedirectResponse
    {
        $this->authorize('update', $centro);
        $this->delCentro($centro, $servizio);

        $servizio->update($request->datiServizio());

        return $this->allaScheda($centro, 'Servizio aggiornato.');
    }

    public function destroyServizio(CentroEstivo $centro, ServizioCentroEstivo $servizio): RedirectResponse
    {
        $this->authorize('delete', $centro);
        $this->delCentro($centro, $servizio);

        if (! $this->eliminaSeLibero($centro, $servizio, 'iscrizioni_centri_estivi_servizi', 'servizio_id')) {
            return $this->allaScheda($centro, null, 'Il servizio è stato scelto da almeno un\'iscrizione, anche annullata: non si può eliminare.');
        }

        return $this->allaScheda($centro, 'Servizio eliminato.');
    }

    private function delCentro(CentroEstivo $centro, PeriodoCentroEstivo|ServizioCentroEstivo $voce): void
    {
        abort_unless($voce->centro_estivo_id === $centro->id, 404);
    }

    /** Elimina la voce del listino se nessuna iscrizione l'ha scelta, con il centro bloccato. */
    private function eliminaSeLibero(CentroEstivo $centro, Model $voce, string $tabella, string $colonna): bool
    {
        return DB::transaction(function () use ($centro, $voce, $tabella, $colonna): bool {
            CentroEstivo::query()->whereKey($centro->getKey())->lockForUpdate()->first();
            if (DB::table($tabella)->where($colonna, $voce->getKey())->exists()) {
                return false;
            }
            $voce->delete();

            return true;
        });
    }

    private function allaScheda(CentroEstivo $centro, ?string $successo, ?string $errore = null): RedirectResponse
    {
        $risposta = redirect()->route('centri-estivi.show', $centro);

        return $errore !== null ? $risposta->with('error', $errore) : $risposta->with('success', $successo);
    }
}
