<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\Movimento;
use App\Models\PagamentoDaVerificare;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Notifications\Prenotazioni\AccontoPagatoNotification;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Notifications\Prenotazioni\PagamentoInRitardoNotification;
use App\Services\Prenotazioni\PrenotazioneService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Un pagamento arrivato su una prenotazione già scaduta (#404). */
class PagamentoInRitardoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Evento $evento;

    private Socio $socio;

    private Account $account;

    private Prenotazione $scaduta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00:00');
        $this->configuraTenant();
        Notification::fake();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(2)->create([
            'associazione_id' => $this->associazione->id, 'titolo' => 'Gita al faro', 'data_evento' => '2027-03-31 09:00:00', 'prezzo' => 20, 'max_posti_per_prenotazione' => 2,
        ]);
        $this->socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1980-05-05']);
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->scaduta = $this->scaduta();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function servizio(): PrenotazioneService
    {
        return app(PrenotazioneService::class);
    }

    private function scaduta(): Prenotazione
    {
        $prenotazione = $this->servizio()->crea($this->account, $this->evento, 1);
        $this->travel(31)->minutes();
        $this->assertSame(1, $this->servizio()->scadiPagamenti());

        return $prenotazione->refresh();
    }

    private function occupa(int $posti): Prenotazione
    {
        return Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'posti' => $posti, 'stato' => Prenotazione::STATO_CONFERMATA]);
    }

    private function paga(string $transazione = 'pi_tardi'): Prenotazione
    {
        $prenotazione = $this->servizio()->onPagamentoCompletato($this->scaduta->id, $this->associazione->id, 'stripe', $transazione, $this->account->id);
        $this->assertNotNull($prenotazione);

        return $prenotazione->refresh();
    }

    /** Con MySQL la prima lettura fissa la fotografia dei dati: se viene prima del lock, i posti presi nel frattempo non si contano. */
    public function test_l_evento_si_blocca_prima_di_ogni_altra_lettura(): void
    {
        $aperta = false;
        $prime = [];
        Event::listen(TransactionBeginning::class, function () use (&$aperta): void {
            $aperta = true;
        });
        DB::listen(function (QueryExecuted $query) use (&$aperta, &$prime): void {
            if ($aperta) {
                $prime[] = $query->sql;
            }
            $aperta = false;
        });
        $this->paga();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->scaduta->fresh()?->stato);
        $this->assertMatchesRegularExpression('/^select \\* from [`"]eventi[`"]/', $prime[0]);

        // Una prenotazione che non c'è, o di un'altra associazione, non apre nemmeno la transazione
        $prime = [];
        $this->assertNull($this->servizio()->onPagamentoCompletato((string) Str::uuid(), $this->associazione->id, 'stripe', 'pi_ignoto'));
        $this->assertNull($this->servizio()->onPagamentoCompletato($this->scaduta->id, (string) Str::uuid(), 'stripe', 'pi_ignoto'));
        $this->assertSame([], $prime);
    }

    public function test_con_un_posto_libero_si_riconferma(): void
    {
        $this->occupa(1);
        $this->assertSame([Prenotazione::STATO_CONFERMATA, 'pi_tardi'], [$this->paga()->stato, $this->scaduta->refresh()->gateway_transaction_id]);
        $this->assertSame([2, 0], [Prenotazione::postiOccupati($this->evento->id), PagamentoDaVerificare::query()->count()]);
        Notification::assertSentTo($this->account, ConfermataNotification::class);

        // Senza un limite di posti c'è sempre
        $this->evento->update(['capienza' => null]);
        $this->scaduta->forceFill(['stato' => Prenotazione::STATO_SCADUTA, 'pagata_at' => null])->save();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->paga('pi_altro')->stato);
    }

    public function test_senza_piu_posti_va_da_verificare_una_volta_sola(): void
    {
        $altra = $this->occupa(2);
        $dopo = $this->paga();
        $this->assertSame([Prenotazione::STATO_SCADUTA, null, null], [$dopo->stato, $dopo->pagata_at, $dopo->gateway_transaction_id]);
        $pagamento = PagamentoDaVerificare::query()->sole();
        $this->assertSame([$this->socio->id, '20.00', 'stripe', 'pi_tardi', true, true], [$pagamento->socio_id, $pagamento->importo, $pagamento->gateway, $pagamento->transaction_id, $pagamento->diPrenotazione(), $pagamento->inRitardo()]);
        $this->assertStringContainsString("prenotazione {$dopo->codice}, evento Gita al faro. I posti erano già andati ad altri.", (string) $pagamento->nota);
        $this->assertSame(0, Movimento::query()->count());
        Notification::assertNotSentTo($this->account, ConfermataNotification::class);
        Notification::assertSentToTimes($this->account, PagamentoInRitardoNotification::class, 1);

        // Il gateway ripete l'avviso quando un posto si è liberato: quel denaro può essere già tornato indietro
        $altra->forceFill(['stato' => Prenotazione::STATO_ANNULLATA])->save();
        $this->assertSame(Prenotazione::STATO_SCADUTA, $this->paga()->stato);
        $this->assertSame(1, PagamentoDaVerificare::query()->count());
        Notification::assertSentToTimes($this->account, PagamentoInRitardoNotification::class, 1);

        $this->actingAs($this->admin)->get(route('quote.da-verificare'))->assertOk()->assertSee('Prenotazione di un evento')->assertSee($dopo->codice);
        $this->post(route('quote.da-verificare.risolvi', $pagamento->id), ['esito' => PagamentoDaVerificare::STATO_CREDITO])->assertSessionHasNoErrors();
        $this->assertSame('-20.00', EstrattoContoRiga::query()->where('descrizione', 'Pagamento in ritardo della prenotazione tenuto come credito')->sole()->importo);
    }

    public function test_chi_ha_prenotato_di_nuovo_non_si_ritrova_con_due_prenotazioni(): void
    {
        $nuova = $this->servizio()->crea($this->account, $this->evento, 1);
        $this->assertSame(Prenotazione::STATO_SCADUTA, $this->paga()->stato);
        $this->assertStringEndsWith('Nel frattempo ha prenotato di nuovo.', (string) PagamentoDaVerificare::query()->sole()->nota);

        // Annullata quella nuova, la vecchia si riconferma con un altro pagamento
        $this->servizio()->annulla($nuova->refresh(), $this->account);
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->paga('pi_secondo')->stato);
    }

    public function test_vale_anche_per_l_acconto(): void
    {
        $this->evento->update(['acconto_percentuale' => 30, 'saldo_giorni_prima' => 10]);
        $this->scaduta = $this->scaduta();
        $acconto = $this->scaduta->pagamenti()->where('tipo', 'acconto')->sole();
        $versa = fn (string $transazione): ?Prenotazione => $this->servizio()->onPagamentoParzialeCompletato($acconto->id, $this->associazione->id, 'stripe', $transazione, $this->account->id)?->refresh();
        $altra = $this->occupa(2);
        $this->assertSame(Prenotazione::STATO_SCADUTA, $versa('pi_uno')->stato);
        $this->assertNull($acconto->refresh()->pagato_at);
        $this->assertSame(['6.00', 0], [PagamentoDaVerificare::query()->sole()->importo, Movimento::query()->count()]);

        $altra->forceFill(['stato' => Prenotazione::STATO_ANNULLATA])->save();
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $versa('pi_due')->stato);
        $this->assertNotNull($acconto->refresh()->pagato_at);
        Notification::assertSentTo($this->account, AccontoPagatoNotification::class);
    }

    public function test_alla_segreteria_lo_si_dice_prima_di_registrare(): void
    {
        $this->actingAs($this->admin);
        $altra = $this->occupa(2);
        $registra = fn () => $this->post(route('eventi.prenotazioni.conferma-pagamento', [$this->evento, $this->scaduta->id]));
        $registra()->assertSessionHas('error', 'La prenotazione è scaduta e i suoi posti sono andati ad altri: aumenta la capienza dell\'evento o annulla qualcuno, poi registra il pagamento.');
        $this->assertSame([Prenotazione::STATO_SCADUTA, 0], [$this->scaduta->refresh()->stato, PagamentoDaVerificare::query()->count()]);
        Notification::assertNotSentTo($this->account, PagamentoInRitardoNotification::class);

        $this->evento->update(['capienza' => 3]);
        $registra()->assertSessionHas('success');
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->scaduta->refresh()->stato);

        $this->scaduta->forceFill(['stato' => Prenotazione::STATO_SCADUTA, 'pagata_at' => null])->save();
        $altra->forceFill(['stato' => Prenotazione::STATO_ANNULLATA])->save();
        $nuova = $this->servizio()->crea($this->account, $this->evento, 1);
        $registra()->assertSessionHas('error', 'La prenotazione è scaduta e la stessa persona ne ha fatta un\'altra: registra il pagamento su quella.');
        // Su una già pagata, o in lista d'attesa, il pagamento non si potrebbe registrare
        foreach ([Prenotazione::STATO_CONFERMATA, Prenotazione::STATO_LISTA_ATTESA] as $stato) {
            $nuova->forceFill(['stato' => $stato])->save();
            $registra()->assertSessionHas('error', 'La prenotazione è scaduta e la stessa persona ne ha un\'altra per questo evento che non è da pagare: se deve valere questa, annulla prima l\'altra, poi registra il pagamento.');
        }
    }

    public function test_nella_pagina_dell_evento_si_vede_il_pagamento_gia_arrivato(): void
    {
        $this->occupa(2);
        $pagina = fn () => $this->actingAs($this->admin)->get(route('eventi.prenotazioni.index', $this->evento))->assertOk();
        $pagina()->assertDontSee('dopo la scadenza')->assertDontSee('è già arrivato un pagamento online');
        $this->paga();
        $pagina()->assertSee('Arrivati online € 20,00 dopo la scadenza')->assertSee('è già arrivato un pagamento online');
        $this->get(route('quote.da-verificare'))->assertOk()->assertSee('per una prenotazione scaduta che non aveva più posto');
        // Un'altra prenotazione scaduta non c'entra
        $altra = Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'stato' => Prenotazione::STATO_SCADUTA]);
        $this->assertSame([$this->scaduta->codice], PagamentoDaVerificare::inRitardoPer(collect([$this->scaduta, $altra]))->keys()->all());
        // Chiuso quello, non serve più avvisare
        PagamentoDaVerificare::query()->sole()->update(['stato' => PagamentoDaVerificare::STATO_RIMBORSATO]);
        $pagina()->assertDontSee('dopo la scadenza');
    }

    public function test_un_evento_annullato_resta_con_il_rimborso_da_fare(): void
    {
        $this->occupa(2);
        $this->evento->forceFill(['annullato_at' => now()])->save();
        $this->assertSame(Prenotazione::STATO_ANNULLATA, $this->paga()->stato);
        $this->assertSame(0, PagamentoDaVerificare::query()->count());
    }

    public function test_chi_torna_dal_pagamento_legge_di_non_pagare_di_nuovo(): void
    {
        $pagina = fn (array $altro = []) => $this->actingAs($this->account, 'account')->get(route('pubblico.prenotazioni.esito', ['associazione' => $this->associazione->slug, 'prenotazione' => $this->scaduta->id] + $altro))->assertOk();
        $pagina(['esito' => 'success'])->assertSee('Se hai completato il pagamento')->assertSee('non pagare di nuovo')->assertSee('puoi fare una nuova prenotazione')->assertDontSee('Puoi effettuare una nuova prenotazione');
        $pagina()->assertDontSee('non pagare di nuovo')->assertSee('Puoi effettuare una nuova prenotazione');
    }
}
