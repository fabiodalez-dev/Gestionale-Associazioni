<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\MovimentoIngresso;
use App\Models\SchedaMinore;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\SchedeMinori;
use App\Services\Privacy\DatiPersonali;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * Scheda riservata del minore: tutore, firma, chi la vede, ritiro,
 * cancellazione.
 */
class SchedaMinoreTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Account $tutore;

    private Socio $figlia;

    private Tutela $tutela;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 15:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true, 'area_istruttori' => true, 'schede_minori' => true]);
        $this->tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->figlia = $this->socio(['nome' => 'Sara', 'cognome' => 'Neri', 'data_nascita' => '2017-05-05', 'tutore_nome' => 'Anna Neri']);
        $this->tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $this->tutore->id, 'socio_id' => $this->figlia->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function socio(array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    private function url(string $coda = ''): string
    {
        return "/a/{$this->associazione->slug}/account/tutele/{$this->tutela->id}/scheda{$coda}";
    }

    /** @param  array<string, mixed>  $altro */
    private function compila(array $altro = []): SchedaMinore
    {
        $this->actingAs($this->tutore, 'account')->post($this->url(), $altro + [
            'avvisi' => 'Allergia alle arachidi', 'note' => 'Terapia in corso', 'consenso' => '1', 'uscita_autonoma' => '0',
            'contatti' => [['nome' => 'Nonna Pina', 'telefono' => '3331112223'], ['nome' => '', 'telefono' => '']],
            'autorizzati' => [['nome' => 'Zio Ugo', 'documento' => 'CI AB123'], ['nome' => '', 'documento' => '']],
        ])->assertSessionHasNoErrors()->assertRedirect($this->url());
        app()->forgetInstance('tenant.pubblico');

        return SchedaMinore::query()->withoutGlobalScopes()->where('socio_id', $this->figlia->id)->sole();
    }

    private function ultimoCodice(): string
    {
        return Notification::sent(new AnonymousNotifiable, CodiceFirmaNotification::class)->last()->codice;
    }

    /** @param  list<string>  $permessi */
    private function comeStaff(string $ruolo, array $permessi = []): Utente
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo]);
        $utente->assignRole($ruolo);
        $utente->givePermissionTo($permessi);
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->actingAs($utente, 'web')->withSession(['associazione_id' => $this->associazione->id]);

        return $utente;
    }

    /** @return array{Socio, Evento} */
    private function lezioneDiOggi(): array
    {
        $maestro = $this->socio(['cognome' => 'Maestri']);
        $istruttore = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $maestro->id, 'nome' => 'Leo', 'cognome' => 'Maestri', 'tariffa_oraria' => 20]);
        $istruttore->forceFill(['vede_schede_minori' => true])->save();
        $corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Minibasket', 'stato' => Corso::STATO_ATTIVO, 'data_fine' => '2027-05-31']);
        CorsoIstruttore::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'istruttore_id' => $istruttore->id]);
        IscrizioneCorso::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'socio_id' => $this->figlia->id, 'stato' => IscrizioneCorso::STATO_ATTIVA, 'data_iscrizione' => '2026-09-01']);
        $lezione = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'titolo' => 'Minibasket', 'data_evento' => '2026-11-10 16:00:00', 'solo_soci' => true]);

        return [$maestro, $lezione];
    }

    public function test_il_tutore_compila_e_firma_e_i_dati_sono_cifrati(): void
    {
        $this->actingAs($this->tutore, 'account')->get($this->url())->assertOk()->assertSee('Allergie e farmaci');
        $this->post($this->url(), ['avvisi' => 'x'])->assertSessionHasErrors('consenso');
        $scheda = $this->compila();
        $grezzo = (string) DB::table('schede_minore')->value('dati');
        $this->assertStringNotContainsString('arachidi', $grezzo);
        $this->assertSame(0, Activity::query()->where('attribute_changes', 'like', '%arachidi%')->count());
        $this->assertSame([['nome' => 'Zio Ugo', 'documento' => 'CI AB123']], $scheda->dati['autorizzati']);
        $this->assertNull($scheda->firmata_il);

        $codice = $this->ultimoCodice();
        $this->post($this->url('/firma'), ['codice' => $codice === '000000' ? '000001' : '000000'])->assertSessionHasErrors('codice');
        $this->post($this->url('/firma'), ['codice' => $codice])->assertSessionHasNoErrors();
        $this->assertNotNull($scheda->fresh()->firmata_il);
        $this->assertSame($this->tutore->nome_completo, $scheda->fresh()->firmata_da);

        // Una modifica va firmata di nuovo, e il codice di prima non vale
        $this->compila(['avvisi' => 'Nessuna']);
        $this->assertNull($scheda->fresh()->firmata_il);
        $this->post($this->url('/firma'), ['codice' => $codice])->assertSessionHasErrors('codice');
        Carbon::setTestNow(now()->addMinutes(11));
        $this->post($this->url('/firma'), ['codice' => $this->ultimoCodice()])->assertSessionHasErrors('codice');

        $this->delete($this->url())->assertSessionHas('success');
        $this->assertModelMissing($scheda);
    }

    public function test_tutore_revocato_estraneo_e_funzione_spenta(): void
    {
        $this->compila();
        $estraneo = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($estraneo, 'account')->get($this->url())->assertNotFound();
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => false]);
        // Spenta la funzione: la scheda scritta si può solo vedere e cancellare
        $this->actingAs($this->tutore, 'account')->get($this->url())->assertOk()->assertSee('non usa più le schede')->assertDontSee('name="consenso"', false);
        $this->post($this->url(), ['consenso' => '1'])->assertNotFound();
        $this->comeStaff('admin_associazione');
        $this->get("/soci/{$this->figlia->id}/scheda-minore")->assertOk()->assertSee('Cancella la scheda')->assertDontSee('name="tipo"', false);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->tutore, 'account');
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => true]);
        $this->tutela->update(['revocata_at' => now()]);
        $this->get($this->url())->assertNotFound();
        $this->delete($this->url())->assertNotFound();
        $this->assertSame(1, SchedaMinore::query()->withoutGlobalScopes()->count());

        $this->tutela->update(['revocata_at' => null]);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => false]);
        $this->delete($this->url())->assertRedirect("/a/{$this->associazione->slug}/account/tutele/{$this->tutela->id}");
        $this->assertSame(0, SchedaMinore::query()->withoutGlobalScopes()->count());
        $this->get($this->url())->assertNotFound();
    }

    public function test_finiti_i_codici_del_giorno_la_scheda_firmata_non_cambia(): void
    {
        foreach (range(1, 5) as $volta) {
            $scheda = $this->compila(['avvisi' => "Versione $volta"]);
        }
        $scheda->update(['firmata_il' => now()]);
        $this->post($this->url(), ['avvisi' => 'Versione 6', 'consenso' => '1'])->assertSessionHasErrors('codice');
        $this->assertSame('Versione 5', $scheda->fresh()->dati['avvisi']);
        $this->assertNotNull($scheda->fresh()->firmata_il);
    }

    public function test_solo_chi_legge_le_schede_autorizza_un_istruttore(): void
    {
        [$maestro, $lezione] = $this->lezioneDiOggi();
        $istruttore = Istruttore::query()->withoutGlobalScopes()->sole();
        $istruttore->forceFill(['vede_schede_minori' => false])->save();
        $this->compila();
        $scheda = "/area-soci/lezioni/{$lezione->id}/minori/{$this->figlia->id}";
        $this->actingAs($maestro, 'socio')->get("/area-soci/lezioni/{$lezione->id}")->assertOk()->assertDontSee('Scheda e ritiro');
        $this->get($scheda)->assertNotFound();
        $this->post($scheda, ['tipo' => 'entrata'])->assertNotFound();

        $this->comeStaff('segretario', ['istruttori.view', 'istruttori.update']);
        $this->get("/istruttori/{$istruttore->id}")->assertOk()->assertSee('Non può aprirle')->assertDontSee('name="vede_schede_minori"', false);
        $this->put("/istruttori/{$istruttore->id}/schede-minori", ['vede_schede_minori' => '1'])->assertForbidden();
        $this->comeStaff('admin_associazione');
        $this->put("/istruttori/{$istruttore->id}/schede-minori", ['vede_schede_minori' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($istruttore->fresh()->vede_schede_minori);
        $this->assertSame(1, Activity::query()->where('description', 'Istruttore autorizzato alle schede dei minori')->whereNotNull('causer_id')->count());
        $this->actingAs($maestro, 'socio')->get($scheda)->assertOk();

        // Collegato a un altro socio, l'autorizzazione va ridata e nel registro si vede
        $istruttore->fresh()->update(['socio_id' => $this->socio()->id]);
        $this->assertFalse($istruttore->fresh()->vede_schede_minori);
        $this->assertSame(1, Activity::query()->where('description', 'Autorizzazione alle schede dei minori tolta')->where('subject_id', $istruttore->id)->whereNotNull('causer_id')->count());
    }

    public function test_nel_gestionale_serve_il_permesso_anche_per_l_esportazione(): void
    {
        $this->compila();
        $this->comeStaff('segretario');
        $this->get("/soci/{$this->figlia->id}/scheda-minore")->assertForbidden();
        $this->get("/soci/{$this->figlia->id}")->assertOk()->assertDontSee('scheda-minore');
        $esportato = fn (): string => (string) json_encode(app(DatiPersonali::class)->socio($this->figlia->fresh()));
        $this->assertStringNotContainsString('arachidi', $esportato());
        // Senza un utente del gestionale (area soci, coda) la scheda resta fuori
        $this->app['auth']->forgetGuards();
        $this->assertStringNotContainsString('arachidi', $esportato());

        $utente = $this->comeStaff('segretario', ['minori.salute']);
        $this->get("/soci/{$this->figlia->id}")->assertSee('scheda-minore');
        $this->get("/soci/{$this->figlia->id}/scheda-minore")->assertOk()->assertSee('arachidi')->assertSee('Terapia in corso');
        $this->get("/soci/{$this->figlia->id}/scheda-minore");
        $this->assertSame(1, Activity::query()->where('log_name', 'accessi')->where('causer_id', $utente->id)->count());
        $this->assertStringContainsString('arachidi', $esportato());

        $altra = Associazione::factory()->create();
        $altrui = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $altrui->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        $this->actingAs($altrui, 'web')->withSession(['associazione_id' => $altra->id])->get("/soci/{$this->figlia->id}/scheda-minore")->assertNotFound();
    }

    public function test_chi_non_legge_le_schede_non_registra_tutele(): void
    {
        $nuovo = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $dati = ['socio_id' => $this->figlia->id, 'valida_dal' => '2026-11-01', 'verificata' => '1'];
        $this->comeStaff('segretario', ['struttura.update']);
        $this->post("/accounts/{$nuovo->id}/tutele", $dati)->assertSessionHasErrors('socio_id');
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => false]);
        $this->post("/accounts/{$nuovo->id}/tutele", $dati)->assertSessionHasNoErrors();
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['schede_minori' => true]);
        $this->comeStaff('admin_associazione');
        $altro = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->post("/accounts/{$altro->id}/tutele", $dati)->assertSessionHasNoErrors();
    }

    public function test_l_istruttore_vede_gli_avvisi_e_segna_entrata_e_uscita(): void
    {
        [$maestro, $lezione] = $this->lezioneDiOggi();
        $scheda = $this->compila();
        $url = "/area-soci/lezioni/{$lezione->id}/minori/{$this->figlia->id}";
        $this->actingAs($maestro, 'socio')->get("/area-soci/lezioni/{$lezione->id}")->assertOk()->assertSee('Scheda e ritiro');
        $this->get($url)->assertOk()->assertSee('arachidi')->assertDontSee('Zio Ugo')->assertDontSee('Terapia in corso')->assertDontSee('Esce da solo');

        $this->post($url, ['tipo' => 'uscita', 'chi' => 'tutore'])->assertSessionHasErrors('tipo');
        $this->post($url, ['tipo' => 'entrata'])->assertSessionHasNoErrors();
        $this->post($url, ['tipo' => 'entrata'])->assertSessionHasErrors('tipo');
        $this->post($url, ['tipo' => 'uscita'])->assertSessionHasErrors('chi');
        $this->post($url, ['tipo' => 'uscita', 'chi' => 'autonoma'])->assertSessionHasErrors('chi');
        $this->post($url, ['tipo' => 'uscita', 'chi' => 'altro'])->assertSessionHasErrors('nome');
        // Finché il tutore non firma, le sue autorizzazioni non valgono
        $this->post($url, ['tipo' => 'uscita', 'chi' => 'autorizzato-0'])->assertSessionHasErrors('chi');
        $scheda->update(['firmata_il' => now()]);
        $this->get($url)->assertSee('Zio Ugo');
        $this->post($url, ['tipo' => 'uscita', 'chi' => 'autorizzato-0'])->assertSessionHasNoErrors();
        $uscita = MovimentoIngresso::query()->withoutGlobalScopes()->where('tipo', 'uscita')->sole();
        $this->assertSame(['Zio Ugo', $lezione->id, $maestro->nome_completo], [$uscita->con_chi, $uscita->evento_id, $uscita->operatore]);

        // Lontano dalla lezione la scheda si chiude; chi non insegna non la vede mai
        $this->actingAs($this->socio(), 'socio')->get($url)->assertNotFound();
        Carbon::setTestNow('2026-11-13 10:00:00');
        $this->actingAs($maestro, 'socio')->get($url)->assertNotFound();
    }

    public function test_cancellazione_automatica(): void
    {
        [, $lezione] = $this->lezioneDiOggi();
        $scheda = $this->compila();
        MovimentoIngresso::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->figlia->id, 'tipo' => 'entrata', 'registrato_il' => now(), 'operatore' => 'Leo']);
        $schede = app(SchedeMinori::class);

        // Corso in corso, o carnet ancora valido: resta. Finito da oltre 30 giorni: via
        Carbon::setTestNow('2027-05-31 10:00:00');
        $this->assertSame(0, $schede->cancellaVecchie());
        Carbon::setTestNow('2027-06-20 10:00:00');
        $this->assertSame(0, $schede->cancellaVecchie());
        Carbon::setTestNow('2027-07-05 10:00:00');
        $carnet = Carnet::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->figlia->id, 'nome' => 'Dieci lezioni', 'ingressi_totali' => 10, 'ingressi_residui' => 4, 'data_acquisto' => '2027-01-10', 'data_scadenza' => '2027-08-31']);
        $this->assertSame(0, $schede->cancellaVecchie());
        $carnet->update(['data_scadenza' => '2027-05-31']);
        $this->artisan('minori:cancella-schede')->assertSuccessful();
        $this->assertModelMissing($scheda);
        $this->assertSame(1, MovimentoIngresso::query()->withoutGlobalScopes()->count());

        // Senza corsi: un anno e un mese; chi non è più socio: subito
        IscrizioneCorso::query()->withoutGlobalScopes()->delete();
        $this->compila();
        Carbon::setTestNow('2028-07-20 10:00:00');
        $this->assertSame(0, $schede->cancellaVecchie());
        $this->assertSame(0, MovimentoIngresso::query()->withoutGlobalScopes()->count());
        Carbon::setTestNow('2028-08-10 10:00:00');
        $this->assertSame(1, $schede->cancellaVecchie());
        $this->compila();
        $this->figlia->update(['stato' => Socio::STATO_RADIATO]);
        $this->assertSame(1, $schede->cancellaVecchie());
        $this->assertModelExists($lezione);
    }

    public function test_unione_di_due_schede_socio(): void
    {
        $scheda = $this->compila();
        $principale = $this->socio(['nome' => 'Sara', 'cognome' => 'Neri', 'data_nascita' => '2017-05-05']);
        $admin = $this->comeStaff('admin_associazione');
        app(MergeSociService::class)->merge($principale, $this->figlia, $admin);
        $this->assertSame($principale->id, $scheda->fresh()->socio_id);
    }
}
