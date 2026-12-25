<?php

namespace Tests\Feature\Dashboard;

use App\Models\Associazione;
use App\Models\Conto;
use App\Models\Evento;
use App\Models\PreferenzaRiepilogo;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RaccoltaFondi;
use App\Models\RichiestaIscrizione;
use App\Models\Scadenza;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\Utente;
use App\Notifications\Operativita\RiepilogoSettimanaleNotification;
use App\Services\Dashboard\RiepilogoSettimanale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Riepilogo settimanale: chi lo riceve, cosa ci trova e quante volte parte.
 */
class RiepilogoSettimanaleTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Un lunedì
        $this->travelTo('2026-11-09 07:20:00');
        $this->configuraTenant();
        Notification::fake();
    }

    private function staff(string $ruolo): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->assignRole($ruolo);

        return $utente->fresh();
    }

    private function accendi(Utente $utente, int $giorno = 1, ?Associazione $associazione = null): PreferenzaRiepilogo
    {
        return PreferenzaRiepilogo::query()->create(['associazione_id' => ($associazione ?? $this->associazione)->id, 'utente_id' => $utente->id, 'giorno' => $giorno]);
    }

    private function scaduta(?Socio $socio = null, float $importo = 30): Quota
    {
        return $this->creaQuota($socio ?? $this->creaSocio(), ['importo' => $importo, 'data_scadenza' => '2026-10-01']);
    }

    private function gira(): void
    {
        $this->artisan('riepilogo:settimanale')->assertSuccessful();
    }

    /** @return array<string, string> titolo => testo */
    private function righe(Utente $utente, ?Associazione $associazione = null): array
    {
        return array_column(app(RiepilogoSettimanale::class)->calcola($utente->fresh(), $associazione ?? $this->associazione), 'testo', 'titolo');
    }

    private function riempi(): void
    {
        $this->associazione->iscrizioni()->aggiorna(['giorni_decisione' => 60]);
        $socio = $this->creaSocio(['cognome' => 'Riservatissimo']);
        $this->scaduta($socio);
        $this->creaQuota($socio, ['importo' => 50, 'data_scadenza' => '2026-11-05', 'data_pagamento' => '2026-11-06']);
        $this->creaQuota($socio, ['importo' => 70, 'data_scadenza' => '2026-10-05', 'data_pagamento' => '2026-10-06']);
        $richiesta = RichiestaIscrizione::query()->create(['associazione_id' => $this->associazione->id, 'stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'dati_form' => ['nome' => 'Ada', 'cognome' => 'Riservatissimo']]);
        $richiesta->forceFill(['created_at' => '2026-10-01 10:00:00'])->save();
        Scadenza::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Chiamare Riservatissimo', 'data_scadenza' => '2026-11-15', 'tipo_scadenza' => 'Altro', 'stato' => Scadenza::STATO_ATTIVA]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa d\'autunno', 'data_evento' => '2026-11-14 18:00:00']);
        Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'posti' => 3, 'stato' => Prenotazione::STATO_CONFERMATA]);
        Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-11-12', 'posti' => 2, 'stato' => Turno::STATO_APERTO]);
        Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-12-12', 'posti' => 2, 'stato' => Turno::STATO_APERTO]);
        $this->creaSocio()->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->save();
        Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cassa sede', 'tipo' => Conto::CASSA, 'saldo_iniziale' => 120, 'saldo_dal' => '2026-01-01']);
    }

    public function test_ognuno_riceve_solo_cio_che_puo_vedere(): void
    {
        $this->riempi();

        $admin = $this->righe($this->admin);
        $this->assertSame('1 in attesa. Per decidere sulla prima restano 21 giorni', $admin['Domande di iscrizione']);
        $this->assertSame('1, per € 50,00', $admin['Quote incassate negli ultimi 7 giorni']);
        $this->assertSame('1, per € 30,00', $admin['Quote scadute e non pagate']);
        $this->assertSame('1 in tutto: scadenza 1', $admin['Scadenze dei prossimi 14 giorni']);
        $this->assertSame('Festa d\'autunno il 14/11, 3 posti prenotati', $admin['Eventi dei prossimi 14 giorni']);
        $this->assertSame('1 con posti liberi. Il primo è il 12/11', $admin['Turni scoperti dei prossimi 14 giorni']);
        $this->assertSame('1 socio non riceve le email', $admin['Indirizzi email da correggere']);
        $this->assertSame('Cassa sede € 120,00', $admin['Saldi di oggi']);
        $this->assertStringNotContainsString('Riservatissimo', implode(' ', $admin));

        $tesoriere = $this->righe($this->staff('tesoriere'));
        $this->assertArrayHasKey('Saldi di oggi', $tesoriere);
        $this->assertArrayNotHasKey('Turni scoperti dei prossimi 14 giorni', $tesoriere);
        $this->assertArrayNotHasKey('Indirizzi email da correggere', $tesoriere);
        $segretario = $this->righe($this->staff('segretario'));
        $this->assertArrayNotHasKey('Saldi di oggi', $segretario);
        $this->assertArrayHasKey('Turni scoperti dei prossimi 14 giorni', $segretario);
        // Senza quote.view nessun importo delle quote
        $volontario = $this->righe($this->staff('volontario'));
        $this->assertArrayNotHasKey('Quote scadute e non pagate', $volontario);
        $this->assertStringNotContainsString('€', implode(' ', $volontario));
        $this->assertSame([], $this->righe($this->creaUtenteSenzaPermessi()));
        // Calcolare per un altro non lascia collegato nessuno
        $this->assertGuest('web');
    }

    public function test_evento_annullato_e_i_suoi_turni_non_compaiono(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'data_evento' => '2026-11-14 18:00:00']);
        Turno::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'data' => '2026-11-14', 'posti' => 2, 'stato' => Turno::STATO_APERTO]);
        $prima = $this->righe($this->admin);
        $this->assertArrayHasKey('Eventi dei prossimi 14 giorni', $prima);
        $this->assertArrayHasKey('Turni scoperti dei prossimi 14 giorni', $prima);

        $evento->forceFill(['annullato_at' => now()])->save();

        $dopo = $this->righe($this->admin);
        $this->assertArrayNotHasKey('Eventi dei prossimi 14 giorni', $dopo);
        $this->assertArrayNotHasKey('Turni scoperti dei prossimi 14 giorni', $dopo);
    }

    public function test_responsabile_di_sede_vede_solo_la_sua(): void
    {
        [$nord, $sud] = array_map(fn (string $nome) => Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome]), ['Nord', 'Sud']);
        $this->scaduta($this->creaSocio(['sede_id' => $nord->id]), 10);
        $this->scaduta($this->creaSocio(['sede_id' => $sud->id]), 200);
        $responsabile = $this->staff('responsabile_sede');
        $responsabile->assegnaSedi([$nord->id]);

        $this->assertSame('1, per € 10,00', $this->righe($responsabile)['Quote scadute e non pagate']);
        $this->assertSame('2, per € 210,00', $this->righe($this->admin)['Quote scadute e non pagate']);
    }

    public function test_la_domenica_saltata_si_recupera_il_lunedi(): void
    {
        $this->scaduta();
        $preferenza = $this->accendi($this->admin, 7);
        // Acceso di lunedì: si aspetta la domenica
        $this->gira();
        Notification::assertNothingSent();
        $this->travelTo('2026-11-15 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 1);

        // Domenica 22 il cron non gira: parte lunedì 23, una volta sola
        $this->travelTo('2026-11-23 07:20:00');
        $this->gira();
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 2);
        $this->travelTo('2026-11-24 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 2);
        // E la domenica dopo quella nuova
        $this->travelTo('2026-11-29 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 3);

        // Martedì perso per tutta la settimana: il lunedì non se ne mandano due di fila
        $preferenza->refresh()->update(['giorno' => 2, 'settimana' => 202648]);
        $this->travelTo('2026-12-07 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 3);
    }

    public function test_spento_e_riacceso_arriva_nel_giorno_scelto(): void
    {
        $this->scaduta();
        $this->accendi($this->admin, 7);
        $this->travelTo('2026-11-15 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 1);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->travelTo('2026-11-18 10:00:00');
        $this->put(route('profile.riepilogo'), ['giorno' => ''])->assertSessionHasNoErrors();
        $this->travelTo('2026-11-23 10:00:00');
        $this->put(route('profile.riepilogo'), ['giorno' => 7])->assertSessionHasNoErrors();

        // Non il martedì, come se la domenica 22 si fosse persa
        $this->travelTo('2026-11-24 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 1);
        $this->travelTo('2026-11-29 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 2);
    }

    public function test_le_scadenze_del_quattordicesimo_giorno_ci_sono_come_nella_pagina(): void
    {
        $raccolta = RaccoltaFondi::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Raccolta di primavera', 'dal' => '2025-05-01', 'al' => '2025-05-02']);
        $this->assertSame('2026-06-29', $raccolta->depositoEntro()->toDateString());

        $this->travelTo('2026-06-14 07:20:00');
        $this->assertArrayNotHasKey('Scadenze dei prossimi 14 giorni', $this->righe($this->admin));
        $this->travelTo('2026-06-15 07:20:00');
        $this->assertSame('1 in tutto: raccolta fondi 1', $this->righe($this->admin)['Scadenze dei prossimi 14 giorni']);
    }

    public function test_una_sola_email_a_settimana_nel_giorno_scelto(): void
    {
        $this->scaduta();
        $this->accendi($this->admin, 3);
        $this->gira();
        Notification::assertNothingSent();

        $this->travelTo('2026-11-11 07:20:00');
        $this->gira();
        $this->gira();
        $this->travelTo('2026-11-12 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 1);

        // La settimana dopo il mercoledì il cron non gira: parte il giovedì
        $this->travelTo('2026-11-19 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 2);
    }

    public function test_senza_novita_nessuna_email(): void
    {
        Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cassa', 'tipo' => Conto::CASSA, 'saldo_iniziale' => 120, 'saldo_dal' => '2026-01-01']);
        $this->accendi($this->admin);
        $this->gira();
        // Ciò che arriva in settimana aspetta il riepilogo dopo
        $this->scaduta();
        $this->travelTo('2026-11-10 07:20:00');
        $this->gira();
        Notification::assertNothingSent();
    }

    public function test_spento_disattivato_o_senza_accesso_non_riceve(): void
    {
        $this->scaduta();
        $altra = Associazione::factory()->create();
        $spento = $this->staff('presidente');
        $disattivato = $this->staff('presidente');
        $spostato = $this->staff('presidente');
        $mai = $this->staff('presidente');
        $scaduto = $this->staff('presidente');
        PreferenzaRiepilogo::query()->create(['associazione_id' => $this->associazione->id, 'utente_id' => $spento->id, 'giorno' => null]);
        $this->accendi($disattivato);
        $this->accendi($spostato);
        $disattivato->update(['attivo' => false]);
        $this->accendi($scaduto);
        DB::table('utenti')->where('id', $scaduto->id)->update(['ruolo' => Utente::RUOLO_OPERATORE, 'accesso_fino_al' => now('Europe/Rome')->subDay()->toDateString()]);
        $spostato->update(['associazione_id' => $altra->id]);
        $this->gira();
        Notification::assertNothingSentTo([$spento, $disattivato, $spostato, $mai, $scaduto]);

        $this->accendi($this->admin);
        $this->associazione->update(['attiva' => false]);
        $this->gira();
        Notification::assertNothingSent();
    }

    public function test_super_admin_una_email_per_ogni_associazione_scelta(): void
    {
        $altra = Associazione::factory()->create();
        $terza = Associazione::factory()->create();
        $this->scaduta(importo: 10);
        foreach ([[$altra, 20], [$terza, 40]] as [$associazione, $importo]) {
            $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);
            Quota::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $associazione->id, 'importo' => $importo, 'data_pagamento' => null, 'data_scadenza' => '2026-10-01']);
        }
        $super = Utente::factory()->superAdmin()->create();
        $this->accendi($super);
        $this->accendi($super, associazione: $altra);
        $this->gira();

        $importi = Notification::sent($super, RiepilogoSettimanaleNotification::class)
            ->mapWithKeys(fn (RiepilogoSettimanaleNotification $n) => [$n->associazione->id => array_column($n->righe, 'testo', 'titolo')['Quote scadute e non pagate']])->all();
        $this->assertEqualsCanonicalizing([$this->associazione->id => '1, per € 10,00', $altra->id => '1, per € 20,00'], $importi);
        $this->assertCount(2, $importi);
    }

    public function test_si_accende_dal_profilo_e_la_dashboard_lo_propone_una_volta(): void
    {
        $this->scaduta();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-proponi-riepilogo', false);
        $this->get(route('profile.show'))->assertOk()->assertSee('Riepilogo settimanale');
        $this->put(route('profile.riepilogo'), ['giorno' => 8])->assertSessionHasErrors('giorno');

        $this->put(route('profile.riepilogo'), ['giorno' => ''])->assertSessionHasNoErrors();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-proponi-riepilogo', false);
        $this->assertNull(PreferenzaRiepilogo::query()->sole()->giorno);

        // Acceso di lunedì per il lunedì: comincia dalla settimana dopo
        $this->put(route('profile.riepilogo'), ['giorno' => 1])->assertSessionHas('success', 'Riepilogo settimanale acceso: arriva ogni lunedì.');
        $this->put(route('profile.riepilogo'), ['giorno' => 1])->assertSessionHasNoErrors();
        $this->gira();
        Notification::assertNothingSent();
        $this->travelTo('2026-11-16 07:20:00');
        $this->gira();
        Notification::assertSentToTimes($this->admin, RiepilogoSettimanaleNotification::class, 1);

        // Ognuno cambia solo il suo
        $altro = $this->staff('presidente');
        $this->actingAs($altro)->put(route('profile.riepilogo'), ['giorno' => 5, 'utente_id' => $this->admin->id])->assertSessionHasNoErrors();
        $this->assertSame(1, PreferenzaRiepilogo::query()->where('utente_id', $this->admin->id)->sole()->giorno);
        $this->assertSame(5, PreferenzaRiepilogo::query()->where('utente_id', $altro->id)->sole()->giorno);
    }

    public function test_il_messaggio_ha_righe_con_link_e_testo_protetto(): void
    {
        $messaggio = (new RiepilogoSettimanaleNotification($this->associazione, [['titolo' => 'Eventi', 'testo' => '<b>Festa</b>', 'url' => route('eventi.index')]]))->toMail($this->admin);
        $html = (string) $messaggio->render();
        $this->assertStringContainsString('&lt;b&gt;Festa&lt;/b&gt;', $html);
        $this->assertStringContainsString('href="'.route('eventi.index').'"', $html);
        $this->assertStringContainsString(route('profile.show'), $html);
        $this->assertStringContainsString(route('eventi.index'), view('emails.layout-text', $messaggio->data())->render());
    }
}
