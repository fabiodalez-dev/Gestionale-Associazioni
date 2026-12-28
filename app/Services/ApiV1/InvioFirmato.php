<?php

namespace App\Services\ApiV1;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Richiesta firmata verso un altro programma, per i webhook e le azioni
 * esterne: `X-Webhook-Firma: t=<secondi>,v1=<HMAC-SHA256 di "t.corpo">`.
 */
class InvioFirmato
{
    public const MUTO = 'Nessuna risposta dal server.';

    /**
     * @return array{0: Response|null, 1: string|null} risposta ed errore; senza errore è andata bene
     */
    public static function manda(string $url, string $segreto, string $id, string $evento, string $corpo): array
    {
        $opzioni = WebhookInUscita::connessione($url);
        if ($opzioni === null) {
            return [null, 'Indirizzo non raggiungibile o non pubblico.'];
        }

        $ora = now()->getTimestamp();
        try {
            $risposta = Http::withHeaders([
                'User-Agent' => 'Gestionale-Associazioni-Webhook',
                'X-Webhook-Id' => $id,
                'X-Webhook-Evento' => $evento,
                'X-Webhook-Firma' => "t=$ora,v1=".hash_hmac('sha256', $ora.'.'.$corpo, $segreto),
            ])->withOptions($opzioni)->withBody($corpo, 'application/json')->withoutRedirecting()->connectTimeout(5)->timeout(10)->post($url);
        } catch (ConnectionException) {
            return [null, self::MUTO];
        }

        return [$risposta, $risposta->successful() ? null : 'Il server ha risposto '.$risposta->status().'.'];
    }
}
