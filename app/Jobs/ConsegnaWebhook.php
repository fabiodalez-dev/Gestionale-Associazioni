<?php

namespace App\Jobs;

use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Services\ApiV1\InvioFirmato;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;

/**
 * Consegna firmata di un webhook (vedi InvioFirmato).
 * Se non riesce riprova dopo 1 minuto, 10 minuti, 1 ora e 6 ore.
 */
class ConsegnaWebhook implements ShouldQueue
{
    use Queueable;

    private const ATTESE = [60, 600, 3600, 21600];

    public int $tries = 5;

    public function __construct(public string $consegnaId) {}

    /** Chiave della pausa di un minuto quando il server non risponde. */
    public static function muto(WebhookUscita $webhook): string
    {
        return 'webhook-muto:'.$webhook->id.':'.md5($webhook->url);
    }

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
        $muto = self::muto($webhook);
        [$risposta, $errore] = Cache::has($muto)
            ? [null, InvioFirmato::MUTO]
            : InvioFirmato::manda($webhook->url, $webhook->segreto, $consegna->id, $consegna->evento, $consegna->contenuto);
        if ($errore === InvioFirmato::MUTO) {
            Cache::add($muto, true, self::ATTESE[0] - 5);
        }
        $tentativi = $consegna->tentativi + 1;
        $riuscita = $errore === null;
        $riprova = ! $riuscita && ! ($this->job instanceof SyncJob) && $this->attempts() < $this->tries;
        $consegna->update([
            'stato' => $riuscita ? 'consegnata' : ($riprova ? 'in_attesa' : 'fallita'),
            'tentativi' => $tentativi,
            'codice_http' => $risposta?->status(),
            'errore' => $errore,
        ]);
        if ($riprova) {
            $this->release(self::ATTESE[$this->attempts() - 1] ?? 21600);
        }
    }
}
