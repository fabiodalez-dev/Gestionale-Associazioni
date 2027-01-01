<?php

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Prenotazioni\ConfermataNotification;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class TutelaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Account $tutore;

    private Socio $minore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->tutore = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->minore = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'data_nascita' => OraItaliana::giorno()->subYears(12),
            'password_hash' => bcrypt('prova-socio'),
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    private function tutela(array $attributi = []): Tutela
    {
        return Tutela::create($attributi + [
            'associazione_id' => $this->associazione->id,
            'account_id' => $this->tutore->id,
            'socio_id' => $this->minore->id,
            'valida_dal' => OraItaliana::giorno()->subDay(),
            'verificata_at' => now(),
        ]);
    }

    private function area(string $path = ''): string
    {
        return '/a/'.$this->associazione->slug.'/account'.$path;
    }

    public function test_segreteria_registra_e_revoca_la_tutela_senza_collegare_il_socio_all_account(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $url = '/accounts/'.$this->tutore->id.'/tutele';
        $altroTenant = Socio::factory()->create(['data_nascita' => OraItaliana::giorno()->subYears(12)]);
        $dati = ['socio_id' => $this->minore->id, 'valida_dal' => OraItaliana::oggi()->toDateString(), 'verificata' => '1'];

        $this->actingAs($admin)->get($url)->assertOk()->assertSee($this->minore->nome_completo);
        $this->post($url, ['socio_id' => $altroTenant->id] + $dati)->assertNotFound();
        $this->post($url, $dati)->assertSessionHasNoErrors();

        $tutela = Tutela::sole();
        $this->assertSame($admin->id, $tutela->creata_da);
        $this->assertNull($this->tutore->fresh()->socio_id);
        $this->post($url, $dati)->assertSessionHasErrors('valida_dal');
        $this->patch($url.'/'.$tutela->id.'/revoca')->assertSessionHasNoErrors();
        $this->assertSame($admin->id, $tutela->fresh()->revocata_da);
        // Una seconda revoca non cambia nulla e non scrive un altro evento
        $this->patch($url.'/'.$tutela->id.'/revoca')->assertSessionHasNoErrors();

        $eventi = Activity::query()->where('subject_type', $tutela->getMorphClass())->where('subject_id', $tutela->id)
            ->orderBy('id')->pluck('event')->all();
        $this->assertSame(['tutela_registrata', 'tutela_revocata'], $eventi);
        $this->assertTrue(Activity::query()->where('event', 'tutela_registrata')->where('causer_id', $admin->id)->exists());
    }

    public function test_tutore_accede_solo_ai_propri_minori_nel_periodo_di_validita(): void
    {
        $valida = $this->tutela();
        $scaduta = $this->tutela(['valida_al' => OraItaliana::giorno()->subDay()]);
        $futura = $this->tutela(['valida_dal' => OraItaliana::giorno()->addDay()]);
        $altro = $this->tutela(['account_id' => Account::factory()->create(['associazione_id' => $this->associazione->id])->id]);

        $this->actingAs($this->tutore, 'account')
            ->get($this->area('/tutele'))->assertOk()->assertSee($this->minore->nome_completo);
        $this->get($this->area('/tutele/'.$valida->id))->assertOk()->assertSee($this->minore->nome_completo);
        $this->get($this->area('/tutele/'.$valida->id.'/modifica-dati'))->assertOk();
        foreach ([$scaduta, $futura, $altro] as $tutela) {
            $this->get($this->area('/tutele/'.$tutela->id))->assertNotFound();
        }
        $this->assertGuest('socio');
        $this->get('/area-soci')->assertRedirect(route('area-soci.login'));

        $this->minore->update(['data_nascita' => OraItaliana::giorno()->subYears(18)]);
        $this->get($this->area('/tutele/'.$valida->id))->assertNotFound();
    }

    public function test_prenotazione_del_tutore_visibile_al_minore_e_non_al_tutore_dopo_revoca(): void
    {
        Notification::fake();
        $tutela = $this->tutela();
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeek(),
            'iscrizioni_aperte' => true,
            'prezzo' => 0,
            'solo_soci' => true,
            'richiede_approvazione' => false,
        ]);

        $this->actingAs($this->tutore, 'account');
        $this->get($this->area('/tutele/'.$tutela->id.'/prenotazioni'))->assertOk()->assertSee($evento->titolo);
        $this->post($this->area('/tutele/'.$tutela->id.'/eventi/'.$evento->id.'/prenota'))->assertSessionHasNoErrors();

        $prenotazione = Prenotazione::sole();
        $this->assertSame($this->tutore->id, $prenotazione->account_id);
        $this->assertSame($this->minore->id, $prenotazione->socio_tutelato_id);

        $url = $this->area('/prenotazioni/'.$prenotazione->id);
        $this->get($url)->assertOk();
        $notifica = new ConfermataNotification($prenotazione);
        $this->assertTrue($notifica->shouldSend($this->tutore));

        $tutela->update(['revocata_at' => now()]);
        $this->assertFalse($notifica->shouldSend($this->tutore));
        $this->get($url)->assertForbidden();
        $this->get($this->area('/prenotazioni'))->assertOk()->assertDontSee($evento->titolo);
        $this->actingAs($this->minore, 'socio')->get('/area-soci/prenotazioni')->assertOk()->assertSee($evento->titolo);
    }

    public function test_pagamento_della_quota_in_tutela_non_espone_il_token_pubblico(): void
    {
        $tutela = $this->tutela();
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->minore->id,
            'payment_token' => str_repeat('a', 64),
            'payment_token_expires' => now()->addDay(),
        ]);

        $url = $this->area('/tutele/'.$tutela->id.'/quote/'.$quota->id.'/pagamento');
        $this->actingAs($this->tutore, 'account')
            ->get($url)->assertOk()->assertDontSee($quota->payment_token);
        $tutela->update(['revocata_at' => now()]);
        $this->get($url)->assertNotFound();
        $this->post($url, ['gateway' => 'stripe'])->assertNotFound();
    }

    public function test_ricevuta_di_una_quota_estranea_non_e_accessibile_dalla_tutela(): void
    {
        $tutela = $this->tutela();
        $altroSocio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $altroSocio->id,
        ]);

        $this->actingAs($this->tutore, 'account')
            ->get($this->area('/tutele/'.$tutela->id.'/quote/'.$quota->id.'/ricevuta'))->assertNotFound();
    }

    public function test_il_link_ai_minori_tutelati_compare_solo_con_una_tutela_attiva(): void
    {
        $this->actingAs($this->tutore, 'account')
            ->get($this->area())->assertOk()->assertDontSee('Minori tutelati');

        $tutela = $this->tutela();
        $this->get($this->area())->assertOk()->assertSee('Minori tutelati');

        $tutela->update(['revocata_at' => now()]);
        $this->get($this->area())->assertOk()->assertDontSee('Minori tutelati');
    }

    public function test_il_tutore_vede_nel_proprio_elenco_anche_le_prenotazioni_fatte_dal_minore(): void
    {
        $this->tutela();
        $accountMinore = Account::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->minore->id,
        ]);
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Torneo Zwirblatt',
            'data_evento' => now()->addWeek(),
        ]);
        Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'account_id' => $accountMinore->id,
            'stato' => Prenotazione::STATO_CONFERMATA,
        ]);
        $estraneo = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $altroEvento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Gara Quorvendi',
            'data_evento' => now()->addWeek(),
        ]);
        Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $altroEvento->id,
            'account_id' => $estraneo->id,
            'stato' => Prenotazione::STATO_CONFERMATA,
        ]);

        $this->actingAs($this->tutore, 'account')->get($this->area('/prenotazioni'))->assertOk()
            ->assertSee('Torneo Zwirblatt')->assertDontSee('Gara Quorvendi');
    }

    private function prenotazioneDelTutore(array $attributi = []): Prenotazione
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Gita Brelmoor',
            'data_evento' => now()->addMonth(),
        ]);

        return Prenotazione::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'account_id' => $this->tutore->id,
            'socio_tutelato_id' => $this->minore->id,
            'stato' => Prenotazione::STATO_CONFERMATA,
            'posti' => 1,
            'prezzo_unitario' => 15,
            'importo_totale' => 15,
            'gateway' => 'stripe',
            'pagata_at' => now()->subHour(),
        ]);
    }

    public function test_dopo_la_revoca_al_tutore_resta_solo_la_ricevuta_di_cio_che_ha_pagato(): void
    {
        $tutela = $this->tutela();
        $prenotazione = $this->prenotazioneDelTutore();
        $url = $this->area('/prenotazioni/'.$prenotazione->id);

        $this->actingAs($this->tutore, 'account')->get($this->area('/prenotazioni'))
            ->assertOk()->assertSee('Gita Brelmoor')->assertDontSee('Ricevute di tutele concluse');

        $tutela->update(['revocata_at' => now()]);

        $this->get($this->area('/prenotazioni'))->assertOk()
            ->assertSee('Ricevute di tutele concluse')->assertSee($url.'/ricevuta', false)
            ->assertDontSee($prenotazione->codice);
        $this->get($url.'/ricevuta')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get($url)->assertForbidden();
        $this->get($url.'/biglietto.pdf')->assertForbidden();
        $this->post($url.'/annulla')->assertForbidden();
        $this->assertFalse((new ConfermataNotification($prenotazione))->shouldSend($this->tutore));

        $estraneo = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($estraneo, 'account')->get($url.'/ricevuta')->assertNotFound();
    }

    public function test_la_ricevuta_resta_dopo_la_scadenza_e_dopo_i_18_anni(): void
    {
        $tutela = $this->tutela(['valida_dal' => OraItaliana::giorno()->subDays(10), 'valida_al' => OraItaliana::giorno()->subDays(2)]);
        // Pagata nell'ultimo giorno di validità, che è compreso
        $prenotazione = $this->prenotazioneDelTutore(['pagata_at' => OraItaliana::giorno()->subDays(2)->setTime(20, 0)]);
        $url = $this->area('/prenotazioni/'.$prenotazione->id.'/ricevuta');

        $this->actingAs($this->tutore, 'account')->get($url)->assertOk();

        $tutela->update(['valida_al' => null]);
        $this->minore->update(['data_nascita' => OraItaliana::giorno()->subYears(18)]);
        $this->get($url)->assertOk();
    }

    /** La tutela vale dal 1° al 31 marzo, in giorni italiani: il pagamento è segnato in UTC. */
    #[TestWith(['2027-02-28 22:59:59', false])]
    #[TestWith(['2027-02-28 23:30:00', true])]
    #[TestWith(['2027-03-31 21:30:00', true])]
    #[TestWith(['2027-03-31 22:30:00', false])]
    public function test_la_ricevuta_segue_i_giorni_italiani_della_tutela(string $pagata, bool $sua): void
    {
        $this->tutela(['valida_dal' => '2027-03-01', 'valida_al' => '2027-03-31']);
        $prenotazione = $this->prenotazioneDelTutore(['pagata_at' => $pagata]);
        $this->assertSame($sua, Prenotazione::query()->pagateDa($this->tutore)->whereKey($prenotazione->id)->exists());

        // Un altro account senza tutele non vede niente
        $this->assertFalse(Prenotazione::query()->pagateDa(Account::factory()->create(['associazione_id' => $this->associazione->id]))->exists());
    }

    public function test_un_pagamento_successivo_alla_revoca_non_da_la_ricevuta_all_ex_tutore(): void
    {
        $this->tutela(['revocata_at' => now()->subHours(2)]);
        $prenotazione = $this->prenotazioneDelTutore();

        $this->actingAs($this->tutore, 'account')
            ->get($this->area('/prenotazioni/'.$prenotazione->id.'/ricevuta'))->assertNotFound();
        $this->get($this->area('/prenotazioni'))->assertOk()->assertDontSee('Gita Brelmoor');
    }

    public function test_il_minore_non_annulla_la_prenotazione_del_tutore_finche_ha_un_tutore_attivo(): void
    {
        Notification::fake();
        $tutela = $this->tutela();
        $accountMinore = Account::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->minore->id,
        ]);
        $prenotazione = $this->prenotazioneDelTutore();
        $url = $this->area('/prenotazioni/'.$prenotazione->id);

        $this->actingAs($accountMinore, 'account')->get($url)->assertOk()
            ->assertSee('può annullarla solo un tutore')->assertDontSee($url.'/annulla', false);
        $this->post($url.'/annulla')->assertForbidden();
        $this->assertSame(Prenotazione::STATO_CONFERMATA, $prenotazione->fresh()->stato);

        // Senza più tutori attivi la prenotazione resta al beneficiario
        $tutela->update(['revocata_at' => now()]);
        $this->get($url)->assertOk()->assertSee($url.'/annulla', false);
        $this->post($url.'/annulla')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Prenotazione::STATO_ANNULLATA, $prenotazione->fresh()->stato);
    }

    public function test_il_tutore_annulla_le_proprie_prenotazioni_e_quelle_del_minore(): void
    {
        Notification::fake();
        $this->tutela();
        $accountMinore = Account::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->minore->id,
        ]);
        $delTutore = $this->prenotazioneDelTutore();
        $delMinore = $this->prenotazioneDelTutore(['account_id' => $accountMinore->id, 'socio_tutelato_id' => null]);
        $altraDelMinore = $this->prenotazioneDelTutore(['account_id' => $accountMinore->id, 'socio_tutelato_id' => null]);

        $this->actingAs($this->tutore, 'account');
        foreach ([$delTutore, $delMinore] as $prenotazione) {
            $this->post($this->area('/prenotazioni/'.$prenotazione->id.'/annulla'))->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame(Prenotazione::STATO_ANNULLATA, $prenotazione->fresh()->stato);
        }

        // Le prenotazioni fatte da sé il minore le annulla come prima
        $this->actingAs($accountMinore, 'account')
            ->post($this->area('/prenotazioni/'.$altraDelMinore->id.'/annulla'))->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(Prenotazione::STATO_ANNULLATA, $altraDelMinore->fresh()->stato);
    }
}
