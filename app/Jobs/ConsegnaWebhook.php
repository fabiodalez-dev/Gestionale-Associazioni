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

    /** Coda a parte dalle email: la smaltisce lo scheduler (routes/console.php) o CronDiRiserva. */
    public const CODA = 'webhooks';

    private const ATTESE = [60, 600, 3600, 21600];

    /** Troppe richieste, o il server davanti risponde ma quello vero è fermo: insistere non serve. */
    private const PAUSA = [429, 502, 503, 504];

    public int $tries = 5;

    public function __construct(public string $consegnaId)
    {
        $this->onQueue(self::CODA);
    }

    /** Chiave della pausa di un minuto quando il server non risponde o chiede di aspettare. */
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

        // Se il server non risponde, per un minuto non lo si richiama e le altre
        // consegne vanno al prossimo tentativo: non fanno aspettare gli altri webhook
        $muto = self::muto($webhook);
        [$risposta, $errore] = Cache::has($muto)
            ? [null, InvioFirmato::MUTO]
            : InvioFirmato::manda($webhook->url, $webhook->segreto, $consegna->id, $consegna->evento, $consegna->contenuto);
        if ($errore === InvioFirmato::MUTO || in_array($risposta?->status(), self::PAUSA, true)) {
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
