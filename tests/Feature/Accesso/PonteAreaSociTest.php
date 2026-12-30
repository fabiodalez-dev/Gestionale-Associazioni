<?php

namespace Tests\Feature\Accesso;

use App\Mail\SchedaCollegataMail;
use App\Models\Associazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Accesso\PonteAreaSoci;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Esportazione\MappaDati;
use App\Services\Privacy\AnonimizzaSocio;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Dal pannello all'area soci senza un secondo accesso (#411). */
class PonteAreaSociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $utente;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create();
        $this->utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->socio = $this->nuovoSocio($this->associazione);
    }

    private function nuovoSocio(Associazione $associazione): Socio
    {
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();

        return $socio->fresh();
    }

    /** Come farebbe la persona: i due accessi aperti, la password confermata, il pulsante. */
    private function collega(?Utente $utente = null, ?Socio $socio = null): void
    {
        $this->actingAs($socio ?? $this->socio, 'socio')->actingAs($utente ?? $this->utente, 'web')
            ->withSession(['auth.password_confirmed_at' => time()])->post(route('profile.area-soci.collega'))->assertRedirect(route('profile.show'));
        $this->nuovoBrowser();
    }

    private function nuovoBrowser(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    /** Un accesso al pannello scritto nella sessione: actingAs() da solo non sopravvive a forgetGuards(). */
    private function nelPannello(): static
    {
        $utente = $this->utente->fresh();
        $this->app['auth']->shouldUse('web');

        return $this->actingAs($utente, 'web')->withSession([auth('web')->getName() => $utente->id]);
    }

    public function test_si_collega_una_volta_e_poi_basta_un_clic(): void
    {
        $this->actingAs($this->utente)->get(route('profile.show'))->assertOk()->assertSee('Entra nell\'area soci', false)->assertDontSee('Collega la mia scheda socio');
        $this->actingAs($this->socio, 'socio')->actingAs($this->utente, 'web')->get(route('profile.show'))->assertOk()->assertSee('Collega la mia scheda socio')->assertSee($this->socio->nome_completo);
        $this->collega();
        $this->assertSame($this->socio->id, $this->utente->refresh()->socio_id);

        $this->actingAs($this->utente)->get(route('profile.show'))->assertOk()->assertSee(route('profile.area-soci'), false)->assertSee('Collegata');
        $this->assertFalse(auth('socio')->check());
        $this->post(route('profile.area-soci'))->assertRedirect(route('area-soci.dashboard'));
        $this->assertSame($this->socio->id, auth('socio')->id());
        $this->get(route('area-soci.dashboard'))->assertOk();
        $this->assertTrue(Activity::query()->where('log_name', 'accessi')->where('event', 'area_soci')->where('causer_id', $this->utente->id)->exists());
        $this->assertDatabaseHas('accessi', ['guard' => 'socio', 'autenticabile_id' => $this->socio->id, 'esito' => 'login']);
        // Uscire dall'area soci non chiude il pannello
        $this->post(route('area-soci.logout'));
        $this->assertSame($this->utente->id, auth('web')->id());
    }

    public function test_senza_i_due_accessi_o_senza_conferma_non_si_collega(): void
    {
        $this->actingAs($this->utente)->withSession(['auth.password_confirmed_at' => time()])->post(route('profile.area-soci.collega'))->assertSessionHas('error');
        $this->nuovoBrowser();
        $this->actingAs($this->socio, 'socio')->actingAs($this->utente, 'web')->post(route('profile.area-soci.collega'))->assertRedirect(route('password.confirm'));
        $this->nuovoBrowser();
        // Un socio di un'altra associazione, uno cessato, e un super admin che non ha un'associazione
        $cessato = $this->nuovoSocio($this->associazione);
        $cessato->forceFill(['stato' => Socio::STATO_RADIATO])->save();
        foreach ([[$this->utente, $this->nuovoSocio(Associazione::factory()->create())], [$this->utente, $cessato], [Utente::factory()->superAdmin()->create(), $this->socio]] as [$utente, $socio]) {
            $this->collega($utente, $socio);
            $this->assertNull($utente->fresh()->socio_id);
        }
        $this->actingAs($this->utente)->post(route('profile.area-soci'))->assertRedirect(route('profile.show'))->assertSessionHas('error');
        $this->assertFalse(auth('socio')->check());
    }

    public function test_una_scheda_e_di_un_solo_operatore(): void
    {
        $this->collega();
        $altro = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->socio, 'socio')->actingAs($altro, 'web')->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('profile.area-soci.collega'))->assertSessionHas('error', 'Questa scheda socio è già collegata a un altro operatore.');
        $this->assertSame([null, $this->socio->id], [$altro->fresh()->socio_id, $this->utente->fresh()->socio_id]);
    }

    /** Chi cambia l'email o la password di una scheda non eredita il passaggio. */
    public function test_password_email_o_accesso_cambiati_fermano_il_passaggio(): void
    {
        $this->collega();
        $prima = $this->socio->only(['email', 'password_hash', 'stato']);
        foreach ([['email' => 'altra@example.test'], ['password_hash' => Hash::make('nuova-123')], ['password_hash' => null], ['stato' => Socio::STATO_RADIATO]] as $cambio) {
            $this->socio->forceFill($cambio)->save();
            $this->actingAs($this->utente->fresh())->post(route('profile.area-soci'))->assertRedirect(route('profile.show'))->assertSessionHas('error');
            $this->assertFalse(auth('socio')->check());
            $this->socio->forceFill($prima)->save();
        }
        $this->socio->delete();
        $this->post(route('profile.area-soci'))->assertSessionHas('error');
    }

    public function test_il_collegamento_cade_se_l_operatore_cambia(): void
    {
        $altra = Associazione::factory()->create();
        foreach ([['attivo' => false], ['email' => 'altra@example.test'], ['associazione_id' => $altra->id], ['password_hash' => 'data-da-un-altro-1']] as $cambio) {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $this->collega($utente);
            $this->assertNotNull($utente->refresh()->socio_id);
            $utente->fill($cambio)->save();
            $this->assertSame([null, null], [$utente->fresh()->socio_id, $utente->fresh()->socio_impronta], (string) array_key_first($cambio));
        }
        // Il nome non c'entra
        $this->collega();
        $this->utente->refresh()->update(['nome' => 'Nuovo']);
        $this->assertNotNull($this->utente->fresh()->socio_id);
    }

    public function test_un_area_soci_aperta_dal_pannello_si_chiude_con_lui(): void
    {
        $this->collega();
        $this->nelPannello()->post(route('profile.area-soci'));
        $this->utente->fresh()->forceFill(['attivo' => false])->saveQuietly();
        $this->app['auth']->forgetGuards();
        $this->get(route('area-soci.dashboard'))->assertRedirect(route('login'));
        $this->assertFalse(auth('socio')->check());

        // Tolto il collegamento, alla pagina dopo
        $this->nuovoBrowser();
        $this->utente->fresh()->forceFill(['attivo' => true])->saveQuietly();
        $this->nelPannello()->post(route('profile.area-soci'));
        $this->utente->fresh()->forceFill(Utente::SENZA_SOCIO)->save();
        $this->app['auth']->forgetGuards();
        $this->get(route('area-soci.dashboard'))->assertRedirect(route('area-soci.login'));
        $this->assertSame($this->utente->id, auth('web')->id());
    }

    /** Tolto il collegamento, la sessione già aperta non lo rifà e non vale nemmeno fuori dall'area soci. */
    public function test_dopo_lo_scollegamento_la_sessione_aperta_dal_pannello_non_serve_piu(): void
    {
        $this->collega();
        $this->nelPannello()->withSession(['auth.password_confirmed_at' => time()])->post(route('profile.area-soci'));
        $this->assertTrue(auth('socio')->check());
        $this->utente->fresh()->forceFill(Utente::SENZA_SOCIO)->save();
        $this->app['auth']->forgetGuards();
        $this->post(route('profile.area-soci.collega'))->assertSessionHas('error');
        $this->assertNull($this->utente->fresh()->socio_id);
        $this->assertFalse(auth('socio')->check());

        // Nemmeno se il collegamento c'è ancora ma è di un'altra scheda, da una pagina qualunque del pannello
        $this->nuovoBrowser();
        $this->collega();
        $this->nelPannello()->post(route('profile.area-soci'));
        $altra = $this->nuovoSocio($this->associazione);
        $this->utente->fresh()->forceFill(['socio_id' => $altra->id])->save();
        $this->app['auth']->forgetGuards();
        $this->get(route('profile.show'))->assertOk();
        $this->assertFalse(auth('socio')->check());
    }

    public function test_una_scheda_tornata_dal_cestino_non_riapre_l_area_soci(): void
    {
        $this->collega();
        $this->nelPannello()->withSession(['auth.password_confirmed_at' => time()])->post(route('profile.area-soci'));
        $this->assertTrue(session()->has(auth('socio')->getName()));

        // Mentre la scheda è nel cestino il socio non si carica: la sessione va tolta lo stesso
        $this->socio->fresh()->delete();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get(route('profile.show'))->assertOk();
        $this->assertFalse(session()->has(auth('socio')->getName()));

        Socio::withTrashed()->findOrFail($this->socio->id)->restore();
        $this->utente->fresh()->forceFill(Utente::SENZA_SOCIO)->save();
        $this->app['auth']->forgetGuards();
        $this->get(route('area-soci.dashboard'))->assertRedirect(route('area-soci.login'));
    }

    public function test_un_accesso_con_la_propria_password_non_dipende_dal_pannello(): void
    {
        $this->collega();
        $this->post(route('area-soci.login.attempt'), ['email' => $this->socio->email, 'password' => 'segreta-123'])->assertRedirect();
        $this->nelPannello()->post(route('profile.area-soci'))->assertRedirect(route('area-soci.dashboard'));
        $this->utente->fresh()->forceFill(['attivo' => false])->saveQuietly();
        $this->app['auth']->forgetGuards();
        $this->get(route('area-soci.dashboard'))->assertRedirect(route('login'));
        $this->get(route('area-soci.dashboard'))->assertOk();
    }

    /** Le sedi assegnate limitano ciò che si gestisce, non la propria scheda. */
    public function test_chi_e_limitato_a_una_sede_usa_la_sua_scheda_anche_se_e_di_un_altra(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $altra = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $this->utente->assegnaSedi([$sede->id]);
        foreach ([$altra->id, null] as $sedeId) {
            $this->socio->forceFill(['sede_id' => $sedeId])->save();
            $this->utente->fresh()->forceFill(Utente::SENZA_SOCIO)->save();
            $this->nuovoBrowser();
            $this->nelPannello()->post(route('area-soci.login.attempt'), ['email' => $this->socio->email, 'password' => 'segreta-123'])->assertSessionHasNoErrors()->assertRedirect(route('area-soci.dashboard'));
            $this->app['auth']->forgetGuards();
            $this->app['auth']->shouldUse('web');
            $this->get(route('profile.show'))->assertOk()->assertSee('Collega la mia scheda socio');
            $this->withSession(['auth.password_confirmed_at' => time()])->post(route('profile.area-soci.collega'))->assertSessionHas('success');

            $this->nuovoBrowser();
            $this->nelPannello()->post(route('profile.area-soci'))->assertRedirect(route('area-soci.dashboard'));
            $this->app['auth']->forgetGuards();
            $this->get(route('area-soci.dashboard'))->assertOk();
            // Nel pannello la scheda resta fuori da ciò che può gestire
            $this->app['auth']->forgetGuards();
            $this->app['auth']->shouldUse('web');
            $this->get(route('profile.show'))->assertOk()->assertSee('Collegata');
            $this->assertNull(Socio::query()->find($this->socio->id));
            $this->assertSame($this->socio->id, auth('socio')->id());
        }
    }

    public function test_se_cambia_l_email_della_scheda_l_area_soci_aperta_si_chiude_e_si_puo_ricollegare(): void
    {
        $this->collega();
        $this->nelPannello()->post(route('profile.area-soci'))->assertRedirect(route('area-soci.dashboard'));
        $this->socio->forceFill(['email' => 'altra@example.test'])->save();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get(route('profile.show'))->assertOk()->assertSee('Il collegamento non vale più', false);
        $this->assertFalse(auth('socio')->check());
        $this->assertSame($this->utente->id, auth('web')->id());

        $this->post(route('area-soci.login.attempt'), ['email' => 'altra@example.test', 'password' => 'segreta-123'])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get(route('profile.show'))->assertOk()->assertSee('Collega la mia scheda socio');
    }

    public function test_uscire_dall_area_soci_lascia_una_riga_sola_nel_registro(): void
    {
        $this->collega();
        $this->nelPannello()->post(route('profile.area-soci'));
        $this->app['auth']->forgetGuards();
        $this->post(route('area-soci.logout'));
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->get(route('profile.show'))->assertOk()->assertSessionMissing(PonteAreaSoci::SESSIONE);
        $uscite = DB::table('accessi')->where('guard', 'socio')->where('esito', 'logout')->pluck('autenticabile_id')->all();
        $this->assertSame([$this->socio->id], $uscite);
    }

    public function test_chi_e_il_socio_riceve_un_avviso_nella_sua_lingua(): void
    {
        Mail::fake();
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => ['en']]);
        $this->socio->forceFill(['lingua' => 'en'])->save();
        $this->collega();
        Mail::assertSent(SchedaCollegataMail::class, 1);
        Mail::assertSent(SchedaCollegataMail::class, fn (SchedaCollegataMail $m): bool => $m->hasTo($this->socio->email) && $m->locale === 'en'
            && str_contains($m->render(), e($this->utente->nome_completo)) && str_contains($m->render(), 'without your password'));

        // Senza un'email, o se l'invio non riesce, il collegamento resta
        $senza = $this->nuovoSocio($this->associazione);
        $senza->forceFill(['email' => null])->save();
        TenantNotificationMailer::avvisa($senza, new SchedaCollegataMail($senza, 'Ada'));
        Mail::assertSent(SchedaCollegataMail::class, 1);
        $this->assertStringContainsString('Password dimenticata', (new SchedaCollegataMail($this->socio, 'Ada'))->render());
    }

    public function test_un_amministratore_puo_solo_scollegare(): void
    {
        $this->collega();
        $collega = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($collega)->delete(route('amministratori.area-soci.scollega', $this->utente))->assertForbidden();

        $super = Utente::factory()->superAdmin()->create();
        $this->actingAs($super)->put(route('amministratori.update', $this->utente), ['nome' => $this->utente->nome, 'cognome' => $this->utente->cognome, 'email' => $this->utente->email, 'ruolo' => 'operatore', 'associazione_id' => $this->associazione->id, 'socio_id' => $this->nuovoSocio($this->associazione)->id]);
        $this->assertSame($this->socio->id, $this->utente->fresh()->socio_id, 'Non si può scegliere un\'altra scheda');
        $this->get(route('amministratori.index'))->assertOk()->assertSee(route('amministratori.area-soci.scollega', $this->utente), false);
        $this->delete(route('amministratori.area-soci.scollega', $this->utente))->assertSessionHas('success');
        $this->assertNull($this->utente->fresh()->socio_id);
        $this->nuovoBrowser();

        $this->collega();
        $this->actingAs($this->utente->fresh())->delete(route('profile.area-soci.scollega'))->assertSessionHas('success');
        $this->assertNull($this->utente->fresh()->socio_id);
    }

    public function test_unione_riduzione_ed_esportazione(): void
    {
        $principale = $this->nuovoSocio($this->associazione);
        $this->collega();
        $esito = app(MergeSociService::class)->merge($principale, $this->socio);
        $this->assertNull($this->utente->fresh()->socio_id, 'Non passa da solo alla scheda che resta');
        $this->assertStringContainsString('dal suo profilo', implode(' ', $esito['avvisi']));

        $this->collega(socio: $principale->fresh());
        $this->assertNotNull($this->utente->fresh()->socio_id);
        app(AnonimizzaSocio::class)->riduci($principale->fresh());
        $this->assertNull($this->utente->fresh()->socio_id);
        $this->assertSame([], array_diff(['socio_id', 'socio_impronta'], MappaDati::SEGRETE['utenti']));
    }
}
