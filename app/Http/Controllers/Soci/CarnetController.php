<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Http\Requests\Soci\CarnetRequest;
use App\Models\Carnet;
use App\Models\Socio;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Carnet di ingressi nella scheda socio (issue #102): aggiunta, modifica ed
 * eliminazione finché il carnet non ha ingressi registrati al check-in.
 * Tenant e perimetro di sede: il binding di {socio} e {carnet} passa dai
 * global scope (id di altri tenant → 404), e il carnet deve essere del socio.
 */
class CarnetController extends Controller
{
    use AuthorizesRequests;

    public function store(CarnetRequest $request, Socio $socio): RedirectResponse
    {
        $this->authorize('create', Carnet::class);

        Carnet::create([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'ingressi_totali' => (int) $request->validated('ingressi_totali'),
            'ingressi_usati' => (int) $request->validated('ingressi_usati'),
            'data_scadenza' => $request->validated('data_scadenza'),
            'serie_id' => $request->validated('serie_id'),
            'note' => $request->validated('note'),
            'creato_da' => $request->user()?->getAuthIdentifier(),
        ]);

        return $this->allaScheda($socio)->with('success', 'Carnet aggiunto.');
    }

    /**
     * Modifica sotto lock: un check-in concorrente non può far scendere il
     * totale sotto gli ingressi usati, e il contatore non viene mai
     * riscritto con un valore vecchio.
     */
    public function update(CarnetRequest $request, Socio $socio, Carnet $carnet): RedirectResponse
    {
        $this->authorize('update', $carnet);
        abort_unless($carnet->socio_id === $socio->id, 404);

        DB::transaction(function () use ($request, $carnet): void {
            /** @var Carnet $bloccato */
            $bloccato = Carnet::query()->whereKey($carnet->id)->lockForUpdate()->firstOrFail();
            $totali = (int) $request->validated('ingressi_totali');

            if ($totali < $bloccato->ingressi_usati) {
                throw ValidationException::withMessages([
                    'ingressi_totali' => 'Il carnet ha già '.$bloccato->ingressi_usati.' ingressi usati: il totale non può essere inferiore.',
                ]);
            }

            $bloccato->update([
                'ingressi_totali' => $totali,
                'data_scadenza' => $request->validated('data_scadenza'),
                'serie_id' => $request->validated('serie_id'),
                'note' => $request->validated('note'),
            ]);
        });

        return $this->allaScheda($socio)->with('success', 'Carnet aggiornato.');
    }

    /**
     * Controllo ed eliminazione sotto lo stesso lock che prende il check-in
     * (CarnetCheckinService): un ingresso registrato mentre si elimina fa
     * restare il carnet invece di sparire insieme al suo registro.
     */
    public function destroy(Socio $socio, Carnet $carnet): RedirectResponse
    {
        // Prima il permesso, poi il motivo per cui il carnet resta
        $this->authorize('update', $carnet);
        abort_unless($carnet->socio_id === $socio->id, 404);

        $eliminato = DB::transaction(function () use ($carnet): bool {
            /** @var Carnet $bloccato */
            $bloccato = Carnet::query()->whereKey($carnet->id)->lockForUpdate()->firstOrFail();

            if ($bloccato->haIngressiRegistrati()) {
                return false;
            }

            $this->authorize('delete', $bloccato);
            $bloccato->delete();

            return true;
        });

        return $eliminato
            ? $this->allaScheda($socio)->with('success', 'Carnet eliminato.')
            : $this->allaScheda($socio)->with('error', 'Il carnet ha già ingressi registrati al check-in: non si può eliminare.');
    }

    private function allaScheda(Socio $socio): RedirectResponse
    {
        return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'carnet']);
    }
}
