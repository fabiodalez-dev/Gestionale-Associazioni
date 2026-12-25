<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\DocumentoVerificabile;
use App\Models\EmailQueue;
use App\Models\Esercizio;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Movimento;
use App\Models\Prenotazione;
use App\Models\Progetto;
use App\Models\Ricevuta;
use App\Models\RimborsoPrenotazione;
use App\Models\Sede;
use App\Models\Utente;
use App\Notifications\Prenotazioni\AnnullataNotification;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Notifications\Prenotazioni\EventoRinviatoNotification;
use App\Notifications\Prenotazioni\PromemoriaEventoNotification;
use App\Services\Economia\PrevisioneCassa;
use App\Services\Economia\PrimaNotaService;
use App\Services\EventiVita\CalendarioPersonaleService;
use App\Services\EventiVita\SerieEventiService;
use App\Services\EventiVita\VitaSocialeService;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Prenotazioni\CheckinBigliettoService;
use App\Services\Prenotazioni\PrenotazioneException;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Prenotazioni\RimborsiPrenotazioni;
use App\Services\Progetti\ProgettoReportService;
use App\Services\Rinnovi\StoricoTesseramentoService;
use App\Services\Tessere\CheckinTesseraService;
use App\Services\Verifica\DocumentoVerificaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Evento annullato o rinviato: cosa succede a prenotazioni, biglietti,
 * calendari, carnet e denaro già incassato.
 */
class EventoAnnullatoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use ModalitaAsd;
    use RefreshDatabase;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
        $this->travelTo('2026-05-10 10:00:00');
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->evento = $this->nuovoEvento();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function nuovoEvento(array $altro = []): Evento
    {
        return Evento::factory()->pubblicato()->conCapienza(4)->aPagamento(20)->create($altro + [
            'associazione_id' => $this->associazione->id, 'titolo' => 'Festa di giugno', 'data_evento' => '2026-06-10 18:00:00',
            'data_fine' => '2026-06-10 22:00:00', 'max_posti_per_prenotazione' => 4, 'annullamento_entro_ore' => 24, 'lista_attesa_attiva' => true,
        ]);
    }

    private function service(): PrenotazioneService
    {
        return app(PrenotazioneService::class);
    }

    private function account(): Account
    {
        return Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id]);
    }

    private function prenota(?string $gateway = 'stripe', ?Evento $evento = null, ?Account $account = null, int $posti = 1): Prenotazione
    {
        $account ??= $this->account();
        $prenotazione = $this->service()->crea($account, $evento ?? $this->evento, $posti);
        if ($gateway !== null) {
            $this->paga($prenotazione, $gateway);
        }

        return $prenotazione->refresh();
    }

    private function paga(Prenotazione $prenotazione, string $gateway = 'stripe'): void
    {
        $parte = $prenotazione->fresh()->pagamentoDovuto();
        $parte !== null
            ? $this->service()->onPagamentoParzialeCompletato($parte->id, $this->associazione->id, $gateway, 'tx-'.$parte->id)
            : $this->service()->onPagamentoCompletato($prenotazione->id, $this->associazione->id, $gateway, 'tx-'.$prenotazione->id);
    }

    private function link(Prenotazione $prenotazione): string
    {
        $url = null;
        Notification::assertSentTo($prenotazione->account, EventoRinviatoNotification::class, function (EventoRinviatoNotification $n) use ($prenotazione, &$url): bool {
            $url = $n->toMail($prenotazione->account)->actionUrl;

            return true;
        });

        return (string) $url;
    }

    private function rinvia(string $data = '2026-07-15 18:00:00', string $entro = '2026-06-01'): void
    {
        $this->actingAs($this->admin, 'web')->post(route('eventi.cambio.rinvia', $this->evento), [
            'nuova_data' => $data, 'entro' => $entro, 'messaggio' => 'Piove tutto il giorno', 'avvisa' => '1',
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->evento->refresh();
    }

    private function rimborsoDi(Prenotazione $prenotazione): RimborsoPrenotazione
    {
        return RimborsoPrenotazione::allTenants()->where('prenotazione_id', $prenotazione->id)->sole();
    }

    private function segnaFatto(RimborsoPrenotazione $rimborso, string $data = '2026-05-10', string $metodo = 'bonifico'): TestResponse
    {
        return $this->actingAs($this->admin, 'web')->from('/rimborsi-eventi')->post(route('rimborsi-eventi.fatto', $rimborso), ['rimborsato_il' => $data, 'metodo' => $metodo]);
    }

    public function test_annullo_dall_inizio_al_rimborso(): void
    {
        $carta = $this->prenota('stripe');
        $paypal = $this->prenota('paypal');
        $contanti = $this->prenota('offline');
        $nonPagata = $this->prenota(null);
        $coda = $this->prenota(null);
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, $coda->stato);
        // Un partecipante senza prenotazione, uno che ha detto no e uno già prenotato
        [$partecipante, $assente] = [$this->creaSocio(['email' => 'viene@example.com']), $this->creaSocio(['email' => 'nonviene@example.com'])];
        foreach ([[$partecipante->id, EventoPartecipante::STATO_FORSE], [$assente->id, EventoPartecipante::STATO_NON_PARTECIPA], [$carta->account->socio_id, EventoPartecipante::STATO_CONFERMATO]] as [$socio, $stato]) {
            EventoPartecipante::query()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'socio_id' => $socio, 'stato_partecipazione' => $stato]);
        }
        $ricevuta = app(RicevutaService::class)->emettiPerPrenotazione($carta);
        $verifica = app(DocumentoVerificaService::class)->perRicevuta($ricevuta);

        $this->actingAs($this->admin, 'web')->get(route('eventi.cambio.show', $this->evento))->assertOk()->assertSee('5</strong> prenotazioni aperte', false)->assertSee('60,00');
        $this->post(route('eventi.cambio.annulla', $this->evento), ['motivo_annullo' => ''])->assertSessionHasErrors('motivo_annullo');
        $this->post(route('eventi.cambio.annulla', $this->evento), ['motivo_annullo' => 'Sala allagata <b>', 'avvisa' => '1'])->assertSessionHas('success');
        $this->evento->refresh();

        foreach ([$carta, $paypal, $contanti, $nonPagata, $coda] as $prenotazione) {
            $this->assertSame(Prenotazione::STATO_ANNULLATA, $prenotazione->refresh()->stato);
            Notification::assertSentTo($prenotazione->account, AnnullataNotification::class);
        }
        // La coda non è stata promossa mentre i posti si liberavano
        Notification::assertNotSentTo($coda->account, ConfermataNotification::class);
        $email = (string) (new AnnullataNotification($carta))->toMail($carta->account)->render();
        $this->assertStringContainsString('20,00', $email);
        $this->assertStringNotContainsString('prenotare di nuovo', $email);
        $messaggio = EmailQueue::query()->withoutGlobalScopes()->sole();
        $this->assertSame('viene@example.com', $messaggio->to_email);
        $this->assertStringContainsString('Sala allagata &lt;b&gt;', $messaggio->body_html);

        // Resta sul sito con l'avviso, senza poter prenotare
        $pagina = route('pubblico.eventi.show', [$this->associazione->slug, $this->evento]);
        $this->get($pagina)->assertOk()->assertSee('L\'evento è stato annullato.')->assertSee('EventCancelled')->assertSee('Sala allagata');
        $this->get(route('pubblico.eventi.index', $this->associazione->slug))->assertOk()->assertSee('Festa di giugno')->assertSee('Annullato');
        try {
            $this->service()->crea($this->account(), $this->evento, 1);
            $this->fail('Un evento annullato non si prenota');
        } catch (PrenotazioneException) {
            $this->assertSame(5, $this->evento->prenotazioni()->count());
        }
        // Seconda volta: niente
        $this->post(route('eventi.cambio.annulla', $this->evento), ['motivo_annullo' => 'Ancora'])->assertSessionHas('error');

        // Tre versamenti, tre rimborsi; chi non aveva pagato non ne ha
        $this->assertEqualsCanonicalizing([$carta->id, $paypal->id, $contanti->id], RimborsoPrenotazione::allTenants()->pluck('prenotazione_id')->all());
        $this->get('/rimborsi-eventi')->assertOk()->assertSee('60,00')->assertSee($carta->codice)->assertSee('(tx-'.$carta->id.')')->assertDontSee($nonPagata->codice);

        $rimborso = $this->rimborsoDi($carta);
        $this->segnaFatto($rimborso, '2026-05-11')->assertSessionHasErrors('rimborsato_il');
        $this->segnaFatto($rimborso, '2026-05-09')->assertSessionHasErrors('rimborsato_il');
        $this->travelTo('2026-05-20 10:00:00');
        $this->segnaFatto($rimborso, '2026-05-18')->assertSessionHasNoErrors()->assertSessionHas('success');
        $uscita = Movimento::allTenants()->where('origine_type', $rimborso->getMorphClass())->sole();
        $this->assertSame([Movimento::TIPO_USCITA, '20.00', '2026-05-18', PrimaNotaService::CATEGORIA_RIMBORSI_EVENTI], [$uscita->tipo, $uscita->importo, $uscita->data->toDateString(), $uscita->categoria?->nome]);
        // L'incasso resta, la ricevuta non vale più e il conto del socio torna a zero
        $this->assertSame(3, Movimento::allTenants()->where('tipo', Movimento::TIPO_ENTRATA)->count());
        $this->assertTrue($verifica->refresh()->isAnnullato());
        $this->assertSame(0.0, round((float) EstrattoContoRiga::query()->withoutGlobalScopes()->where('socio_id', $carta->account->socio_id)->sum('importo'), 2));
        $this->assertSame(40.0, Prenotazione::incassato(Prenotazione::query()->where('evento_id', $this->evento->id)));

        // Una volta sola, anche con due richieste arrivate insieme
        $this->segnaFatto($rimborso, '2026-05-18')->assertSessionHasErrors('rimborso');
        $this->assertSame(1, Movimento::allTenants()->where('origine_type', $rimborso->getMorphClass())->count());

        // Chi non aveva ancora chiesto la ricevuta non ne ottiene una dopo il rimborso
        $this->segnaFatto($this->rimborsoDi($paypal), '2026-05-18', 'paypal')->assertSessionHasNoErrors();
        $this->assertNull(app(RicevutaService::class)->emettiPerPrenotazione($paypal));
        $this->assertSame(1, Ricevuta::allTenants()->count());
    }

    public function test_rimborso_non_dovuto_vuole_un_motivo_e_non_scrive_movimenti(): void
    {
        $prenotazione = $this->prenota();
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $rimborso = $this->rimborsoDi($prenotazione);

        $this->actingAs($this->admin, 'web')->post(route('rimborsi-eventi.non-dovuto', $rimborso), ['nota' => ''])->assertSessionHasErrors('nota');
        $this->post(route('rimborsi-eventi.non-dovuto', $rimborso), ['nota' => 'Lo lascia come donazione'])->assertSessionHasNoErrors();
        $this->post(route('rimborsi-eventi.non-dovuto', $rimborso), ['nota' => 'Di nuovo'])->assertSessionHasErrors('rimborso');
        $this->assertSame([RimborsoPrenotazione::NON_DOVUTO, 'Lo lascia come donazione', 0], [$rimborso->refresh()->stato, $rimborso->nota, Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->count()]);
        $this->get('/rimborsi-eventi?stato=non_dovuto')->assertOk()->assertSee('Lo lascia come donazione');

        // Poi cambia idea: si può ancora restituire
        $this->segnaFatto($rimborso)->assertSessionHasNoErrors();
        $this->assertSame(1, Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->count());
    }

    public function test_pagamento_arrivato_dopo_l_annullo_finisce_fra_i_rimborsi(): void
    {
        $singolo = $this->prenota(null);
        $conAcconto = $this->nuovoEvento(['acconto_percentuale' => 30, 'saldo_giorni_prima' => 5, 'acconto_rimborsabile' => false]);
        $diviso = $this->prenota('stripe', $conAcconto);
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $diviso->stato);

        foreach ([$this->evento, $conAcconto] as $evento) {
            $this->service()->annullaEvento($evento, 'Pioggia', $this->admin, false);
        }
        // Acconto non rimborsabile, ma l'evento lo annulla l'associazione
        $this->assertSame(['6.00'], RimborsoPrenotazione::allTenants()->pluck('importo')->all());

        foreach ([1, 2] as $consegna) {
            $this->service()->onPagamentoCompletato($singolo->id, $this->associazione->id, 'stripe', 'pi_tardi');
            $saldo = $diviso->pagamenti()->where('tipo', 'saldo')->sole();
            $this->service()->onPagamentoParzialeCompletato($saldo->id, $this->associazione->id, 'stripe', 'pi_saldo_tardi');
        }
        foreach ([$singolo, $diviso] as $prenotazione) {
            $this->assertSame(Prenotazione::STATO_ANNULLATA, $prenotazione->refresh()->stato);
            $this->assertStringContainsString('dopo l\'annullamento', (string) $prenotazione->motivo_annullamento);
        }
        $this->assertEqualsCanonicalizing(['6.00', '14.00', '20.00'], RimborsoPrenotazione::allTenants()->pluck('importo')->all());
        $this->assertSame(40.0, (float) Movimento::allTenants()->where('tipo', Movimento::TIPO_ENTRATA)->sum('importo'));

        // Acconto e saldo si chiudono a parte
        $acconto = RimborsoPrenotazione::allTenants()->where('importo', 6)->sole();
        $this->segnaFatto($acconto)->assertSessionHasNoErrors();
        $this->assertSame(RimborsoPrenotazione::DA_FARE, RimborsoPrenotazione::allTenants()->where('importo', 14)->sole()->stato);
    }

    public function test_evento_eliminato_con_pagamenti_entra_fra_i_rimborsi(): void
    {
        $prenotazione = $this->prenota();
        $this->actingAs($this->admin, 'web')->delete(route('eventi.destroy', $this->evento))->assertRedirect();
        $this->assertSame('Evento eliminato', $this->rimborsoDi($prenotazione)->motivo);
        $this->get('/rimborsi-eventi')->assertOk()->assertSee('Festa di giugno');
        $this->segnaFatto($this->rimborsoDi($prenotazione))->assertSessionHasNoErrors();
    }

    public function test_biglietti_check_in_e_promemoria_si_fermano(): void
    {
        $this->travelTo('2026-06-09 10:00:00');
        $prenotazione = $this->prenota();
        $this->assertSame(1, $this->service()->inviaPromemoriaEventi());
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        // Anche con una prenotazione rimasta confermata per errore
        $prenotazione->refresh()->forceFill(['stato' => Prenotazione::STATO_CONFERMATA])->saveQuietly();

        $this->assertSame(0, $this->service()->inviaPromemoriaEventi());
        Notification::assertSentToTimes($prenotazione->account, PromemoriaEventoNotification::class, 1);
        $this->actingAs($this->admin, 'web');
        $esito = app(CheckinBigliettoService::class)->registra(['codice' => $prenotazione->codice], $this->evento->id, $this->admin->id);
        $this->assertSame('evento_annullato', $esito->corpo['code']);
        $esito = app(CheckinTesseraService::class)->registra($this->evento->fresh(), ['socio_id' => $prenotazione->account->socio_id], $this->admin->id, $this->associazione->id);
        $this->assertSame('evento_annullato', $esito->corpo['code']);
        $this->post(route('eventi.presenze.store', $this->evento), ['prenotazioni' => [$prenotazione->id]])->assertSessionHas('error');
        $this->assertNull($prenotazione->fresh()->checkin_at);
        $this->assertSame(0, EventoPartecipante::allTenants()->count());
    }

    public function test_calendari_aggiornati(): void
    {
        $prenotazione = $this->prenota();
        $url = route('pubblico.eventi.ics', [$this->associazione->slug, $this->evento]);
        $this->assertStringContainsString("SEQUENCE:0\r\n", $this->get($url)->getContent());
        $this->evento->update(['descrizione' => 'Non cambia il calendario']);
        $this->assertSame(0, $this->evento->refresh()->revisione);

        $this->rinvia();
        $this->assertStringContainsString("SEQUENCE:1\r\n", $this->get($url)->getContent());
        $this->assertStringNotContainsString('CANCELLED', $this->get($url)->getContent());
        $this->get(route('pubblico.eventi.show', [$this->associazione->slug, $this->evento]))->assertSee('EventRescheduled')->assertSee('10/06/2026 18:00');

        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        foreach ([$this->get($url)->getContent(), $this->get(route('pubblico.calendario.ics', $this->associazione->slug))->getContent()] as $ics) {
            $this->assertStringContainsString("SEQUENCE:2\r\nSTATUS:CANCELLED\r\n", $ics);
            $this->assertStringContainsString('SUMMARY:Annullato: Festa di giugno', $ics);
        }
        // Anche nel calendario personale di chi aveva prenotato, non in quello degli altri
        $voci = fn (Account $a) => app(CalendarioPersonaleService::class)->vociSocio($a->socio, $this->associazione)->filter(fn ($v) => $v->annullata)->count();
        $this->assertSame([1, 0], [$voci($prenotazione->account), $voci($this->account())]);
    }

    public function test_rinvio_con_una_conferma_una_rinuncia_e_un_silenzio(): void
    {
        $this->evento->update(['acconto_percentuale' => 30, 'saldo_giorni_prima' => 5, 'acconto_rimborsabile' => false]);
        $conferma = $this->prenota('stripe', posti: 2);
        $rinuncia = $this->prenota('paypal');
        $silenzio = $this->prenota('stripe');
        $coda = $this->prenota(null);
        $this->rinvia();
        $this->assertSame(['2026-07-15 18:00:00', '2026-06-10 18:00:00', '2026-07-15 22:00:00'], [$this->evento->data_evento->toDateTimeString(), $this->evento->rinviato_dal->toDateTimeString(), $this->evento->data_fine->toDateTimeString()]);
        // Il saldo si sposta con l'evento
        $this->assertSame('2026-07-10', $conferma->pagamenti()->where('tipo', 'saldo')->value('entro')->toDateString());

        // Aprire il link non risponde: lo fanno anche i controlli della posta
        $this->get($this->link($conferma))->assertOk()->assertSee('15/07/2026 18:00')->assertSee('Piove tutto il giorno');
        $this->assertSame(Prenotazione::RINVIO_ATTESA, $conferma->refresh()->rinvio_risposta);
        $this->post($this->link($conferma), ['risposta' => 'conferma'])->assertSessionHas('success');
        $this->assertSame([Prenotazione::RINVIO_CONFERMA, Prenotazione::STATO_ACCONTO_PAGATO], [$conferma->refresh()->rinvio_risposta, $conferma->stato]);

        $this->post($this->link($rinuncia), ['risposta' => 'rinuncia'])->assertSessionHas('success');
        $this->assertSame([Prenotazione::RINVIO_RINUNCIA, Prenotazione::STATO_ANNULLATA], [$rinuncia->refresh()->rinvio_risposta, $rinuncia->stato]);
        // Rimborso anche per l'acconto non rimborsabile, e il posto va al primo in coda
        $this->assertSame(['6.00', $rinuncia->id], [RimborsoPrenotazione::allTenants()->sole()->importo, RimborsoPrenotazione::allTenants()->sole()->prenotazione_id]);
        $this->assertSame(Prenotazione::STATO_IN_ATTESA_PAGAMENTO, $coda->refresh()->stato);
        $this->post($this->link($rinuncia), ['risposta' => 'conferma'])->assertSessionHas('error');
        $this->assertSame(Prenotazione::STATO_ANNULLATA, $rinuncia->refresh()->stato);

        $this->actingAs($this->admin, 'web')->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()
            ->assertSee('Ha confermato la nuova data')->assertSee('Non ha risposto al rinvio')->assertSee('Rimborso € 6,00: da fare');

        // Passato il termine il link non vale più e chi tace resta prenotato
        $linkSilenzio = $this->link($silenzio);
        $this->travelTo('2026-06-02 00:01:00');
        $this->get($linkSilenzio)->assertForbidden();
        $this->post($linkSilenzio, ['risposta' => 'rinuncia'])->assertForbidden();
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $silenzio->refresh()->stato);
    }

    public function test_link_del_rinvio_alterato_vecchio_o_di_un_altra_persona(): void
    {
        [$mia, $altrui] = [$this->prenota(), $this->prenota()];
        $this->rinvia();
        $primo = $this->link($mia);
        $this->post(str_replace($mia->id, $altrui->id, $primo), ['risposta' => 'rinuncia'])->assertForbidden();
        $this->post($primo.'x', ['risposta' => 'rinuncia'])->assertForbidden();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $altrui->refresh()->stato);

        // Un secondo rinvio chiede di nuovo e spegne i link di prima
        $this->post($primo, ['risposta' => 'conferma'])->assertSessionHas('success');
        $this->travel(1)->hours();
        $this->rinvia('2026-08-01 18:00:00', '2026-07-01');
        $this->assertSame(Prenotazione::RINVIO_ATTESA, $mia->refresh()->rinvio_risposta);
        $this->post($primo, ['risposta' => 'rinuncia'])->assertNotFound();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $mia->refresh()->stato);

        // Poi l'evento si annulla: la risposta non serve più
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $this->assertSame(Prenotazione::STATO_ANNULLATA, $mia->refresh()->stato);
        $this->assertSame(2, RimborsoPrenotazione::allTenants()->count());
    }

    public function test_rinuncia_dall_account_oltre_il_termine_normale(): void
    {
        $this->travelTo('2026-06-10 09:00:00');
        $prenotazione = $this->prenota();
        $this->evento->update(['annullamento_entro_ore' => 9999]);
        $dettaglio = route('pubblico.account.prenotazioni.show', [$this->associazione->slug, $prenotazione->id]);
        $this->actingAs($prenotazione->account, 'account')->get($dettaglio)->assertOk()->assertDontSee('Annulla prenotazione');
        $this->rinvia('2026-07-15 18:00:00', '2026-06-20');
        $this->get($dettaglio)->assertOk()->assertSee('Conferma o rinuncia')->assertSee('Annulla prenotazione');
        $this->post(route('pubblico.account.prenotazioni.annulla', [$this->associazione->slug, $prenotazione->id]));
        $this->assertSame([Prenotazione::STATO_ANNULLATA, Prenotazione::RINVIO_RINUNCIA], [$prenotazione->refresh()->stato, $prenotazione->rinvio_risposta]);
        $this->assertSame('Rinuncia dopo il rinvio', $this->rimborsoDi($prenotazione)->motivo);
    }

    public function test_date_del_rinvio_sbagliate(): void
    {
        $this->actingAs($this->admin, 'web');
        $url = route('eventi.cambio.rinvia', $this->evento);
        $this->post($url, ['nuova_data' => '2026-05-01 10:00', 'entro' => '2026-04-01'])->assertSessionHasErrors(['nuova_data', 'entro']);
        $this->post($url, ['nuova_data' => '2026-07-01 10:00', 'entro' => '2026-07-02'])->assertSessionHasErrors('entro');
        $this->post($url, ['nuova_data' => '2026-06-10 18:00', 'entro' => '2026-06-01'])->assertSessionHasErrors('nuova_data');
        $this->post($url, ['nuova_data' => '2026-07-01 10:00', 'nuova_fine' => '2026-07-01 09:00', 'entro' => '2026-06-01'])->assertSessionHasErrors('nuova_fine');
        $this->assertNull($this->evento->refresh()->rinviato_at);

        // Qualcuno è già entrato
        $prenotazione = $this->prenota();
        $prenotazione->forceFill(['checkin_at' => now(), 'posti_entrati' => 1])->saveQuietly();
        $this->post($url, ['nuova_data' => '2026-07-01 10:00', 'entro' => '2026-06-01'])->assertSessionHas('error');
        // E dopo una settimana dalla fine non si tocca più
        $this->travelTo('2026-06-18 10:00:00');
        $this->post(route('eventi.cambio.annulla', $this->evento), ['motivo_annullo' => 'Tardi'])->assertSessionHas('error');
        $this->assertNull($this->evento->refresh()->annullato_at);
    }

    public function test_lezione_annullata_avvisa_gli_iscritti_e_restituisce_gli_ingressi(): void
    {
        $this->attivaAsd($this->associazione);
        $corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => Corso::STATO_ATTIVO]);
        $minore = $this->creaSocio(['email' => null, 'data_nascita' => '2016-01-01', 'tutore_nome' => 'Anna', 'tutore_email' => 'anna@example.com', 'stato' => 'Attivo']);
        $adulto = $this->creaSocio(['email' => 'adulto@example.com', 'data_nascita' => '1990-01-01', 'stato' => 'Attivo']);
        $carnet = collect([$minore, $adulto])->map(fn ($s) => Carnet::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $s->id, 'corso_id' => $corso->id, 'nome' => '10 ingressi', 'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-05-01']));
        [$lezione, $altra] = [$this->nuovoEvento(['prezzo' => 0, 'corso_id' => $corso->id, 'titolo' => 'Judo', 'data_evento' => '2026-05-10 18:00:00', 'data_fine' => null]), $this->nuovoEvento(['prezzo' => 0, 'corso_id' => $corso->id, 'titolo' => 'Judo', 'data_evento' => '2026-05-12 18:00:00', 'data_fine' => null])];
        app(CheckinTesseraService::class)->registraSocio($lezione, $adulto);
        $this->assertSame(9, $carnet[1]->fresh()->ingressi_residui);

        $this->actingAs($this->admin, 'web')->get(route('eventi.cambio.show', $lezione))->assertOk()->assertSee('Vale solo per questa data');
        $this->post(route('eventi.cambio.annulla', $lezione), ['motivo_annullo' => 'Palestra chiusa', 'avvisa' => '1'])->assertSessionHas('success');
        $this->assertSame([10, 10], $carnet->map(fn ($c) => $c->fresh()->ingressi_residui)->all());
        $this->assertEqualsCanonicalizing(['anna@example.com', 'adulto@example.com'], EmailQueue::query()->withoutGlobalScopes()->pluck('to_email')->all());

        // Da qui nessun ingresso si scala, e l'altra lezione resta com'era
        app(CheckinTesseraService::class)->registraSocio($lezione->refresh(), $adulto);
        $this->assertSame(10, $carnet[1]->fresh()->ingressi_residui);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_STORNO)->count());
        $this->assertNull($altra->refresh()->annullato_at);
        $this->get(route('corsi.show', $corso))->assertOk();
    }

    public function test_il_rinvio_tiene_la_durata_e_una_lezione_con_presenze_non_si_rinvia(): void
    {
        $this->attivaAsd($this->associazione);
        $corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => Corso::STATO_ATTIVO]);
        $lezione = $this->nuovoEvento(['prezzo' => 0, 'corso_id' => $corso->id, 'data_evento' => '2026-05-10 18:00:00', 'data_fine' => '2026-05-10 20:00:00']);
        $this->actingAs($this->admin, 'web')->get(route('eventi.cambio.show', $lezione))->assertOk()->assertSee('Ora finisce il 10/05/2026 20:00');
        $rinvia = fn (array $dati) => $this->post(route('eventi.cambio.rinvia', $lezione), $dati + ['nuova_data' => '2026-05-20 17:00', 'entro' => '2026-05-15']);
        $rinvia([])->assertSessionHas('success');
        $this->assertSame(['2026-05-20 17:00:00', '2026-05-20 19:00:00'], [$lezione->refresh()->data_evento->toDateTimeString(), $lezione->data_fine->toDateTimeString()]);
        $rinvia(['nuova_data' => '2026-05-11 18:00', 'nuova_fine' => '2026-05-11 19:00', 'entro' => '2026-05-10'])->assertSessionHas('success');
        $this->assertSame('2026-05-11 19:00:00', $lezione->refresh()->data_fine->toDateTimeString());

        // Entrato con la tessera: nessun biglietto, ma la presenza c'è
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        EventoPartecipante::query()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $lezione->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
        $rinvia([])->assertSessionHas('error');
        $this->assertSame('2026-05-11 18:00:00', $lezione->refresh()->data_evento->toDateTimeString());

        // Per una festa «Confermato» vuol dire che pensa di venire: si rinvia
        EventoPartecipante::query()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
        $this->rinvia();
        $this->assertSame('2026-07-15 22:00:00', $this->evento->data_fine->toDateTimeString());
    }

    public function test_un_evento_annullato_non_conta_fra_le_presenze_e_i_rimborsi_entrano_nella_previsione(): void
    {
        $prenotazione = $this->prenota();
        $socio = $prenotazione->account->socio;
        $altro = $this->nuovoEvento(['titolo' => 'Altra festa']);
        foreach ([$this->evento, $altro] as $evento) {
            EventoPartecipante::query()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
        }
        $prenotazione->forceFill(['checkin_at' => now(), 'posti_entrati' => 1])->saveQuietly();
        $vita = app(VitaSocialeService::class);
        $conta = fn (): array => [$vita->statisticheSocio($socio)['partecipazioni_admin']->count(), $vita->topPartecipanti($this->associazione->id)->count(), (int) app(StoricoTesseramentoService::class)->timeline($socio)->sum('presenze')];
        $this->assertSame([2, 1, 2], $conta());
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $this->assertSame([1, 0, 1], $conta());

        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->evento->refresh()->update(['progetto_id' => $progetto->id]);
        $pdf = view('progetti.report-pdf', ['progetto' => $progetto->load('eventi'), 'associazione' => $this->associazione, 'rendiconto' => app(ProgettoReportService::class)->rendiconto($progetto), 'oreVolontariato' => app(ProgettoReportService::class)->oreVolontariato($progetto), 'partecipantiPerEvento' => collect([$this->evento->id => 1])])->render();
        $this->assertStringContainsString('Festa di giugno (annullato)', $pdf);

        $this->actingAs($this->admin, 'web')->withSession(['associazione_id' => $this->associazione->id]);
        $uscite = fn (): array => array_values(array_filter(app(PrevisioneCassa::class)->calcola(3)['mesi'][0]['voci'], fn (array $v): bool => $v['fonte'] === 'rimborsi_eventi'));
        $this->assertSame([-2000], array_column($uscite(), 'centesimi'));
        $this->segnaFatto($this->rimborsoDi($prenotazione), '2026-05-10')->assertSessionHasNoErrors();
        $this->assertSame([], $uscite());
    }

    public function test_esercizio_chiuso_il_rimborso_va_a_oggi(): void
    {
        $prenotazione = $this->prenota();
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $this->travelTo('2027-02-10 10:00:00');
        Esercizio::query()->create(['associazione_id' => $this->associazione->id, 'dal' => '2026-01-01', 'al' => '2026-12-31', 'chiuso_il' => now(), 'rendiconto' => []]);
        $prima = Movimento::allTenants()->sole()->toArray();

        $this->segnaFatto($this->rimborsoDi($prenotazione), '2026-12-20')->assertSessionHasNoErrors();
        $uscita = Movimento::allTenants()->where('tipo', Movimento::TIPO_USCITA)->sole();
        $this->assertSame('2027-02-10', $uscita->data->toDateString());
        $this->assertStringContainsString('20/12/2026', (string) $uscita->descrizione);
        $this->assertSame('2026-12-20', $this->rimborsoDi($prenotazione)->rimborsato_il->toDateString());
        $this->assertSame($prima, Movimento::allTenants()->where('tipo', Movimento::TIPO_ENTRATA)->sole()->toArray());
    }

    public function test_nella_serie_cambia_solo_la_data_scelta(): void
    {
        $serie = app(SerieEventiService::class);
        $this->actingAs($this->admin, 'web');
        $date = collect($serie->creaSerie(['associazione_id' => $this->associazione->id, 'titolo' => 'Aperitivo', 'data_evento' => '2026-06-01 19:00:00', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO], 'settimanale', now()->parse('2026-06-16')));
        $this->assertCount(3, $date);
        $this->service()->annullaEvento($date[1], 'Pioggia', $this->admin);
        $serie->aggiornaSerie($date[0]->fresh(), ['titolo' => 'Aperitivo sociale']);

        $this->assertSame([false, true, false], $date->map(fn (Evento $e) => $e->refresh()->isAnnullato())->all());
        $this->get(route('eventi.serie.show', $date[0]))->assertOk()->assertSee('Annullato')->assertSee('vale per una data sola');
        $this->get('/eventi')->assertOk()->assertSee('Annullato');
    }

    public function test_permessi_sedi_e_altre_associazioni(): void
    {
        [$roma, $milano] = [Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Roma']), Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Milano'])];
        $this->evento->update(['sede_id' => $roma->id]);
        $prenotazione = $this->prenota();
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $rimborso = $this->rimborsoDi($prenotazione);
        $this->assertSame($roma->id, $rimborso->sede_id);
        $altroEvento = $this->nuovoEvento();

        // Senza permessi, o dell'altra sede
        $nessuno = $this->creaUtenteSenzaPermessi();
        $diMilano = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $diMilano->givePermissionTo(['economia.view', 'economia.create']);
        $diMilano->sedi()->attach($milano->id);
        $this->actingAs($nessuno)->get('/rimborsi-eventi')->assertForbidden();
        $this->post(route('rimborsi-eventi.fatto', $rimborso), ['rimborsato_il' => '2026-05-10', 'metodo' => 'bonifico'])->assertForbidden();
        $this->actingAs($diMilano)->get('/rimborsi-eventi')->assertOk()->assertDontSee($prenotazione->codice);
        $this->post(route('rimborsi-eventi.fatto', $rimborso), ['rimborsato_il' => '2026-05-10', 'metodo' => 'bonifico'])->assertNotFound();

        // Un'altra associazione
        $estranea = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $estranea->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $estranea->id]);
        $this->get('/rimborsi-eventi')->assertOk()->assertDontSee($prenotazione->codice);
        $this->post(route('rimborsi-eventi.fatto', $rimborso), ['rimborsato_il' => '2026-05-10', 'metodo' => 'bonifico'])->assertNotFound();
        $this->post(route('eventi.cambio.annulla', $altroEvento), ['motivo_annullo' => 'No'])->assertNotFound();
        $this->assertSame([RimborsoPrenotazione::DA_FARE, null], [$rimborso->refresh()->stato, $altroEvento->refresh()->annullato_at]);
    }

    public function test_documento_della_ricevuta_dice_che_e_annullata(): void
    {
        $prenotazione = $this->prenota();
        $this->service()->annullaEvento($this->evento, 'Pioggia', $this->admin, false);
        $ricevuta = app(RicevutaService::class)->emettiPerPrenotazione($prenotazione);
        app(DocumentoVerificaService::class)->perRicevuta($ricevuta);
        app(RimborsiPrenotazioni::class)->segnaFatto($this->rimborsoDi($prenotazione), '2026-05-10', 'contanti', null, $this->admin);
        // Riscaricarla non la rimette in vita
        $this->assertSame($ricevuta->id, app(RicevutaService::class)->emettiPerPrenotazione($prenotazione)?->id);
        $this->assertTrue(app(DocumentoVerificaService::class)->perRicevuta($ricevuta)->isAnnullato());
        $this->assertSame(1, DocumentoVerificabile::query()->withoutGlobalScopes()->count());
        $this->actingAs($this->admin, 'web')->get(route('prenotazioni.ricevuta', $prenotazione->id))->assertOk();
    }
}
