<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\TelegramRequest;
use App\Services\Comunicazione\CanaleTelegram;
use App\Settings\TelegramSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Crypt;

/** Sezione «Canale Telegram» delle configurazioni. */
class TelegramController extends Controller
{
    public function update(TelegramRequest $request): RedirectResponse
    {
        $impostazioni = $request->associazioneCorrente()->impostazioni(TelegramSettings::class);
        $dati = ['attivo' => $request->boolean('attivo'), 'canale' => (string) $request->validated('canale')];
        if (filled($request->validated('bot_token'))) {
            $dati['token_cifrato'] = Crypt::encryptString($request->validated('bot_token'));
        } elseif ($request->boolean('rimuovi_token')) {
            $dati['token_cifrato'] = null;
        }
        $impostazioni->aggiorna($dati);

        if ($impostazioni->attivo && ! $impostazioni->configurato()) {
            $impostazioni->aggiorna(['attivo' => false]);

            return $this->torna('Impostazioni salvate, ma la pubblicazione resta spenta: manca il token del bot.', 'warning');
        }

        return $this->torna('Impostazioni salvate.');
    }

    public function prova(TelegramRequest $request, CanaleTelegram $telegram): RedirectResponse
    {
        $associazione = $request->associazioneCorrente();
        $impostazioni = $associazione->impostazioni(TelegramSettings::class);
        if (! $impostazioni->configurato()) {
            return $this->torna('Salva prima il canale e il token del bot.', 'error');
        }
        $errore = $telegram->invia($impostazioni, 'Messaggio di prova di '.$associazione->nome.'. Il canale è collegato.');

        return $errore === null ? $this->torna('Messaggio di prova inviato nel canale.') : $this->torna($errore, 'error');
    }

    private function torna(string $messaggio, string $tipo = 'success'): RedirectResponse
    {
        return redirect()->route('configurazioni.index', ['section' => 'telegram'])->with($tipo, $messaggio);
    }
}
