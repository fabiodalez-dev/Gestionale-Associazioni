<?php

namespace App\Services\Comunicazione;

use App\Models\Associazione;
use App\Settings\SmsSettings;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * SMS con l'account Twilio dell'associazione.
 */
class InvioSms
{
    /**
     * @throws ValidationException
     */
    public function invia(Associazione $associazione, string $numero, string $testo): void
    {
        $sms = $associazione->impostazioni(SmsSettings::class);
        $risposta = Http::withBasicAuth($sms->account, (string) $sms->token())->asForm()->timeout(10)
            ->post('https://api.twilio.com/2010-04-01/Accounts/'.rawurlencode($sms->account).'/Messages.json', ['To' => $numero, 'From' => $sms->mittente, 'Body' => $testo]);

        if ($risposta->failed()) {
            report(new \RuntimeException('SMS non inviato, codice Twilio '.($risposta->json('code') ?? $risposta->status())));

            throw ValidationException::withMessages(['canale' => 'SMS non inviato. Riprova con l\'email.']);
        }
    }
}
