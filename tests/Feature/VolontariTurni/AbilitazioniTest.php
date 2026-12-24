<?php

namespace Tests\Feature\VolontariTurni;

use App\Http\Controllers\Economia\ScadenzarioController;
use App\Models\Abilitazione;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Istruttore;
use App\Models\Mansione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Models\Turno;
use App\Models\Utente;
use App\Notifications\VolontariTurni\AbilitazioneInScadenzaNotification;
use App\Notifications\VolontariTurni\AbilitazioniInScadenzaNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Catalogo, requisiti, avvisi, promemoria e controlli riservati. */
class AbilitazioniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $anna;

    private TipoAbilitazione $soccorso;

    private TipoAbilitazione $casellario;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-03-01 09:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->utente('admin_associazione');
        $this->anna = $this->socio('Anna');
        $this->soccorso = $this->tipo('Primo soccorso', ['durata_mesi' => 24]);
        $this->casellario = $this->tipo('Certificato del casellario', ['riservata' => true]);
        $this->come($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function utente(string $ruolo, array $altro = []): Utente
    {
        $fabbrica = $ruolo === 'admin_associazione' ? Utente::factory()->adminAssociazione() : Utente::factory();
        $utente = $fabbrica->create($altro + ['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo === 'admin_associazione' ? $ruolo : 'operatore']);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function socio(string $nome, array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Rossi', 'stato' => Socio::STATO_ATTIVO, 'volontario_attivo' => true, 'email' => mb_strtolower($nome).'@example.org', 'email_opt_out' => false]);
    }

    /** @param  array<string, mixed>  $altro */
    private function tipo(string $nome, array $altro = []): TipoAbilitazione
    {
        return TipoAbilitazione::query()->create($altro + ['associazione_id' => $this->associazione->id, 'nome' => $nome])->refresh();
    }

    private function istruttore(string $nome = 'Ivo', ?Socio $socio = null): Istruttore
    {
        return Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Bianchi', 'email' => mb_strtolower($nome).'@example.org', 'socio_id' => $socio?->id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function abilitazione(Socio|Istruttore $persona, TipoAbilitazione $tipo, ?string $scade, array $altro = []): Abilitazione
    {
        return Abilitazione::query()->create($altro + [
            'associazione_id' => $this->associazione->id, 'tipo_id' => $tipo->id, 'conseguita_il' => '2025-04-01', 'scade_il' => $scade, 'registrata_da' => 'Prova',
            $persona instanceof Socio ? 'socio_id' : 'istruttore_id' => $persona->id,
        ]);
    }

    private function turno(string $data = '2027-03-10'): Turno
    {
        $mansione = Mansione::query()->firstOrCreate(['associazione_id' => $this->associazione->id, 'nome' => 'Infermeria']);
        $mansione->requisiti()->sync([$this->soccorso->id, $this->casellario->id]);

        return Turno::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Sagra', 'data' => $data, 'ora_inizio' => '10:00', 'ora_fine' => '12:00', 'posti' => 5, 'mansione_id' => $mansione->id, 'stato' => 'aperto']);
    }

    public function test_la_scadenza_viene_dalla_durata_e_i_doppioni_si_rifiutano(): void
    {
        $url = route('abilitazioni.socio.store', $this->anna);
        $dati = ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2027-02-28', 'ente' => 'Croce Rossa'];
        $this->post($url, $dati)->assertSessionHasNoErrors();
        $prima = Abilitazione::query()->sole();
        $this->assertSame(['2029-02-28', 'Croce Rossa', $this->admin->nome_completo], [$prima->scade_il->toDateString(), $prima->ente, $prima->registrata_da]);

        $this->post($url, $dati)->assertSessionHasErrors('conseguita_il');
        $this->post($url, ['conseguita_il' => '2027-04-01'] + $dati)->assertSessionHasErrors('conseguita_il');
        $this->get(route('abilitazioni.socio', $this->anna))->assertOk()->assertSee('Croce Rossa')->assertSee('28/02/2029');
        $this->get(route('allegati.index', ['abilitazioni', $prima->id]))->assertOk()->assertSee('Primo soccorso di');
    }

    public function test_un_turno_a_chi_non_ha_il_requisito_mostra_un_avviso(): void
    {
        $turno = $this->turno();
        $this->post(route('turni.assegna', $turno), ['socio_id' => $this->anna->id, 'conferma' => 1])
            ->assertSessionHas('success')->assertSessionHas('warning', fn (string $a) => str_contains($a, ': mancano Certificato del casellario, Primo soccorso.'));
        $this->get(route('turni.show', $turno))->assertOk()->assertSee('Manca: Certificato del casellario, Primo soccorso');

        // Conta il giorno del turno, non oggi
        $this->abilitazione($this->anna, $this->soccorso, '2027-03-09');
        $this->get(route('turni.show', $turno))->assertSee('Primo soccorso');
        $this->abilitazione($this->anna, $this->soccorso, '2027-03-10');
        $this->get(route('turni.show', $turno))->assertDontSee('Primo soccorso');

        // Chi non ha il permesso non legge di che controllo si tratta
        $this->come($this->utente('operatore'));
        $this->get(route('turni.show', $turno))->assertSee('un controllo riservato')->assertDontSee('casellario');
        $this->abilitazione($this->anna, $this->casellario, null);
        $this->post(route('turni.assegna', $turno), ['socio_id' => $this->anna->id])->assertSessionMissing('warning');
    }

    public function test_un_corso_a_un_istruttore_esterno_senza_requisito_mostra_un_avviso(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => Corso::STATO_ATTIVO]);
        $this->put(route('abilitazioni.tipi.update', $this->soccorso), ['nome' => 'Primo soccorso', 'durata_mesi' => 24, 'corsi' => [$corso->id]])->assertSessionHasNoErrors();
        $ivo = $this->istruttore();
        $this->post(route('istruttori.corsi.store', $ivo), ['corso_id' => $corso->id])->assertSessionHas('warning', 'Bianchi Ivo: manca Primo soccorso.');
        $this->get(route('istruttori.show', $ivo))->assertSee('Manca: Primo soccorso');
        $this->get(route('abilitazioni.index', ['da_sistemare' => 1]))->assertOk()->assertSee('Bianchi Ivo')->assertDontSee('Rossi Anna');

        $this->post(route('abilitazioni.istruttore.store', $ivo), ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2027-01-10'])->assertSessionHasNoErrors();
        $this->get(route('istruttori.show', $ivo))->assertDontSee('Manca: Primo soccorso');
        $this->get(route('abilitazioni.istruttore', $ivo))->assertOk()->assertSee('10/01/2029');

        // L'operatore non vede gli istruttori, quindi nemmeno le loro righe
        $this->come($this->utente('operatore'));
        $this->get(route('abilitazioni.index'))->assertOk()->assertSee('Rossi Anna')->assertDontSee('Bianchi Ivo');
        $this->get(route('abilitazioni.istruttore', $ivo))->assertForbidden();
        $this->delete(route('abilitazioni.destroy', Abilitazione::query()->withoutGlobalScopes()->sole()))->assertForbidden();

        // Se diventa socio le abilitazioni passano alla sua scheda
        $this->come($this->admin);
        $ivo->update(['socio_id' => $this->anna->id]);
        $this->get(route('abilitazioni.socio', $this->anna))->assertSee('10/01/2029');
        $this->get(route('abilitazioni.istruttore', $ivo))->assertSee('10/01/2029');
    }

    public function test_chi_insegna_si_controlla_anche_se_non_e_piu_socio(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $corso = Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo', 'stato' => Corso::STATO_ATTIVO]);
        $corso->requisiti()->sync([$this->soccorso->id]);
        $dino = $this->socio('Dino', ['stato' => Socio::STATO_RADIATO, 'volontario_attivo' => false]);
        $ivo = $this->istruttore('Dino', $dino);
        // Il tesoriere assegna i corsi, quindi vede l'avviso
        $this->come($this->utente('tesoriere'));
        $this->post(route('istruttori.corsi.store', $ivo), ['corso_id' => $corso->id])->assertSessionHas('warning', 'Bianchi Dino: manca Primo soccorso.');
        $this->come($this->admin);
        $this->get(route('abilitazioni.index', ['da_sistemare' => 1]))->assertOk()->assertSee('Rossi Dino');

        $dino->delete();
        $this->get(route('abilitazioni.index', ['da_sistemare' => 1]))->assertOk()->assertSee('Bianchi Dino');
        $this->get(route('abilitazioni.istruttore', $ivo))->assertOk()->assertSee(route('abilitazioni.istruttore.store', $ivo));
        $this->post(route('abilitazioni.istruttore.store', $ivo), ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2025-04-20'])->assertSessionHasNoErrors();
        $this->assertSame($dino->id, Abilitazione::query()->withoutGlobalScopes()->sole()->socio_id);
        $this->get(route('istruttori.show', $ivo))->assertDontSee('Manca: Primo soccorso');
        $this->get(route('abilitazioni.index', ['da_sistemare' => 1]))->assertDontSee('Bianchi Dino');

        $dino->restore();
        $this->artisan('abilitazioni:promemoria')->assertSuccessful();
        Notification::assertSentTo($dino, AbilitazioneInScadenzaNotification::class);
    }

    public function test_i_promemoria_partono_a_sessanta_e_trenta_giorni_una_volta_sola(): void
    {
        $scade = $this->abilitazione($this->anna, $this->soccorso, '2027-04-30');
        $this->abilitazione($this->istruttore(), $this->soccorso, '2027-04-30');
        $this->abilitazione($this->socio('Bea'), $this->casellario, '2027-04-30');
        $this->abilitazione($this->socio('Ciro', ['email_opt_out' => true]), $this->soccorso, '2027-04-30');
        $this->abilitazione($this->socio('Dino', ['stato' => Socio::STATO_RADIATO]), $this->soccorso, '2027-04-30');
        $rinnovata = $this->socio('Elsa');
        $this->abilitazione($rinnovata, $this->soccorso, '2027-04-30');
        $this->abilitazione($rinnovata, $this->soccorso, '2029-02-01', ['conseguita_il' => '2027-02-01']);
        $this->app['auth']->forgetGuards();
        session()->flush();

        $manda = fn () => $this->artisan('abilitazioni:promemoria')->assertSuccessful();
        $manda();
        $manda();
        Notification::assertSentTimes(AbilitazioneInScadenzaNotification::class, 2);
        Notification::assertSentTo($this->anna, AbilitazioneInScadenzaNotification::class, 1);
        $this->assertCount(1, Notification::sent(new AnonymousNotifiable, AbilitazioneInScadenzaNotification::class));
        Notification::assertSentToTimes($this->admin, AbilitazioniInScadenzaNotification::class, 1);
        Notification::assertSentTo($this->admin, AbilitazioniInScadenzaNotification::class, fn ($n) => collect($n->righe)->pluck('persona')->sort()->values()->all() === ['Anna Rossi', 'Bea Rossi', 'Bianchi Ivo', 'Ciro Rossi']);

        Carbon::setTestNow('2027-03-31 09:00:00');
        $manda();
        $manda();
        Notification::assertSentTo($this->anna, AbilitazioneInScadenzaNotification::class, 2);
        $this->assertSame(30, $scade->fresh()->promemoria);

        $this->come($this->admin);
        $this->get(route('scadenzario.index', ['tipo' => 'abilitazione']))->assertOk()->assertSee('Certificato del casellario')->assertDontSee('Elsa Rossi');
        $this->assertArrayHasKey('abilitazione', ScadenzarioController::FONTI);
        $this->come($this->utente('operatore'));
        $this->get(route('scadenzario.index', ['tipo' => 'abilitazione']))->assertSee('Primo soccorso')->assertSee('Anna Rossi')->assertDontSee('casellario')->assertDontSee('Bianchi Ivo');
    }

    public function test_di_un_controllo_riservato_restano_solo_la_data_e_chi_lo_ha_fatto(): void
    {
        Storage::fake('media_private');
        $url = route('abilitazioni.socio.store', $this->anna);
        $dati = ['tipo_id' => $this->casellario->id, 'conseguita_il' => '2027-02-20', 'ente' => 'Procura'];
        $this->post($url, $dati)->assertSessionHasNoErrors();
        $controllo = Abilitazione::query()->sole();
        $this->assertNull($controllo->ente);

        $file = ['file' => UploadedFile::fake()->create('certificato.pdf', 10, 'application/pdf')];
        $this->post(route('allegati.store', ['abilitazioni', $controllo->id]), $file)->assertForbidden();
        // Il tipo usato non smette di essere riservato
        $this->put(route('abilitazioni.tipi.update', $this->casellario), ['nome' => 'Certificato del casellario'])->assertSessionHasNoErrors();
        $this->assertTrue($this->casellario->fresh()->riservata);
        $this->delete(route('abilitazioni.tipi.destroy', $this->casellario))->assertSessionHasErrors('tipo');

        $this->come($this->utente('operatore'));
        $this->get(route('abilitazioni.socio', $this->anna))->assertOk()->assertDontSee('casellario');
        $this->get(route('abilitazioni.index'))->assertOk()->assertDontSee('casellario');
        // Nemmeno una riga vuota: si capirebbe che il controllo c'è
        $this->anna->update(['volontario_attivo' => false]);
        $this->get(route('abilitazioni.index'))->assertOk()->assertDontSee('Rossi Anna');
        $this->get(route('abilitazioni.tipi'))->assertOk()->assertDontSee('Certificato del casellario');
        $this->get(route('allegati.index', ['abilitazioni', $controllo->id]))->assertForbidden();
        $this->delete(route('abilitazioni.destroy', $controllo))->assertForbidden();
        $this->post($url, ['conseguita_il' => '2027-02-21'] + $dati)->assertSessionHasErrors('tipo_id');
        $export = (string) json_encode(app(DatiPersonali::class)->socio($this->anna)['abilitazioni']);
        $this->assertStringContainsString('controllo riservato', $export);
        $this->assertStringNotContainsString('2027-02-20', $export);
        $this->put(route('abilitazioni.tipi.update', $this->casellario), ['nome' => 'Altro'])->assertForbidden();
        $this->post(route('abilitazioni.tipi.tipiche'))->assertSessionHasNoErrors();
        $this->assertSame(5, TipoAbilitazione::query()->where('riservata', false)->count());
        $this->assertSame(1, TipoAbilitazione::query()->where('riservata', true)->count());
    }

    public function test_un_altra_associazione_e_un_altra_sede_non_vedono_niente(): void
    {
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $altrove = $this->abilitazione($this->anna, $this->soccorso, null);
        $qui = $this->socio('Zoe', ['sede_id' => $sede->id]);
        $responsabile = $this->utente('responsabile_sede', ['limitato_sedi' => true]);
        $responsabile->sedi()->attach($sede->id);
        $this->come($responsabile);
        $this->get(route('abilitazioni.index'))->assertOk()->assertSee('Rossi Zoe')->assertDontSee('Rossi Anna');
        $this->get(route('abilitazioni.socio', $this->anna))->assertNotFound();
        $this->post(route('abilitazioni.socio.store', $qui), ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2027-02-20'])->assertSessionHasNoErrors();
        $this->get(route('abilitazioni.tipi'))->assertForbidden();

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $this->come($estraneo);
        $this->get(route('abilitazioni.socio', $this->anna))->assertNotFound();
        $this->delete(route('abilitazioni.destroy', $altrove))->assertNotFound();
        $this->put(route('abilitazioni.tipi.update', $this->soccorso), ['nome' => 'X'])->assertNotFound();
        $suo = Socio::factory()->create(['associazione_id' => $altra->id]);
        $this->post(route('abilitazioni.socio.store', $suo), ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2027-02-20'])->assertSessionHasErrors('tipo_id');
    }

    public function test_chi_e_limitato_a_una_sede_gestisce_le_abilitazioni_di_un_istruttore(): void
    {
        Storage::fake('media_private');
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $diAnna = $this->istruttore('Anna', $this->anna);
        $esterno = $this->istruttore();
        $nonInsegna = $this->abilitazione($this->socio('Carla'), $this->soccorso, null);
        $segretario = $this->utente('segretario', ['limitato_sedi' => true]);
        $segretario->sedi()->attach($sede->id);
        $this->come($segretario);

        foreach ([$diAnna, $esterno] as $istruttore) {
            $this->post(route('abilitazioni.istruttore.store', $istruttore), ['tipo_id' => $this->soccorso->id, 'conseguita_il' => '2027-02-20'])->assertSessionHasNoErrors();
            $riga = Abilitazione::query()->withoutGlobalScope('sede')->whereDate('conseguita_il', '2027-02-20')->sole();
            $this->get(route('allegati.index', ['abilitazioni', $riga->id]))->assertOk()->assertSee($istruttore->nome);
            $this->post(route('allegati.store', ['abilitazioni', $riga->id]), ['file' => UploadedFile::fake()->create('attestato.pdf', 5, 'application/pdf')])->assertSessionHasNoErrors();
            $this->assertSame(1, $riga->media()->count());
            $this->delete(route('abilitazioni.destroy', $riga))->assertRedirect();
            $this->assertDatabaseMissing('abilitazioni', ['id' => $riga->id]);
        }
        // Il socio di un'altra sede che non insegna resta nascosto
        $this->get(route('allegati.index', ['abilitazioni', $nonInsegna->id]))->assertNotFound();
        $this->delete(route('abilitazioni.destroy', $nonInsegna))->assertNotFound();
    }

    public function test_unione_esportazione_ed_eliminazione_del_socio(): void
    {
        Storage::fake('media_private');
        $doppio = $this->socio('Annina');
        $abilitazione = $this->abilitazione($doppio, $this->soccorso, null, ['ente' => 'Croce Verde']);
        $this->post(route('allegati.store', ['abilitazioni', $abilitazione->id]), ['file' => UploadedFile::fake()->create('attestato.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        app(MergeSociService::class)->merge($this->anna, $doppio);
        $this->assertSame($this->anna->id, $abilitazione->fresh()->socio_id);
        $this->assertStringContainsString('Croce Verde', (string) json_encode(app(DatiPersonali::class)->socio($this->anna->fresh())));

        $file = $abilitazione->fresh()->getFirstMedia('allegati');
        $this->anna->fresh()->forceDelete();
        $this->assertModelMissing($abilitazione);
        $this->assertModelMissing($file);
    }
}
