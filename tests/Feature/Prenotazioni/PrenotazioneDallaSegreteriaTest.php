<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\FeedbackEvento;
use App\Models\Prenotazione;
use App\Models\Ricevuta;
use App\Models\RimborsoPrenotazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Notifications\EventiVita\FeedbackEventoNotification;
use App\Notifications\Prenotazioni\AccontoPagatoNotification;
use App\Notifications\Prenotazioni\BigliettoPrenotazioneNotification;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Notifications\Prenotazioni\EventoRinviatoNotification;
use App\Notifications\Prenotazioni\InAttesaPagamentoNotification;
use App\Notifications\Prenotazioni\PagamentoScadutoNotification;
use App\Notifications\Prenotazioni\PrenotazioneNotification;
use App\Notifications\Prenotazioni\PromemoriaEventoNotification;
use App\Notifications\Prenotazioni\PromozioneListaAttesaNotification;
use App\Services\EventiVita\CalendarioPersonaleService;
use App\Services\EventiVita\FeedbackEventiService;
use App\Services\EventiVita\VitaSocialeService;
use App\Services\Prenotazioni\BigliettoService;
use App\Services\Prenotazioni\DestinatarioPrenotazione;
use App\Services\Prenotazioni\FoglioAccompagnatore;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Notification as Avviso;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** «Nuova prenotazione» fatta dalla segreteria, anche per chi non ha un account (#404). */
class PrenotazioneDallaSegreteriaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Evento $evento;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00:00');
        $this->configuraTenant();
        Notification::fake();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->pubblicato()->conCapienza(3)->create([
            'associazione_id' => $this->associazione->id, 'titolo' => 'Gita al faro', 'data_evento' => '2027-03-31 09:00:00', 'max_posti_per_prenotazione' => 2, 'prezzo' => 0,
        ]);
        $this->socio = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Neri', 'email' => 'ada@example.com', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1980-05-05', 'telefono' => '333 1234567']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function prenota(?Socio $socio = null, array $altro = []): TestResponse
    {
        return $this->post(route('eventi.prenotazioni.store', $this->evento), $altro + ['socio_id' => ($socio ?? $this->socio)->id, 'posti' => 1]);
    }

    private function sua(?Socio $socio = null): Prenotazione
    {
        return Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $this->evento->id)->delSocio($socio ?? $this->socio)->latest('created_at')->firstOrFail();
    }

    /** @param  class-string<Avviso>  $quale */
    private function inviata(string $quale, string $email = 'ada@example.com'): Avviso
    {
        $trovata = null;
        Notification::assertSentOnDemand($quale, function (Avviso $n, array $canali, AnonymousNotifiable $a) use (&$trovata, $email): bool {
            $trovata = $n;

            return $a->routes['mail'] === $email && $canali === ['mail'];
        });
        $this->assertNotNull($trovata);

        return $trovata;
    }

    private function testo(PrenotazioneNotification $avviso): string
    {
        return (string) $avviso->toMail(Notification::route('mail', 'ada@example.com'))->render();
    }

    public function test_senza_account_si_conferma_e_il_nome_del_socio_compare_ovunque(): void
    {
        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertSee('Nuova prenotazione');
        $this->get(route('eventi.prenotazioni.create', $this->evento))->assertOk()->assertSee('Neri Ada')->assertSee('3 posti liberi')->assertDontSee('name="entro"', false);
        // Più posti di quanti ne può prendere chi prenota dal sito
        $this->prenota(null, ['posti' => 3])->assertRedirect(route('eventi.prenotazioni.index', $this->evento))->assertSessionHas('success');

        $prenotazione = $this->sua();
        $this->assertSame([null, $this->socio->id, Prenotazione::STATO_CONFERMATA, 3, null], [$prenotazione->account_id, $prenotazione->socio_tutelato_id, $prenotazione->stato, $prenotazione->posti, $prenotazione->scadenza_pagamento_at]);
        $testo = $this->testo($this->inviata(ConfermataNotification::class));
        $this->assertStringContainsString('Ciao Ada', $testo);
        // Senza un account il pulsante porterebbe a una pagina dove non può entrare
        $this->assertStringNotContainsString('/prenotazioni/'.$prenotazione->id, $testo);

        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertSee('Neri Ada')->assertSee('Senza account, prenotato dalla segreteria');
        $this->assertStringContainsString('Neri;Ada;ada@example.com', $this->get(route('eventi.prenotazioni.export', $this->evento))->streamedContent());
        $this->assertStringStartsWith('%PDF', app(BigliettoService::class)->pdfBinary($prenotazione));
        $this->get(route('ricerca-globale', ['q' => $prenotazione->codice]))->assertOk()->assertJsonPath('gruppi.0.risultati.0.sottotitolo', 'Gita al faro — Ada Neri');
        $this->post(route('eventi.prenotazioni.reinvia', [$this->evento, $prenotazione->id]))->assertSessionHas('success', "Biglietto {$prenotazione->codice} reinviato a ada@example.com.");
        $this->inviata(BigliettoPrenotazioneNotification::class);
    }

    public function test_acconto_con_il_termine_scelto_dalla_segreteria_poi_saldo(): void
    {
        $this->evento->update(['prezzo' => 50, 'acconto_percentuale' => 30, 'saldo_giorni_prima' => 10]);
        $this->get(route('eventi.prenotazioni.create', $this->evento))->assertOk()->assertSee('Acconto da pagare entro il')->assertSee('value="2027-03-08"', false)->assertSee('max="2027-03-21"', false);
        $this->prenota(null, ['entro' => '2027-03-22'])->assertSessionHasErrors('entro');
        $this->prenota(null, ['entro' => '2027-02-28'])->assertSessionHasErrors('entro');
        $this->prenota(null, ['entro' => '2027-03-12'])->assertSessionHasNoErrors();

        $prenotazione = $this->sua();
        $this->assertSame([Prenotazione::STATO_IN_ATTESA_PAGAMENTO, '2027-03-12 22:59:59', 15.0], [$prenotazione->stato, $prenotazione->scadenza_pagamento_at->toDateTimeString(), $prenotazione->importoDovuto()]);
        $testo = $this->testo($this->inviata(InAttesaPagamentoNotification::class));
        $this->assertStringContainsString('rivolgiti alla segreteria', $testo);
        $this->assertStringNotContainsString('/paga', $testo);
        $this->get(route('scadenzario.index', ['tipo' => 'saldo']))->assertOk()->assertSee('Acconto di Ada Neri');
        // Salvato è un istante UTC: chi legge vede la mezzanotte italiana del giorno scelto
        $this->assertStringContainsString('fino alle 23:59 del 12/03/2027', $testo);
        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertSee('entro 12/03/2027 23:59');
        $this->get(route('soci.show', $this->socio))->assertOk()->assertSee('entro il 12/03/2027');

        // Molto più dei 30 minuti del sito, ma non oltre il giorno scelto
        $this->travelTo('2027-03-12 20:00:00');
        $this->assertSame(0, app(PrenotazioneService::class)->scadiPagamenti());
        $this->actingAs($this->admin)->post(route('eventi.prenotazioni.conferma-pagamento', [$this->evento, $prenotazione->id]))->assertSessionHas('success');
        $this->assertSame(Prenotazione::STATO_ACCONTO_PAGATO, $prenotazione->refresh()->stato);
        $this->assertStringContainsString('rivolgiti alla segreteria', $this->testo($this->inviata(AccontoPagatoNotification::class)));
        $this->post(route('eventi.prenotazioni.conferma-pagamento', [$this->evento, $prenotazione->id]))->assertSessionHas('success');
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $prenotazione->refresh()->stato);

        $acconto = $prenotazione->pagamenti()->firstOrFail();
        $this->get(route('prenotazioni.ricevuta', [$prenotazione->id, 'pagamento' => $acconto->id]))->assertOk();
        $this->assertSame([$this->socio->id, 'Neri'], [Ricevuta::query()->sole()->socio_id, Ricevuta::query()->sole()->intestatario_cognome]);
    }

    public function test_non_pagata_entro_il_giorno_scelto_i_posti_si_liberano(): void
    {
        $this->evento->update(['prezzo' => 20]);
        $this->prenota()->assertSessionHasNoErrors();
        // Senza una data scritta vale quella proposta
        $this->assertSame('2027-03-08', $this->sua()->scadenza_pagamento_at->toDateString());
        $this->travelTo('2027-03-09 00:01:00');
        $this->assertSame(1, app(PrenotazioneService::class)->scadiPagamenti());
        $this->assertSame(Prenotazione::STATO_SCADUTA, $this->sua()->stato);
        $this->inviata(PagamentoScadutoNotification::class);
        // Si può rifare
        $this->actingAs($this->admin);
        $this->prenota()->assertSessionHasNoErrors();
        $this->assertSame(2, Prenotazione::query()->count());
    }

    public function test_il_termine_e_la_mezzanotte_italiana_anche_con_l_ora_legale(): void
    {
        $this->evento->update(['prezzo' => 20, 'data_evento' => '2027-04-30 09:00:00']);
        $this->assertStringContainsString('entro il 10/04/2027', (string) $this->prenota(null, ['entro' => '2027-04-10'])->assertSessionHasNoErrors()->getSession()->get('success'));
        $this->assertSame(['2027-04-10 21:59:59', '10/04/2027 23:59'], [$this->sua()->scadenza_pagamento_at->toDateTimeString(), $this->sua()->pagareEntro()?->format('d/m/Y H:i')]);
        $this->assertNull((new Prenotazione)->pagareEntro());
        $this->travelTo('2027-04-10 22:01:00');
        $this->assertSame(1, app(PrenotazioneService::class)->scadiPagamenti());
    }

    public function test_chi_non_ha_un_account_ha_il_nome_nei_rimborsi_e_nella_previsione_di_cassa(): void
    {
        $this->evento->update(['prezzo' => 50, 'acconto_percentuale' => 30, 'saldo_giorni_prima' => 10]);
        $this->prenota()->assertSessionHasNoErrors();
        $this->post(route('eventi.prenotazioni.conferma-pagamento', [$this->evento, $this->sua()->id]))->assertSessionHas('success');
        $voci = collect($this->get(route('previsione-cassa.index'))->assertOk()->viewData('previsione')['mesi'])->flatMap(fn (array $mese): array => $mese['voci']);
        $this->assertContains('Gita al faro, Ada Neri', $voci->pluck('descrizione')->all());
        RimborsoPrenotazione::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'prenotazione_id' => $this->sua()->id, 'versamento_id' => $this->sua()->id, 'importo' => 15, 'motivo' => 'Evento annullato']);
        $this->get(route('rimborsi-eventi.index'))->assertOk()->assertSee('Ada Neri')->assertDontSee('Account eliminato')->assertDontSee('Per Neri');
        $this->socio->delete();
        $this->get(route('rimborsi-eventi.index'))->assertOk()->assertSee('Socio eliminato o di un')->assertDontSee('Account eliminato');
    }

    public function test_foglio_dell_accompagnatore_e_vita_sociale(): void
    {
        $this->prenota()->assertSessionHasNoErrors();
        $foglio = fn (bool $datiSoci): ?string => app(FoglioAccompagnatore::class)->per($this->evento, $datiSoci)['confermati'][0]['telefono'];
        // Il telefono viene dalla scheda, solo per chi può vedere i soci
        $this->assertSame(['333 1234567', null], [$foglio(true), $foglio(false)]);
        $this->get(route('soci.show', $this->socio))->assertOk()->assertSee('prenotazioni fatte dalla segreteria')->assertSee('Gita al faro')->assertDontSee('non sono tracciabili');
    }

    public function test_con_un_account_suo_o_del_tutore_e_come_se_avesse_prenotato_da_se(): void
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->prenota()->assertSessionHasNoErrors();
        $this->assertSame([$account->id, null], [$this->sua()->account_id, $this->sua()->socio_tutelato_id]);
        Notification::assertSentTo($account, ConfermataNotification::class);

        $figlia = $this->creaSocio(['nome' => 'Sara', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '2018-01-01', 'email' => null]);
        Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $figlia->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $this->prenota($figlia)->assertSessionHasNoErrors();
        $this->assertSame([$account->id, $figlia->id], [$this->sua($figlia)->account_id, $this->sua($figlia)->socio_tutelato_id]);

        // Un account spento non conta: si scrive alla scheda
        $account->update(['attivo' => false]);
        $altro = $this->creaSocio(['email' => 'altro@example.com', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1970-01-01']);
        Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $altro->id, 'attivo' => false]);
        $this->prenota($altro)->assertSessionHasNoErrors();
        $this->assertNull($this->sua($altro)->account_id);
        $this->inviata(ConfermataNotification::class, 'altro@example.com');
    }

    public function test_minorenne_senza_email_si_scrive_al_tutore_e_senza_indirizzo_lo_si_dice(): void
    {
        $figlio = $this->creaSocio(['nome' => 'Leo', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '2018-01-01', 'email' => null, 'tutore_email' => 'tutore@example.com']);
        $this->prenota($figlio)->assertSessionHasNoErrors();
        $this->inviata(ConfermataNotification::class, 'tutore@example.com');

        $muto = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1970-01-01', 'email' => null]);
        $this->assertStringContainsString('avvisalo tu', (string) $this->prenota($muto)->assertSessionHasNoErrors()->getSession()->get('success'));
        $this->post(route('eventi.prenotazioni.reinvia', [$this->evento, $this->sua($muto)->id]))->assertSessionHas('error', 'Chi ha prenotato non è raggiungibile via email.');
        $this->assertNull($this->sua($muto)->getEmailPagatore());
        $this->assertSame('tutore@example.com', $this->sua($figlio)->getEmailPagatore());
    }

    public function test_a_iscrizioni_chiuse_e_senza_passare_dall_approvazione(): void
    {
        $this->evento->update(['iscrizioni_aperte' => false, 'richiede_approvazione' => true]);
        $this->prenota()->assertSessionHasNoErrors();
        $this->assertSame([Prenotazione::STATO_CONFERMATA, $this->admin->id], [$this->sua()->stato, $this->sua()->approvata_da]);
    }

    public function test_quando_non_si_puo(): void
    {
        $this->prenota()->assertSessionHasNoErrors();
        $this->prenota()->assertSessionHas('error', 'Questo socio ha già una prenotazione attiva per questo evento.');
        $this->prenota($this->creaSocio(['stato' => Socio::STATO_TRASFERITO]))->assertSessionHasErrors('socio_id');
        $this->prenota(Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]))->assertSessionHasErrors('socio_id');
        $sospeso = $this->creaSocio(['stato' => Socio::STATO_SOSPESO]);
        $this->evento->update(['solo_soci' => true]);
        $this->prenota($sospeso)->assertSessionHas('error', 'Questo evento è riservato ai soci attivi.');
        $this->evento->update(['solo_soci' => false, 'lista_attesa_attiva' => false]);
        $this->prenota($sospeso, ['posti' => 3])->assertSessionHas('error', 'I posti per questo evento sono esauriti.');
        $this->prenota($sospeso, ['posti' => 51])->assertSessionHasErrors('posti');

        foreach ([['stato_pubblicazione' => Evento::STATO_BOZZA], ['stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'annullato_at' => now()], ['annullato_at' => null, 'data_evento' => '2027-02-28 10:00:00']] as $stato) {
            $this->evento->forceFill($stato)->save();
            $this->get(route('eventi.prenotazioni.create', $this->evento))->assertRedirect(route('eventi.prenotazioni.index', $this->evento))->assertSessionHas('error');
        }
        $this->evento->forceFill(['stato_pubblicazione' => Evento::STATO_BOZZA, 'data_evento' => '2027-03-31 09:00:00'])->save();
        $this->prenota($sospeso)->assertSessionHas('error');
        $this->assertSame(1, Prenotazione::query()->count());

        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->get(route('eventi.prenotazioni.create', $this->evento))->assertForbidden();
        $this->prenota($sospeso)->assertForbidden();
    }

    public function test_dalla_lista_d_attesa_vale_il_termine_scelto(): void
    {
        $this->evento->update(['prezzo' => 20, 'lista_attesa_attiva' => true]);
        $primo = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1970-01-01']);
        $this->prenota($primo, ['posti' => 3])->assertSessionHasNoErrors();
        $this->prenota(null, ['entro' => '2027-03-20'])->assertSessionHasNoErrors();
        $this->assertSame(Prenotazione::STATO_LISTA_ATTESA, $this->sua()->stato);

        $this->post(route('eventi.prenotazioni.annulla', [$this->evento, $this->sua($primo)->id]))->assertSessionHas('success');
        $this->assertSame([Prenotazione::STATO_IN_ATTESA_PAGAMENTO, '2027-03-20'], [$this->sua()->stato, $this->sua()->scadenza_pagamento_at->toDateString()]);
        $testo = $this->testo($this->inviata(PromozioneListaAttesaNotification::class));
        $this->assertStringContainsString('entro il 20/03/2027 23:59', $testo);
        $this->assertStringNotContainsString('24 ore', $testo);
    }

    public function test_dati_del_primo_posto_dalla_scheda_senza_dichiarare_la_presa_visione(): void
    {
        $this->socio->update(['codice_fiscale' => 'NREDAA80E45H501T']);
        $this->evento->update(['dati_partecipanti' => ['raccogli' => true, 'codice_fiscale' => true, 'data_nascita' => true, 'telefono' => true, 'presa_visione' => 'Ho letto il programma']]);
        $this->assertStringContainsString('Dati dei partecipanti', (string) $this->prenota(null, ['posti' => 2])->assertSessionHasNoErrors()->getSession()->get('success'));

        $prenotazione = $this->sua();
        $primo = $prenotazione->partecipanti()->sole();
        $this->assertSame(['Ada', 'Neri', 'NREDAA80E45H501T', '1980-05-05'], [$primo->nome, $primo->cognome, $primo->codice_fiscale, $primo->data_nascita->toDateString()]);
        $this->assertSame(['333 1234567', null], [$prenotazione->telefono, $prenotazione->presa_visione]);
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee('Neri');
    }

    public function test_tariffe_ed_extra(): void
    {
        $dati = ['associazione_id' => $this->associazione->id];
        $adulti = $this->evento->tariffe()->create($dati + ['nome' => 'Adulti', 'prezzo' => 10]);
        $soci = $this->evento->tariffe()->create($dati + ['nome' => 'Soci', 'prezzo' => 5, 'riservata_soci' => true]);
        $this->get(route('eventi.prenotazioni.create', $this->evento))->assertOk()->assertSee('Adulti')->assertDontSee('name="posti"', false);
        $this->prenota(null, ['tariffe' => []])->assertSessionHas('error', 'Scegli almeno un posto fra le tariffe.');
        $this->prenota($this->creaSocio(['stato' => Socio::STATO_SOSPESO]), ['tariffe' => [$soci->id => 1]])->assertSessionHas('error', 'La tariffa «Soci» è riservata ai soci.');
        $this->prenota(null, ['tariffe' => [$adulti->id => 1, $soci->id => 1]])->assertSessionHasNoErrors();
        $this->assertSame(['15.00', 2], [$this->sua()->importo_totale, $this->sua()->posti]);
    }

    public function test_rinvio_promemoria_e_feedback_arrivano_al_socio(): void
    {
        $this->prenota()->assertSessionHasNoErrors();
        $this->post(route('eventi.cambio.rinvia', $this->evento), ['nuova_data' => '2027-04-10 09:00:00', 'entro' => '2027-03-20', 'messaggio' => 'Mareggiata', 'avvisa' => '1'])->assertSessionHasNoErrors();
        $url = $this->inviata(EventoRinviatoNotification::class)->toMail(Notification::route('mail', 'ada@example.com'))->actionUrl;
        $this->get($url)->assertOk();
        $this->post($url, ['risposta' => Prenotazione::RINVIO_CONFERMA])->assertSessionHas('success');
        $this->assertSame(Prenotazione::RINVIO_CONFERMA, $this->sua()->rinvio_risposta);

        $this->travelTo('2027-04-08 20:00:00');
        $this->assertSame(1, app(PrenotazioneService::class)->inviaPromemoriaEventi());
        $this->inviata(PromemoriaEventoNotification::class);

        $this->sua()->forceFill(['checkin_at' => '2027-04-10 09:00:00', 'posti_entrati' => 1])->save();
        $this->evento->refresh();
        $this->travelTo('2027-04-11 10:00:00');
        $this->assertSame(1, app(FeedbackEventiService::class)->inviaRichieste());
        $this->assertStringContainsString('Ciao Ada', (string) $this->inviata(FeedbackEventoNotification::class)->toMail(Notification::route('mail', 'ada@example.com'))->render());
        $this->assertSame(1, FeedbackEvento::query()->withoutGlobalScopes()->count());
    }

    public function test_dal_link_del_rinvio_puo_anche_rinunciare_ma_solo_li(): void
    {
        $this->prenota()->assertSessionHasNoErrors();
        try {
            app(PrenotazioneService::class)->annulla($this->sua(), null);
            $this->fail('Senza un rinvio nessuno annulla senza dire chi è');
        } catch (\RuntimeException) {
            $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->sua()->stato);
        }
        $this->post(route('eventi.cambio.rinvia', $this->evento), ['nuova_data' => '2027-04-10 09:00:00', 'entro' => '2027-03-20', 'messaggio' => 'Mareggiata', 'avvisa' => '1'])->assertSessionHasNoErrors();
        $url = $this->inviata(EventoRinviatoNotification::class)->toMail(Notification::route('mail', 'ada@example.com'))->actionUrl;
        $this->post($url, ['risposta' => Prenotazione::RINVIO_RINUNCIA])->assertSessionHas('success');
        $this->assertSame([Prenotazione::STATO_ANNULLATA, Prenotazione::RINVIO_RINUNCIA], [$this->sua()->stato, $this->sua()->rinvio_risposta]);
    }

    public function test_a_chi_ha_perso_la_tutela_non_si_scrive_piu(): void
    {
        $figlio = $this->creaSocio(['nome' => 'Leo', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '2018-01-01', 'email' => null, 'tutore_email' => 'ex@example.com']);
        $this->prenota($figlio)->assertSessionHasNoErrors();
        $prenotazione = $this->sua($figlio);
        $avviso = $this->inviata(ConfermataNotification::class, 'ex@example.com');
        $this->assertTrue($avviso->shouldSend(Notification::route('mail', 'ex@example.com')));
        $this->post(route('eventi.cambio.rinvia', $this->evento), ['nuova_data' => '2027-04-10 09:00:00', 'entro' => '2027-03-20', 'messaggio' => 'Mareggiata', 'avvisa' => '1'])->assertSessionHasNoErrors();
        $url = $this->inviata(EventoRinviatoNotification::class, 'ex@example.com')->toMail(Notification::route('mail', 'ex@example.com'))->actionUrl;

        // La scheda passa a un altro tutore: il link vecchio non è il suo
        $this->get($url)->assertOk();
        $figlio->update(['tutore_email' => 'nuovo@example.com']);
        $this->get($url)->assertNotFound();
        $this->assertFalse($avviso->shouldSend(Notification::route('mail', 'ex@example.com')));
        $figlio->update(['tutore_email' => 'ex@example.com']);
        $this->get($url)->assertOk();

        $ex = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'ex@example.com']);
        Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $ex->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now(), 'revocata_at' => now()]);
        $this->assertNull(DestinatarioPrenotazione::di($prenotazione->fresh()));
        // Né un messaggio rimasto in coda né il link già ricevuto
        $this->assertFalse($avviso->shouldSend(Notification::route('mail', 'ex@example.com')));
        $this->get($url)->assertNotFound();
        $this->post($url, ['risposta' => Prenotazione::RINVIO_RINUNCIA])->assertNotFound();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $prenotazione->fresh()->stato);
    }

    public function test_il_link_del_rinvio_nell_area_personale_vale_per_chi_la_guarda(): void
    {
        $figlio = $this->creaSocio(['nome' => 'Leo', 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '2018-01-01', 'email' => null, 'tutore_email' => 'scheda@example.com']);
        $this->prenota($figlio)->assertSessionHasNoErrors();
        $this->post(route('eventi.cambio.rinvia', $this->evento), ['nuova_data' => '2027-04-10 09:00:00', 'entro' => '2027-03-20', 'messaggio' => 'Mareggiata', 'avvisa' => '1'])->assertSessionHasNoErrors();
        // Il tutore apre un account dopo la prenotazione, con un'altra email
        $tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'tutore@example.com']);
        $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $pagina = $this->actingAs($tutore, 'account')->get(route('pubblico.account.prenotazioni.show', ['associazione' => $this->associazione->slug, 'prenotazione' => $this->sua($figlio)->id]))->assertOk();
        $url = (string) $pagina->viewData('urlRinvio');
        $this->get($url)->assertOk();

        // Tolta la tutela, il link copiato prima non serve più
        $tutela->update(['revocata_at' => now()]);
        $this->get($url)->assertNotFound();
        $this->post($url, ['risposta' => Prenotazione::RINVIO_RINUNCIA])->assertNotFound();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $this->sua($figlio)->stato);
    }

    public function test_l_email_della_scheda_la_vede_solo_chi_vede_i_soci(): void
    {
        $this->evento->update(['dati_partecipanti' => ['raccogli' => true]]);
        $this->prenota()->assertSessionHasNoErrors();
        $pagine = [route('eventi.prenotazioni.export', $this->evento), route('eventi.dati-partecipanti.export', $this->evento)];
        foreach ($pagine as $pagina) {
            $this->assertStringContainsString('ada@example.com', $this->get($pagina)->assertOk()->streamedContent());
        }
        $soloEventi = $this->creaUtenteSenzaPermessi();
        $soloEventi->givePermissionTo('eventi.view', 'eventi.update');
        $this->actingAs($soloEventi);
        foreach ($pagine as $pagina) {
            $csv = $this->get($pagina)->assertOk()->streamedContent();
            $this->assertStringContainsString('Neri', $csv);
            $this->assertStringNotContainsString('ada@example.com', $csv);
        }
        $this->get(route('eventi.prenotazioni.index', $this->evento))->assertOk()->assertDontSee('Nuova prenotazione')->assertDontSee('ada@example.com');
        $this->prenota($this->socio)->assertForbidden();
    }

    public function test_scheda_calendario_presenze_e_dati_personali(): void
    {
        $this->prenota()->assertSessionHasNoErrors();
        $altro = $this->creaSocio(['stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1970-01-01']);
        $vita = app(VitaSocialeService::class);
        // Di chi non ha un account si contano le sue, non quelle di tutti gli altri senza account
        $this->assertSame([1, 0], [$vita->statisticheSocio($this->socio)['prenotazioni_totali'], $vita->statisticheSocio($altro)['prenotazioni_totali']]);
        $calendario = fn (Socio $s): int => app(CalendarioPersonaleService::class)->vociSocio($s, $this->associazione)->count();
        $this->assertSame([1, 0], [$calendario($this->socio), $calendario($altro)]);
        $this->get(route('eventi.presenze.index', $this->evento))->assertOk()->assertSee('Ada Neri');

        $this->assertSame('Gita al faro', app(DatiPersonali::class)->socio($this->socio)['prenotazioni_eventi'][0]['evento']);
        $this->assertSame([], app(DatiPersonali::class)->socio($altro)['prenotazioni_eventi']);

        // Se poi apre un account la ritrova lì
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->assertTrue($account->prenotazioniVisibili()->whereKey($this->sua()->id)->exists());
        $this->assertTrue($account->can('annulla', $this->sua()));
    }
}
