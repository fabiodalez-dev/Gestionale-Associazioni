<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Pagamenti\Gateways\PayPalGateway;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\StripeGateway;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Services\Pagamenti\Pagabile;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Account che ha completato il pagamento online: dal checkout del tutore al
 * webhook, fino alla ricevuta (pagante e accesso a tutela finita).
 */
class PaganteOnlineTest extends TestCase
{
    use ConfiguraTenantQuote;
    use ModalitaAsd;
    use RefreshDatabase;

    private Account $tutore;

    private Socio $minore;

    private Tutela $tutela;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();

        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->tutore = Account::factory()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Verdi',
        ]);
        $this->minore = $this->creaSocio([
            'data_nascita' => OraItaliana::giorno()->subYears(12), 'stato' => Socio::STATO_ATTIVO,
            'tutore_nome' => 'Paolo Neri', 'tutore_codice_fiscale' => 'NREPLA80A01H501X',
        ]);
        $this->tutela = Tutela::create([
            'associazione_id' => $this->associazione->id, 'account_id' => $this->tutore->id,
            'socio_id' => $this->minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now(),
        ]);
    }

    private function area(string $path): string
    {
        return '/a/'.$this->associazione->slug.'/account'.$path;
    }

    private function quota(): Quota
    {
        return $this->creaQuota($this->minore, [
            'data_pagamento' => null, 'payment_token' => str_repeat('b', 64), 'payment_token_expires' => now()->addDay(),
        ]);
    }

    /** @param array<string, string> $extra */
    private function webhookStripe(Pagabile $pagabile, array $extra = []): TestResponse
    {
        $this->mock(StripeGatewayInterface::class, fn ($mock) => $mock->shouldReceive('constructWebhookEvent')
            ->andReturnUsing(fn (string $payload) => json_decode($payload, true)));

        return $this->postJson(route('webhooks.stripe'), [
            'type' => 'checkout.session.completed',
            'data' => ['object' => [
                'id' => 'cs_1', 'payment_intent' => 'pi_1',
                'metadata' => $extra + [
                    'tipo' => $pagabile->getPagabileTipo(), 'pagabile_id' => $pagabile->getPagabileId(),
                    'associazione_id' => $this->associazione->id,
                ],
            ]],
        ], ['Stripe-Signature' => 't=1,v1=abc'])->assertOk();
    }

    public function test_il_checkout_del_tutore_porta_il_suo_account_ai_gateway(): void
    {
        $config = $this->configuraStripe();
        $quota = $this->quota();
        $ricevuto = null;
        $this->mock(StripeGatewayInterface::class, function ($mock) use (&$ricevuto): void {
            $mock->shouldReceive('createCheckoutSession')->once()
                ->andReturnUsing(function ($config, Pagabile $pagabile) use (&$ricevuto): string {
                    $ricevuto = $pagabile;

                    return 'https://checkout.stripe.test/x';
                });
        });

        $this->actingAs($this->tutore, 'account')
            ->post($this->area('/tutele/'.$this->tutela->id.'/quote/'.$quota->id.'/pagamento'), ['gateway' => 'stripe'])
            ->assertVersoIlPagamento('https://checkout.stripe.test/x');

        $this->assertSame($this->tutore->id, $ricevuto->getPagatoreAccountId());
        // Aprire il checkout non basta: si registra solo a pagamento confermato
        $this->assertNull($quota->fresh()->pagata_da_account_id);

        $stripe = app(StripeGateway::class)->buildCheckoutParams($config, $ricevuto, 'https://a', 'https://b');
        $this->assertSame($this->tutore->id, $stripe['metadata']['pagato_da']);
        $paypal = app(PayPalGateway::class)->buildOrderPayload($config, $ricevuto, 'https://a', 'https://b');
        $this->assertSame($quota->id.'|da:'.$this->tutore->id, $paypal['purchase_units'][0]['custom_id']);

        // Dal link pubblico nulla cambia
        $anonima = Quota::query()->findOrFail($quota->id);
        $this->assertArrayNotHasKey('pagato_da', app(StripeGateway::class)->buildCheckoutParams($config, $anonima, 'https://a', 'https://b')['metadata']);
        $this->assertSame($quota->id, app(PayPalGateway::class)->buildOrderPayload($config, $anonima, 'https://a', 'https://b')['purchase_units'][0]['custom_id']);
    }

    public function test_dopo_la_revoca_il_tutore_scarica_la_ricevuta_della_quota_che_ha_pagato(): void
    {
        $this->configuraStripe();
        $quota = $this->quota();
        $this->webhookStripe($quota, ['pagato_da' => $this->tutore->id]);
        $this->assertSame($this->tutore->id, $quota->fresh()->pagata_da_account_id);

        $this->tutela->update(['revocata_at' => now()]);
        $url = $this->area('/quote/'.$quota->id.'/ricevuta');

        $this->actingAs($this->tutore, 'account')->get($this->area('/prenotazioni'))->assertOk()
            ->assertSee('Ricevute di tutele concluse')->assertSee($url, false);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($this->area('/tutele/'.$this->tutela->id))->assertNotFound();

        // Un altro ex tutore che non ha pagato non la vede
        $altro = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        Tutela::create(['account_id' => $altro->id, 'revocata_at' => now()] + $this->tutela->only(['associazione_id', 'socio_id', 'valida_dal', 'verificata_at']));
        $this->actingAs($altro, 'account')->get($url)->assertNotFound();

        // Quota passata a un altro socio: la ricevuta non segue l'ex tutore
        $quota->fresh()->forceFill(['socio_id' => $this->creaSocio()->id])->save();
        $this->actingAs($this->tutore, 'account')->get($url)->assertNotFound();
    }

    public function test_paypal_registra_il_pagatore_dal_capture(): void
    {
        $this->configuraPayPal();
        $quota = $this->quota();
        $customId = $quota->id.'|da:'.$this->tutore->id;
        $this->mock(PayPalGatewayInterface::class, function ($mock) use ($customId): void {
            $mock->shouldReceive('verifyWebhookSignature')->once()->andReturnTrue();
            $mock->shouldReceive('captureOrder')->once()->andReturn(['status' => 'COMPLETED', 'purchase_units' => [[
                'payments' => ['captures' => [['id' => 'CAPTURE-1', 'custom_id' => $customId]]],
            ]]]);
        });

        $this->postJson(route('webhooks.paypal'), [
            'event_type' => 'CHECKOUT.ORDER.APPROVED',
            'resource' => ['id' => 'ORDER-1', 'purchase_units' => [['custom_id' => $customId]]],
        ])->assertOk();

        $this->assertTrue($quota->fresh()->isPagata());
        $this->assertSame($this->tutore->id, $quota->fresh()->pagata_da_account_id);
    }

    public function test_un_pagatore_sconosciuto_o_di_un_altra_associazione_non_blocca_l_incasso(): void
    {
        $this->configuraStripe();
        $estraneo = Account::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);

        foreach ([$estraneo->id, (string) Str::uuid(), 'non-un-uuid'] as $pagatore) {
            $quota = $this->quota();
            $this->webhookStripe($quota, ['pagato_da' => $pagatore]);
            $this->assertTrue($quota->fresh()->isPagata());
            $this->assertNull($quota->fresh()->pagata_da_account_id);
        }
    }

    public function test_la_ricevuta_asd_indica_come_pagante_chi_ha_pagato_online(): void
    {
        $this->attivaAsd($this->associazione);
        $this->configuraStripe();

        // Nome diverso dal tutore della scheda e nessun socio collegato: il
        // codice fiscale dell'altro genitore non va attribuito a chi ha pagato
        $quota = $this->quota();
        $this->webhookStripe($quota, ['pagato_da' => $this->tutore->id]);
        $ricevuta = Ricevuta::allTenants()->where('quota_id', $quota->id)->sole();
        $this->assertSame('Anna Verdi', $ricevuta->pagante_nome);
        $this->assertNull($ricevuta->pagante_codice_fiscale);

        // Stesso nome della scheda, in ordine diverso
        $this->minore->update(['tutore_nome' => 'VERDI  Anna', 'tutore_codice_fiscale' => 'VRDNNA80A41H501X']);
        $quota = $this->quota();
        $this->webhookStripe($quota, ['pagato_da' => $this->tutore->id]);
        $this->assertSame('VRDNNA80A41H501X', Ricevuta::allTenants()->where('quota_id', $quota->id)->sole()->pagante_codice_fiscale);

        // Senza account resta il tutore della scheda, come prima
        $quota = $this->quota();
        $this->webhookStripe($quota);
        $this->assertSame('VERDI  Anna', Ricevuta::allTenants()->where('quota_id', $quota->id)->sole()->pagante_nome);
    }

    public function test_un_incasso_allo_sportello_non_ha_un_account_pagante(): void
    {
        $quota = $this->quota();
        $quota->forceFill(['pagata_da_account_id' => $this->tutore->id])->save();

        app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', OraItaliana::oggi()->toDateString(), $this->admin);

        $this->assertNull($quota->fresh()->pagata_da_account_id);
    }

    public function test_la_ricevuta_della_prenotazione_resta_a_chi_ha_pagato_e_non_a_chi_ha_prenotato(): void
    {
        $this->configuraStripe();
        $altroTutore = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $altra = Tutela::create(['account_id' => $altroTutore->id] + $this->tutela->only(['associazione_id', 'socio_id', 'valida_dal', 'verificata_at']));
        $evento = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addMonth()]);
        $prenotazione = Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id, 'evento_id' => $evento->id,
            'account_id' => $this->tutore->id, 'socio_tutelato_id' => $this->minore->id,
            'stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO, 'posti' => 1, 'prezzo_unitario' => 15, 'importo_totale' => 15,
            'pagata_at' => null, 'scadenza_pagamento_at' => now()->addHour(),
        ]);

        $this->webhookStripe($prenotazione, ['pagato_da' => $altroTutore->id]);
        $this->assertSame($altroTutore->id, $prenotazione->fresh()->pagata_da_account_id);

        Tutela::query()->whereKey([$this->tutela->id, $altra->id])->update(['revocata_at' => now()->addMinute()]);
        $this->travel(5)->minutes();
        $url = $this->area('/prenotazioni/'.$prenotazione->id.'/ricevuta');
        $this->actingAs($altroTutore, 'account')->get($url)->assertOk();
        $this->actingAs($this->tutore, 'account')->get($url)->assertNotFound();
    }
}
