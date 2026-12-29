<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\Chiusura;
use App\Models\PrestitoAttrezzatura;
use App\Models\RegolaConservazione;
use App\Models\RichiestaPrestito;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\SpaziRisorse\RichiestaPrestitoNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\SpaziRisorse\PrestitiSoci;
use App\Settings\PrestitiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Prestiti chiesti dall'area soci: catalogo, coda, approvazione, consegna, proroga, blocchi. */
class PrestitiSociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2027-03-01 09:00:00');
        Notification::fake();
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->syncRoles(['admin_associazione']);
        $this->socio = $this->socio('Anna');
        $this->imposta();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function imposta(array $dati = []): void
    {
        $this->associazione->impostazioni(PrestitiSettings::class)->aggiorna($dati + ['attivi' => true, 'categorie' => ['Libri'], 'giorni' => 14, 'massimo' => 3, 'proroghe' => 1, 'blocca_ritardo' => false]);
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $nome, array $dati = []): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Neri', 'email' => mb_strtolower($nome).'@example.com', 'stato' => Socio::STATO_ATTIVO]);
    }

    /** @param  array<string, mixed>  $dati */
    private function bene(string $nome = 'Atlante', array $dati = []): Attrezzatura
    {
        return Attrezzatura::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'categoria' => 'Libri', 'quantita' => 1]);
    }

    private function comeSocio(?Socio $socio = null): self
    {
        $this->app['auth']->forgetGuards();

        // Le impostazioni restano sull'associazione già caricata
        return $this->actingAs(($socio ?? $this->socio)->unsetRelations(), 'socio');
    }

    private function comeStaff(?Utente $utente = null): self
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function chiede(Attrezzatura $bene, ?Socio $socio = null): TestResponse
    {
        return $this->comeSocio($socio)->post(route('area-soci.prestiti.store'), ['bene' => $bene->id]);
    }

    private function richiesta(Attrezzatura $bene, ?Socio $socio = null, string $stato = RichiestaPrestito::ATTESA): RichiestaPrestito
    {
        return RichiestaPrestito::create(['associazione_id' => $this->associazione->id, 'attrezzatura_id' => $bene->id, 'socio_id' => ($socio ?? $this->socio)->id, 'stato' => $stato]);
    }

    /** @param  array<string, mixed>  $dati */
    private function prestito(Attrezzatura $bene, ?Socio $socio = null, array $dati = []): PrestitoAttrezzatura
    {
        return PrestitoAttrezzatura::create($dati + ['associazione_id' => $this->associazione->id, 'attrezzatura_id' => $bene->id, 'socio_id' => ($socio ?? $this->socio)->id, 'quantita' => 1, 'dal' => '2027-02-20', 'restituzione_prevista' => '2027-03-06']);
    }

    public function test_catalogo_solo_categorie_scelte_e_cose_che_si_prestano(): void
    {
        $this->bene('Atlante', ['descrizione' => 'Carte del mondo', 'valore_unitario' => 987.65]);
        $this->bene('Romanzo');
        $nascosti = [
            $this->bene('Cassaforte', ['categoria' => 'Ufficio']),
            $this->bene('Senza categoria', ['categoria' => null]),
            $this->bene('Rotto', ['stato' => Attrezzatura::STATO_FUORI_USO]),
            $this->bene('Furgone', ['mezzo' => true]),
        ];
        $altrui = Attrezzatura::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Di altri', 'categoria' => 'Libri', 'quantita' => 1]);

        $pagina = $this->comeSocio()->get(route('area-soci.prestiti'))->assertOk()->assertSee('Atlante')->assertSee('Romanzo')->assertSee('Carte del mondo')->assertDontSee('987');
        foreach ([...$nascosti, $altrui] as $bene) {
            $pagina->assertDontSee($bene->nome);
            $this->chiede($bene)->assertNotFound();
        }
        $this->assertSame(0, RichiestaPrestito::query()->count());
        $this->comeSocio()->get(route('area-soci.prestiti', ['cerca' => 'mondo']))->assertSee('Atlante')->assertDontSee('Romanzo');
        $this->get(route('area-soci.prestiti', ['cerca' => '%', 'categoria' => ['x']]))->assertOk()->assertSee('Non c\'è niente');
        $this->get(route('area-soci.dashboard'))->assertSee(route('area-soci.prestiti'), false);
    }

    public function test_spento_di_base_resta_visibile_solo_quello_che_si_ha(): void
    {
        $nuova = Associazione::factory()->create();
        $this->assertFalse($nuova->impostazioni(PrestitiSettings::class)->attivi);

        $this->imposta(['attivi' => false]);
        $bene = $this->bene();
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertNotFound();
        $this->chiede($bene)->assertNotFound();
        $prestito = $this->prestito($bene);
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertOk()->assertSee('06/03/2027')->assertDontSee('Che cosa si può chiedere');
        $this->post(route('area-soci.prestiti.proroga', $prestito))->assertSessionHasErrors('prestito');
    }

    public function test_dalla_richiesta_alla_consegna(): void
    {
        Chiusura::create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Chiusi', 'dal' => '2027-03-15', 'al' => '2027-03-16']);
        $bene = $this->bene();
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->comeSocio()->post(route('area-soci.prestiti.store'), ['bene' => $bene->id, 'nota' => 'Per sabato'])->assertSessionHas('success');
        $richiesta = RichiestaPrestito::query()->sole();
        $this->assertSame([RichiestaPrestito::ATTESA, 'Per sabato', false], [$richiesta->stato, $richiesta->nota, $richiesta->da_tutore]);
        Notification::assertSentTo($this->admin, RichiestaPrestitoNotification::class, fn ($n) => str_contains($n->toMail($this->admin)->subject, 'Atlante') && str_contains($n->toArray($this->admin)['socio'], 'Anna'));
        Notification::assertNotSentTo($operatore->syncRoles([]), RichiestaPrestitoNotification::class);

        $this->comeStaff()->get(route('prestiti.richieste.index'))->assertOk()->assertSee('Anna Neri')->assertSee('Per sabato')->assertSee('Un pezzo libero');
        $this->get(route('prestiti.index'))->assertSee('Chiesti dai soci');
        $this->post(route('prestiti.richieste.consegna', $richiesta))->assertSessionHasErrors('prestito');
        $this->post(route('prestiti.richieste.approva', $richiesta), ['risposta' => 'Passa martedì.'])->assertSessionHas('success', 'Pezzo tenuto da parte: il socio riceve un\'email.');
        Notification::assertSentOnDemand(RichiestaPrestitoNotification::class, function ($n, array $canali, AnonymousNotifiable $a): bool {
            $email = $n->toMail($a);

            return $a->routes['mail'] === 'anna@example.com' && $email->subject === 'Puoi ritirare: Atlante' && in_array('Passa martedì.', $email->introLines, true) && $email->actionUrl === route('area-soci.prestiti');
        });
        $this->assertSame(0, app(PrestitiSoci::class)->liberi($bene));
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertSee('Pronto: puoi ritirarlo')->assertSee('Passa martedì.');

        // Il 15 e il 16 si è chiusi: torna il 17
        $this->comeStaff()->post(route('prestiti.richieste.consegna', $richiesta))->assertSessionHas('success', 'Consegnato: torna entro il 17/03/2027.');
        $prestito = PrestitoAttrezzatura::query()->sole();
        $this->assertSame(['2027-03-01', $this->socio->id, 1], [$prestito->dal->toDateString(), $prestito->socio_id, $prestito->quantita]);
        $this->assertSame([RichiestaPrestito::CONSEGNATA, $prestito->id], [$richiesta->fresh()->stato, $richiesta->fresh()->prestito_id]);
        $this->post(route('prestiti.richieste.consegna', $richiesta))->assertSessionHasErrors('prestito');
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertSee('17/03/2027');
    }

    public function test_coda_un_pezzo_non_va_a_due_persone(): void
    {
        $bene = $this->bene();
        $bruno = $this->socio('Bruno');
        $carla = $this->socio('Carla');
        $inCasa = $this->prestito($bene, $carla);
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertSee('Non disponibile adesso')->assertSee('Mettiti in coda');
        $this->chiede($bene)->assertSessionHas('success');
        $this->travel(1)->hours();
        $this->chiede($bene, $bruno)->assertSessionHas('success');
        [$prima, $seconda] = RichiestaPrestito::query()->withoutGlobalScopes()->orderBy('created_at')->get()->all();

        $this->comeStaff()->get(route('prestiti.richieste.index'))->assertSeeInOrder(['Nessun pezzo libero', 'Anna Neri', 'Bruno Neri']);
        $this->post(route('prestiti.richieste.approva', $prima))->assertSessionHasErrors('prestito');
        $this->post(route('prestiti.restituisci', $inCasa))->assertSessionHas('warning');
        $this->assertTrue(app(PrestitiSoci::class)->prossimo($bene)->is($prima));
        $this->post(route('prestiti.richieste.approva', $prima))->assertSessionHasNoErrors();
        // Il pezzo c'è ancora, ma è tenuto da parte
        $this->post(route('prestiti.richieste.approva', $seconda))->assertSessionHasErrors('prestito');
        $this->post(route('prestiti.richieste.approva', $prima))->assertSessionHasErrors('prestito');

        // Chi rinuncia libera il pezzo per chi viene dopo
        $this->comeSocio()->delete(route('area-soci.prestiti.rinuncia', $prima))->assertSessionHas('success');
        $this->assertSame(RichiestaPrestito::ANNULLATA, $prima->fresh()->stato);
        $this->delete(route('area-soci.prestiti.rinuncia', $prima))->assertSessionHasErrors('prestito');
        $this->delete(route('area-soci.prestiti.rinuncia', $seconda))->assertNotFound();
        $this->comeStaff()->post(route('prestiti.richieste.approva', $seconda))->assertSessionHasNoErrors();

        // Se la segreteria ha dato via il pezzo a mano, la consegna si ferma
        $this->prestito($bene, $carla);
        $this->post(route('prestiti.richieste.consegna', $seconda))->assertSessionHasErrors('prestito');
        $this->post(route('prestiti.restituisci', PrestitoAttrezzatura::query()->attivi()->sole()))->assertSessionMissing('warning');
    }

    public function test_rifiuto_e_socio_senza_email(): void
    {
        $senza = $this->socio('Dario', ['email' => null]);
        $richiesta = $this->richiesta($this->bene(), $senza);
        $this->comeStaff()->post(route('prestiti.richieste.rifiuta', $richiesta), ['risposta' => str_repeat('a', 501)])->assertSessionHasErrors('risposta');
        $this->post(route('prestiti.richieste.rifiuta', $richiesta), ['risposta' => 'È in restauro.'])->assertSessionHas('success', 'Richiesta chiusa. Manca un indirizzo email che funziona: avvisa tu il socio.');
        Notification::assertSentOnDemandTimes(RichiestaPrestitoNotification::class, 0);
        $this->comeSocio($senza)->get(route('area-soci.prestiti'))->assertSee('Non accolta')->assertSee('È in restauro.');
        $this->travel(2)->months();
        $this->get(route('area-soci.prestiti'))->assertDontSee('È in restauro.');
    }

    public function test_limiti_doppioni_e_ritardi(): void
    {
        [$uno, $due, $tre] = [$this->bene('Uno', ['quantita' => 5]), $this->bene('Due'), $this->bene('Tre')];
        $this->imposta(['massimo' => 2]);
        $this->chiede($uno)->assertSessionHas('success');
        $this->chiede($uno)->assertSessionHasErrors(['prestito' => 'Lo hai già in prestito o lo hai già chiesto.']);
        $inCasa = $this->prestito($due, null, ['restituzione_prevista' => '2027-02-27']);
        $this->chiede($due)->assertSessionHasErrors('prestito');
        $this->chiede($tre)->assertSessionHasErrors(['prestito' => 'Puoi avere al massimo 2 fra prestiti e richieste.']);

        // Il ritardo blocca solo se l'associazione lo vuole
        $this->imposta(['massimo' => 5]);
        $this->chiede($tre)->assertSessionHas('success');
        $this->imposta(['massimo' => 5, 'blocca_ritardo' => true]);
        $quattro = $this->bene('Quattro');
        $this->chiede($quattro)->assertSessionHasErrors(['prestito' => 'Hai un prestito in ritardo: riportalo prima di chiederne altri.']);
        $inCasa->update(['restituito_at' => now()]);
        $this->chiede($quattro)->assertSessionHas('success');
        $this->comeSocio()->post(route('area-soci.prestiti.store'), ['bene' => 'x'])->assertSessionHasErrors('bene');
    }

    public function test_proroga_dal_socio(): void
    {
        $bene = $this->bene();
        $prestito = $this->prestito($bene);
        $proroga = fn (PrestitoAttrezzatura $p) => $this->comeSocio()->post(route('area-soci.prestiti.proroga', $p));
        $this->comeSocio()->get(route('area-soci.prestiti'))->assertSee('Tienilo altri 14 giorni');

        $coda = $this->richiesta($bene, $this->socio('Bruno'));
        $proroga($prestito)->assertSessionHasErrors(['prestito' => 'Un\'altra persona lo sta aspettando.']);
        $coda->delete();
        $proroga($prestito)->assertSessionHas('success', 'Puoi tenerlo fino al 20/03/2027.');
        $this->assertSame(['2027-03-20', 1], [$prestito->fresh()->restituzione_prevista->toDateString(), $prestito->fresh()->proroghe_socio]);
        $proroga($prestito)->assertSessionHasErrors(['prestito' => 'Per tenerlo ancora chiedi all\'associazione.']);

        // Quelle della segreteria non hanno limite e non contano
        $this->comeStaff()->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2027-03-25'])->assertSessionHas('success', 'Prestito prorogato al 25/03/2027.');
        $this->assertSame(1, $prestito->fresh()->proroghe_socio);

        $tardi = $this->prestito($this->bene('Tardi'), null, ['restituzione_prevista' => '2027-02-25']);
        $proroga($tardi)->assertSessionHasErrors('prestito');
        $chiuso = $this->prestito($this->bene('Chiuso'), null, ['restituito_at' => now()]);
        $proroga($chiuso)->assertSessionHasErrors(['prestito' => 'Questo prestito è già chiuso.']);
        $proroga($this->prestito($this->bene('Altrui'), $this->socio('Carla')))->assertNotFound();
    }

    public function test_foto_del_bene(): void
    {
        $bene = $this->bene();
        $this->comeStaff()->post(route('attrezzature.foto.store', $bene), ['foto' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertSessionHasErrors('foto');
        $this->post(route('attrezzature.foto.store', $bene), ['foto' => UploadedFile::fake()->image('a.jpg', 600, 400)])->assertSessionHas('success', 'Foto salvata.');
        $this->get(route('attrezzature.show', $bene))->assertOk()->assertSee(route('attrezzature.foto', $bene), false);
        $this->get(route('attrezzature.foto', $bene))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $this->comeSocio()->get(route('area-soci.prestiti'))->assertSee(route('area-soci.prestiti.foto', $bene), false);
        $this->get(route('area-soci.prestiti.foto', $bene))->assertOk();
        $this->imposta(['categorie' => ['Altro']]);
        $this->comeSocio()->get(route('area-soci.prestiti.foto', $bene))->assertNotFound();

        $this->comeStaff()->delete(route('attrezzature.foto.destroy', $bene))->assertSessionHas('success');
        $this->get(route('attrezzature.foto', $bene))->assertNotFound();
        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->comeStaff($senza->syncRoles([]))->post(route('attrezzature.foto.store', $bene), ['foto' => UploadedFile::fake()->image('a.jpg')])->assertForbidden();
    }

    public function test_impostazioni_permessi_e_sedi(): void
    {
        $this->bene();
        $dati = ['attivi' => 1, 'categorie' => ['Libri'], 'giorni' => 21, 'massimo' => 4, 'proroghe' => 0, 'blocca_ritardo' => 1];
        $salva = fn (array $d) => $this->comeStaff()->put(route('prestiti.richieste.impostazioni'), $d);
        $salva(['categorie' => []] + $dati)->assertSessionHasErrors('categorie');
        $salva(['categorie' => ['Inventata'], 'giorni' => 0, 'massimo' => 0, 'proroghe' => 11] + $dati)->assertSessionHasErrors(['categorie.0', 'giorni', 'massimo', 'proroghe']);
        $salva($dati)->assertSessionHas('success', 'Impostazioni salvate.');
        $impostazioni = $this->associazione->fresh()->impostazioni(PrestitiSettings::class);
        $this->assertSame([true, ['Libri'], 21, 4, 0, true], [$impostazioni->attivi, $impostazioni->categorie, $impostazioni->giorni, $impostazioni->massimo, $impostazioni->proroghe, $impostazioni->blocca_ritardo]);

        // Chi vede una sede gestisce solo i suoi soci, ma i pezzi si contano tutti
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $bene = $this->bene('Globo');
        $delNord = $this->richiesta($bene, $this->socio('Nora', ['sede_id' => $nord->id]));
        $altrove = $this->richiesta($bene, null, RichiestaPrestito::APPROVATA);
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $limitato->syncRoles(['responsabile_sede']);
        $limitato->syncPermissions(['spazi.view', 'spazi.create', 'spazi.update']);
        $limitato->assegnaSedi([$nord->id]);
        $this->comeStaff($limitato->fresh())->get(route('prestiti.richieste.index'))->assertOk()->assertSee('Nora Neri')->assertDontSee('Anna Neri')->assertSee('Nessun pezzo libero')->assertDontSee('Giorni di prestito');
        $this->put(route('prestiti.richieste.impostazioni'), $dati)->assertForbidden();
        $this->post(route('prestiti.richieste.approva', $altrove))->assertNotFound();
        $this->post(route('prestiti.richieste.approva', $delNord))->assertSessionHasErrors('prestito');

        $legge = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $legge->syncRoles([]);
        $legge->syncPermissions(['spazi.view']);
        $this->comeStaff($legge->fresh())->get(route('prestiti.richieste.index'))->assertOk()->assertDontSee('Approva');
        $this->post(route('prestiti.richieste.approva', $delNord))->assertForbidden();
        $this->post(route('prestiti.richieste.rifiuta', $delNord))->assertForbidden();
        $this->post(route('prestiti.richieste.consegna', $altrove))->assertForbidden();
    }

    public function test_dal_sito_e_per_un_minorenne(): void
    {
        $bene = $this->bene('Atlante', ['quantita' => 3]);
        $figlia = $this->socio('Figlia', ['data_nascita' => '2017-05-05']);
        $genitore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'genitore@example.com', 'socio_id' => $this->socio->id]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $genitore->id, 'socio_id' => $figlia->id, 'valida_dal' => '2027-01-01', 'verificata_at' => now()]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($genitore, 'account');
        $this->get(route('pubblico.account.prestiti', 'circolo'))->assertOk()->assertSee('Atlante');
        $this->post(route('pubblico.account.prestiti.store', 'circolo'), ['bene' => $bene->id])->assertSessionHas('success');
        $this->post(route('pubblico.account.tutele.prestiti.store', ['circolo', $tutela]), ['bene' => $bene->id])->assertSessionHas('success');
        $perLei = RichiestaPrestito::query()->withoutGlobalScopes()->where('socio_id', $figlia->id)->sole();
        $this->assertTrue($perLei->da_tutore);
        $this->get(route('pubblico.account.tutele.prestiti', ['circolo', $tutela]))->assertOk()->assertSee('In attesa');

        app()->forgetInstance('tenant.pubblico');
        $this->comeStaff()->post(route('prestiti.richieste.approva', $perLei))->assertSessionHasNoErrors();
        Notification::assertSentOnDemand(RichiestaPrestitoNotification::class, fn ($n, array $c, AnonymousNotifiable $a): bool => $a->routes['mail'] === 'genitore@example.com' && $n->toMail($a)->actionUrl === route('pubblico.account.tutele.prestiti', ['circolo', $tutela]));

        // Le parole scambiate con il genitore restano sue: né nella pagina né nei dati della figlia
        $perLei->update(['nota' => 'Parole del genitore', 'risposta' => 'Risposta al genitore']);
        $this->comeSocio($figlia)->get(route('area-soci.prestiti'))->assertOk()->assertSee('Pronto: puoi ritirarlo')->assertDontSee('Risposta al genitore');
        $this->delete(route('area-soci.prestiti.rinuncia', $perLei))->assertNotFound();
        $dati = app(DatiPersonali::class);
        $this->assertStringNotContainsString('al genitore', (string) json_encode($dati->socio($figlia->fresh())));
        $this->assertStringContainsString('Risposta al genitore', (string) json_encode($dati->account($genitore->fresh())));

        // Finita la tutela non arriva più niente a quell'indirizzo; chiuso l'account, la richiesta se ne va
        $tutela->update(['revocata_at' => now()]);
        $this->assertNull($perLei->fresh()->indirizzoRisposta());
        $genitore->fresh()->anonimizza();
        $this->assertNull($perLei->fresh());
        $this->assertSame(1, RichiestaPrestito::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());
    }

    public function test_unione_conservazione_e_dati_personali(): void
    {
        $bene = $this->bene('Atlante', ['quantita' => 5]);
        $doppio = $this->socio('Annina');
        $prestito = $this->prestito($bene, $doppio);
        $richiesta = $this->richiesta($this->bene('Altro'), $doppio);
        app(MergeSociService::class)->merge($this->socio, $doppio);
        $this->assertSame([$this->socio->id, $this->socio->id], [$prestito->fresh()->socio_id, $richiesta->fresh()->socio_id]);

        $this->assertCount(1, app(DatiPersonali::class)->socio($this->socio->fresh())['prestiti_chiesti']);

        // Aperte mai; le altre dopo i mesi scelti
        RegolaConservazione::create(['associazione_id' => $this->associazione->id, 'categoria' => 'richieste_prestito', 'mesi' => 6]);
        $chiusa = $this->richiesta($bene, null, RichiestaPrestito::CONSEGNATA);
        $chiusa->update(['chiusa_il' => '2027-03-01 10:00:00', 'prestito_id' => $prestito->id]);
        $this->travelTo('2027-10-01 09:00:00');
        $servizio = app(Conservazione::class);
        $servizio->applica($this->associazione->id, $servizio->anteprima($this->associazione->id));
        $this->assertNull($chiusa->fresh());
        $this->assertNotNull($richiesta->fresh());
        $this->assertNotNull($prestito->fresh());

        app(AnonimizzaSocio::class)->riduci($this->socio->fresh());
        $this->assertNull($richiesta->fresh());
        $this->assertNotNull($prestito->fresh());
    }
}
