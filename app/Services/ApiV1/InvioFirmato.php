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
        $host = (string) parse_url($url, PHP_URL_HOST);
        $porta = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
        // Ci si collega agli IP appena controllati, senza una seconda risoluzione DNS
        $indirizzi = WebhookInUscita::indirizzi($url);
        if ($indirizzi === null) {
            return [null, 'Indirizzo non raggiungibile o non pubblico.'];
        }
        $opzioni = $indirizzi === [] ? [] : ['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ["$host:$porta:".implode(',', array_map(fn (string $ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $indirizzi))]]];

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
