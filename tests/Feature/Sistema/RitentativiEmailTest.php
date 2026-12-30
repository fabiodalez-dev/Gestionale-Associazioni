<?php

namespace Tests\Feature\Sistema;

use App\Jobs\ConsegnaWebhook;
use App\Models\VerbaleFirmatario;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Support\RitentativiEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification as Notifiche;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * #414 — le email si riprovano nei minuti dopo, non la notte; i webhook hanno
 * una coda loro che parte dallo scheduler.
 */
class RitentativiEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
    }

    /** @return array<string, mixed> */
    private function ultimo(): array
    {
        return json_decode((string) DB::table('jobs')->orderByDesc('id')->value('payload'), true);
    }

    private function avvisa(Notification $notifica): void
    {
        Notifiche::route('mail', 'anna@example.com')->notify($notifica);
    }

    private function lavora(): void
    {
        Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    }

    public function test_ogni_email_in_coda_ha_i_suoi_tentativi(): void
    {
        $this->avvisa(new NotificaCheFallisce);
        $this->assertSame([4, '60,300,900'], [$this->ultimo()['maxTries'], $this->ultimo()['backoff']]);

        Mail::to('anna@example.com')->queue(new MailInCoda);
        $this->assertSame([4, '60,300,900'], [$this->ultimo()['maxTries'], $this->ultimo()['backoff']]);

        // Chi lo dice da sé vince: il codice di firma vale 10 minuti
        $this->avvisa(new CodiceFirmaNotification(new VerbaleFirmatario, '123456'));
        $this->assertSame([3, '60,120'], [$this->ultimo()['maxTries'], $this->ultimo()['backoff']]);
        $this->assertLessThan(600, array_sum(explode(',', $this->ultimo()['backoff'])));

        // Gli altri job non cambiano
        ConsegnaWebhook::dispatch((string) Str::uuid());
        $this->assertSame([5, null], [$this->ultimo()['maxTries'], $this->ultimo()['backoff']]);
        dispatch(function (): void {});
        $this->assertNull($this->ultimo()['maxTries']);
    }

    public function test_un_email_che_non_parte_si_riprova_e_poi_resta_tra_i_falliti(): void
    {
        $this->freezeSecond();
        NotificaCheFallisce::$chiamate = 0;
        $this->avvisa(new NotificaCheFallisce);
        foreach (RitentativiEmail::ATTESE as $i => $attesa) {
            $this->lavora();
            $this->assertSame($i + 1, NotificaCheFallisce::$chiamate);
            $this->assertSame(now()->getTimestamp() + $attesa, (int) DB::table('jobs')->value('available_at'));
            // Un attimo prima non parte
            $this->travel($attesa - 1)->seconds();
            $this->lavora();
            $this->assertSame($i + 1, NotificaCheFallisce::$chiamate);
            $this->travel(1)->seconds();
        }
        $this->assertSame(0, DB::table('failed_jobs')->count());
        $this->lavora();
        $this->assertSame([RitentativiEmail::TENTATIVI, 0, 1], [NotificaCheFallisce::$chiamate, DB::table('jobs')->count(), DB::table('failed_jobs')->count()]);
    }

    /** @return array<int, Event> */
    private function programmati(string $comando): array
    {
        return array_values(array_filter(app(Schedule::class)->events(), fn (Event $e): bool => str_contains((string) $e->command, $comando)));
    }

    public function test_niente_rilancio_notturno_e_webhook_dallo_scheduler(): void
    {
        $this->assertSame([], $this->programmati('queue:retry'));
        $this->assertCount(1, $this->programmati('queue:prune-failed'));

        $webhook = $this->programmati('queue:work');
        $this->assertCount(1, $webhook);
        $this->assertStringContainsString('--queue='.ConsegnaWebhook::CODA.' --stop-when-empty --max-time=50', (string) $webhook[0]->command);
        $this->assertSame('* * * * *', $webhook[0]->expression);
        $this->assertTrue($webhook[0]->withoutOverlapping && $webhook[0]->runInBackground);

        // Senza consegne, o con la coda sincrona, non parte nessun processo
        $this->assertFalse($webhook[0]->filtersPass($this->app));
        ConsegnaWebhook::dispatch((string) Str::uuid());
        $this->assertTrue($webhook[0]->filtersPass($this->app));
        config(['queue.default' => 'sync']);
        $this->assertFalse($webhook[0]->filtersPass($this->app));
    }
}

class NotificaCheFallisce extends Notification implements ShouldQueue
{
    use Queueable;

    public static int $chiamate = 0;

    /** @return list<string> */
    public function via(AnonymousNotifiable $chi): array
    {
        return ['mail'];
    }

    public function toMail(AnonymousNotifiable $chi): never
    {
        self::$chiamate++;
        throw new RuntimeException('Connessione SMTP rifiutata');
    }
}

class MailInCoda extends Mailable implements ShouldQueue
{
    use Queueable;

    public function build(): self
    {
        return $this->subject('Prova')->html('Prova');
    }
}
