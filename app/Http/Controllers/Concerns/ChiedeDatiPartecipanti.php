<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Requests\FrontendPubblico\PrenotaEventoRequest;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Socio;
use App\Services\EventiVita\VitaSocialeService;
use App\Services\Prenotazioni\DatiPartecipanti;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\TariffeEvento;
use Illuminate\Contracts\View\View;

/** La pagina dei dati di chi partecipa, fra la scelta dei posti e la prenotazione: per sé e per un minore tutelato. */
trait ChiedeDatiPartecipanti
{
    /** @throws PrenotazioneException */
    private function paginaDati(PrenotaEventoRequest $request, Associazione $associazione, Evento $evento, Account $account, ?Socio $tutelato, string $invia, string $indietro): View
    {
        // Posti e tariffe sbagliati si dicono prima di far scrivere i nomi
        ['posti' => $posti, 'righe' => $righe] = app(TariffeEvento::class)->componi($evento, $tutelato !== null ? 1 : (int) ($request->validated('posti') ?? 1), $request->tariffe(), $tutelato !== null || VitaSocialeService::accountAbilitatoSoloSoci($account));
        $massimo = $tutelato !== null ? 1 : max(1, (int) $evento->max_posti_per_prenotazione);
        if ($posti < 1 || $posti > $massimo) {
            throw PrenotazioneException::postiNonValidi($massimo);
        }
        $dati = app(DatiPartecipanti::class);

        return view('pubblico.eventi.partecipanti', [
            'associazione' => $associazione,
            'evento' => $evento,
            'chiede' => $evento->datiPartecipanti(),
            'postiScelti' => $dati->posti($posti, $righe),
            'primo' => $dati->primo($account, $tutelato),
            'telefono' => $account->telefono,
            'regolamento' => $evento->regolamento(),
            'versione' => $dati->versione($evento),
            'scelte' => array_filter($request->tariffe()),
            'invia' => $invia,
            'indietro' => $indietro,
        ]);
    }

    /** @return array<string, mixed> parametri dell'indirizzo della pagina dei dati */
    private function sceltaPosti(PrenotaEventoRequest $request): array
    {
        return ['posti' => (int) ($request->validated('posti') ?? 1), 'tariffe' => array_filter($request->tariffe())];
    }
}
