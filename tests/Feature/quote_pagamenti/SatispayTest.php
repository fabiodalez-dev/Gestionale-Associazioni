<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\Donazione;
use App\Models\PagamentoSatispay;
use App\Models\PaymentGatewaySetting;
use App\Services\Pagamenti\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class SatispayTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private string $pubblica = '';

    private function configura(): PaymentGatewaySetting
    {
        $chiave = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($chiave, $privata);
        $this->pubblica = openssl_pkey_get_details($chiave)['key'];

        return PaymentGatewaySetting::factory()->create([
            'associazione_id' => $this->associazione->id,
            'satispay_enabled' => true,
            'satispay_mode' => 'sandbox',
            'satispay_key_id' => 'chiave-1',
            'satispay_private_key_encrypted' => $privata,
        ]);
    }

    public function test_l_attivazione_salva_la_chiave_cifrata(): void
    {
        Http::fake(['staging.authservices.satispay.com/*' => Http::sequence()->push(['code' => 'x'], 403)->push(['key_id' => 'abc'])]);
        $corpo = ['satispay_enabled' => 1, 'satispay_mode' => 'sandbox', 'satispay_codice' => 'ABC123', 'paypal_mode' => 'sandbox', 'valuta' => 'EUR'];
        $this->put(route('quote.impostazioni.update'), $corpo)->assertSessionHasErrors('satispay_codice');
        $this->put(route('quote.impostazioni.update'), $corpo)->assertSessionHasNoErrors();
        $config = PaymentGatewaySetting::forTenant($this->associazione->id);
        $this->assertTrue($config->isSatispayOperational());
        $this->assertStringContainsString('PRIVATE KEY', $config->satispay_private_key);
        $this->assertStringNotContainsString('PRIVATE KEY', $config->getRawOriginal('satispay_private_key_encrypted'));
        $this->assertArrayNotHasKey('satispay_private_key_encrypted', $config->toArray());
    }

    public function test_crea_il_pagamento_firmato_e_accredita_solo_lo_stato_letto_da_satispay(): void
    {
        $this->configura();
        $quota = $this->creaQuota($this->creaSocio(), ['importo' => 25.5]);
        $pagamento = ['id' => 'pagamento-1', 'status' => 'PENDING', 'amount_unit' => 2550, 'currency' => 'EUR', 'metadata' => ['tipo' => 'quota', 'pagabile_id' => $quota->id]];
        $stato = 'PENDING';
        $importo = 2550;
        Http::fake(function (Request $r) use (&$stato, &$importo, $pagamento) {
            return Http::response($r->method() === 'POST'
                ? $pagamento + ['redirect_url' => 'https://staging.online.satispay.com/pay/pagamento-1']
                : array_merge($pagamento, ['status' => $stato, 'amount_unit' => $importo]));
        });
        $this->post(route('pagamento.checkout', ['token' => app(PaymentService::class)->generatePaymentToken($quota)]), ['gateway' => 'satispay'])->assertVersoIlPagamento('https://staging.online.satispay.com/pay/pagamento-1');

        Http::assertSent(function (Request $r) use ($quota): bool {
            preg_match('/signature="([^"]+)"/', $r->header('Authorization')[0], $firma);
            $digest = 'SHA-256='.base64_encode(hash('sha256', $r->body(), true));
            $messaggio = "(request-target): post /g_business/v1/payments\nhost: staging.authservices.satispay.com\ndate: {$r->header('Date')[0]}\ndigest: {$digest}";

            return openssl_verify($messaggio, base64_decode($firma[1]), $this->pubblica, OPENSSL_ALGO_SHA256) === 1
                && $r['amount_unit'] === 2550 && $r['metadata']['pagabile_id'] === $quota->id && str_ends_with($r['callback_url'], '?payment_id={uuid}');
        });

        $notifica = route('webhooks.satispay', $this->associazione->id).'?payment_id=pagamento-1';
        $this->get($notifica)->assertOk()->assertJson(['status' => 'ignored']);
        $stato = 'ACCEPTED';
        $importo = 100;
        $this->get($notifica)->assertJson(['status' => 'ignored']);
        $this->assertNull($quota->refresh()->data_pagamento);
        $importo = 2550;
        $this->get($notifica)->assertJson(['status' => 'ok']);
        $this->get($notifica)->assertOk();
        $this->assertNotNull($quota->refresh()->data_pagamento);
        $this->assertSame('satispay', $quota->gateway);
        $this->assertDatabaseCount('movimenti', 1);
        $this->get(route('webhooks.satispay', $this->associazione->id).'?payment_id=../x')->assertStatus(400);
    }

    public function test_un_pagamento_senza_notifica_si_registra_al_controllo(): void
    {
        $this->configura();
        $quota = $this->creaQuota($this->creaSocio(), ['importo' => 25]);
        $pagamento = ['id' => 'pagamento-7', 'status' => 'PENDING', 'amount_unit' => 2500, 'currency' => 'EUR', 'metadata' => ['tipo' => 'quota', 'pagabile_id' => $quota->id]];
        $stato = 'PENDING';
        Http::fake(function (Request $r) use (&$stato, $pagamento) {
            return Http::response(['status' => $stato] + $pagamento + ['redirect_url' => 'https://staging.online.satispay.com/pay/pagamento-7']);
        });
        $this->post(route('pagamento.checkout', ['token' => app(PaymentService::class)->generatePaymentToken($quota)]), ['gateway' => 'satispay'])->assertVersoIlPagamento('https://staging.online.satispay.com/pay/pagamento-7');

        $this->travel(5)->minutes();
        $this->artisan('satispay:ricontrolla')->assertSuccessful();
        $this->assertNull(PagamentoSatispay::query()->sole()->chiuso_il);
        $stato = 'ACCEPTED';
        $this->artisan('satispay:ricontrolla')->assertSuccessful();
        $this->assertNotNull($quota->refresh()->data_pagamento);
        $this->assertNotNull(PagamentoSatispay::query()->sole()->chiuso_il);
        $this->artisan('satispay:ricontrolla')->expectsOutputToContain('ricontrollati: 0');
    }

    public function test_si_dona_con_satispay_dal_sito(): void
    {
        $this->configura();
        Http::fake(['*' => Http::response(['id' => 'p', 'redirect_url' => 'https://staging.online.satispay.com/pay/p'])]);
        $this->get(route('pubblico.dona.show', $this->associazione->slug))->assertOk()->assertSee('Dona con Satispay');
        $this->post(route('pubblico.dona.store', $this->associazione->slug), ['importo' => 10, 'donatore_nome' => 'A', 'donatore_email' => 'a@example.com', 'gateway' => 'satispay'])
            ->assertVersoIlPagamento('https://staging.online.satispay.com/pay/p');
        $this->assertSame(1, Donazione::query()->count());
    }
}
