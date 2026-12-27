<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\PaymentGatewaySetting;
use App\Models\Prenotazione;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Spatie\Honeypot\ProtectAgainstSpam;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Ritorno al sito dell'associazione dopo una donazione o una prenotazione (#289). */
class RitornoDonazioniEventiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const SITO = 'https://www.circolo.example';

    private const PAGINA = self::SITO.'/sostienici?da=menu';

    private const PULSANTE = 'Torna al sito dell\'associazione';

    /** @var list<string> indirizzi di ritorno consegnati al gateway */
    private array $indirizzi = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->forceFill(['slug' => 'circolo', 'frontend_pubblico_attivo' => true])->save();
        $this->associazione->moduli()->aggiorna(['sito_web' => self::SITO]);
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function stripe(?string $risposta): void
    {
        $this->configuraStripe();
        $ricorda = function ($config, $pagabile, string $successo, string $annulla) use ($risposta): ?string {
            $this->indirizzi = [$successo, $annulla];

            return $risposta;
        };
        $this->mock(StripeGatewayInterface::class, function ($mock) use ($ricorda): void {
            $mock->shouldReceive('createCheckoutSession')->andReturnUsing($ricorda);
            $mock->shouldReceive('createSubscriptionCheckout')->andReturnUsing($ricorda);
        });
    }

    /** @return array<string, mixed> */
    private function dona(string $ritorno, array $altro = []): array
    {
        return $altro + ['importo' => '25.00', 'donatore_nome' => 'Mario Rossi', 'donatore_email' => 'mario@example.com', 'gateway' => 'stripe', 'ritorno' => $ritorno];
    }

    public function test_la_donazione_riporta_alla_pagina_da_cui_si_e_partiti(): void
    {
        $this->stripe('https://checkout.stripe.com/x');
        $this->get('/a/circolo/dona?ritorno='.urlencode(self::PAGINA))->assertOk()->assertSee('name="ritorno" value="'.self::PAGINA.'"', false);
        $this->post('/a/circolo/dona', $this->dona(self::PAGINA))->assertVersoIlPagamento('https://checkout.stripe.com/x');

        foreach ($this->indirizzi as $indirizzo) {
            $this->get($indirizzo)->assertOk()->assertSee('href="'.self::PAGINA.'"', false)->assertSee(self::PULSANTE);
            // La pagina è dentro la firma: cambiarla la rompe
            $this->get(str_replace('sostienici', 'altro', $indirizzo))->assertForbidden();
        }
        $this->get($this->indirizzi[1])->assertSee(route('pubblico.dona.show', ['circolo', 'ritorno' => self::PAGINA]));
    }

    public function test_un_altro_sito_non_conta_e_senza_sito_non_c_e_il_pulsante(): void
    {
        $this->stripe('https://checkout.stripe.com/x');
        $this->get('/a/circolo/dona?ritorno='.urlencode('https://altrove.example/x'))->assertOk()->assertDontSee('name="ritorno"', false);
        $this->post('/a/circolo/dona', $this->dona('https://altrove.example/x'))->assertVersoIlPagamento('https://checkout.stripe.com/x');
        $this->assertStringNotContainsString('ritorno', $this->indirizzi[0]);
        $this->get($this->indirizzi[0])->assertOk()->assertSee('href="'.self::SITO.'"', false)->assertDontSee('altrove.example');

        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->get($this->indirizzi[0])->assertOk()->assertDontSee(self::PULSANTE);
    }

    public function test_il_ritorno_resta_anche_se_il_pagamento_non_parte(): void
    {
        $this->stripe(null);
        $modulo = route('pubblico.dona.show', ['circolo', 'ritorno' => self::PAGINA]);
        $this->post('/a/circolo/dona', $this->dona(self::PAGINA))->assertRedirect($modulo)->assertSessionHas('checkout_error');
        $this->post('/a/circolo/dona', $this->dona(self::PAGINA, ['gateway' => 'paypal']))->assertRedirect($modulo);
        $this->post('/a/circolo/dona', $this->dona(self::PAGINA, ['frequenza' => 'month']))->assertRedirect($modulo)->assertSessionHasErrors('frequenza');
    }

    public function test_donazione_che_si_ripete(): void
    {
        $this->stripe('https://checkout.stripe.com/x');
        PaymentGatewaySetting::forTenant($this->associazione->id)->update(['stripe_ricorrenti' => true]);
        $this->post('/a/circolo/dona', $this->dona(self::PAGINA, ['frequenza' => 'month']))->assertVersoIlPagamento('https://checkout.stripe.com/x');
        $this->get($this->indirizzi[0])->assertOk()->assertSee('href="'.self::PAGINA.'"', false);
        $this->assertSame(route('pubblico.dona.show', ['circolo', 'ritorno' => self::PAGINA]), $this->indirizzi[1]);

        // Anche fermandola da qui si resta sulla stessa strada
        $ferma = $this->get($this->indirizzi[0])->viewData('urlFerma');
        $dopo = $this->post($ferma)->assertRedirect()->headers->get('Location');
        $this->get($dopo)->assertOk()->assertSee('href="'.self::PAGINA.'"', false);
    }

    public function test_dopo_il_pagamento_di_un_evento_si_torna_alla_pagina_anche_senza_sessione(): void
    {
        $this->stripe('https://checkout.stripe.com/x');
        $evento = Evento::factory()->pubblicato()->conCapienza(5)->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek(), 'prezzo' => 10]);
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'password' => 'password-di-prova-1']);
        $this->ricorda('/a/circolo/eventi?ritorno='.urlencode(self::SITO.'/calendario'));
        $this->actingAs($account, 'account')->post("/a/circolo/eventi/{$evento->id}/prenota", ['posti' => 1])->assertSessionHasNoErrors();
        $prenotazione = Prenotazione::allTenants()->sole();

        // Tornando dal gateway il browser non manda il cookie di sessione: si rifà l'accesso
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $esito = '/a/circolo/prenotazioni/'.$prenotazione->id.'/esito';
        $this->get($esito)->assertRedirect('/a/circolo/login');
        $this->post('/a/circolo/login', ['email' => $account->email, 'password' => 'password-di-prova-1'])->assertRedirect($esito);
        $this->get($esito)->assertOk()->assertSee('href="'.self::SITO.'/calendario"', false);
    }

    /** Il client dei test non tiene i cookie: li rimanda come farebbe il browser. */
    private function ricorda(string $indirizzo): void
    {
        $nome = 'ritorno_sito_'.$this->associazione->id;
        $cookie = $this->get($indirizzo)->assertOk()->getCookie($nome);
        $this->assertNotNull($cookie);
        $this->assertSame(['lax', true], [$cookie->getSameSite(), $cookie->isHttpOnly()]);
        $this->withCookie($nome, (string) $cookie->getValue());
        // La coda dei cookie resta fra una richiesta e l'altra solo nei test
        Cookie::flushQueuedCookies();
    }

    public function test_la_prenotazione_ricorda_la_pagina_anche_dopo_l_accesso(): void
    {
        $evento = Evento::factory()->pubblicato()->conCapienza(5)->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek(), 'prezzo' => 0]);
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'password' => 'password-di-prova-1']);
        $pagina = self::SITO.'/calendario';
        $this->ricorda('/a/circolo/eventi?ritorno='.urlencode($pagina));
        // Un indirizzo di un altro sito non cancella quello buono
        $this->get("/a/circolo/eventi/{$evento->id}?ritorno=".urlencode('https://altrove.example'))->assertOk()->assertCookieMissing('ritorno_sito_'.$this->associazione->id);
        $this->post('/a/circolo/login', ['email' => $account->email, 'password' => 'password-di-prova-1'])->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($account, 'account');
        $this->post("/a/circolo/eventi/{$evento->id}/prenota", ['posti' => 1])->assertSessionHasNoErrors();
        $esito = '/a/circolo/prenotazioni/'.Prenotazione::allTenants()->sole()->id.'/esito';
        $this->get($esito)->assertOk()->assertSee('href="'.$pagina.'"', false)->assertSee(self::PULSANTE);

        // Se l'associazione cambia sito, la vecchia pagina non vale più
        $this->associazione->moduli()->aggiorna(['sito_web' => 'https://nuovo.example']);
        $this->get($esito)->assertOk()->assertSee('href="https://nuovo.example"', false)->assertDontSee('circolo.example');
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->get($esito)->assertOk()->assertDontSee(self::PULSANTE);
    }

    public function test_la_pagina_di_un_associazione_non_vale_per_un_altra(): void
    {
        $altra = Associazione::factory()->create(['slug' => 'altra', 'frontend_pubblico_attivo' => true]);
        $altra->moduli()->aggiorna(['sito_web' => 'https://altra.example']);
        $this->get('/a/circolo/eventi?ritorno='.urlencode(self::PAGINA))->assertOk()->assertCookie('ritorno_sito_'.$this->associazione->id, self::PAGINA);
        Cookie::flushQueuedCookies();
        // Anche entrando dal calendario
        $this->get('/a/circolo/calendario?ritorno='.urlencode(self::PAGINA))->assertOk()->assertCookie('ritorno_sito_'.$this->associazione->id, self::PAGINA);
        Cookie::flushQueuedCookies();
        $this->get('/a/altra/eventi?ritorno='.urlencode(self::PAGINA))->assertOk()->assertCookieMissing('ritorno_sito_'.$altra->id);
    }
}
