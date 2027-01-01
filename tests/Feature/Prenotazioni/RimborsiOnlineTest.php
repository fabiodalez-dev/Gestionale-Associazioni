<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Prenotazione;
use App\Models\RimborsoPrenotazione;
use App\Models\Utente;
use App\Services\Pagamenti\Gateways\PayPalGateway;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Support\OraItaliana;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response as RispostaPsr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Psr\Http\Message\RequestInterface;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Rimborsi chiesti a Stripe, PayPal e Satispay. I gateway sono quelli veri:
 * finte sono solo le risposte HTTP, prese dalla documentazione ufficiale.
 */
class RimborsiOnlineTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    /** @var list<array{metodo: string, url: string, intestazioni: array<string, string>, corpo: array<string, mixed>}> */
    private array $richieste = [];

    /** @var list<array{0: int, 1: array<string, mixed>}|'timeout'> risposte dei gateway, in ordine */
    private array $risposte = [];

    private Evento $evento;

    private PaymentGatewaySetting $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
        $this->travelTo('2026-05-10 10:00:00');
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048]), $chiave);
        $this->config = PaymentGatewaySetting::factory()->conStripe()->conPayPal()->create([
            'associazione_id' => $this->associazione->id, 'satispay_enabled' => true, 'satispay_mode' => 'sandbox',
            'satispay_key_id' => 'chiave-1', 'satispay_private_key_encrypted' => $chiave, 'rimborsi_online' => true,
        ]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(50)->aPagamento(20)->create([
            'associazione_id' => $this->associazione->id, 'titolo' => 'Festa di giugno', 'data_evento' => '2026-06-10 18:00:00', 'data_fine' => null,
        ]);
        $this->gatewayFinti();
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param array<string, string> $intestazioni */
    private function rispondi(string $metodo, string $url, array $intestazioni, mixed $corpo): array|string
    {
        $this->richieste[] = ['metodo' => strtoupper($metodo), 'url' => $url, 'intestazioni' => array_change_key_case($intestazioni), 'corpo' => (array) $corpo];
        $this->assertNotEmpty($this->risposte, "Richiesta non prevista: {$metodo} {$url}");

        return array_shift($this->risposte);
    }

    private function gatewayFinti(): void
    {
        $rispondi = $this->rispondi(...);
        ApiRequestor::setHttpClient(new class($rispondi) implements ClientInterface
        {
            public function __construct(private readonly \Closure $rispondi) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $intestazioni = [];
                foreach ($headers as $riga) {
                    [$nome, $valore] = explode(':', $riga, 2);
                    $intestazioni[$nome] = trim($valore);
                }
                $risposta = ($this->rispondi)($method, $absUrl, $intestazioni, $params);
                if ($risposta === 'timeout') {
                    throw ApiConnectionException::factory('Operation timed out');
                }

                return [json_encode($risposta[1]), $risposta[0], []];
            }
        });

        $this->app->instance(PayPalGateway::class, new class($rispondi) extends PayPalGateway
        {
            public function __construct(private readonly \Closure $rispondi) {}

            protected function prepara(PayPalClient $provider): void
            {
                $provider->setClient(new Client(['http_errors' => false, 'handler' => HandlerStack::create(function (RequestInterface $r) {
                    if (str_ends_with($r->getUri()->getPath(), '/oauth2/token')) {
                        return Create::promiseFor(new RispostaPsr(200, [], (string) json_encode(['access_token' => 'token', 'token_type' => 'Bearer'])));
                    }
                    $risposta = ($this->rispondi)($r->getMethod(), (string) $r->getUri(), array_map(fn (array $v): string => $v[0], $r->getHeaders()), json_decode((string) $r->getBody(), true));

                    return $risposta === 'timeout'
                        ? Create::rejectionFor(new ConnectException('Operation timed out', $r))
                        : Create::promiseFor(new RispostaPsr($risposta[0], [], (string) json_encode($risposta[1])));
                })]));
            }
        });

        Http::fake(function (Request $r) use ($rispondi) {
            $risposta = $rispondi($r->method(), $r->url(), array_map(fn (array $v): string => $v[0], $r->headers()), $r->data());
            if ($risposta === 'timeout') {
                throw new ConnectionException('Operation timed out');
            }

            return Http::response($risposta[1], $risposta[0]);
        });
    }

    /** Prenotazione pagata con questo gateway, poi l'evento si annulla. */
    private function rimborso(string $gateway): RimborsoPrenotazione
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id]);
        $evento = $this->evento->replicate(['slug']);
        $evento->save();
        $prenotazioni = app(PrenotazioneService::class);
        $prenotazione = $prenotazioni->crea($account, $evento, 1);
        $prenotazioni->onPagamentoCompletato($prenotazione->id, $this->associazione->id, $gateway, match ($gateway) {
            'stripe' => 'pi_1GszsK2eZvKYlo2CfhZyoZLp', 'paypal' => '2GG279541U471931P', 'satispay' => 'pagamento-1', default => 'offline-1',
        });
        $prenotazioni->annullaEvento($evento, 'Pioggia', $this->admin, false);

        return RimborsoPrenotazione::allTenants()->where('prenotazione_id', $prenotazione->id)->sole();
    }

    /** @return array<string, mixed> */
    private function stripe(string $stato = 'succeeded', array $altro = []): array
    {
        return $altro + ['id' => 're_1Nispe2eZvKYlo2Cd31jOCgZ', 'object' => 'refund', 'amount' => 2000, 'created' => strtotime('2026-05-10 10:00:01 UTC'), 'currency' => 'eur',
            'metadata' => [], 'payment_intent' => 'pi_1GszsK2eZvKYlo2CfhZyoZLp', 'reason' => null, 'status' => $stato, 'failure_reason' => null];
    }

    private function chiedi(RimborsoPrenotazione $rimborso, string $azione = 'online'): TestResponse
    {
        return $this->from('/rimborsi-eventi')->post(route('rimborsi-eventi.'.$azione, $rimborso));
    }

    private function aMano(RimborsoPrenotazione $rimborso): TestResponse
    {
        return $this->from('/rimborsi-eventi')->post(route('rimborsi-eventi.fatto', $rimborso), ['rimborsato_il' => OraItaliana::oggi()->toDateString(), 'metodo' => 'bonifico']);
    }

    private function uscite(): int
    {
        return Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->count();
    }

    public function test_spento_in_partenza_e_acceso_solo_dalle_impostazioni(): void
    {
        $this->config->update(['rimborsi_online' => false]);
        $this->assertFalse(PaymentGatewaySetting::factory()->create()->refresh()->rimborsi_online);
        $rimborso = $this->rimborso('stripe');
        $this->get('/rimborsi-eventi')->assertOk()->assertSee('Segna come fatto')->assertDontSee('Rimborsa con');
        $this->chiedi($rimborso)->assertSessionHasErrors('rimborso');
        $this->assertSame([[], null], [$this->richieste, $rimborso->refresh()->online_stato]);

        $this->get(route('quote.impostazioni.edit'))->assertOk()->assertSee('Non è ancora stato provato con conti veri');
        $dati = ['paypal_mode' => 'sandbox', 'valuta' => 'EUR', 'satispay_mode' => 'sandbox'];
        $this->put(route('quote.impostazioni.update'), $dati + ['rimborsi_online' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($this->config->refresh()->rimborsi_online);
        // Il gateway è spento per i nuovi pagamenti, ma ciò che ha incassato si rimborsa
        $this->assertFalse($this->config->stripe_enabled);
        $this->get('/rimborsi-eventi')->assertOk()->assertSee('Rimborsa con Stripe');
        $this->put(route('quote.impostazioni.update'), $dati)->assertSessionHasNoErrors();
        $this->assertFalse($this->config->refresh()->rimborsi_online);
    }

    public function test_stripe_rimborsa_una_volta_e_scrive_l_uscita(): void
    {
        $rimborso = $this->rimborso('stripe');
        // Poco dopo mezzanotte in Italia, il giorno prima in UTC
        $this->travelTo('2026-05-10 22:30:05');
        $this->risposte = [[200, $this->stripe(altro: ['created' => strtotime('2026-05-10 22:30:00 UTC')])]];
        $this->chiedi($rimborso)->assertSessionHas('success');
        $rimborso->refresh();

        [$richiesta] = $this->richieste;
        $this->assertSame(['POST', 'https://api.stripe.com/v1/refunds'], [$richiesta['metodo'], $richiesta['url']]);
        $this->assertSame(['pi_1GszsK2eZvKYlo2CfhZyoZLp', 2000, $rimborso->id], [$richiesta['corpo']['payment_intent'], $richiesta['corpo']['amount'], $richiesta['corpo']['metadata']['rimborso_id']]);
        $this->assertSame($rimborso->online_chiave, $richiesta['intestazioni']['idempotency-key']);
        $this->assertSame([RimborsoPrenotazione::FATTO, null, 're_1Nispe2eZvKYlo2Cd31jOCgZ', 'stripe', $this->admin->id], [$rimborso->stato, $rimborso->online_stato, $rimborso->online_id, $rimborso->metodo, $rimborso->chiuso_da]);
        $uscita = Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->sole();
        $this->assertSame(['20.00', 'stripe', '2026-05-11'], [$uscita->importo, $uscita->metodo, $uscita->data->toDateString()]);
        $this->get('/rimborsi-eventi?stato=fatto')->assertOk()->assertSee('re_1Nispe2eZvKYlo2Cd31jOCgZ');

        // Doppio clic: nessuna seconda richiesta
        $this->chiedi($rimborso)->assertSessionHasErrors('rimborso');
        $this->aMano($rimborso)->assertSessionHasErrors('rimborso');
        $this->assertSame([1, 1], [count($this->richieste), $this->uscite()]);
    }

    public function test_paypal_e_satispay_mandano_la_richiesta_documentata(): void
    {
        $paypal = $this->rimborso('paypal');
        $this->risposte = [[201, ['id' => '0K35355239430361V', 'status' => 'COMPLETED', 'links' => []]]];
        $this->chiedi($paypal)->assertSessionHas('success');
        $paypal->refresh();
        $richiesta = array_pop($this->richieste);
        $this->assertSame(['POST', 'https://api-m.sandbox.paypal.com/v2/payments/captures/2GG279541U471931P/refund'], [$richiesta['metodo'], $richiesta['url']]);
        $this->assertSame([$paypal->online_chiave, 'Bearer token'], [$richiesta['intestazioni']['paypal-request-id'], $richiesta['intestazioni']['authorization']]);
        $this->assertSame(['value' => '20.00', 'currency_code' => 'EUR'], $richiesta['corpo']['amount']);
        $this->assertSame([RimborsoPrenotazione::FATTO, 'paypal', '0K35355239430361V', '2026-05-10'], [$paypal->stato, $paypal->metodo, $paypal->online_id, $paypal->rimborsato_il->toDateString()]);

        $satispay = $this->rimborso('satispay');
        $this->risposte = [[200, ['id' => 'rimborso-1', 'type' => 'REFUND_TO_BUSINESS', 'status' => 'ACCEPTED', 'amount_unit' => 2000, 'currency' => 'EUR', 'insert_date' => '2026-05-10T10:00:01.000Z']]];
        $this->chiedi($satispay)->assertSessionHas('success');
        $satispay->refresh();
        $richiesta = array_pop($this->richieste);
        $this->assertSame(['POST', 'https://staging.authservices.satispay.com/g_business/v1/payments'], [$richiesta['metodo'], $richiesta['url']]);
        $this->assertSame($satispay->online_chiave, $richiesta['intestazioni']['idempotency-key']);
        $this->assertSame('SHA-256='.base64_encode(hash('sha256', (string) json_encode($richiesta['corpo'], JSON_UNESCAPED_UNICODE), true)), $richiesta['intestazioni']['digest']);
        $this->assertSame(['REFUND', 2000, 'EUR', 'pagamento-1'], [$richiesta['corpo']['flow'], $richiesta['corpo']['amount_unit'], $richiesta['corpo']['currency'], $richiesta['corpo']['parent_payment_uid']]);
        $this->assertSame([RimborsoPrenotazione::FATTO, 'rimborso-1', 2], [$satispay->stato, $satispay->online_id, $this->uscite()]);
    }

    public function test_senza_risposta_resta_da_verificare_e_nessuno_lo_ripete(): void
    {
        foreach (['stripe', 'paypal', 'satispay'] as $gateway) {
            $this->richieste = [];
            $rimborso = $this->rimborso($gateway);
            $this->risposte = ['timeout'];
            $this->chiedi($rimborso)->assertSessionHas('warning');
            $rimborso->refresh();
            $chiave = $rimborso->online_chiave;
            $this->assertSame([RimborsoPrenotazione::DA_FARE, RimborsoPrenotazione::ONLINE_VERIFICA, 1], [$rimborso->stato, $rimborso->online_stato, count($this->richieste)], $gateway);

            // Appena chiesto può ancora concludersi: niente seconda richiesta e niente chiusura a mano
            $this->chiedi($rimborso)->assertSessionHasErrors('rimborso');
            $this->aMano($rimborso)->assertSessionHasErrors('rimborso');
            $this->chiedi($rimborso, 'non-partito')->assertSessionHasErrors('rimborso');
            $this->post(route('rimborsi-eventi.non-dovuto', $rimborso), ['nota' => 'No'])->assertSessionHasErrors('rimborso');
            $this->get('/rimborsi-eventi')->assertOk()->assertSee('Da verificare.')->assertDontSee('Segna come fatto')->assertDontSee('Rimborsa con');

            // Il controllo automatico legge soltanto; Satispay senza id non si può cercare
            $this->travel(1)->hours();
            $this->risposte = match ($gateway) {
                'stripe' => [[200, ['object' => 'list', 'data' => [], 'has_more' => false, 'url' => '/v1/refunds']]],
                'paypal' => [[200, ['id' => '2GG279541U471931P', 'status' => 'COMPLETED']]],
                default => [],
            };
            $this->artisan('rimborsi:controlla')->assertSuccessful();
            $this->assertSame([], $this->risposte);
            $this->assertSame(1, collect($this->richieste)->where('metodo', 'POST')->count(), $gateway);
            $this->assertSame(RimborsoPrenotazione::ONLINE_VERIFICA, $rimborso->refresh()->online_stato);

            // Una persona guarda nella dashboard, non lo trova e lo richiede: stessa chiave
            $this->get('/rimborsi-eventi')->assertSee('Non è partito')->assertSee('Segna come fatto');
            $this->chiedi($rimborso, 'non-partito')->assertSessionHas('success');
            $this->risposte = [match ($gateway) {
                'stripe' => [200, $this->stripe()],
                'paypal' => [200, ['id' => '0K35355239430361V', 'status' => 'COMPLETED']],
                default => [200, ['id' => 'rimborso-1', 'status' => 'ACCEPTED']],
            }];
            $this->chiedi($rimborso)->assertSessionHas('success');
            $this->assertSame([RimborsoPrenotazione::FATTO, $chiave], [$rimborso->refresh()->stato, $rimborso->online_chiave]);
            $ultima = end($this->richieste)['intestazioni'];
            $this->assertSame($chiave, $ultima['idempotency-key'] ?? $ultima['paypal-request-id'], $gateway);
        }
        $this->assertSame(3, $this->uscite());
    }

    public function test_il_controllo_ritrova_un_rimborso_partito_senza_risposta(): void
    {
        $stripe = $this->rimborso('stripe');
        $this->risposte = [[500, ['error' => ['type' => 'api_error', 'message' => 'Errore']]]];
        $this->chiedi($stripe)->assertSessionHas('warning');
        $paypal = $this->rimborso('paypal');
        $this->risposte = [[409, ['name' => 'RESOURCE_CONFLICT', 'details' => [['issue' => 'PREVIOUS_REQUEST_IN_PROGRESS']]]]];
        $this->chiedi($paypal)->assertSessionHas('warning');
        $this->assertSame(0, $this->uscite());

        $this->travelTo('2026-05-12 09:00:00');
        $elenco = ['object' => 'list', 'url' => '/v1/refunds', 'has_more' => false, 'data' => [$this->stripe(altro: ['id' => 're_altro']), $this->stripe(altro: ['metadata' => ['rimborso_id' => $stripe->id]])]];
        $this->risposte = [[200, $elenco]];
        $this->chiedi($stripe, 'controlla')->assertSessionHas('success');
        $this->risposte = [[200, ['id' => '2GG279541U471931P', 'status' => 'REFUNDED']]];
        $this->chiedi($paypal, 'controlla')->assertSessionHas('success');

        $this->assertSame(['re_1Nispe2eZvKYlo2Cd31jOCgZ', RimborsoPrenotazione::FATTO, RimborsoPrenotazione::FATTO], [$stripe->refresh()->online_id, $stripe->stato, $paypal->refresh()->stato]);
        // Alla data in cui è partito, non a quella del controllo
        $this->assertSame(['2026-05-10', '2026-05-10'], [$stripe->rimborsato_il->toDateString(), $paypal->rimborsato_il->toDateString()]);
        $this->assertSame(2, $this->uscite());
        $this->chiedi($stripe, 'controlla');
        $this->assertSame([4, 2], [count($this->richieste), $this->uscite()]);
    }

    public function test_rimborso_in_corso_si_conclude_o_fallisce_piu_tardi(): void
    {
        $riuscito = $this->rimborso('stripe');
        $this->risposte = [[200, $this->stripe('pending')]];
        $this->chiedi($riuscito)->assertSessionHas('success');
        $this->assertSame([RimborsoPrenotazione::ONLINE_IN_CORSO, 0], [$riuscito->refresh()->online_stato, $this->uscite()]);
        $this->travel(2)->days();
        $this->aMano($riuscito)->assertSessionHasErrors('rimborso');
        $this->chiedi($riuscito, 'non-partito')->assertSessionHasErrors('rimborso');
        $this->get('/rimborsi-eventi')->assertSee('Rimborso in corso su Stripe')->assertDontSee('Segna come fatto')->assertDontSee('Non è dovuto');

        // Il gateway non risponde: lo stato non cambia
        $this->risposte = ['timeout'];
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->assertSame(RimborsoPrenotazione::ONLINE_IN_CORSO, $riuscito->refresh()->online_stato);
        $this->risposte = [[200, $this->stripe()]];
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->assertStringEndsWith('/v1/refunds/re_1Nispe2eZvKYlo2Cd31jOCgZ', end($this->richieste)['url']);
        $this->assertSame([RimborsoPrenotazione::FATTO, 1], [$riuscito->refresh()->stato, $this->uscite()]);
        $this->artisan('rimborsi:controlla')->assertSuccessful();

        $fallito = $this->rimborso('stripe');
        $this->risposte = [[200, $this->stripe('pending')], [200, $this->stripe('failed', ['failure_reason' => 'insufficient_funds'])]];
        $this->chiedi($fallito);
        $prima = $fallito->refresh()->online_chiave;
        $this->chiedi($fallito, 'controlla')->assertSessionHas('error');
        $this->get('/rimborsi-eventi')->assertSee('insufficient_funds')->assertSee('Rimborsa con Stripe')->assertSee('Segna come fatto');
        // Un tentativo nuovo ha una chiave nuova
        $this->risposte = [[200, $this->stripe()]];
        $this->chiedi($fallito)->assertSessionHas('success');
        $this->assertNotSame($prima, $fallito->refresh()->online_chiave);
        $this->assertSame(2, $this->uscite());
    }

    public function test_un_rimborso_in_corso_che_non_si_legge_piu_passa_a_una_persona(): void
    {
        $inCorso = function (): RimborsoPrenotazione {
            $rimborso = $this->rimborso('stripe');
            $this->risposte = [[200, $this->stripe('pending')]];
            $this->chiedi($rimborso)->assertSessionHas('success');

            return $rimborso->refresh();
        };
        // Chiavi tolte
        $senzaChiavi = $inCorso();
        $this->config->update(['stripe_secret_key_encrypted' => null]);
        $this->travel(1)->hours();
        $this->chiedi($senzaChiavi, 'controlla')->assertSessionHas('warning');
        $this->assertSame([RimborsoPrenotazione::ONLINE_VERIFICA, 're_1Nispe2eZvKYlo2Cd31jOCgZ'], [$senzaChiavi->refresh()->online_stato, $senzaChiavi->online_id]);
        $this->get('/rimborsi-eventi')->assertSee('Non è partito')->assertSee('Segna come fatto');
        $this->aMano($senzaChiavi)->assertSessionHasNoErrors();

        // Chiavi di un altro conto: dopo una settimana di seguito senza risposte
        $this->config->update(['stripe_secret_key_encrypted' => 'sk_test_altro']);
        $altroConto = $inCorso();
        $nonTrovato = [404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'x']]];
        foreach ([[8, $nonTrovato, RimborsoPrenotazione::ONLINE_IN_CORSO], [1, [200, $this->stripe('pending')], RimborsoPrenotazione::ONLINE_IN_CORSO], [9, $nonTrovato, RimborsoPrenotazione::ONLINE_IN_CORSO], [6, $nonTrovato, RimborsoPrenotazione::ONLINE_IN_CORSO], [2, $nonTrovato, RimborsoPrenotazione::ONLINE_VERIFICA]] as [$giorni, $risposta, $atteso]) {
            $this->travel($giorni)->days();
            $this->risposte = [$risposta];
            $this->artisan('rimborsi:controlla')->assertSuccessful();
            $this->assertSame($atteso, $altroConto->refresh()->online_stato);
        }
        $this->chiedi($altroConto, 'non-partito')->assertSessionHasNoErrors();
        $this->aMano($altroConto)->assertSessionHasNoErrors();

        // Ancora in corso dopo due mesi: un ultimo controllo, poi basta
        $lento = $inCorso();
        $this->travel(61)->days();
        $this->risposte = [[200, $this->stripe('pending')]];
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->assertSame([RimborsoPrenotazione::ONLINE_VERIFICA, []], [$lento->refresh()->online_stato, $this->risposte]);
    }

    public function test_se_la_prima_nota_non_si_scrive_l_identificativo_resta_e_si_riprova(): void
    {
        $rimborso = $this->rimborso('satispay');
        $rotta = true;
        Movimento::creating(function () use (&$rotta): void {
            throw_if($rotta, new \RuntimeException('Database occupato'));
        });
        $fatto = [200, ['id' => 'rimborso-1', 'status' => 'ACCEPTED', 'insert_date' => '2026-05-10T10:00:01.000Z']];
        $this->risposte = [$fatto];
        $this->chiedi($rimborso)->assertRedirect()->assertSessionHas('warning');
        $rimborso->refresh();
        $this->assertSame([RimborsoPrenotazione::DA_FARE, RimborsoPrenotazione::ONLINE_RESTITUITO, 'rimborso-1', 0], [$rimborso->stato, $rimborso->online_stato, $rimborso->online_id, $this->uscite()]);
        $this->get('/rimborsi-eventi')->assertSee('Restituito con Satispay')->assertSee('Manca la scrittura in prima nota')->assertDontSee('Rimborsa con')->assertDontSee('Segna come fatto')->assertDontSee('Non è partito');

        // Il denaro è tornato: chiavi tolte o tempo passato non lo rimettono in dubbio
        $this->config->update(['satispay_key_id' => null]);
        $this->travel(70)->days();
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->assertSame(RimborsoPrenotazione::ONLINE_RESTITUITO, $rimborso->refresh()->online_stato);
        $this->aMano($rimborso)->assertSessionHasErrors('rimborso');
        $this->chiedi($rimborso, 'non-partito')->assertSessionHasErrors('rimborso');
        $this->post(route('rimborsi-eventi.non-dovuto', $rimborso), ['nota' => 'No'])->assertSessionHasErrors('rimborso');

        // Si riprova solo la scrittura, alla data in cui il denaro è partito
        $rotta = false;
        $this->artisan('rimborsi:controlla')->assertSuccessful();
        $this->assertSame('2026-05-10', Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->sole()->data->toDateString());
        $this->assertSame([RimborsoPrenotazione::FATTO, null, null, 1], [$rimborso->refresh()->stato, $rimborso->online_stato, $rimborso->online_messaggio, $this->uscite()]);
        $this->assertCount(1, $this->richieste);
    }

    public function test_rifiuto_certo_e_pagamento_gia_rimborsato(): void
    {
        $casi = [
            ['stripe', 400, ['error' => ['type' => 'invalid_request_error', 'code' => 'charge_disputed', 'message' => 'x']], 'contestato', RimborsoPrenotazione::ONLINE_RIFIUTATO],
            ['paypal', 422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'TRANSACTION_DISPUTED']]], 'contestato', RimborsoPrenotazione::ONLINE_RIFIUTATO],
            ['satispay', 400, ['code' => 131, 'message' => 'x', 'wlt' => 'y'], 'ultimo anno', RimborsoPrenotazione::ONLINE_RIFIUTATO],
            // Restituito da qualcun altro: non si sa quando, lo controlla una persona
            ['stripe', 400, ['error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded', 'message' => 'x']], 'già stato rimborsato', RimborsoPrenotazione::ONLINE_VERIFICA],
            ['paypal', 422, ['name' => 'UNPROCESSABLE_ENTITY', 'details' => [['issue' => 'REFUND_AMOUNT_EXCEEDED']]], 'già stato rimborsato', RimborsoPrenotazione::ONLINE_VERIFICA],
        ];
        foreach ($casi as [$gateway, $stato, $corpo, $messaggio, $atteso]) {
            $rimborso = $this->rimborso($gateway);
            $this->risposte = [[$stato, $corpo]];
            $this->chiedi($rimborso);
            $this->assertStringContainsString($messaggio, (string) $rimborso->refresh()->online_messaggio);
            $this->assertSame([$atteso, RimborsoPrenotazione::DA_FARE], [$rimborso->online_stato, $rimborso->stato], $messaggio);
            // A mano si chiude sempre: subito dopo un rifiuto, dopo l'attesa se è da verificare
            $this->travel($atteso === RimborsoPrenotazione::ONLINE_VERIFICA ? 11 : 0)->minutes();
            $this->aMano($rimborso)->assertSessionHasNoErrors();
        }
        $this->assertSame([5, 5], [$this->uscite(), count($this->richieste)]);
    }

    public function test_un_rifiuto_dopo_un_esito_incerto_non_chiude_il_dubbio(): void
    {
        $rimborso = $this->rimborso('satispay');
        $this->risposte = ['timeout', [403, ['code' => 45, 'message' => 'x', 'wlt' => 'y']]];
        $this->chiedi($rimborso);
        $this->travel(20)->minutes();
        $this->chiedi($rimborso, 'non-partito')->assertSessionHasNoErrors();
        $this->chiedi($rimborso)->assertSessionHas('warning');
        $this->assertSame(RimborsoPrenotazione::ONLINE_VERIFICA, $rimborso->refresh()->online_stato);
        $this->assertStringContainsString('prima richiesta', $rimborso->online_messaggio);
        $this->assertSame(0, $this->uscite());
    }

    public function test_contanti_permessi_e_altre_associazioni(): void
    {
        $contanti = $this->rimborso('offline');
        $this->get('/rimborsi-eventi')->assertOk()->assertDontSee('Rimborsa con');
        $this->chiedi($contanti)->assertSessionHasErrors('rimborso');
        $rimborso = $this->rimborso('stripe');

        $soloVista = $this->creaUtenteSenzaPermessi();
        $soloVista->givePermissionTo('economia.view');
        $this->actingAs($soloVista)->get('/rimborsi-eventi')->assertOk()->assertDontSee('Rimborsa con');
        foreach (['online', 'controlla', 'non-partito'] as $azione) {
            $this->chiedi($rimborso, $azione)->assertForbidden();
        }
        $altra = Associazione::factory()->create();
        PaymentGatewaySetting::factory()->conStripe()->create(['associazione_id' => $altra->id, 'rimborsi_online' => true]);
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        foreach (['online', 'controlla', 'non-partito'] as $azione) {
            $this->chiedi($rimborso, $azione)->assertNotFound();
        }
        $this->assertSame([[], null, Prenotazione::STATO_ANNULLATA], [$this->richieste, $rimborso->refresh()->online_stato, $rimborso->prenotazione()->withoutGlobalScopes()->value('stato')]);
    }
}
