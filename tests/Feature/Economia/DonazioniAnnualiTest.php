<?php

namespace Tests\Feature\Economia;

use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\PaymentGatewaySetting;
use App\Notifications\Economia\RiepilogoDonazioniNotification;
use App\Services\Economia\DonazioniRicorrenti;
use App\Services\Economia\RiepilogoDonazioni;
use App\Services\Economia\TracciatoErogazioni;
use App\Services\Pagamenti\EsitoWebhook;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class DonazioniAnnualiTest extends TestCase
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

    private const CF = 'RSSMRA80A01H501U';

    private function donazione(array $dati = []): Donazione
    {
        return Donazione::create($dati + [
            'associazione_id' => $this->associazione->id,
            'donatore_nome' => 'Mario Rossi',
            'donatore_email' => 'mario@example.com',
            'donatore_codice_fiscale' => self::CF,
            'importo' => 100,
            'stato' => Donazione::STATO_PAGATA,
            'gateway' => 'bonifico',
            'pagata_at' => '2026-03-10 10:00:00',
        ]);
    }

    public function test_ricorrente_ogni_fattura_stripe_crea_una_sola_donazione_e_si_ferma_dal_link(): void
    {
        Notification::fake();
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class, function ($mock) {
            $mock->shouldReceive('constructWebhookEvent')->andReturnUsing(fn (string $p) => json_decode($p, true));
            $mock->shouldReceive('createSubscriptionCheckout')->once()->andReturn('https://checkout.stripe.com/x');
            $mock->shouldReceive('cancelSubscription')->once()->withArgs(fn ($c, string $id) => $id === 'sub_1')->andReturn(true);
        });
        $slug = $this->associazione->slug;
        $corpo = ['importo' => 10, 'frequenza' => 'month', 'donatore_nome' => 'Mario Rossi', 'donatore_email' => 'mario@example.com', 'donatore_codice_fiscale' => strtolower(self::CF), 'gateway' => 'stripe'];
        $this->post(route('pubblico.dona.store', $slug), ['gateway' => 'paypal'] + $corpo)->assertSessionHas('checkout_error');
        // Finché non si dichiara il webhook pronto non si offre: gli addebiti non arriverebbero qui
        $this->get(route('pubblico.dona.show', $slug))->assertOk()->assertDontSee('Ogni mese');
        $this->post(route('pubblico.dona.store', $slug), $corpo)->assertSessionHasErrors('frequenza');
        $this->assertSame(0, DonazioneRicorrente::query()->count());
        PaymentGatewaySetting::forTenant($this->associazione->id)->update(['stripe_ricorrenti' => true]);
        $this->get(route('pubblico.dona.show', $slug))->assertSee('Ogni mese');
        $this->post(route('pubblico.dona.store', $slug), $corpo)->assertVersoIlPagamento('https://checkout.stripe.com/x');
        $ricorrenza = DonazioneRicorrente::query()->firstOrFail();
        $this->assertSame(self::CF, $ricorrenza->donatore_codice_fiscale);

        $meta = ['tipo' => 'donazione_ricorrente', 'pagabile_id' => $ricorrenza->id, 'associazione_id' => $this->associazione->id];
        $invia = fn (string $id, string $tipo, array $oggetto) => $this->postJson(route('webhooks.stripe'), ['id' => $id, 'type' => $tipo, 'data' => ['object' => $oggetto]], ['Stripe-Signature' => 't=1,v1=a'])->assertOk();
        $fattura = ['id' => 'in_1', 'amount_paid' => 1000, 'parent' => ['subscription_details' => ['subscription' => 'sub_1', 'metadata' => $meta]]];
        $invia('evt_1', 'invoice.paid', $fattura);
        $invia('evt_2', 'invoice.paid', $fattura);
        $invia('evt_3', 'invoice.paid', ['id' => 'in_2'] + $fattura);
        // Una fattura Stripe che non è nostra non tocca nulla
        $invia('evt_4', 'invoice.paid', ['id' => 'in_9', 'amount_paid' => 500]);
        $this->assertSame(2, $ricorrenza->donazioni()->count());
        $this->assertDatabaseCount('movimenti', 2);
        $this->assertSame(DonazioneRicorrente::STATO_ATTIVA, $ricorrenza->refresh()->stato);

        $parametri = ['associazione' => $slug, 'ricorrenza' => $ricorrenza->id];
        $this->get(route('pubblico.dona.ricorrente', $parametri))->assertForbidden();
        // Il link per fermarsi funziona anche con il sito spento
        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->get(URL::signedRoute('pubblico.dona.ricorrente', $parametri))->assertOk()->assertSee('Ferma la donazione');
        $this->post(URL::signedRoute('pubblico.dona.ricorrente.ferma', $parametri))->assertSessionHas('success');
        $this->assertSame(DonazioneRicorrente::STATO_TERMINATA, $ricorrenza->refresh()->stato);
    }

    public function test_fermata_prima_della_conferma_di_stripe_l_abbonamento_si_chiude_all_arrivo(): void
    {
        Notification::fake();
        $this->configuraStripe();
        $chiuso = false;
        $this->mock(StripeGatewayInterface::class, function ($mock) use (&$chiuso) {
            $mock->shouldReceive('constructWebhookEvent')->andReturnUsing(fn (string $p) => json_decode($p, true));
            $mock->shouldReceive('cancelSubscription')->andReturnUsing(function () use (&$chiuso): bool {
                return $chiuso;
            });
        });
        $ricorrenza = DonazioneRicorrente::create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'A', 'donatore_email' => 'a@example.com', 'importo' => 10, 'frequenza' => 'month']);
        $servizio = app(DonazioniRicorrenti::class);
        $this->assertTrue($servizio->termina($ricorrenza));

        $evento = ['subscription' => 'sub_9', 'metadata' => ['tipo' => 'donazione_ricorrente', 'pagabile_id' => $ricorrenza->id, 'associazione_id' => $this->associazione->id]];
        $this->assertSame(EsitoWebhook::FALLITO, $servizio->evento('checkout.session.completed', $evento, $this->associazione->id));
        $chiuso = true;
        $this->assertSame(EsitoWebhook::OK, $servizio->evento('checkout.session.completed', $evento, $this->associazione->id));
        $this->assertSame([DonazioneRicorrente::STATO_TERMINATA, 'sub_9'], [$ricorrenza->refresh()->stato, $ricorrenza->stripe_subscription_id]);

        // Attiva ma senza abbonamento: non si dice che è ferma
        $ricorrenza->update(['stato' => DonazioneRicorrente::STATO_ATTIVA, 'stripe_subscription_id' => null]);
        $this->assertFalse($servizio->termina($ricorrenza));
    }

    public function test_il_file_per_il_730_somma_i_centesimi(): void
    {
        foreach ([0.1, 0.7, 0.2] as $importo) {
            $this->donazione(['importo' => $importo]);
        }
        $this->assertSame([self::CF => 1], app(TracciatoErogazioni::class)->erogazioni($this->associazione->id, 2026)->all());
    }

    public function test_riepilogo_per_donatore_e_file_per_il_730(): void
    {
        Notification::fake();
        $this->associazione->update(['nome' => 'Società Più', 'codice_fiscale' => '01234567890', 'citta' => 'Roma', 'provincia' => 'RM', 'email' => 'ente@example.com']);
        $prima = $this->donazione();
        // Senza codice fiscale: lo completa la segreteria. Contanti a parte, importi troncati all'euro
        $senza = $this->donazione(['donatore_codice_fiscale' => null, 'importo' => 20.9]);
        // Chi scrive il codice fiscale di un altro non ne riceve i dati né blocca la comunicazione
        $estranea = $this->donazione(['donatore_email' => 'estraneo@example.com', 'importo' => 1, 'no_precompilata' => true]);
        $this->donazione(['gateway' => 'contanti', 'importo' => 50]);
        $this->donazione(['donatore_codice_fiscale' => 'VRDLGI80A01H501O', 'donatore_email' => 'no@example.com', 'no_precompilata' => true]);
        // Donazione del 2025 restituita nel 2026
        $vecchia = $this->donazione(['importo' => 70, 'pagata_at' => '2025-05-01']);
        $this->post(route('donazioni.rimborsa', $vecchia), ['data' => '2026-04-01'])->assertSessionHasNoErrors();
        $this->post(route('donazioni.rimborsa', $vecchia), ['data' => '2026-04-01'])->assertSessionHasErrors('data');
        $this->assertDatabaseHas('movimenti', ['tipo' => 'uscita', 'importo' => 70]);

        $this->put(route('donazioni.donatore', $senza), ['anno' => 2026, 'codice_fiscale' => self::CF])->assertSessionHasNoErrors();
        $this->put(route('donazioni.donatore', $senza), ['anno' => 2026, 'codice_fiscale' => self::CF])->assertNotFound();
        $this->assertCount(1, app(RiepilogoDonazioni::class)->donatore($this->associazione->id, 2026, $estranea->id)['donazioni']);
        $this->get(route('donazioni.riepilogo', ['anno' => 2026]))->assertOk()->assertSee('120,90')->assertSee('50,00');
        $this->get(route('donazioni.attestazione', [$prima, 'anno' => 2026]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('donazioni.attestazione', [$prima, 'anno' => 2024]))->assertNotFound();

        $file = $this->get(route('donazioni.tracciato-file', ['anno' => 2026, 'invio' => '0']))->assertOk()->getContent();
        $righe = str_split($file, 1800);
        $this->assertCount(4, $righe);
        $this->assertSame(['0', '1', '2', '9'], array_map(fn (string $r) => $r[0], $righe));
        foreach ($righe as $riga) {
            $this->assertSame("A\r\n", substr($riga, 1797));
        }
        $this->assertSame('EON000'.str_repeat(' ', 17).'01234567890'.str_pad('SOCIETA PIU', 60).str_pad('ROMA', 40).'RM', substr($righe[0], 1, 136));
        $this->assertSame('  82026', substr($righe[0], 137, 7));
        $this->assertSame('ente@example.com', rtrim(substr($righe[0], 161, 100)));
        $this->assertSame(self::CF.'000000120', substr($righe[1], 1, 25));
        $this->assertSame(self::CF.'2025000000070', substr($righe[2], 1, 29));
        $this->get(route('donazioni.tracciato-file', ['anno' => 2026, 'invio' => '1']))->assertSessionHasErrors('protocollo');

        $this->post(route('donazioni.invia'), ['anno' => 2026])->assertSessionHasNoErrors();
        Notification::assertSentOnDemandTimes(RiepilogoDonazioniNotification::class, 3);
        $email = (new RiepilogoDonazioniNotification($this->associazione, 2026, $prima->id))->toMail(new \stdClass);
        $this->assertCount(1, $email->rawAttachments);
    }

    public function test_registra_una_donazione_a_mano(): void
    {
        $this->post(route('donazioni.store'), ['donatore_nome' => 'A', 'donatore_codice_fiscale' => 'SBAGLIATO', 'importo' => 10, 'pagata_at' => OraItaliana::oggi()->toDateString(), 'gateway' => 'bonifico'])->assertSessionHasErrors('donatore_codice_fiscale');
        $this->post(route('donazioni.store'), ['donatore_nome' => 'A', 'importo' => 10, 'pagata_at' => OraItaliana::oggi()->toDateString(), 'gateway' => 'bonifico'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['importo' => 10, 'tipo' => 'entrata', 'metodo' => 'bonifico']);
        $this->get(route('donazioni.index'))->assertOk()->assertSee('Registra una donazione');
        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('donazioni.riepilogo'))->assertForbidden();
    }

    public function test_se_il_pagamento_non_si_apre_non_resta_una_donazione_a_meta(): void
    {
        $this->configuraStripe();
        PaymentGatewaySetting::forTenant($this->associazione->id)->update(['stripe_ricorrenti' => true]);
        $this->mock(StripeGatewayInterface::class, fn ($mock) => $mock->shouldReceive('createSubscriptionCheckout')->once()->andReturnNull());
        $this->post(route('pubblico.dona.store', $this->associazione->slug), ['importo' => 10, 'frequenza' => 'month', 'donatore_nome' => 'Mario Rossi', 'donatore_email' => 'mario@example.com', 'gateway' => 'stripe'])
            ->assertRedirect(route('pubblico.dona.show', $this->associazione->slug))->assertSessionHas('checkout_error')->assertSessionHasInput('importo', 10);
        $this->assertSame(0, DonazioneRicorrente::query()->count());
    }

    public function test_si_dona_con_paypal_dal_sito(): void
    {
        $this->configuraPayPal();
        $this->mock(PayPalGatewayInterface::class, fn ($mock) => $mock->shouldReceive('createOrder')->once()->andReturn('https://paypal.test/o'));
        $this->post(route('pubblico.dona.store', $this->associazione->slug), ['importo' => 10, 'donatore_nome' => 'Mario Rossi', 'donatore_email' => 'mario@example.com', 'gateway' => 'paypal'])->assertVersoIlPagamento('https://paypal.test/o');
        $this->assertSame(1, Donazione::query()->count());
    }
}
