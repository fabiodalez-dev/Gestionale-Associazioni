<?php

namespace Tests\Feature\Sistema;

use Illuminate\Contracts\Queue\ShouldQueue;
use ReflectionClass;
use Tests\TestCase;

/**
 * Su hosting condiviso il cron lancia un queue:work ogni minuto (#58): un
 * job ancora in esecuzione oltre retry_after viene preso da un secondo
 * worker, che lo esegue di nuovo in parallelo e ne consuma i tentativi.
 * Laravel chiede quindi retry_after più lungo del timeout di ogni job.
 */
class CodaRetryAfterTest extends TestCase
{
    public function test_retry_after_supera_il_timeout_di_ogni_job(): void
    {
        $jobs = [];
        foreach (glob(app_path('Jobs/*.php')) ?: [] as $file) {
            $classe = 'App\\Jobs\\'.basename($file, '.php');
            $riflessione = new ReflectionClass($classe);

            if (! $riflessione->implementsInterface(ShouldQueue::class) || ! $riflessione->hasProperty('timeout')) {
                continue;
            }

            $timeout = $riflessione->getProperty('timeout')->getDefaultValue();
            if (is_int($timeout)) {
                $jobs[$classe] = $timeout;
            }
        }

        $this->assertNotEmpty($jobs);

        foreach (['database', 'redis', 'beanstalkd'] as $connessione) {
            $retryAfter = (int) config("queue.connections.{$connessione}.retry_after");

            foreach ($jobs as $classe => $timeout) {
                $this->assertGreaterThan(
                    $timeout,
                    $retryAfter,
                    "retry_after della coda {$connessione} ({$retryAfter} s) non supera il timeout di {$classe} ({$timeout} s)",
                );
            }
        }
    }
}
