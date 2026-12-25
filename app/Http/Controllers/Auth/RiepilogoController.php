<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PreferenzaRiepilogo;
use App\Models\Utente;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Riepilogo settimanale: ognuno accende e spegne il suo, per l'associazione in cui sta lavorando. */
class RiepilogoController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        /** @var Utente $utente */
        $utente = $request->user();
        $associazioneId = (string) PreferenzaRiepilogo::currentAssociazioneId();
        $giorno = $request->validate(['giorno' => ['nullable', 'integer', Rule::in(array_keys(PreferenzaRiepilogo::GIORNI))]], [], ['giorno' => 'giorno'])['giorno'] ?? null;

        $preferenza = PreferenzaRiepilogo::query()->firstOrNew(['associazione_id' => $associazioneId, 'utente_id' => $utente->id]);
        $oggi = now('Europe/Rome');
        $settimana = PreferenzaRiepilogo::settimana($oggi);
        // Con un giorno nuovo: se è già passato si comincia dalla prossima settimana, altrimenti
        // la scorsa conta come fatta, o il recupero di un invio saltato arriverebbe prima del giorno scelto
        if ($giorno !== null && (int) $giorno !== $preferenza->giorno && $preferenza->settimana !== $settimana) {
            $preferenza->settimana = (int) $giorno <= $oggi->isoWeekday() ? $settimana : PreferenzaRiepilogo::settimana($oggi->copy()->subWeek());
        }
        PreferenzaRiepilogo::query()->updateOrCreate(
            ['associazione_id' => $associazioneId, 'utente_id' => $utente->id],
            ['giorno' => $giorno, 'settimana' => $preferenza->settimana],
        );

        return back()->with('success', $giorno === null ? 'Il riepilogo settimanale è spento. Lo trovi nel tuo profilo.' : 'Riepilogo settimanale acceso: arriva ogni '.mb_strtolower(PreferenzaRiepilogo::GIORNI[(int) $giorno]).'.');
    }
}
