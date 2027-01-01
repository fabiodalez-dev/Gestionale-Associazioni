<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\Account;
use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\Conto;
use App\Models\DistintaSepa;
use App\Models\Esercizio;
use App\Models\IncassoOnline;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\Nucleo;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\PagamentoDaVerificare;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RigaBanca;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Quote\RiepilogoPagamentoUnicoNotification;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Services\Pagamenti\Pagabile;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Settings\BonificoSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\TestCase;

/**
 * Pagamento unico di più quote: chi può pagare cosa, importi fermati, incasso
 * online e con bonifico, casi in cui una quota cambia nel frattempo.
 */
class PagamentoUnicoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Account $tutore;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->tutore = Account::factory()->create(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function pagabile(Socio $socio, string $importo, array $dati = []): Quota
    {
        return $this->creaQuota($socio, $dati + ['importo' => $importo, 'data_pagamento' => null, 'payment_token' => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addHours(72)]);
    }

    private function minore(?Account $tutore = null): Socio
    {
        $minore = $this->creaSocio(['data_nascita' => OraItaliana::giorno()->subYears(10), 'stato' => Socio::STATO_ATTIVO]);
        Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => ($tutore ?? $this->tutore)->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);

        return $minore;
    }

    /** @return list<Quota> tre quote di tre minori: 10,01 + 20,02 + 33,30 */
    private function tre(): array
    {
        return [$this->pagabile($this->minore(), '10.01'), $this->pagabile($this->minore(), '20.02'), $this->pagabile($this->minore(), '33.30', ['categoria' => Quota::CATEGORIA_CORSO])];
    }

    /** @param list<Quota> $quote */
    private function prepara(array $quote, Account|Socio|null $chi = null): PagamentoCumulativo
    {
        return app(PagamentiCumulativi::class)->prepara($chi ?? $this->tutore, array_map(fn (Quota $q): string => $q->id, $quote));
    }

    private function incassa(PagamentoCumulativo $pagamento, string $transazione = 'pi_1'): void
    {
        $this->assertTrue(app(PaymentService::class)->onPagamentoCumulativoCompletato($pagamento->id, $this->associazione->id, 'stripe', $transazione, (float) $pagamento->importo, $this->tutore));
    }

    private function sito(string $path = ''): string
    {
        return '/a/'.$this->associazione->slug.'/account/da-pagare'.$path;
    }

    private function webhook(PagamentoCumulativo $pagamento, int $centesimi, string $transazione = 'pi_1'): TestResponse
    {
        return $this->postJson(route('webhooks.stripe'), ['type' => 'checkout.session.completed', 'data' => ['object' => [
            'id' => 'cs_1', 'payment_intent' => $transazione, 'amount_total' => $centesimi, 'currency' => 'eur', 'payment_status' => 'paid',
            'metadata' => ['tipo' => Pagabile::TIPO_CUMULATIVO, 'pagabile_id' => $pagamento->id, 'associazione_id' => $this->associazione->id, 'pagato_da' => $this->tutore->id],
        ]]], ['Stripe-Signature' => 't=1,v1=abc']);
    }

    public function test_il_tutore_paga_tre_minori_con_un_pagamento_e_ogni_quota_ha_la_sua_ricevuta(): void
    {
        $this->configuraStripe();
        $quote = $this->tre();
        $chiesto = null;
        $this->mock(StripeGatewayInterface::class, function ($mock) use (&$chiesto): void {
            $mock->shouldReceive('createCheckoutSession')->once()->andReturnUsing(function ($config, Pagabile $p) use (&$chiesto): string {
                $chiesto = [$p->getPagabileTipo(), $p->getImporto()];

                return 'https://checkout.stripe.test/unico';
            });
            $mock->shouldReceive('constructWebhookEvent')->andReturnUsing(fn (string $payload) => json_decode($payload, true));
        });

        $this->actingAs($this->tutore, 'account')->get($this->sito())->assertOk()->assertSee('33,30')->assertSee('data-scelta-quote', false);
        $risposta = $this->post($this->sito(), ['quote' => array_map(fn (Quota $q) => $q->id, $quote)]);
        $pagamento = PagamentoCumulativo::query()->withoutGlobalScopes()->sole();
        $risposta->assertRedirect(url($this->sito('/'.$pagamento->id)));
        $this->assertSame('63.33', $pagamento->importo);
        $this->get($this->sito('/'.$pagamento->id))->assertOk()->assertSee('63,33')->assertSee('Paga con carta');
        $this->post($this->sito('/'.$pagamento->id), ['gateway' => 'stripe'])->assertVersoIlPagamento('https://checkout.stripe.test/unico');
        $this->assertSame([Pagabile::TIPO_CUMULATIVO, 63.33], $chiesto);

        // La pagina di ritorno informa soltanto: paga la notifica, anche se arriva due volte
        $this->get($this->sito('/'.$pagamento->id.'?result=success'))->assertOk()->assertSee('Stiamo aspettando la conferma')->assertDontSee('Paga con carta');
        $this->assertNull($quote[0]->refresh()->data_pagamento);
        $this->webhook($pagamento, 100)->assertOk();
        $this->assertNull($quote[0]->refresh()->data_pagamento);
        $this->webhook($pagamento, 6333)->assertOk();
        $this->webhook($pagamento, 6333)->assertOk();

        foreach ($quote as $quota) {
            $quota->refresh();
            $this->assertSame(['pi_1', $this->tutore->id], [$quota->gateway_transaction_id, $quota->pagata_da_account_id]);
            $this->assertNotNull($quota->data_pagamento);
        }
        $this->assertSame(3, Ricevuta::query()->withoutGlobalScopes()->distinct()->count('quota_id'));
        $this->assertSame(3, Ricevuta::query()->withoutGlobalScopes()->count());
        $movimenti = Movimento::query()->withoutGlobalScopes()->get();
        $this->assertCount(3, $movimenti);
        $this->assertSame(6333, (int) round($movimenti->sum(fn (Movimento $m) => (float) $m->importo) * 100));
        $this->assertSame(0, PagamentoDaVerificare::query()->withoutGlobalScopes()->count());
        Notification::assertSentToTimes($this->tutore, RiepilogoPagamentoUnicoNotification::class, 1);
        $this->get($this->sito('/'.$pagamento->id))->assertOk()->assertSee('Pagamento ricevuto il');
        $this->get($this->sito())->assertOk()->assertSee('Non ci sono quote da pagare online.');
    }

    public function test_il_riepilogo_elenca_le_quote_e_segnala_quelle_da_verificare(): void
    {
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $quote[1]->update(['data_pagamento' => OraItaliana::giorno(), 'metodo_pagamento' => 'contanti']);
        $this->incassa($pagamento);

        $html = (string) (new RiepilogoPagamentoUnicoNotification($pagamento->fresh()))->toMail($this->tutore)->render();
        $this->assertStringContainsString('63,33', $html);
        $this->assertStringContainsString('33,30', $html);
        $this->assertSame(1, substr_count($html, '(da verificare)'));
    }

    public function test_quota_pagata_eliminata_o_cambiata_nel_frattempo_va_da_verificare_senza_perdere_denaro(): void
    {
        $quote = [...$this->tre(), $this->pagabile($this->minore(), '40.00')];
        $pagamento = $this->prepara($quote);
        app(PaymentService::class)->registerOfflinePayment($quote[0], 'contanti', OraItaliana::oggi()->toDateString(), $this->admin);
        $quote[1]->delete();
        $quote[2]->update(['importo' => '12.00']);

        $this->incassa($pagamento);
        $this->incassa($pagamento);

        $sospesi = PagamentoDaVerificare::query()->withoutGlobalScopes()->get();
        $this->assertSame(['10.01', '20.02', '33.30'], $sospesi->pluck('importo')->map(fn ($i) => number_format((float) $i, 2, '.', ''))->sort()->values()->all());
        $this->assertCount(3, $sospesi->pluck('transaction_id')->unique());
        $this->assertTrue($sospesi->every(fn (PagamentoDaVerificare $p) => str_starts_with($p->transaction_id, 'pi_1#')));
        $this->assertSame('contanti', $quote[0]->refresh()->metodo_pagamento);
        $this->assertNull($quote[2]->refresh()->data_pagamento);
        $this->assertSame('pi_1', $quote[3]->refresh()->gateway_transaction_id);
        // Incassato = quota pagata + parti da verificare
        $this->assertSame((int) round((float) $pagamento->importo * 100), 4000 + (int) round($sospesi->sum(fn ($p) => (float) $p->importo) * 100));
        $this->assertSame(1, Movimento::query()->withoutGlobalScopes()->where('origine_id', $quote[3]->id)->count());
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('quote.da-verificare'))->assertOk()->assertSee('Pagamento unico')->assertSee('ancora da pagare');
    }

    public function test_un_incasso_interrotto_riprende_dalle_righe_rimaste(): void
    {
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        // Come se il server si fosse fermato dopo la prima quota
        $pagamento->update(['gateway' => 'stripe', 'gateway_transaction_id' => 'pi_1', 'incassato_il' => now()]);
        $riga = $pagamento->righe()->withoutGlobalScopes()->firstOrFail();
        app(PaymentService::class)->onPaymentCompleted((string) $riga->quota_id, $this->associazione->id, 'stripe', 'pi_1', (float) $riga->importo, $this->tutore, $riga);
        $this->assertSame(1, Movimento::query()->withoutGlobalScopes()->count());

        $this->incassa($pagamento);
        $this->assertSame(3, Movimento::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, PagamentoDaVerificare::query()->withoutGlobalScopes()->count());
        $this->assertSame([PagamentoCumulativoRiga::PAGATA], PagamentoCumulativoRiga::query()->withoutGlobalScopes()->pluck('esito')->unique()->all());
    }

    public function test_un_secondo_pagamento_o_uno_sparito_resta_intero_da_verificare(): void
    {
        $pagamento = $this->prepara($this->tre());
        $this->incassa($pagamento);
        $this->incassa($pagamento, 'pi_2');
        $this->incassa($pagamento, 'pi_2');
        $doppio = PagamentoDaVerificare::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['pi_2', '63.33', true], [$doppio->transaction_id, (string) $doppio->importo, $doppio->diPagamentoUnico()]);
        $this->assertSame(3, Movimento::query()->withoutGlobalScopes()->count());

        app(PaymentService::class)->onPagamentoCumulativoCompletato('00000000-0000-4000-8000-000000000000', $this->associazione->id, 'paypal', 'cap_9', 15.0);
        $this->assertDatabaseHas('pagamenti_da_verificare', ['transaction_id' => 'cap_9', 'importo' => 15]);
    }

    public function test_si_vedono_e_si_pagano_solo_le_quote_gia_pagabili_oggi(): void
    {
        [$una, $due] = $this->tre();
        $altrui = $this->pagabile($this->minore(Account::factory()->create(['associazione_id' => $this->associazione->id])), '71.00');
        $spazio = $this->pagabile($una->socio, '72.00', ['categoria' => Quota::CATEGORIA_SPAZIO]);
        $scaduta = $this->pagabile($una->socio, '73.00', ['payment_token_expires' => now()->subHour()]);
        $senzaLink = $this->pagabile($una->socio, '74.00', ['payment_token' => null]);
        $this->actingAs($this->tutore, 'account');
        $pagina = $this->get($this->sito())->assertOk();
        foreach ([$altrui, $spazio, $scaduta, $senzaLink] as $vietata) {
            $pagina->assertDontSee(number_format((float) $vietata->importo, 2, ',', '.'));
            $this->post($this->sito(), ['quote' => [$una->id, $vietata->id]])->assertSessionHasErrors('quote');
        }
        $this->post($this->sito(), ['quote' => [$una->id]])->assertSessionHasErrors('quote');
        $this->post($this->sito(), ['quote' => [$una->id, $una->id]])->assertSessionHasErrors('quote');
        $this->assertSame(0, PagamentoCumulativo::query()->withoutGlobalScopes()->count());

        // Il pagamento preparato da una persona non si apre da un'altra
        $pagamento = $this->prepara([$una, $due]);
        $this->actingAs(Account::factory()->create(['associazione_id' => $this->associazione->id]), 'account')->get($this->sito('/'.$pagamento->id))->assertNotFound();
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->actingAs(Account::factory()->create(['associazione_id' => $altra->id]), 'account')->get('/a/'.$altra->slug.'/account/da-pagare/'.$pagamento->id)->assertNotFound();
    }

    public function test_un_addebito_sepa_toglie_solo_la_sua_quota_anche_quando_viene_eliminata(): void
    {
        [$una, $due, $tre] = $this->tre();
        $base = ['associazione_id' => $this->associazione->id];
        $mandato = MandatoSepa::query()->create($base + ['socio_id' => $una->socio_id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'X', 'firmato_il' => OraItaliana::giorno()]);
        $distinta = DistintaSepa::query()->create($base + ['addebito_il' => OraItaliana::giorno()->addWeek(), 'messaggio' => 'D1', 'totale' => 10.01]);
        $addebito = AddebitoSepa::query()->create($base + ['distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $una->id, 'importo' => 10.01, 'descrizione' => 'Quota'])->refresh();
        $pagabili = fn (): array => app(PagamentiCumulativi::class)->pagabili($this->tutore)->pluck('id')->sort()->values()->all();
        $altre = collect([$due->id, $tre->id])->sort()->values()->all();
        $this->assertSame(AddebitoSepa::ESITO_IN_CORSO, $addebito->esito);
        $this->assertSame($altre, $pagabili());

        // L'addebito resta in corso senza quota: le altre si pagano ancora
        $una->forceDelete();
        $this->assertNull($addebito->fresh()->quota_id);
        $this->assertSame($altre, $pagabili());
        $this->actingAs($this->tutore, 'account')->get($this->sito())->assertOk()->assertSee('20,02')->assertSee('33,30');
    }

    public function test_con_la_tutela_revocata_o_un_importo_cambiato_non_si_avvia(): void
    {
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class)->shouldReceive('createCheckoutSession')->never();
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $this->actingAs($this->tutore, 'account');

        $quote[2]->update(['importo' => '99.00']);
        $this->post($this->sito('/'.$pagamento->id), ['gateway' => 'stripe'])->assertRedirect(url($this->sito()))->assertSessionHas('checkout_error');
        $quote[2]->update(['importo' => '33.30']);
        $this->get($this->sito('/'.$pagamento->id))->assertOk();

        Tutela::query()->withoutGlobalScopes()->where('socio_id', $quote[0]->socio_id)->update(['revocata_at' => now()]);
        $this->get($this->sito('/'.$pagamento->id))->assertRedirect(url($this->sito()));
        $this->post($this->sito('/'.$pagamento->id), ['gateway' => 'stripe'])->assertRedirect(url($this->sito()));
    }

    public function test_la_stessa_scelta_riusa_il_pagamento_e_un_gateway_fermo_libera_le_quote(): void
    {
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class)->shouldReceive('createCheckoutSession')->twice()->andReturn(null, 'https://checkout.stripe.test/x');
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $this->assertTrue($pagamento->is($this->prepara(array_reverse($quote))));
        $this->assertFalse($pagamento->is($this->prepara([$quote[0], $quote[1]])));

        $servizio = app(PagamentiCumulativi::class);
        $this->assertNull($servizio->avvia($pagamento, $this->tutore, 'stripe', 'https://a.test', 'https://b.test'));
        $this->assertFalse(CalcoloQuota::checkoutInCorso($quote[0]));
        $this->assertSame('https://checkout.stripe.test/x', $servizio->avvia($pagamento, $this->tutore, 'stripe', 'https://a.test', 'https://b.test'));
        // Da qui un codice sconto non cambia più l'importo
        $this->assertTrue(CalcoloQuota::checkoutInCorso($quote[0]));
    }

    public function test_il_socio_paga_le_sue_quote_dalla_sua_area(): void
    {
        $socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'password_hash' => 'Socio!2026']);
        $quote = [$this->pagabile($socio, '15.00'), $this->pagabile($socio, '25.00', ['anno' => OraItaliana::oggi()->year - 1])];
        $estranea = $this->pagabile($this->creaSocio(), '81.00');
        $this->actingAs($socio, 'socio');
        $this->get(route('area-soci.quote'))->assertOk()->assertSee('Paga più quote insieme');
        $this->get(route('area-soci.da-pagare.index'))->assertOk()->assertSee('25,00')->assertDontSee('81,00');
        $this->post(route('area-soci.da-pagare.store'), ['quote' => [$quote[0]->id, $estranea->id]])->assertSessionHasErrors('quote');
        $this->post(route('area-soci.da-pagare.store'), ['quote' => [$quote[0]->id, $quote[1]->id]])->assertRedirect();
        $pagamento = PagamentoCumulativo::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$socio->id, null], [$pagamento->socio_id, $pagamento->account_id]);
        $this->get(route('area-soci.da-pagare.show', $pagamento->id))->assertOk()->assertSee('40,00');
    }

    public function test_un_bonifico_con_il_codice_del_gruppo_paga_tutte_le_quote(): void
    {
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Circolo Prova APS']);
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $this->actingAs($this->tutore, 'account')->get($this->sito('/'.$pagamento->id))->assertOk()->assertSee($pagamento->codice.' 3 quote');

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $riga = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => '63.33', 'descrizione' => 'Bonifico '.strtolower($pagamento->codice).' 3 quote', 'impronta' => hash('sha256', 'x'), 'nome_file' => 'x.csv']);
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');

        $this->assertSame([$pagamento->id, RigaBanca::STATO_ABBINATA], [$riga->refresh()->pagamento_cumulativo_id, $riga->stato]);
        $this->assertSame(['bonifico'], Quota::query()->whereKey(array_map(fn (Quota $q) => $q->id, $quote))->pluck('metodo_pagamento')->unique()->all());
        $this->assertSame([3, 3], [Movimento::query()->count(), Ricevuta::query()->count()]);
        $this->get(route('banca.index'))->assertOk();
        // Lo stesso pagamento non si incassa con una seconda riga
        $altra = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => '63.33', 'descrizione' => 'Bonifico '.$pagamento->codice, 'impronta' => hash('sha256', 'y'), 'nome_file' => 'x.csv']);
        $this->post(route('banca.abbina', $altra), ['proposta' => 'cumulativo:'.$pagamento->id])->assertSessionHasErrors('riga');
        // Riaperta, si propone di nuovo senza pagare due volte
        $this->post(route('banca.riapri', $riga));
        $this->assertSame('cumulativo:'.$pagamento->id, app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->whereKey($riga->id)->get())[$riga->id][0]['valore']);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'cumulativo:'.$pagamento->id])->assertSessionHasNoErrors();
        $this->assertSame(3, Movimento::query()->count());
    }

    public function test_dopo_un_bonifico_unico_i_movimenti_scritti_a_mano_si_propongono_ancora(): void
    {
        $pagamento = $this->prepara($this->tre());
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $riga = fn (string $testo, string $importo): RigaBanca => RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => $importo, 'descrizione' => $testo, 'impronta' => hash('sha256', $testo), 'nome_file' => 'x.csv']);
        $this->post(route('banca.abbina', $riga('Bonifico '.$pagamento->codice, '63.33')), ['proposta' => 'cumulativo:'.$pagamento->id])->assertSessionHasNoErrors();

        $aMano = Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => '10.01', 'data' => OraItaliana::giorno(), 'descrizione' => 'Mercatino di Natale', 'metodo' => 'bonifico', 'categoria_id' => null]);
        $mercatino = $riga('MERCATINO DI NATALE', '10.01');
        $proposte = app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->whereKey($mercatino->id)->get())[$mercatino->id];
        // Solo quello: la quota da 10,01 del pagamento unico è già abbinata con le altre
        $this->assertSame(['movimento:'.$aMano->id], array_column($proposte, 'valore'));
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertSame($aMano->id, $mercatino->refresh()->movimento_id);
    }

    public function test_un_bonifico_con_una_quota_gia_pagata_non_si_abbina_da_solo(): void
    {
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        app(PaymentService::class)->registerOfflinePayment($quote[0], 'contanti', OraItaliana::oggi()->toDateString(), $this->admin);
        $riga = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => '63.33', 'descrizione' => $pagamento->codice, 'impronta' => hash('sha256', 'x'), 'nome_file' => 'x.csv']);
        $this->post(route('banca.abbina-sicure'));
        $this->assertSame(RigaBanca::STATO_NUOVA, $riga->refresh()->stato);

        $this->post(route('banca.abbina', $riga), ['proposta' => 'cumulativo:'.$pagamento->id])->assertSessionHasNoErrors();
        $sospeso = PagamentoDaVerificare::query()->sole();
        $this->assertSame(['bonifico', '10.01', $quote[0]->id], [$sospeso->gateway, (string) $sospeso->importo, $sospeso->quota_id]);
        $this->assertSame(3, Movimento::query()->count());
    }

    public function test_la_commissione_si_chiede_una_volta_e_si_divide_al_centesimo(): void
    {
        $this->associazione->refresh();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        PaymentGatewaySetting::query()->updateOrCreate(['associazione_id' => $this->associazione->id], ['valuta' => 'eur']);
        Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Gateway', 'tipo' => 'online', 'metodi' => 'stripe, paypal, satispay', 'saldo_iniziale' => 0, 'saldo_dal' => OraItaliana::giorno()->startOfYear()]);
        $this->put(route('conti.accrediti.regole'), ['attive' => 1, 'dal' => OraItaliana::giorno()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $this->mock(StripeGatewayInterface::class)->shouldReceive('commissione')->with(Mockery::any(), 'pi_1')->once()->andReturn(1.19);
        $this->incassa($this->prepara($this->tre()));

        $this->artisan('pagamenti:commissioni')->assertSuccessful();
        $commissioni = IncassoOnline::query()->pluck('commissione');
        $this->assertCount(3, $commissioni);
        $this->assertSame(119, (int) round($commissioni->sum(fn ($c) => (float) $c) * 100));
        $this->assertSame(119, (int) round((float) Movimento::query()->where('tipo', Movimento::TIPO_USCITA)->sum('importo') * 100));
    }

    public function test_la_divisione_torna_sempre_al_centesimo(): void
    {
        $pagamento = $this->prepara($this->tre());
        foreach ([0, 1, 2, 119, 6333] as $centesimi) {
            $parti = $pagamento->ripartisci($centesimi);
            $this->assertSame([3, $centesimi], [count($parti), array_sum($parti)]);
            $this->assertGreaterThanOrEqual(0, min($parti));
        }
        $this->assertSame([1001, 2002, 3330], collect($pagamento->ripartisci(6333))->sort()->values()->all());
    }

    public function test_con_l_esercizio_chiuso_il_movimento_va_in_quello_aperto(): void
    {
        $this->travelTo('2027-02-10 09:00:00');
        $quote = $this->tre();
        $pagamento = $this->prepara($quote);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('esercizi.chiudi'), ['anno' => 2026])->assertSessionHasNoErrors();
        $this->assertSame(1, Esercizio::query()->whereNotNull('chiuso_il')->count());
        $riga = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-12-30', 'importo' => '63.33', 'descrizione' => $pagamento->codice, 'impronta' => hash('sha256', 'x'), 'nome_file' => 'x.csv']);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'cumulativo:'.$pagamento->id])->assertSessionHasNoErrors();
        $this->assertSame(['2027-02-10'], Movimento::query()->get()->map(fn (Movimento $m) => $m->data->toDateString())->unique()->all());
        $this->assertSame(3, Movimento::query()->count());
        $this->assertSame(['2026-12-30'], Quota::query()->get()->map(fn (Quota $q) => $q->data_pagamento?->toDateString())->unique()->all());
    }

    public function test_paypal_incassa_il_gruppo_anche_se_la_prima_notifica_si_era_fermata(): void
    {
        $this->configuraPayPal();
        $pagamento = $this->prepara($this->tre());
        $personalizzato = Pagabile::TIPO_CUMULATIVO.':'.$pagamento->id;
        $esito = ['status' => 'COMPLETED', 'purchase_units' => [['custom_id' => $personalizzato, 'payments' => ['captures' => [['id' => 'CAP-1', 'custom_id' => $personalizzato, 'amount' => ['value' => '63.33', 'currency_code' => 'EUR']]]]]]];
        $this->mock(PayPalGatewayInterface::class, function ($mock) use ($esito): void {
            $mock->shouldReceive('verifyWebhookSignature')->andReturnTrue();
            // Ordine già incassato: PayPal rifiuta il secondo incasso, ma i dettagli lo dicono completato
            $mock->shouldReceive('captureOrder')->once()->andReturn(['error' => ['name' => 'UNPROCESSABLE_ENTITY']]);
            $mock->shouldReceive('showOrderDetails')->andReturn($esito);
        });
        $this->postJson(route('webhooks.paypal'), ['event_type' => 'CHECKOUT.ORDER.APPROVED', 'resource' => ['id' => 'ORDER-1', 'purchase_units' => [['custom_id' => $personalizzato]]]])->assertOk();
        $this->assertSame(3, Quota::query()->withoutGlobalScopes()->where('gateway_transaction_id', 'CAP-1')->count());
        $this->assertSame(3, Movimento::query()->withoutGlobalScopes()->count());
    }

    public function test_allo_sportello_si_incassano_insieme_le_quote_del_nucleo_tutte_o_nessuna(): void
    {
        $nucleo = Nucleo::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Famiglia']);
        $capo = $this->creaSocio(['nucleo_id' => $nucleo->id]);
        $quote = [$this->creaQuota($capo, ['importo' => '10.10', 'data_pagamento' => null]), $this->creaQuota($this->creaSocio(['nucleo_id' => $nucleo->id]), ['importo' => '20.20', 'data_pagamento' => null])];
        $estranea = $this->creaQuota($this->creaSocio(), ['importo' => '5.00', 'data_pagamento' => null]);
        $dati = fn (array $scelte): array => ['quote' => array_map(fn (Quota $q) => $q->id, $scelte), 'payment_method' => 'contanti', 'payment_date' => OraItaliana::oggi()->toDateString()];
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->get(route('soci.show', ['socio' => $capo, 'tab' => 'quote-tessere']))->assertOk()->assertSee('data-incassa-insieme', false)->assertSee('20,20');
        $url = route('soci.quote.incassa', $capo);
        $this->post($url, $dati([$quote[0], $estranea]))->assertSessionHasErrors('quote');
        $this->post($url, $dati([$quote[0]]))->assertSessionHasErrors('quote');
        $this->post($url, ['payment_method' => 'stripe'] + $dati($quote))->assertSessionHasErrors('payment_method');
        $this->assertNull($quote[0]->refresh()->data_pagamento);

        $this->post($url, $dati($quote))->assertSessionHasNoErrors()->assertSessionHas('success', '2 quote pagate, in tutto € 30,30.');
        $this->post($url, $dati($quote))->assertSessionHasErrors('quote');
        $this->assertSame([2, 2], [Movimento::query()->count(), Ricevuta::query()->count()]);

        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($senza)->withSession(['associazione_id' => $this->associazione->id])->post($url, $dati($quote))->assertForbidden();
    }

    public function test_un_pagamento_gia_incassato_non_si_riapre(): void
    {
        $pagamento = $this->prepara($this->tre());
        $this->incassa($pagamento);
        $this->mock(StripeGatewayInterface::class, fn ($mock) => $mock->shouldNotReceive('createCheckoutSession'));
        $pagina = $this->sito('/'.$pagamento->id);
        $this->actingAs($this->tutore, 'account')->post($pagina, ['gateway' => 'stripe'])->assertRedirect(url($pagina))->assertSessionMissing('checkout_error');
    }
}
