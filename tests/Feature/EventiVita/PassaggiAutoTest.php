<?php

namespace Tests\Feature\EventiVita;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\PassaggioAuto;
use App\Models\PostoAuto;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\EventiVita\PassaggioAutoNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\EventiVita\PassaggiAuto;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\VitaSocialeSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/** Passaggi in auto: chi li vede, posti esauriti, rinunce, telefoni, minorenni, eventi annullati, pulizia. */
class PassaggiAutoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Evento $gita;

    private Socio $anna;

    private Socio $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2027-03-01 09:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
        $this->associazione->impostazioni(VitaSocialeSettings::class)->aggiorna(['passaggi' => true]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->syncRoles(['admin_associazione']);
        $this->gita = $this->evento('Gita al lago');
        $this->anna = $this->iscritto('Anna');
        $this->bruno = $this->iscritto('Bruno');
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function evento(string $titolo, array $dati = []): Evento
    {
        return Evento::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => $titolo, 'data_evento' => '2027-03-14 08:00:00', 'data_fine' => null, 'stato_pubblicazione' => 'pubblicato']);
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $nome, array $dati = []): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Neri', 'email' => mb_strtolower($nome).'@example.com', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** @param  array<string, mixed>  $dati */
    private function iscritto(string $nome, array $dati = []): Socio
    {
        $socio = $this->socio($nome, $dati);
        EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->gita->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);

        return $socio;
    }

    private function come(Socio|Account|Utente $chi): self
    {
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');

        return match (true) {
            $chi instanceof Socio => $this->actingAs($chi->unsetRelations(), 'socio'),
            $chi instanceof Account => $this->actingAs($chi, 'account'),
            default => $this->actingAs($chi, 'web')->withSession(['associazione_id' => $this->associazione->id]),
        };
    }

    /** @param  array<string, mixed>  $dati */
    private function offre(Socio $socio, array $dati = []): TestResponse
    {
        return $this->come($socio)->post(route('area-soci.passaggi.store'), $dati + ['voce' => 'evento:'.$this->gita->id, 'posti' => 1, 'partenza' => 'Stazione', 'nota' => 'Alle sette', 'telefono' => '333 111 1111']);
    }

    private function sale(Socio $socio, PassaggioAuto $auto, string $telefono = '333 222 2222'): TestResponse
    {
        return $this->come($socio)->post(route('area-soci.passaggi.sali', $auto), ['telefono' => $telefono]);
    }

    /** @param  array<string, mixed>  $dati */
    private function auto(Socio $guida, array $dati = []): PassaggioAuto
    {
        return PassaggioAuto::create($dati + ['associazione_id' => $this->associazione->id, 'evento_id' => $this->gita->id, 'socio_id' => $guida->id, 'posti' => 2, 'partenza' => 'Stazione', 'telefono' => '333 111 1111']);
    }

    private function scrittoA(string $email, string $momento): void
    {
        Notification::assertSentOnDemand(PassaggioAutoNotification::class, fn (PassaggioAutoNotification $n, array $c, AnonymousNotifiable $a): bool => $a->routes['mail'] === $email && $n->momento === $momento
            && str_contains($n->toMail($a)->introLines[0], '«Gita al lago», domenica 14 marzo') && ! str_contains((string) json_encode($n->toMail($a)->toArray()), '333'));
    }

    public function test_spento_di_base_e_acceso_dallo_staff(): void
    {
        $this->assertFalse(PassaggiAuto::attivi(Associazione::factory()->create()));
        $this->assertFalse(PassaggiAuto::attivi(null));
        $this->come($this->admin)->put(route('passaggi.impostazioni'), ['passaggi' => 0])->assertSessionHas('success', 'Spento.');
        $this->assertFalse(PassaggiAuto::attivi($this->associazione->fresh()));
        $this->come($this->anna)->get(route('area-soci.passaggi'))->assertNotFound();
        $this->offre($this->anna)->assertNotFound();
        $this->get(route('area-soci.dashboard'))->assertDontSee(route('area-soci.passaggi'), false);
        $this->come($this->admin)->put(route('passaggi.impostazioni'), ['passaggi' => 1])->assertSessionHasNoErrors();
        $this->come($this->anna)->get(route('area-soci.passaggi'))->assertOk()->assertSee('Gita al lago')->assertSee('l\'associazione non organizza il viaggio');
    }

    public function test_solo_chi_va_e_solo_eventi_da_fare(): void
    {
        $fuori = $this->socio('Carla');
        $this->come($fuori)->get(route('area-soci.passaggi'))->assertOk()->assertDontSee('Gita al lago');
        $this->offre($fuori)->assertNotFound();
        $auto = $this->auto($this->anna);
        $this->sale($fuori, $auto)->assertNotFound();

        // Chi ha prenotato dal sito conta come chi è segnato dallo staff
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $fuori->id]);
        $prenotazione = Prenotazione::factory()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->gita->id, 'account_id' => $account->id, 'stato' => Prenotazione::STATO_CONFERMATA]);
        $this->sale($fuori, $auto)->assertSessionHas('success');
        $this->assertTrue(app(PassaggiAuto::class)->iscritti($this->gita)->contains($fuori->id));
        $prenotazione->update(['stato' => Prenotazione::STATO_ANNULLATA]);
        $this->assertFalse(app(PassaggiAuto::class)->iscritti($this->gita)->contains($fuori->id));

        foreach (['Passato' => ['data_evento' => '2027-02-20 08:00:00'], 'Bozza' => ['stato_pubblicazione' => 'bozza'], 'Saltato' => ['annullato_at' => now()]] as $titolo => $dati) {
            $evento = $this->evento($titolo, $dati);
            EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $this->anna->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
            $this->come($this->anna)->get(route('area-soci.passaggi'))->assertDontSee($titolo);
            $this->offre($this->anna, ['voce' => 'evento:'.$evento->id])->assertNotFound();
        }
        $this->offre($this->anna, ['voce' => 'altro'])->assertNotFound();
    }

    public function test_offerta_posti_esauriti_e_telefoni(): void
    {
        $this->offre($this->anna, ['posti' => 9, 'partenza' => '', 'telefono' => 'boh'])->assertSessionHasErrors(['posti', 'partenza', 'telefono']);
        $this->offre($this->anna)->assertSessionHas('success');
        $auto = PassaggioAuto::query()->sole();
        $this->offre($this->anna)->assertSessionHasErrors(['passaggio' => 'Hai già un\'auto per questo appuntamento.']);
        $this->sale($this->anna, $auto)->assertSessionHasErrors('passaggio');

        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertSee('Anna Neri')->assertSee('Stazione')->assertSee('posti liberi: 1')->assertDontSee('333 111 1111');
        $this->sale($this->bruno, $auto, '')->assertSessionHasErrors('telefono');
        $this->sale($this->bruno, $auto)->assertSessionHas('success');
        $this->scrittoA('anna@example.com', PassaggioAutoNotification::PRESO);
        $this->get(route('area-soci.passaggi'))->assertSee('333 111 1111')->assertSee('Hai un posto qui.');
        $this->come($this->anna)->get(route('area-soci.passaggi'))->assertSee('Bruno Neri')->assertSee('333 222 2222');

        // Un altro iscritto vede l'auto piena, ma né i telefoni né chi c'è dentro
        $carla = $this->iscritto('Carla');
        $this->come($carla)->get(route('area-soci.passaggi'))->assertSee('al completo')->assertDontSee('333 111')->assertDontSee('333 222')->assertDontSee('Bruno Neri');
        $this->sale($carla, $auto)->assertSessionHasErrors(['passaggio' => 'In quest\'auto non c\'è più posto.']);
        $this->offre($this->bruno)->assertSessionHasErrors('passaggio');
        $this->assertSame(1, PostoAuto::query()->count());
    }

    public function test_rinunce_da_tutte_e_due_le_parti(): void
    {
        $auto = $this->auto($this->anna);
        $carla = $this->iscritto('Carla');
        $this->sale($this->bruno, $auto);
        $posto = PostoAuto::query()->sole();
        $this->come($carla)->delete(route('area-soci.passaggi.libera', $posto))->assertNotFound();
        $this->delete(route('area-soci.passaggi.destroy', $auto))->assertNotFound();

        $this->come($this->bruno)->delete(route('area-soci.passaggi.libera', $posto))->assertSessionHas('success', 'Posto liberato.');
        $this->scrittoA('anna@example.com', PassaggioAutoNotification::LASCIATO);
        $this->sale($this->bruno, $auto)->assertSessionHas('success');
        $this->come($this->anna)->delete(route('area-soci.passaggi.libera', PostoAuto::query()->sole()))->assertSessionHas('success');
        $this->scrittoA('bruno@example.com', PassaggioAutoNotification::TOLTO);

        $this->sale($carla, $auto)->assertSessionHas('success');
        $this->come($this->anna)->delete(route('area-soci.passaggi.destroy', $auto))->assertSessionHas('success');
        $this->scrittoA('carla@example.com', PassaggioAutoNotification::RITIRATO);
        $this->assertSame([0, 0], [PassaggioAuto::query()->count(), PostoAuto::query()->count()]);
    }

    public function test_chi_guida_si_ritira_o_evento_annullato(): void
    {
        $auto = $this->auto($this->anna);
        $this->sale($this->bruno, $auto);
        $carla = $this->iscritto('Carla');
        EventoPartecipante::query()->where('socio_id', $this->anna->id)->update(['stato_partecipazione' => EventoPartecipante::STATO_NON_PARTECIPA]);
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertSee('Chi guida non risulta più iscritto');
        $this->come($carla)->get(route('area-soci.passaggi'))->assertDontSee('Anna Neri');
        $this->sale($carla, $auto)->assertSessionHasErrors('passaggio');

        $this->gita->update(['annullato_at' => now()]);
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertOk()->assertDontSee('Gita al lago');
        $this->sale($carla, $auto)->assertNotFound();
    }

    public function test_minorenni_e_parole_del_tutore(): void
    {
        $figlio = $this->iscritto('Leo', ['data_nascita' => '2015-05-05']);
        $genitore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Gina', 'cognome' => 'Verdi', 'email' => 'genitore@example.com', 'telefono' => '333 999 9999']);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $genitore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $auto = $this->auto($this->anna);
        $this->come($figlio)->get(route('area-soci.passaggi'))->assertOk()->assertSee('chi ne ha la tutela')->assertDontSee('Prendo un posto');
        $this->sale($figlio, $auto)->assertForbidden();
        $this->offre($figlio)->assertForbidden();

        $this->come($genitore)->get(route('pubblico.account.tutele.passaggi', ['circolo', $tutela]))->assertOk()->assertSee('333 999 9999')->assertSee('Prendo un posto');
        $this->post(route('pubblico.account.tutele.passaggi.sali', ['circolo', $tutela, $auto]), ['telefono' => '333 999 9999'])->assertSessionHas('success');
        $posto = PostoAuto::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$figlio->id, $genitore->id, true], [$posto->socio_id, $posto->account_id, $posto->da_tutore]);
        $this->come($figlio)->get(route('area-soci.passaggi'))->assertDontSee('333 111 1111');
        $this->delete(route('area-soci.passaggi.libera', $posto))->assertForbidden();
        $this->come($genitore)->delete(route('pubblico.account.tutele.passaggi.libera', ['circolo', $tutela, $posto]))->assertSessionHas('success');

        // Quando guida il genitore, il nome che si legge è il suo
        $this->post(route('pubblico.account.tutele.passaggi.store', ['circolo', $tutela]), ['voce' => 'evento:'.$this->gita->id, 'posti' => 2, 'partenza' => 'Casa nostra', 'telefono' => '333 999 9999'])->assertSessionHas('success');
        $suo = PassaggioAuto::query()->withoutGlobalScopes()->where('socio_id', $figlio->id)->sole();
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertSee('Gina Verdi')->assertDontSee('Leo Neri');
        $dati = app(DatiPersonali::class);
        $this->assertStringNotContainsString('Casa nostra', (string) json_encode($dati->socio($figlio->fresh())));
        $this->assertStringContainsString('Casa nostra', (string) json_encode($dati->account($genitore->fresh())));
        $genitore->fresh()->anonimizza();
        $this->assertNull($suo->fresh());
    }

    public function test_tutela_finita(): void
    {
        $figlio = $this->iscritto('Leo', ['data_nascita' => '2015-05-05']);
        $figlia = $this->iscritto('Mia', ['data_nascita' => '2016-05-05']);
        $genitore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Gina', 'cognome' => 'Verdi']);
        foreach ([$figlio, $figlia] as $minore) {
            Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $genitore->id, 'socio_id' => $minore->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        }
        $sua = $this->auto($figlio, ['account_id' => $genitore->id, 'da_tutore' => true]);
        $this->sale($this->bruno, $sua)->assertSessionHas('success');
        $diAnna = $this->auto($this->anna);
        $posto = PostoAuto::create(['associazione_id' => $this->associazione->id, 'passaggio_id' => $diAnna->id, 'socio_id' => $figlia->id, 'account_id' => $genitore->id, 'da_tutore' => true, 'telefono' => '333 999 9999']);
        $this->artisan('passaggi:pulisci')->assertSuccessful();
        $this->assertNotNull($sua->fresh());

        Tutela::query()->withoutGlobalScopes()->update(['revocata_at' => now()]);
        $carla = $this->iscritto('Carla');
        $this->come($carla)->get(route('area-soci.passaggi'))->assertDontSee('Gina Verdi');
        $this->sale($carla, $sua)->assertSessionHasErrors('passaggio');
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertSee('Chi guida non risulta più iscritto');

        // Nella notte l'auto e il posto se ne vanno, e chi resta lo sa
        $this->artisan('passaggi:pulisci')->assertSuccessful();
        $this->assertSame([null, null], [$sua->fresh(), $posto->fresh()]);
        $this->scrittoA('bruno@example.com', PassaggioAutoNotification::RITIRATO);
        $this->scrittoA('anna@example.com', PassaggioAutoNotification::LASCIATO);
    }

    public function test_account_del_tutore_disattivato(): void
    {
        $figlio = $this->iscritto('Leo', ['data_nascita' => '2015-05-05']);
        $genitore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Gina', 'cognome' => 'Verdi']);
        Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $genitore->id, 'socio_id' => $figlio->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $sua = $this->auto($figlio, ['account_id' => $genitore->id, 'da_tutore' => true]);
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertSee('Gina Verdi');

        $genitore->forceFill(['attivo' => false])->save();
        $this->come($this->bruno)->get(route('area-soci.passaggi'))->assertDontSee('Gina Verdi');
        $this->sale($this->bruno, $sua)->assertSessionHasErrors('passaggio');
        $this->artisan('passaggi:pulisci')->assertSuccessful();
        $this->assertNull($sua->fresh());
    }

    public function test_gara_di_una_squadra(): void
    {
        $this->attivaAsd($this->associazione);
        $squadra = Squadra::create(['associazione_id' => $this->associazione->id, 'nome' => 'Under 14']);
        $gara = Convocazione::create(['associazione_id' => $this->associazione->id, 'squadra_id' => $squadra->id, 'titolo' => 'Trofeo', 'ritrovo' => '2027-03-07 08:30:00', 'inizio' => '2027-03-07 10:00:00', 'rispondi_entro' => '2027-03-06', 'creata_da' => 'Mister']);
        foreach ([[$this->anna, Convocato::PRESENTE], [$this->bruno, Convocato::ASSENTE]] as [$socio, $stato]) {
            Convocato::create(['associazione_id' => $this->associazione->id, 'convocazione_id' => $gara->id, 'socio_id' => $socio->id, 'stato' => $stato]);
        }
        // Prima la gara, che è più vicina; l'ora è quella del ritrovo
        $this->come($this->anna)->get(route('area-soci.passaggi'))->assertSeeInOrder(['Trofeo', '7 marzo, 8:30', 'Gita al lago']);
        $this->offre($this->anna, ['voce' => 'gara:'.$gara->id])->assertSessionHas('success');
        $auto = PassaggioAuto::query()->sole();
        $this->assertSame([$gara->id, null], [$auto->convocazione_id, $auto->evento_id]);
        $this->sale($this->bruno, $auto)->assertNotFound();
        $this->come($this->admin)->get(route('passaggi.index'))->assertSee('Trofeo');
        $gara->update(['annullata' => true]);
        $this->come($this->anna)->get(route('area-soci.passaggi'))->assertDontSee('Trofeo');
    }

    public function test_quadro_per_chi_organizza(): void
    {
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $nora = $this->iscritto('Nora', ['sede_id' => $nord->id]);
        $this->come($this->admin)->get(route('passaggi.index'))->assertOk()->assertSee('Nessuno ha ancora offerto');
        $auto = $this->auto($this->anna);
        $this->sale($this->bruno, $auto);
        $this->assertSame([$nora->id], app(PassaggiAuto::class)->aPiedi($this->gita)->all());
        $this->come($this->admin)->get(route('passaggi.index'))->assertSee('Gita al lago')->assertSee('Anna Neri da Stazione: posti occupati 1 su 2')->assertSee('Soci senza passaggio: 1')->assertSee('Nora Neri')->assertDontSee('333 111')->assertDontSee('333 222');

        // Chi vede una sede conta tutti ma legge solo i nomi dei suoi
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $this->anna->update(['sede_id' => $sud->id]);
        $this->bruno->update(['sede_id' => $sud->id]);
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles([]);
        $limitato->syncPermissions(['eventi.view', 'eventi.update', 'soci.view']);
        $limitato->assegnaSedi([$nord->id]);
        $this->come($limitato->fresh())->get(route('passaggi.index'))->assertOk()->assertSee('auto di un\'altra sede')->assertDontSee('Anna Neri')->assertDontSee('Bruno Neri')->assertDontSee('Stazione');
        $this->put(route('passaggi.impostazioni'), ['passaggi' => 0])->assertForbidden();
        $limitato->syncPermissions([]);
        $this->come($limitato->fresh())->get(route('passaggi.index'))->assertForbidden();
    }

    public function test_pulizia_unione_e_anonimizzazione(): void
    {
        $lunga = $this->evento('Lunga', ['data_evento' => '2027-03-14 08:00:00', 'data_fine' => '2027-03-20 08:00:00']);
        $this->auto($this->anna);
        $restata = $this->auto($this->bruno, ['evento_id' => $lunga->id]);
        PostoAuto::create(['associazione_id' => $this->associazione->id, 'passaggio_id' => $restata->id, 'socio_id' => $this->anna->id, 'telefono' => '333 111 1111']);
        $this->travelTo('2027-03-21 06:00:00');
        $this->artisan('passaggi:pulisci')->expectsOutput('Passaggi cancellati: 0')->assertSuccessful();
        $this->travelTo('2027-03-21 09:00:00');
        $this->artisan('passaggi:pulisci')->expectsOutput('Passaggi cancellati: 1');
        $this->assertSame([$restata->id], PassaggioAuto::query()->pluck('id')->all());

        $carla = $this->socio('Carla');
        app(MergeSociService::class)->merge($carla, $this->anna);
        $this->assertSame($carla->id, PostoAuto::query()->sole()->socio_id);
        app(AnonimizzaSocio::class)->riduci($carla->fresh());
        $this->assertSame(0, PostoAuto::query()->count());
        app(AnonimizzaSocio::class)->riduci($this->bruno->fresh());
        $this->assertSame(0, PassaggioAuto::query()->count());
    }
}
