<?php

namespace Tests\Feature\Servizi;

use App\Jobs\ConsegnaWebhook;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Services\ApiV1\EsempiWebhook;
use App\Services\ApiV1\WebhookInUscita;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Eventi simulati, indirizzo di prova e nuovi tentativi tutti insieme (#326). */
class ProveWebhookTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private WebhookUscita $webhook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->webhook = WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://hooks.example.com/vero', 'segreto' => 'prova', 'eventi' => ['socio.creato', 'quota.pagata']]);
    }

    /** @param array<string, mixed> $dati */
    private function consegna(array $dati = [], string $aggiornata = '-1 hour'): WebhookConsegna
    {
        $consegna = WebhookConsegna::create($dati + ['associazione_id' => $this->associazione->id, 'webhook_id' => $this->webhook->id, 'evento' => 'socio.creato', 'contenuto' => '{}', 'stato' => 'fallita', 'tentativi' => 5]);
        WebhookConsegna::query()->whereKey($consegna->id)->toBase()->update(['updated_at' => now()->modify($aggiornata)]);

        return $consegna;
    }

    public function test_ogni_evento_simulato_ha_i_campi_pieni_e_non_salva_niente(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $corpi = [];
        foreach (array_keys(WebhookUscita::EVENTI) as $evento) {
            $this->post(route('webhook.prova', $this->webhook), ['evento' => $evento, 'url_prova' => 'https://hooks.example.com/webhook-test/1'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Prova consegnata: il server ha risposto 200.');
            $this->assertFalse(EsempiWebhook::modello($evento)->exists);
        }
        foreach (Http::recorded() as [$richiesta]) {
            /** @var Request $richiesta */
            $this->assertSame('https://hooks.example.com/webhook-test/1', $richiesta->url());
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $richiesta->header('X-Webhook-Firma')[0], $m);
            $this->assertSame(hash_hmac('sha256', $m[1].'.'.$richiesta->body(), 'prova'), $m[2]);
            $corpo = json_decode($richiesta->body(), true);
            $this->assertTrue($corpo['prova']);
            $this->assertSame($corpo['evento'], $richiesta->header('X-Webhook-Evento')[0]);
            $corpi[$corpo['evento']] = $corpo['dati'];
        }

        $this->assertSame(array_keys(WebhookUscita::EVENTI), array_keys($corpi));
        foreach ($corpi as $evento => $dati) {
            $vuoti = array_keys(array_filter($dati, fn (mixed $v): bool => $v === null));
            // Solo una domanda non ancora approvata non ha il socio
            $this->assertSame(in_array($evento, ['iscrizione.ricevuta', 'iscrizione.rifiutata'], true) ? ['socio_id'] : [], $vuoti, $evento);
        }
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $corpi['quota.pagata']['data_pagamento']);
        $this->assertSame([0, 0, 0], [WebhookConsegna::query()->count(), Socio::allTenants()->count(), Quota::allTenants()->count()]);
    }

    public function test_stessi_campi_dell_evento_vero(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->creaQuota($this->creaSocio(), ['data_pagamento' => OraItaliana::giorno(), 'metodo_pagamento' => 'bonifico']);
        $veri = WebhookConsegna::query()->get()->mapWithKeys(fn (WebhookConsegna $c): array => [$c->evento => json_decode($c->contenuto, true)]);
        $this->assertEqualsCanonicalizing(['socio.creato', 'quota.pagata'], $veri->keys()->all());

        foreach ($veri as $evento => $vero) {
            $this->assertArrayNotHasKey('prova', $vero);
            $this->post(route('webhook.prova', $this->webhook), ['evento' => $evento, 'url_prova' => 'https://hooks.example.com/t']);
            $finto = json_decode(Http::recorded()->last()[0]->body(), true);
            $this->assertSame(array_keys($vero['dati']), array_keys($finto['dati']));
            $this->assertSame(array_map(get_debug_type(...), $vero['dati']), array_map(get_debug_type(...), $finto['dati']));
        }
    }

    public function test_un_evento_simulato_vuole_un_indirizzo_di_prova_valido(): void
    {
        Http::fake();
        foreach ([null, '', 'http://hooks.example.com/x', 'https://10.0.0.8/x', 'https://localhost/x', 'https://hooks.example.com/'.str_repeat('a', 500)] as $url) {
            $this->post(route('webhook.prova', $this->webhook), ['evento' => 'socio.creato', 'url_prova' => $url])->assertSessionHasErrors('url_prova');
        }
        $this->post(route('webhook.prova', $this->webhook), ['evento' => 'altro', 'url_prova' => 'https://hooks.example.com/x'])->assertSessionHasErrors('evento');
        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->post(route('webhook.prova', $this->webhook))->assertForbidden();
        $this->post(route('webhook.riprova-tutte', $this->webhook))->assertForbidden();
        Http::assertNothingSent();

        $this->expectException(InvalidArgumentException::class);
        EsempiWebhook::modello('altro');
    }

    public function test_il_messaggio_di_prova_si_registra_solo_verso_l_indirizzo_salvato(): void
    {
        Queue::fake();
        Http::fake(['hooks.example.com/vero' => Http::sequence()->push('ok')->push('riservato', 404), 'hooks.example.com/t' => fn () => throw new ConnectionException('x')]);

        $this->post(route('webhook.prova', $this->webhook))->assertSessionHas('success');
        $this->post(route('webhook.prova', $this->webhook), ['evento' => 'prova'])->assertSessionHas('error', 'Il server ha risposto 404.');
        $this->assertSame([['consegnata', 200, 1], ['fallita', 404, 1]], WebhookConsegna::query()->orderBy('codice_http')->get()->map(fn (WebhookConsegna $c): array => [$c->stato, $c->codice_http, $c->tentativi])->all());

        $this->post(route('webhook.prova', $this->webhook), ['url_prova' => 'https://hooks.example.com/t'])->assertSessionHas('error', 'Nessuna risposta dal server.');
        $this->assertSame(2, WebhookConsegna::query()->count());
        $this->assertSame('https://hooks.example.com/vero', $this->webhook->fresh()->url);
        // Nessun nuovo tentativo automatico
        Queue::assertNothingPushed();
        $this->get(route('webhook.show', $this->webhook))->assertOk()->assertDontSee('riservato')->assertDontSee('Riprova le non riuscite');
    }

    public function test_webhook_spento_e_associazione_disattivata(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        $this->webhook->update(['attivo' => false]);
        $this->post(route('webhook.prova', $this->webhook))->assertSessionHas('error');
        // Mentre si costruisce il flusso il webhook vero può restare spento
        $this->post(route('webhook.prova', $this->webhook), ['evento' => 'socio.creato', 'url_prova' => 'https://hooks.example.com/t'])->assertSessionHas('success');
        Http::assertSentCount(1);
        $this->consegna();
        $this->post(route('webhook.riprova-tutte', $this->webhook))->assertSessionHas('error');
        $this->get(route('webhook.show', $this->webhook))->assertDontSee('Riprova le non riuscite');

        $this->actingAs($this->admin->fresh());
        $this->associazione->update(['attiva' => false]);
        $this->post(route('webhook.prova', $this->webhook), ['evento' => 'socio.creato', 'url_prova' => 'https://hooks.example.com/t']);
        Http::assertSentCount(1);
    }

    public function test_riprova_insieme_le_non_riuscite_dalla_meno_recente(): void
    {
        Queue::fake();
        $nuova = $this->consegna(aggiornata: '-1 hour');
        $vecchia = $this->consegna(aggiornata: '-3 hours');
        $aspetta = $this->consegna(['stato' => 'in_attesa', 'tentativi' => 2], '-2 hours');
        // Queste no: mai tentata, appena tentata, già arrivata, una prova, un altro webhook
        $this->consegna(['stato' => 'in_attesa', 'tentativi' => 0]);
        $this->consegna(['stato' => 'in_attesa', 'tentativi' => 1], '-20 seconds');
        $this->consegna(['stato' => 'consegnata']);
        $this->consegna(['evento' => 'prova']);
        $altro = WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'Altro', 'url' => 'https://hooks.example.com/y', 'segreto' => 'x', 'eventi' => ['socio.creato']]);
        $this->consegna(['webhook_id' => $altro->id]);
        Cache::put(ConsegnaWebhook::muto($this->webhook), true, 55);

        $this->get(route('webhook.show', $this->webhook))->assertOk()->assertSee('Riprova le non riuscite (3)');
        $this->post(route('webhook.riprova-tutte', $this->webhook))->assertSessionHas('success', 'Nuovo tentativo in partenza. Consegne: 3.');
        $this->assertSame([$vecchia->id, $aspetta->id, $nuova->id], Queue::pushed(ConsegnaWebhook::class)->map(fn (ConsegnaWebhook $l): string => $l->consegnaId)->all());
        $this->assertSame('in_attesa', $nuova->fresh()->stato);
        $this->assertFalse(Cache::has(ConsegnaWebhook::muto($this->webhook)));

        // Un secondo clic non le accoda di nuovo
        $this->post(route('webhook.riprova-tutte', $this->webhook))->assertSessionHas('success', 'Niente da riprovare.');
        Queue::assertPushed(ConsegnaWebhook::class, 3);
    }

    public function test_non_piu_di_cento_per_volta(): void
    {
        Queue::fake();
        foreach (range(1, WebhookInUscita::MASSIMO_RIPROVE + 2) as $n) {
            $this->consegna();
        }

        $this->assertSame(WebhookInUscita::MASSIMO_RIPROVE, app(WebhookInUscita::class)->riprovaTutte($this->webhook));
        $this->assertSame(2, app(WebhookInUscita::class)->riprovaTutte($this->webhook));
    }
}
