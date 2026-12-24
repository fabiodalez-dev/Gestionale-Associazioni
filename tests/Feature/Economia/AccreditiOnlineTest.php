<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\Conto;
use App\Models\Giroconto;
use App\Models\IncassoOnline;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\SaldiConti;
use App\Services\Pagamenti\Gateways\PayPalGateway;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\StripeGateway;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/**
 * Commissioni e accrediti dei pagamenti online: letture ripetute, commissione
 * ricavata, conto del gateway che torna a zero, sedi e isolamento.
 */
class AccreditiOnlineTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Conto $online;

    private Conto $banca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        PaymentGatewaySetting::query()->updateOrCreate(['associazione_id' => $this->associazione->id], ['valuta' => 'eur']);
        $base = ['associazione_id' => $this->associazione->id, 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01'];
        $this->online = Conto::query()->create($base + ['nome' => 'Gateway', 'tipo' => 'online', 'metodi' => 'stripe, paypal, satispay']);
        $this->banca = Conto::query()->create($base + ['nome' => 'Banca', 'tipo' => 'banca']);
    }

    private function incasso(string $gateway, string $transazione, float $importo, string $data = '2027-02-01'): void
    {
        $quota = $this->creaQuota($this->creaSocio(), ['importo' => $importo, 'data_pagamento' => $data, 'gateway' => $gateway, 'metodo_pagamento' => $gateway, 'gateway_transaction_id' => $transazione]);
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
    }

    private function accendi(): void
    {
        $this->put(route('conti.accrediti.regole'), ['attive' => 1, 'dal' => '2027-01-15'])->assertSessionHasNoErrors();
    }

    /**
     * @param  list<string>  $transazioni
     * @param  array<string, mixed>  $dati
     */
    private function accredita(array $transazioni, float $importo, array $dati = []): TestResponse
    {
        return $this->post(route('conti.accrediti.store'), $dati + ['da_conto_id' => $this->online->id, 'a_conto_id' => $this->banca->id, 'incassi' => IncassoOnline::query()->whereIn('transazione', $transazioni)->pluck('id')->all(), 'data' => '2027-02-08', 'importo' => $importo]);
    }

    public function test_le_commissioni_si_registrano_una_volta_e_il_conto_torna_a_zero(): void
    {
        $this->mock(StripeGatewayInterface::class)->shouldReceive('commissione')->with(Mockery::any(), 'pi_1')->once()->andReturn(0.63)
            ->getMock()->shouldReceive('commissione')->with(Mockery::any(), 'pi_2')->twice()->andReturn(null, 0.4);
        $this->mock(PayPalGatewayInterface::class)->shouldReceive('commissione')->never();
        $this->incasso('stripe', 'pi_0', 99, '2027-01-10');
        $this->incasso('stripe', 'pi_1', 25);
        $this->incasso('stripe', 'pi_2', 10);

        $this->artisan('pagamenti:commissioni');
        $this->assertSame(0, IncassoOnline::query()->count());
        $this->accendi();
        $this->artisan('pagamenti:commissioni');
        $this->artisan('pagamenti:commissioni');
        $this->artisan('pagamenti:commissioni');

        $this->assertSame(['0.63', '0.40'], IncassoOnline::query()->orderBy('transazione')->pluck('commissione')->all());
        $uscite = Movimento::query()->where('tipo', 'uscita')->with('categoria')->get();
        $this->assertCount(2, $uscite);
        $this->assertSame([PrimaNotaService::CATEGORIA_COMMISSIONI, $this->online->id], [$uscite[0]->categoria?->nome, $uscite[0]->conto_id]);

        $this->get(route('conti.accrediti.index'))->assertOk()->assertSee('0,63')->assertDontSee('99,00');
        $this->accredita(['pi_1', 'pi_2'], 34)->assertSessionHasErrors('importo');
        $this->accredita(['pi_1', 'pi_2'], 33.97)->assertSessionHasNoErrors();
        $this->accredita(['pi_1', 'pi_2'], 33.97)->assertSessionHasErrors('incassi');
        $saldi = app(SaldiConti::class);
        $this->assertSame([99.0, 33.97], [$saldi->al($this->online, '2027-02-10'), $saldi->al($this->banca, '2027-02-10')]);
        $this->get(route('conti.accrediti.index'))->assertOk()->assertSee('Accredito Stripe, 2 incassi');

        // Eliminato il giroconto, gli incassi tornano in attesa con la loro commissione
        $this->delete(route('conti.giroconti.destroy', Giroconto::query()->sole()));
        $this->assertSame(2, IncassoOnline::query()->whereNull('giroconto_id')->whereNotNull('commissione')->count());
    }

    public function test_la_commissione_che_manca_si_ricava_dall_accredito(): void
    {
        $this->accendi();
        $this->incasso('satispay', 's1', 30);
        $this->incasso('satispay', 's2', 20);
        $this->incasso('stripe', 'pi_9', 20);
        $this->artisan('pagamenti:commissioni');
        $this->accredita(['s1', 'pi_9'], 49)->assertSessionHasErrors('incassi');
        $this->accredita(['s1', 's2'], 30)->assertSessionHasErrors('importo');
        $this->accredita(['s1', 's2'], 49.5, ['data' => '2027-01-31'])->assertSessionHasErrors('data');
        $this->assertSame(0, IncassoOnline::query()->whereNotNull('commissione')->count());
        $this->accredita(['s1', 's2'], 44.24, ['trattenuto' => 5])->assertSessionHasNoErrors();
        $this->assertSame(['0.45', '0.31'], IncassoOnline::query()->where('gateway', 'satispay')->orderBy('transazione')->pluck('commissione')->all());

        // Eliminato l'accredito sbagliato, le commissioni ricavate si rifanno con l'importo giusto
        $this->delete(route('conti.giroconti.destroy', Giroconto::query()->sole()))->assertSessionHasNoErrors();
        $this->assertSame(0, IncassoOnline::query()->whereNotNull('commissione')->count());
        $this->assertSame(0, Movimento::query()->where('tipo', 'uscita')->count());
        // I 5 € lasciati sul gateway arrivano con il versamento dopo
        $this->accredita(['s1', 's2'], 44.5, ['trattenuto' => 5])->assertSessionHasNoErrors();
        $this->assertSame('0.50', number_format((float) Movimento::query()->where('tipo', 'uscita')->sum('importo'), 2));
        $this->incasso('satispay', 's3', 10);
        $this->artisan('pagamenti:commissioni');
        $this->accredita(['s3'], 14.9)->assertSessionHasErrors('importo');
        $this->accredita(['s3'], 14.9, ['residuo' => 5])->assertSessionHasNoErrors();
    }

    public function test_spostando_l_incasso_la_commissione_lo_segue(): void
    {
        $this->mock(StripeGatewayInterface::class)->shouldReceive('commissione')->andReturn(0.63);
        $this->accendi();
        $this->incasso('stripe', 'pi_1', 25);
        $this->artisan('pagamenti:commissioni');
        $altro = Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Altro', 'tipo' => 'online', 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01']);
        $this->put(route('prima-nota.conto', Movimento::query()->where('tipo', 'entrata')->sole()), ['conto_id' => $altro->id])->assertSessionHasNoErrors();
        $this->assertSame([$altro->id], Movimento::query()->pluck('conto_id')->unique()->values()->all());
    }

    public function test_risposte_dei_gateway(): void
    {
        $stripe = fn (mixed $saldo) => StripeGateway::commissioneDa(['latest_charge' => ['balance_transaction' => $saldo]], 'EUR');
        $this->assertSame(0.63, $stripe(['fee' => 63, 'net' => 2437, 'currency' => 'eur']));
        $this->assertNull($stripe('txn_1'));
        $this->assertNull($stripe(null));
        $this->assertNull($stripe(['fee' => 63, 'currency' => 'usd']));
        $paypal = fn (array $commissione) => PayPalGateway::commissioneDa(['status' => 'COMPLETED', 'seller_receivable_breakdown' => ['paypal_fee' => $commissione]], 'eur');
        $this->assertSame(1.2, $paypal(['currency_code' => 'EUR', 'value' => '1.20']));
        $this->assertNull($paypal([]));
    }

    public function test_un_altra_associazione_non_vede_e_non_accredita(): void
    {
        $this->accendi();
        $this->incasso('satispay', 's1', 30);
        $this->artisan('pagamenti:commissioni');
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $id = IncassoOnline::query()->sole()->id;
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->get(route('conti.accrediti.index'))->assertOk()->assertDontSee('30,00');
        $this->accredita([], 29.5, ['incassi' => [$id]])->assertNotFound();
        $this->assertNull(IncassoOnline::query()->withoutGlobalScopes()->findOrFail($id)->giroconto_id);
    }
}
