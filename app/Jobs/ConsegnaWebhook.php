<?php

namespace App\Jobs;

use App\Models\WebhookConsegna;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Consegna firmata: `X-Webhook-Firma: t=<secondi>,v1=<HMAC-SHA256 di "t.corpo">`.
 * Se non riesce riprova dopo 1 minuto, 10 minuti, 1 ora e 6 ore.
 */
class ConsegnaWebhook implements ShouldQueue
{
    use Queueable;

    private const ATTESE = [60, 600, 3600, 21600];

    private const MUTO = 'Nessuna risposta dal server.';

    public int $tries = 5;

    public function __construct(public string $consegnaId) {}

    public function handle(): void
    {
        $consegna = WebhookConsegna::allTenants()->with(['webhook' => fn ($q) => $q->withoutGlobalScopes()])->find($this->consegnaId);
        $webhook = $consegna?->webhook;
        if ($consegna === null || $webhook === null || $consegna->stato === 'consegnata') {
            return;
        }

        $ferma = match (true) {
            ! $consegna->associazione?->attiva => 'Associazione disattivata.',
            ! $webhook->attivo => 'Webhook spento.',
            default => null,
        };
        if ($ferma !== null) {
            $consegna->update(['stato' => 'fallita', 'errore' => $ferma]);

            return;
        }

        // Le consegne usano la coda delle email: se il server non risponde, per
        // un minuto non lo si richiama e le altre vanno al prossimo tentativo
        $muto = 'webhook-muto:'.$webhook->id.':'.md5($webhook->url);
        [$codice, $errore] = Cache::has($muto) ? [null, self::MUTO] : $this->invia($webhook->url, $webhook->segreto, $consegna);
        if ($errore === self::MUTO) {
            Cache::add($muto, true, self::ATTESE[0] - 5);
        }
        $tentativi = $consegna->tentativi + 1;
        $riuscita = $errore === null;
        $riprova = ! $riuscita && ! ($this->job instanceof SyncJob) && $this->attempts() < $this->tries;
        $consegna->update([
            'stato' => $riuscita ? 'consegnata' : ($riprova ? 'in_attesa' : 'fallita'),
            'tentativi' => $tentativi,
            'codice_http' => $codice,
            'errore' => $errore,
        ]);
        if ($riprova) {
            $this->release(self::ATTESE[$this->attempts() - 1] ?? 21600);
        }
    }

    /**
     * @return array{0: int|null, 1: string|null}
     */
    private function invia(string $url, string $segreto, WebhookConsegna $consegna): array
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
                'X-Webhook-Id' => $consegna->id,
                'X-Webhook-Evento' => $consegna->evento,
                'X-Webhook-Firma' => "t=$ora,v1=".hash_hmac('sha256', $ora.'.'.$consegna->contenuto, $segreto),
            ])->withOptions($opzioni)->withBody($consegna->contenuto, 'application/json')->withoutRedirecting()->connectTimeout(5)->timeout(10)->post($url);
        } catch (ConnectionException) {
            return [null, self::MUTO];
        }

        return [$risposta->status(), $risposta->successful() ? null : 'Il server ha risposto '.$risposta->status().'.'];
    }
}
