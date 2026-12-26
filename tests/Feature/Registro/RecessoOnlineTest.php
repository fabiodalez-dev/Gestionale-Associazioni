<?php

namespace Tests\Feature\Registro;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Registro\RecessoNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\RecessoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Dimissioni chieste online, ritirate o registrate dalla segreteria. */
class RecessoOnlineTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'Password-di-prova-1';

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->admin = $this->admin($this->associazione->id);
        $this->socio = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri', 'email' => 'anna@example.com']);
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
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => self::PASSWORD]);
    }

    private function admin(string $associazioneId): Utente
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazioneId]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);

        return $admin;
    }

    private function come(Utente|Socio|Account $chi): static
    {
        $this->esci();
        $guardia = match (true) {
            $chi instanceof Utente => 'web',
            $chi instanceof Socio => 'socio',
            default => 'account',
        };

        // Come in una richiesta vera: niente impostazioni lette prima
        $chi->unsetRelations();

        return $this->actingAs($chi, $guardia)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    private function esci(): void
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->flushSession();
    }

    private function accendi(): void
    {
        $this->come($this->admin)->put(route('cessazioni.recesso.impostazioni'), ['attivo' => '1', 'testo' => 'La quota di quest anno resta dovuta.', 'regola_data' => 'Dalla fine del mese.'])->assertSessionHas('success');
    }

    /** @param  array<string, mixed>  $dati */
    private function chiedi(array $dati = []): TestResponse
    {
        return $this->come($this->socio->fresh())->post(route('area-soci.recesso.store'), $dati + ['password' => self::PASSWORD, 'motivo' => 'Cambio città']);
    }

    private function aperta(): RichiestaRecesso
    {
        return RichiestaRecesso::allTenants()->aperte()->sole();
    }

    /** @param  array<string, mixed>  $dati */
    private function registra(array $dati = []): TestResponse
    {
        return $this->come($this->admin)->post(route('cessazioni.store'), $dati + ['socio_id' => $this->socio->id, 'tipo' => 'dimissioni', 'data' => '2026-11-10']);
    }

    private function scritteA(string $indirizzo, string $passo): int
    {
        return Notification::sent(new AnonymousNotifiable, RecessoNotification::class, fn (RecessoNotification $n, array $canali, AnonymousNotifiable $a): bool => $a->routes['mail'] === $indirizzo && $n->passo === $passo)->count();
    }

    private function linkRicevuto(): string
    {
        $link = '';
        Notification::assertSentTo(new AnonymousNotifiable, RecessoNotification::class, function (RecessoNotification $n, array $canali, AnonymousNotifiable $a) use (&$link): bool {
            $link = $n->passo === RecessoNotification::LINK ? $n->toMail($a)->actionUrl : $link;

            return $link !== '';
        });

        return $link;
    }

    public function test_spento_in_partenza_e_non_si_accende_senza_testo(): void
    {
        $this->come($this->socio)->get(route('area-soci.profilo'))->assertOk()->assertDontSee('Lascio l');
        $this->get(route('area-soci.recesso'))->assertNotFound();
        $this->post(route('area-soci.recesso.store'), ['password' => self::PASSWORD])->assertNotFound();
        $this->come($this->admin)->put(route('cessazioni.recesso.impostazioni'), ['attivo' => '1', 'testo' => ''])->assertSessionHasErrors('testo', null, 'recesso');
        $this->assertFalse($this->associazione->fresh()->impostazioni(RecessoSettings::class)->attivo);
    }

    public function test_richiesta_con_password_registrazione_ed_email(): void
    {
        $this->accendi();
        $this->come($this->socio)->get(route('area-soci.profilo'))->assertSee(route('area-soci.recesso'));
        $this->get(route('area-soci.recesso'))->assertOk()->assertSee('La quota di quest anno resta dovuta.')->assertSee('Dalla fine del mese.');
        $this->chiedi(['password' => 'sbagliata'])->assertSessionHasErrors('password');
        $this->assertSame(0, RichiestaRecesso::allTenants()->count());
        $this->chiedi()->assertSessionHas('success');
        $this->chiedi()->assertSessionHas('warning');
        $richiesta = $this->aperta();
        $this->assertSame(['Anna Neri', 'Cambio città'], [$richiesta->richiedente, $richiesta->motivo]);
        // La richiesta non cambia niente
        $this->assertSame(Socio::STATO_ATTIVO, $this->socio->fresh()->stato);
        $this->assertSame(0, Cessazione::allTenants()->count());
        Notification::assertSentToTimes($this->admin, RecessoNotification::class, 1);
        $this->assertSame(1, $this->scritteA('anna@example.com', RecessoNotification::RICEVUTA));

        // In Cessazioni la finestra è già compilata
        $this->come($this->admin)->get(route('cessazioni.index'))->assertOk()->assertSee('Dimissioni chieste online')->assertSee('Cambio città');
        $this->get(route('cessazioni.index', ['recesso' => $richiesta->id]))->assertOk()
            ->assertSee('value="'.$richiesta->id.'"', false)->assertSee('Dimissioni chieste online il 10/11/2026')->assertSee('La regola che hai scritto');
        // Le dimissioni valgono da fine mese: si registrano quel giorno, e intanto non cambia niente
        foreach ([['recesso_id' => $richiesta->id], []] as $da) {
            $this->registra($da + ['data' => '2026-11-30'])->assertSessionHasErrors('data');
        }
        $this->assertSame([Socio::STATO_ATTIVO, 0], [$this->socio->fresh()->stato, Cessazione::allTenants()->count()]);
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->registra(['recesso_id' => $richiesta->id, 'data' => '2026-11-30'])->assertSessionHas('success');
        $cessazione = Cessazione::allTenants()->sole();
        $this->assertSame('2026-11-30', $cessazione->data->toDateString());
        $this->assertSame($cessazione->id, $richiesta->fresh()->cessazione_id);
        $this->assertNotNull($richiesta->fresh()->registrata_at);
        $this->assertSame(Socio::STATO_RADIATO, $this->socio->fresh()->stato);
        $this->assertSame(1, $this->scritteA('anna@example.com', RecessoNotification::REGISTRATA));
        $mail = (new RecessoNotification($richiesta->fresh(), RecessoNotification::REGISTRATA))->toMail(new AnonymousNotifiable)->render();
        $this->assertStringContainsString('30/11/2026', (string) $mail);
        $this->get(route('cessazioni.index'))->assertDontSee('Dimissioni chieste online');
    }

    public function test_ritiro_prima_della_registrazione(): void
    {
        $this->accendi();
        $this->chiedi();
        $richiesta = $this->aperta();
        $this->get(route('area-soci.recesso'))->assertSee('Ritira la richiesta')->assertDontSee('La tua password');
        $this->delete(route('area-soci.recesso.ritira'))->assertSessionHas('success');
        $this->delete(route('area-soci.recesso.ritira'))->assertSessionHas('warning');
        $this->assertNotNull($richiesta->fresh()->ritirata_at);

        // La finestra era già aperta: la cessazione non passa
        $this->registra(['recesso_id' => $richiesta->id])->assertSessionHas('error');
        $this->assertSame(0, Cessazione::allTenants()->count());
        $this->assertSame(Socio::STATO_ATTIVO, $this->socio->fresh()->stato);

        // Ritirata a voce: la segna la segreteria e chi ha chiesto lo sa
        $this->chiedi()->assertSessionHas('success');
        $seconda = $this->aperta();
        $this->come($this->admin)->post(route('cessazioni.recesso.ritirata', $seconda))->assertSessionHas('success');
        $this->assertSame($this->admin->id, $seconda->fresh()->ritirata_da);
        $this->assertSame(1, $this->scritteA('anna@example.com', RecessoNotification::RITIRATA));
        $this->post(route('cessazioni.recesso.ritirata', $seconda))->assertSessionHas('warning');

        // Spenta la funzione, una richiesta aperta si ritira ancora
        $this->chiedi();
        $this->come($this->admin)->put(route('cessazioni.recesso.impostazioni'), ['testo' => 'x']);
        $this->come($this->socio->fresh())->get(route('area-soci.recesso'))->assertOk()->assertSee('Ritira la richiesta');
        $this->delete(route('area-soci.recesso.ritira'))->assertRedirect(route('area-soci.documenti'))->assertSessionHas('success');
    }

    public function test_dopo_la_registrazione_non_si_ritira_e_un_altra_cessazione_chiude_la_richiesta(): void
    {
        $this->accendi();
        $this->chiedi();
        $richiesta = $this->aperta();
        $this->registra(['tipo' => 'decesso'])->assertSessionHas('success');
        $this->assertNotNull($richiesta->fresh()->registrata_at);
        // Nessuna email di dimissioni registrate se l'uscita ha un altro motivo
        $this->assertSame(0, $this->scritteA('anna@example.com', RecessoNotification::REGISTRATA));
        $this->post(route('cessazioni.recesso.ritirata', $richiesta))->assertSessionHas('warning');
        $this->assertNull($richiesta->fresh()->ritirata_at);
    }

    public function test_conferma_con_link_per_chi_non_ricorda_la_password(): void
    {
        $this->accendi();
        $this->come($this->socio)->get(route('area-soci.recesso'))->assertSee('La tua password')->assertSee('Conferma con un link via email');
        $this->chiedi(['conferma' => 'link', 'password' => null])->assertSessionHas('success');
        $richiesta = RichiestaRecesso::allTenants()->sole();
        $this->assertNull($richiesta->confermata_at);
        Notification::assertNotSentTo($this->admin, RecessoNotification::class);
        $this->come($this->admin)->get(route('cessazioni.index'))->assertDontSee('Dimissioni chieste online');

        $link = $this->linkRicevuto();
        $this->esci();
        $this->get(route('recesso.link', $richiesta->id))->assertForbidden();
        // Aprire il link non basta: un programma di posta lo può aprire da solo
        $this->get($link)->assertOk()->assertSee('Conferma la richiesta');
        $this->assertNull($richiesta->fresh()->confermata_at);
        $this->post($link)->assertSessionHas('success');
        $this->post($link)->assertSessionHas('warning');
        $this->assertNotNull($richiesta->fresh()->confermata_at);
        Notification::assertSentToTimes($this->admin, RecessoNotification::class, 1);
        $this->get($link)->assertSee('è alla segreteria');
        $this->come($this->socio->fresh())->delete(route('area-soci.recesso.ritira'))->assertSessionHas('success');
        $this->esci();
        $this->get($link)->assertOk()->assertSee('è chiusa')->assertDontSee('è alla segreteria');
        Carbon::setTestNow('2026-11-10 11:01:00');
        $this->get($link)->assertForbidden();
    }

    public function test_senza_un_indirizzo_che_funziona_non_si_promette_un_link(): void
    {
        $this->accendi();
        $this->socio->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->save();
        $this->come($this->socio->fresh())->get(route('area-soci.recesso'))->assertOk()->assertSee('La tua password')->assertDontSee('Conferma con un link via email');
        $this->chiedi(['conferma' => 'link', 'password' => null])->assertSessionHasErrors('password');
        $this->assertSame(0, RichiestaRecesso::allTenants()->count());
    }

    public function test_un_socio_nel_cestino_non_resta_in_elenco(): void
    {
        $this->accendi();
        $this->chiedi();
        $this->socio->delete();
        $this->come($this->admin)->get(route('cessazioni.index'))->assertOk()->assertDontSee('Cambio città');
        $this->socio->restore();
        $this->get(route('cessazioni.index'))->assertSee('Cambio città');
    }

    public function test_una_richiesta_mai_confermata_si_cancella_dopo_un_giorno(): void
    {
        $this->accendi();
        $this->chiedi(['conferma' => 'link', 'password' => null]);
        $prova = fn () => $this->artisan('model:prune', ['--model' => [RichiestaRecesso::class]])->assertSuccessful();
        $prova();
        $this->assertSame(1, RichiestaRecesso::allTenants()->count());
        Carbon::setTestNow('2026-11-11 10:01:00');
        $prova();
        $this->assertSame(0, RichiestaRecesso::allTenants()->count());
    }

    public function test_limite_ai_tentativi(): void
    {
        $this->accendi();
        foreach (range(1, 5) as $_) {
            $this->chiedi(['password' => 'sbagliata']);
        }
        $this->chiedi()->assertSessionHasErrors(['password' => 'Troppi tentativi: riprova tra qualche minuto.']);
        $this->assertSame(0, RichiestaRecesso::allTenants()->count());
    }

    public function test_per_un_minorenne_chiede_il_tutore_e_un_tutore_revocato_no(): void
    {
        $this->accendi();
        $figlio = $this->socio(['nome' => 'Leo', 'cognome' => 'Blu', 'data_nascita' => '2012-05-05', 'email' => 'leo@example.com']);
        [$ugo, $ada] = array_map(function (string $nome) use ($figlio): array {
            $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Blu', 'email' => strtolower($nome).'@example.com', 'password' => self::PASSWORD]);
            $tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $account->id, 'socio_id' => $figlio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);

            return [$account, "/a/{$this->associazione->slug}/account/tutele/{$tutela->id}/recesso", $tutela];
        }, ['Ugo', 'Ada']);

        $this->come($figlio)->get(route('area-soci.recesso'))->assertOk()->assertSee('la fa chi ne ha la tutela')->assertDontSee('La tua password');
        $this->post(route('area-soci.recesso.store'), ['password' => self::PASSWORD])->assertForbidden();
        $this->come($ugo[0])->post($ugo[1], ['password' => self::PASSWORD, 'motivo' => 'Motivo riservato'])->assertSessionHas('success');
        $richiesta = $this->aperta();
        $this->assertSame([$figlio->id, true, 'Ugo Blu (per Leo Blu)'], [$richiesta->socio_id, $richiesta->da_tutore, $richiesta->richiedente]);

        // L'altro tutore vede che c'è, non il motivo, e non la ritira
        $this->come($ada[0])->get($ada[1])->assertOk()->assertSee('Richiesta in attesa')->assertDontSee('Motivo riservato')->assertDontSee('Ritira la richiesta');
        $this->delete($ada[1])->assertForbidden();
        $this->assertArrayNotHasKey('motivo', app(DatiPersonali::class)->socio($figlio)['richieste_di_recesso'][0]);

        $ugo[2]->update(['revocata_at' => now()]);
        $this->come($ugo[0])->get($ugo[1])->assertNotFound();
        $this->delete($ugo[1])->assertNotFound();
        $this->come($this->admin)->get(route('cessazioni.index'))->assertSee('non ha più la tutela');
        // Ora può ritirarla chi ha ancora la tutela, e all'ex tutore non si scrive più
        $this->post(route('cessazioni.store'), ['socio_id' => $this->socio->id, 'tipo' => 'dimissioni', 'data' => '2026-11-30', 'recesso_id' => $richiesta->id])->assertSessionHas('error');
        $this->come($ada[0])->delete($ada[1])->assertSessionHas('success');
        $this->assertNotNull($richiesta->fresh()->ritirata_at);
        $this->assertNull($richiesta->fresh()->indirizzo());
    }

    public function test_permessi_sede_e_altra_associazione(): void
    {
        $this->accendi();
        $this->chiedi();
        $richiesta = $this->aperta();
        $altra = Associazione::factory()->create();
        $estraneo = $this->admin($altra->id);
        $this->come($estraneo)->get(route('cessazioni.index', ['recesso' => $richiesta->id]))->assertOk()->assertDontSee('Anna Neri');
        $this->post(route('cessazioni.recesso.ritirata', $richiesta))->assertNotFound();

        $consigliere = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'consigliere']);
        $consigliere->assignRole('consigliere');
        $this->come($consigliere)->get(route('cessazioni.index'))->assertOk()->assertDontSee('Segna come ritirata');
        $this->post(route('cessazioni.recesso.ritirata', $richiesta))->assertForbidden();
        $this->put(route('cessazioni.recesso.impostazioni'), ['testo' => 'x'])->assertForbidden();

        // Chi segue un'altra sede non vede la richiesta e non cambia i testi di tutti
        $limitato = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'segretario']);
        $limitato->assignRole('segretario');
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $nord = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $limitato->sedi()->attach($nord->id);
        $this->socio->update(['sede_id' => $sud->id]);
        $this->come($limitato->fresh())->get(route('cessazioni.index'))->assertOk()->assertDontSee('Anna Neri');
        $this->post(route('cessazioni.recesso.ritirata', $richiesta))->assertNotFound();
        $this->put(route('cessazioni.recesso.impostazioni'), ['testo' => 'x'])->assertForbidden();
        $this->assertNull($richiesta->fresh()->ritirata_at);
    }

    public function test_dati_personali_unione_e_riduzione(): void
    {
        $this->accendi();
        $this->chiedi();
        $richiesta = $this->aperta();
        $this->assertSame('Cambio città', app(DatiPersonali::class)->socio($this->socio)['richieste_di_recesso'][0]['motivo']);

        $principale = $this->socio(['nome' => 'Anna', 'cognome' => 'Neri']);
        $this->come($this->admin);
        app(MergeSociService::class)->merge($principale, $this->socio);
        $this->assertSame($principale->id, $richiesta->fresh()->socio_id);
        app(AnonimizzaSocio::class)->riduci($principale->fresh());
        $this->assertNull($richiesta->fresh()->motivo);
        $this->assertNull($richiesta->fresh()->richiedente);
    }
}
