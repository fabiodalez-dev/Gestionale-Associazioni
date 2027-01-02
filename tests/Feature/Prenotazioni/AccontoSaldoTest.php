<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\Movimento;
use App\Models\PagamentoDaVerificare;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\Ricevuta;
use App\Models\RimborsoPrenotazione;
use App\Models\Tutela;
use App\Notifications\Prenotazioni\AccontoPagatoNotification;
use App\Notifications\Prenotazioni\AnnullataNotification;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Notifications\Prenotazioni\SaldoDaPagareNotification;
use App\Services\Integrita\IntegritaService;
use App\Services\Pagamenti\CustomIdPayPal;
use App\Services\Pagamenti\PaymentService;
use App\Services\Prenotazioni\CheckinBigliettoService;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Privacy\DatiPersonali;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Acconto alla prenotazione e saldo entro una data: stati, incassi, ricevute,
 * promemoria, doppi pagamenti e prenotazioni senza acconto.
 */
class AccontoSaldoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Evento $evento;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(3)->aPagamento(50)->create([
            'associazione_id' => $this->associazione->id, 'data_evento' => OraItaliana::adesso()->addDays(30), 'max_posti_per_prenotazione' => 3,
            'acconto_percentuale' => 30, 'saldo_giorni_prima' => 10,
        ]);
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function service(): PrenotazioneService
    {
        return app(PrenotazioneService::class);
    }

    private function paga(Prenotazione $prenotazione, string $transazione): Prenotazione
    {
        $parte = $prenotazione->fresh()->pagamentoDovuto();
        $this->assertNotNull($parte);

        return $this->service()->onPagamentoParzialeCompletato($parte->id, $this->associazione->id, 'stripe', $transazione, $this->account->id);
    }

    public function test_acconto_e_saldo_nello_scadenzario_e_nella_scheda_del_socio(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 2);
        $chi = trim($this->account->nome.' '.$this->account->cognome);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $scheda = route('soci.show', $this->account->socio_id);
        $this->get(route('scadenzario.index', ['tipo' => 'saldo']))->assertOk()->assertSee('Acconto di '.$chi)->assertSee('€ 30,00, ');
        $this->get($scheda)->assertOk()->assertSee('In attesa di pagamento')->assertSee('Acconto, € 30,00');

        $this->paga($prenotazione, 'pi_1');
        $voci = $this->get(route('scadenzario.index', ['tipo' => 'saldo']))->assertOk()->viewData('voci');
        $this->assertSame(['Saldo di '.$chi], $voci->pluck('titolo')->all());
        $this->get($scheda)->assertOk()->assertSee('Saldo, € 70,00')->assertSee('entro il '.OraItaliana::giorno()->addDays(20)->format('d/m/Y'));

        // Il saldo scaduto resta in vista con qualunque periodo
        $this->travel(21)->days();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $arretrati = $this->get(route('scadenzario.index'))->assertOk()->viewData('arretrati');
        $this->assertSame([1, 70.0], [$arretrati['numero'], $arretrati['importo']]);

        $this->paga($prenotazione, 'pi_2');
        $this->assertSame(0, $this->get(route('scadenzario.index'))->viewData('arretrati')['numero']);
        $this->get($scheda)->assertOk()->assertSee('data-eventi-pagati', false)->assertSee('€ 100,00')->assertDontSee('Saldo, €');
    }

    public function test_il_saldo_di_un_evento_eliminato_non_e_da_incassare(): void
    {
        $this->paga($this->service()->crea($this->account, $this->evento, 1), 'pi_1');
        $this->evento->delete();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->assertCount(0, $this->get(route('scadenzario.index', ['tipo' => 'saldo']))->assertOk()->viewData('voci'));
        $this->travel(25)->days();
        $this->assertSame(0, $this->get(route('scadenzario.index'))->assertOk()->viewData('arretrati')['numero']);
    }

    public function test_nella_scheda_del_socio_si_vedono_i_rimborsi(): void
    {
        $prenotazione = $this->paga($this->service()->crea($this->account, $this->evento, 2), 'pi_1');
        $rimborso = RimborsoPrenotazione::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'prenotazione_id' => $prenotazione->id, 'versamento_id' => $prenotazione->id, 'importo' => 12, 'motivo' => 'Evento annullato']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $scheda = route('soci.show', $this->account->socio_id);
        $this->get($scheda)->assertOk()->assertSee('da rimborsare € 12,00')->assertDontSee('rimborsati €');
        $rimborso->update(['stato' => RimborsoPrenotazione::FATTO]);
        $this->get($scheda)->assertOk()->assertSee('rimborsati € 12,00')->assertDontSee('da rimborsare');
        $rimborso->update(['stato' => RimborsoPrenotazione::NON_DOVUTO]);
        $this->get($scheda)->assertOk()->assertDontSee('rimborsati €')->assertDontSee('da rimborsare');
    }

    public function test_un_pagamento_non_fatto_in_tempo_non_resta_fra_quelli_da_incassare(): void
    {
        $this->service()->crea($this->account, $this->evento, 1);
        $this->travel(2)->hours();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $pagina = $this->get(route('scadenzario.index'))->assertOk();
        $this->assertSame([0, 0], [$pagina->viewData('voci')->count(), $pagina->viewData('arretrati')['numero']]);
    }

    public function test_acconto_poi_saldo(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 2);
        $this->assertSame(['acconto' => '30.00', 'saldo' => '70.00'], $prenotazione->pagamenti->pluck('importo', 'tipo')->all());
        $this->assertSame(OraItaliana::giorno()->addDays(20)->toDateString(), $prenotazione->pagamenti->last()->entro->toDateString());
        $url = "/a/{$this->associazione->slug}/prenotazioni/{$prenotazione->id}";
        $this->actingAs($this->account, 'account')->get("{$url}/paga")->assertOk()->assertSee('30,00')->assertSee('70,00');

        $this->paga($prenotazione, 'pi_1');
        $prenotazione->refresh();
        $this->assertSame([Prenotazione::STATO_ACCONTO_PAGATO, null, 30.0], [$prenotazione->stato, $prenotazione->pagata_at, $prenotazione->versato()]);
        $this->assertSame(2, Prenotazione::postiOccupati($this->evento->id));
        Notification::assertSentTo($this->account, AccontoPagatoNotification::class);
        Notification::assertNotSentTo($this->account, ConfermataNotification::class);

        // Il biglietto non vale ancora e i posti non scadono
        $this->travel(2)->hours();
        $this->service()->scadiPagamenti();
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $prenotazione->fresh()->stato);
        $this->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}/biglietto")->assertNotFound();
        foreach (["{$url}/esito", "{$url}/paga", "/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}", "/a/{$this->associazione->slug}/account/prenotazioni"] as $pagina) {
            $this->get($pagina)->assertOk();
        }

        $this->paga($prenotazione, 'pi_2');
        $prenotazione->refresh();
        $this->assertSame([Prenotazione::STATO_CONFERMATA, 100.0], [$prenotazione->stato, $prenotazione->versato()]);
        $this->assertNotNull($prenotazione->pagata_at);
        Notification::assertSentTo($this->account, ConfermataNotification::class);

        // Un movimento, una riga in estratto conto e una ricevuta per versamento
        $this->assertSame(['30.00', '70.00'], Movimento::allTenants()->where('origine_type', (new PagamentoPrenotazione)->getMorphClass())->orderBy('importo')->pluck('importo')->all());
        $this->assertSame(0, Movimento::allTenants()->where('origine_type', $prenotazione->getMorphClass())->count());
        $righe = EstrattoContoRiga::query()->withoutGlobalScopes()->where('socio_id', $this->account->socio_id)->get();
        $this->assertSame([3, 0.0], [$righe->count(), round((float) $righe->sum('importo'), 2)]);
        $this->assertSame(100.0, Prenotazione::incassato(Prenotazione::query()->where('evento_id', $this->evento->id)));
        foreach ($prenotazione->pagamenti as $parte) {
            $this->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}/ricevuta?pagamento={$parte->id}")->assertOk();
        }
        $this->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}/ricevuta")->assertOk();
        $this->assertSame(['30.00', '70.00'], Ricevuta::allTenants()->orderBy('importo')->pluck('importo')->all());
        $this->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}/ricevuta?pagamento=altro")->assertNotFound();
    }

    public function test_lo_stesso_acconto_pagato_due_volte_non_salda(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 1);
        $acconto = $prenotazione->pagamentoDovuto();
        $this->assertSame('pagamento_prenotazione:'.$acconto->id, CustomIdPayPal::componi($acconto));
        foreach (['pi_1', 'pi_1', 'pi_altro'] as $transazione) {
            $this->service()->onPagamentoParzialeCompletato($acconto->id, $this->associazione->id, 'stripe', $transazione);
        }
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $prenotazione->fresh()->stato);
        $this->assertSame(['pi_1'], PagamentoPrenotazione::allTenants()->whereNotNull('pagato_at')->pluck('gateway_transaction_id')->all());
        $this->assertSame(1, Movimento::allTenants()->count());

        // Un'altra associazione non può registrarlo
        $saldo = $prenotazione->fresh()->pagamentoDovuto();
        $this->assertNull($this->service()->onPagamentoParzialeCompletato($saldo->id, (string) str()->uuid(), 'stripe', 'pi_9'));
        $this->assertNull($saldo->fresh()->pagato_at);
        // Un incasso di tipo inesistente non fa ritentare il gateway
        $this->assertTrue(app(PaymentService::class)->onPagamentoPrenotazioneCompletato((string) str()->uuid(), $this->associazione->id, 'stripe', 'pi_10'));
    }

    public function test_dopo_la_data_del_saldo_si_paga_tutto_e_senza_acconto_non_cambia_nulla(): void
    {
        $this->travelTo($this->evento->data_evento->copy()->subDays(10));
        $prenotazione = $this->service()->crea($this->account, $this->evento, 1);
        $this->assertSame([0, 50.0], [$prenotazione->pagamenti->count(), $prenotazione->importoDovuto()]);
        $this->service()->onPagamentoCompletato($prenotazione->id, $this->associazione->id, 'stripe', 'pi_1');
        $this->assertSame([Prenotazione::STATO_CONFERMATA, 50.0], [$prenotazione->fresh()->stato, $prenotazione->fresh()->versato()]);
        $this->assertSame(1, Movimento::allTenants()->where('origine_type', $prenotazione->getMorphClass())->count());
    }

    public function test_ufficio_registra_acconto_e_saldo_e_vede_il_ritardo(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 1);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $conferma = route('eventi.prenotazioni.conferma-pagamento', [$this->evento, $prenotazione->id]);
        $acconto = $prenotazione->pagamentoDovuto();
        $this->post($conferma, ['pagamento' => $acconto->id])->assertSessionHas('success');
        // Doppio clic: la pagina vecchia non registra anche il saldo
        $this->post($conferma, ['pagamento' => $acconto->id])->assertSessionHas('error');
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $prenotazione->fresh()->stato);

        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertSee('Acconto pagato')->assertSee('35,00');
        $this->get(route('scadenzario.index', ['dal' => OraItaliana::oggi()->toDateString(), 'al' => OraItaliana::giorno()->addDays(40)->toDateString(), 'tipo' => 'saldo']))->assertOk()->assertSee('35,00');
        $this->get(route('prenotazioni.ricevuta', [$prenotazione->id, 'pagamento' => $acconto->id]))->assertOk();
        $this->assertSame('Manca il saldo: il biglietto vale solo dopo averlo pagato.', app(CheckinBigliettoService::class)->registra(['codice' => $prenotazione->codice], null, $this->admin->id, $this->admin)->messaggio);

        $this->post($conferma)->assertSessionHas('success');
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $prenotazione->fresh()->stato);
    }

    public function test_promemoria_del_saldo_una_volta_prima_e_una_dopo(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 1);
        $this->paga($prenotazione, 'pi_1');
        $this->assertSame(0, $this->service()->inviaPromemoriaSaldi());
        $this->travel(14)->days();
        $this->assertSame([1, 0], [$this->service()->inviaPromemoriaSaldi(), $this->service()->inviaPromemoriaSaldi()]);
        $this->travel(7)->days();
        $this->assertSame([1, 0], [$this->service()->inviaPromemoriaSaldi(), $this->service()->inviaPromemoriaSaldi()]);
        Notification::assertSentToTimes($this->account, SaldoDaPagareNotification::class, 2);
        // In ritardo si può ancora pagare, e nessuno viene annullato da solo
        $this->actingAs($this->account, 'account')->get("/a/{$this->associazione->slug}/prenotazioni/{$prenotazione->id}/paga")->assertOk()->assertSee('Andava pagato');
        $this->paga($prenotazione, 'pi_2');
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $prenotazione->fresh()->stato);
    }

    public function test_lista_d_attesa_e_annullo_con_acconto_versato(): void
    {
        $prima = $this->service()->crea($this->account, $this->evento, 3);
        $altro = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $inCoda = $this->service()->crea($altro, $this->evento, 1);
        $this->assertSame([Prenotazione::STATO_LISTA_ATTESA, 0], [$inCoda->stato, $inCoda->pagamenti->count()]);
        $this->paga($prima, 'pi_1');

        $this->service()->annulla($prima->fresh(), $this->account);
        // I posti tornano liberi, l'acconto resta a credito finché non si rimborsa
        $this->assertSame([Prenotazione::STATO_ANNULLATA, 45.0], [$prima->fresh()->stato, $prima->fresh()->versato()]);
        $this->assertSame(-45.0, round((float) EstrattoContoRiga::query()->withoutGlobalScopes()->where('socio_id', $this->account->socio_id)->sum('importo'), 2));
        $inCoda = $inCoda->fresh();
        $this->assertSame([Prenotazione::STATO_IN_ATTESA_PAGAMENTO, 15.0], [$inCoda->stato, $inCoda->importoDovuto()]);
    }

    public function test_evento_spostato_sposta_anche_il_saldo(): void
    {
        $prenotazione = $this->service()->crea($this->account, $this->evento, 1);
        $this->paga($prenotazione, 'pi_1');
        $entro = fn (): string => $prenotazione->pagamenti()->where('tipo', PagamentoPrenotazione::SALDO)->sole()->entro->toDateString();
        $this->evento->fresh()->update(['data_evento' => $this->evento->data_evento->copy()->addDays(60)]);
        $this->assertSame(OraItaliana::giorno()->addDays(80)->toDateString(), $entro());
        // Anticipato oltre la scadenza: si paga subito, mai in una data passata
        $this->evento->fresh()->update(['data_evento' => OraItaliana::adesso()->addDays(3)]);
        $this->assertSame(OraItaliana::oggi()->toDateString(), $entro());
        // Data sbagliata rimessa a posto: torna anche la scadenza. La sola ora non cambia nulla
        $this->evento->fresh()->update(['data_evento' => $this->evento->data_evento]);
        $giusta = $this->evento->data_evento->copy()->subDays($this->evento->fresh()->saldo_giorni_prima)->toDateString();
        $this->assertSame($giusta, $entro());
        $prenotazione->pagamenti()->where('tipo', PagamentoPrenotazione::SALDO)->sole()->forceFill(['sollecitato_il' => OraItaliana::giorno()])->save();
        $this->evento->fresh()->update(['data_evento' => $this->evento->data_evento->copy()->setTime(9, 5)]);
        $this->assertNotNull($prenotazione->pagamenti()->where('tipo', PagamentoPrenotazione::SALDO)->sole()->sollecitato_il);
    }

    public function test_acconto_versato_in_riparazione_annullo_ricevuta_ed_esportazione(): void
    {
        $minore = $this->creaSocio(['data_nascita' => OraItaliana::giorno()->subYears(9)]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $this->account->id, 'socio_id' => $minore->id, 'valida_dal' => OraItaliana::giorno()->subDay(), 'verificata_at' => now()]);
        $this->evento->update(['acconto_rimborsabile' => false]);
        $prenotazione = $this->service()->crea($this->account, $this->evento->fresh(), 1);
        $prenotazione->forceFill(['socio_tutelato_id' => $minore->id])->save();
        $acconto = $prenotazione->pagamentoDovuto();
        $this->paga($prenotazione, 'pi_1');
        // Pagato due volte: la segreteria lo trova fra i pagamenti da verificare, una volta sola
        foreach (['pi_2', 'pi_2'] as $doppio) {
            $this->service()->onPagamentoParzialeCompletato($acconto->id, $this->associazione->id, 'stripe', $doppio);
        }
        $this->assertSame([$minore->id, '15.00'], [PagamentoDaVerificare::allTenants()->sole()->socio_id, PagamentoDaVerificare::allTenants()->sole()->importo]);
        $this->actingAs($this->admin, 'web')->withSession(['associazione_id' => $this->associazione->id])->get(route('quote.da-verificare'))->assertOk()->assertSee($prenotazione->codice);
        $this->post(route('quote.da-verificare.risolvi', PagamentoDaVerificare::allTenants()->sole()), ['esito' => 'credito'])->assertSessionHas('success');
        $this->assertTrue(EstrattoContoRiga::query()->withoutGlobalScopes()->where('descrizione', 'Pagamento doppio della prenotazione tenuto come credito')->exists());

        // La ricevuta dell'acconto resta a chi l'ha pagato anche a tutela finita
        $tutela->update(['revocata_at' => now()->addMinute()]);
        $this->travel(5)->minutes();
        $this->actingAs($this->account, 'account')->get("/a/{$this->associazione->slug}/account/prenotazioni/{$prenotazione->id}/ricevuta?pagamento={$acconto->id}")->assertOk();
        $this->get("/a/{$this->associazione->slug}/account/prenotazioni")->assertOk()->assertSee($this->evento->titolo);
        $this->assertSame('15.00', app(DatiPersonali::class)->account($this->account)['prenotazioni'][0]['acconto_e_saldo'][0]['importo']);

        // La riparazione non annulla chi ha già versato
        $this->evento->fresh()->delete();
        app(IntegritaService::class)->ripara('prenotazioni-evento-eliminato', $this->associazione->id);
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $prenotazione->fresh()->stato);
        $testo = implode(' ', (new AnnullataNotification($prenotazione->fresh()))->toMail($this->account)->introLines);
        $this->assertStringContainsString("l'acconto non è rimborsabile", $testo);
    }
}
