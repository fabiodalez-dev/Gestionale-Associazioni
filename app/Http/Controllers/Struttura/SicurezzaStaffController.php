<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Settings\SicurezzaStaffSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Riquadro «Sicurezza degli accessi» di Ruoli e permessi. */
class SicurezzaStaffController extends Controller
{
    public function __invoke(Request $request, ObbligoDoppioFattore $obbligo): RedirectResponse
    {
        Gate::authorize('gestisciRuoli', Utente::class);

        $dati = $request->validate([
            'doppio_fattore' => ['nullable', 'boolean'],
            'doppio_fattore_ruoli' => ['array', Rule::requiredIf($request->boolean('doppio_fattore'))],
            'doppio_fattore_ruoli.*' => ['string', Rule::in(array_keys(SicurezzaStaffSettings::ruoliPossibili()))],
            'avvisa_cariche' => ['nullable', 'boolean'],
        ], ['doppio_fattore_ruoli.required' => 'Scegli almeno un ruolo a cui chiedere il doppio fattore.']);

        $associazione = Associazione::query()->findOrFail(session('associazione_id'));
        $associazione->impostazioni(SicurezzaStaffSettings::class)->aggiorna([
            'doppio_fattore_ruoli' => $request->boolean('doppio_fattore') ? $dati['doppio_fattore_ruoli'] : [],
            'avvisa_cariche' => $request->boolean('avvisa_cariche'),
        ]);
        $obbligo->allineaTutti($associazione);

        activity('sicurezza')->causedBy($request->user())->performedOn($associazione)
            ->withProperties(['doppio_fattore' => $request->boolean('doppio_fattore') ? $dati['doppio_fattore_ruoli'] : [], 'avvisa_cariche' => $request->boolean('avvisa_cariche')])
            ->log('Cambiata la sicurezza degli accessi dello staff');

        return redirect()->route('ruoli.index')->with('success', 'Sicurezza degli accessi salvata.');
    }
}
