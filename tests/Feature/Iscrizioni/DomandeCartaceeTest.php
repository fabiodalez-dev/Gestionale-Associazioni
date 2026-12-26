<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\CandidatoSeduta;
use App\Models\GruppoDinamico;
use App\Models\Quota;
use App\Models\RegolaConservazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Iscrizioni\AvvisoIscrizioneNotification;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Services\Iscrizioni\RicorsoIscrizioneService;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\Registro\LibroSociService;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\Relazioni\StatisticheAnnualiService;
use App\Services\Soci\SociFilter;
use App\Settings\IscrizioniSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Domande presentate su carta (#260): dalla scheda inserita a mano alla seduta, e la scheda di chi non è ammesso. */
class DomandeCartaceeTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Riunione $riunione;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-20 10:00:00');
        Notification::fake();
        Storage::fake('media_private');
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['costo_tessera' => 25]);
        $this->admin = $this->utente('admin_associazione');
        $this->entra($this->admin);
        $this->riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => '2027-03-18 21:00:00', 'odg' => [['punto' => 'Varie']]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entra(Utente $utente): void
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    private function utente(string $ruolo, array $dati = []): Utente
    {
        $utente = Utente::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo === 'admin_associazione' ? Utente::RUOLO_ADMIN_ASSOCIAZIONE : Utente::RUOLO_OPERATORE]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function sede(string $nome): Sede
    {
        return Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome]);
    }

    private function scheda(string $cognome, array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => $cognome, 'email' => mb_strtolower($cognome).'@example.org', 'stato' => Socio::STATO_IN_ATTESA, 'data_iscrizione' => '2027-03-19']);
    }

    private function domanda(Socio $socio, string $data = '2027-02-10'): RichiestaIscrizione
    {
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$socio->id => $data]])->assertSessionHasNoErrors()->assertSessionHas('success');

        return RichiestaIscrizione::query()->where('socio_id', $socio->id)->inAttesa()->sole();
    }

    /** @param  array<string, array<string, mixed>>  $esiti  domanda => riga */
    private function delibera(array $esiti, string $data = '2027-03-18'): TestResponse
    {
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $this->riunione->id, 'richieste' => array_keys($esiti)])->assertSessionHasNoErrors();
        $candidati = [];
        foreach ($esiti as $id => $riga) {
            $candidati[CandidatoSeduta::query()->where('richiesta_id', $id)->sole()->id] = $riga;
        }

        return $this->post(route('riunioni.ammissioni.delibera', $this->riunione), ['delibera_numero' => '7/2027', 'delibera_data' => $data, 'favorevoli' => 5, 'contrari' => 0, 'astenuti' => 0, 'genera_tessera' => '0', 'genera_quota' => '1', 'candidati' => $candidati]);
    }

    /** @return array<string, mixed> */
    private function respinto(array $dati = []): array
    {
        return $dati + ['esito' => 'respinto', 'motivo' => 'Manca un requisito', 'favorevoli' => 0, 'contrari' => 5, 'astenuti' => 0];
    }

    public function test_domanda_su_carta_ammessa_in_seduta(): void
    {
        $conEmail = $this->scheda('Alfa');
        $senzaEmail = $this->scheda('Beta', ['email' => null]);
        $this->scheda('Gamma');
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('Domande presentate su carta')->assertSee('Gamma Ada');

        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$conEmail->id => '2027-02-10', $senzaEmail->id => '2027-01-15']])->assertSessionHas('success', '2 domande registrate: ora puoi portarle in seduta o deciderle.');
        // Di nuovo: nessun doppione
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$conEmail->id => '2027-02-11']])->assertSessionHas('error');
        $domande = RichiestaIscrizione::query()->perDataDomanda()->get();
        $this->assertSame([$senzaEmail->id, $conEmail->id], $domande->pluck('socio_id')->all());
        $this->assertSame('2027-01-15', $domande[0]->dataDomanda()->toDateString());

        $this->delibera(array_fill_keys($domande->modelKeys(), ['esito' => 'ammesso']))->assertSessionHasNoErrors()->assertSessionHas('success');
        foreach ([$conEmail, $senzaEmail] as $socio) {
            $this->assertSame(Socio::STATO_ATTIVO, $socio->fresh()->stato);
            $this->assertSame('2027-03-18', $socio->fresh()->data_iscrizione->toDateString());
        }
        $this->assertSame(2, Quota::query()->where('stato', Quota::STATO_DA_PAGARE)->count());
        $this->assertSame(['7/2027', '7/2027'], array_column(app(LibroSociService::class)->righe(), 'delibera_numero'));
        // Chi non ha un'email non la riceve, e la pagina lo dice
        Notification::assertSentTimes(IscrizioneApprovataNotification::class, 1);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertOk()->assertSee('domanda su carta del 15/01/2027')->assertSee('Non ha un\'email: comunica tu l\'esito.', false);
        $this->assertStringStartsWith('%PDF', $this->get(route('riunioni.ammissioni.pdf', $this->riunione))->assertOk()->getContent());
    }

    public function test_la_data_e_quella_del_foglio(): void
    {
        $socio = $this->scheda('Alfa');
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$socio->id => '2027-03-21']])->assertSessionHasErrors('date.'.$socio->id);
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$socio->id => '']])->assertSessionHas('error');
        $this->assertSame(0, RichiestaIscrizione::query()->count());

        // Firmata dopo la delibera: non può essere stata decisa lì
        $domanda = $this->domanda($socio, '2027-03-19');
        $this->delibera([$domanda->id => ['esito' => 'ammesso']])->assertSessionHasErrors();
        $this->assertTrue($domanda->fresh()->isInAttesa());

        // Registrata per errore: finché è in seduta non si toglie, poi sì e la scheda resta
        $this->delete(route('richieste-iscrizione.cartacee.togli', $domanda))->assertSessionHas('error');
        $this->delete(route('riunioni.ammissioni.togli', [$this->riunione, CandidatoSeduta::query()->sole()->id]));
        $this->delete(route('richieste-iscrizione.cartacee.togli', $domanda))->assertSessionHas('success');
        $this->assertModelMissing($domanda);
        $this->assertSame(Socio::STATO_IN_ATTESA, $socio->fresh()->stato);
    }

    public function test_termini_e_promemoria_dalla_data_del_foglio(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['giorni_decisione' => 60]);
        $vicina = $this->domanda($this->scheda('Alfa'), '2027-01-25');
        $this->domanda($this->scheda('Beta'), '2027-03-15');
        $this->domanda($this->scheda('Gamma'), '2026-06-01');
        $this->assertSame('2027-03-26', $vicina->decidereEntro(60)->toDateString());
        $this->artisan('iscrizioni:promemoria')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, AvvisoIscrizioneNotification::class, 1);
    }

    public function test_approva_e_rifiuta_dalla_scheda_si_bloccano_con_una_domanda(): void
    {
        $socio = $this->scheda('Alfa');
        $domanda = $this->domanda($socio);
        $this->get(route('soci.index', ['status' => Socio::STATO_IN_ATTESA, 'tessera_stato' => 'all']))->assertOk()->assertSee('Domanda da decidere')->assertDontSee('title="Approva pre-iscrizione"', false);
        $this->get(route('soci.edit', $socio))->assertOk()->assertDontSee('Approva pre-iscrizione');
        $this->post(route('soci.approva', $socio))->assertSessionHas('error');
        $this->post(route('soci.rifiuta', $socio))->assertSessionHas('error');
        $this->assertSame(Socio::STATO_IN_ATTESA, $socio->fresh()->stato);

        // Senza domanda la strada di prima resta
        $this->delete(route('richieste-iscrizione.cartacee.togli', $domanda));
        $this->post(route('soci.approva', $socio))->assertSessionHas('success');
        $this->assertSame(Socio::STATO_IN_ATTESA_DI_PAGAMENTO, $socio->fresh()->stato);
    }

    public function test_respinti_uno_conservato_e_uno_eliminato(): void
    {
        [$tenuto, $tolto] = [$this->scheda('Alfa'), $this->scheda('Beta', ['email' => null])];
        [$a, $b] = [$this->domanda($tenuto), $this->domanda($tolto)];
        $this->get(route('richieste-iscrizione.index'))->assertSee('Conserva la scheda come «Non ammesso»');
        $this->delibera([$a->id => $this->respinto(['conserva' => '1']), $b->id => $this->respinto(['conserva' => '0'])])->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertSame(Socio::STATO_NON_AMMESSO, $tenuto->fresh()->stato);
        $this->assertSame($tenuto->id, $a->fresh()->socio_id);
        $this->assertNull(Socio::withTrashed()->find($tolto->id));
        $this->assertTrue($b->fresh()->isRifiutata());
        $this->assertSame('Ada Beta', $b->fresh()->nomeCandidato());
        Notification::assertSentTimes(IscrizioneRifiutataNotification::class, 1);
        $this->assertSame(12, RegolaConservazione::query()->where('categoria', 'schede_non_ammessi')->sole()->mesi);
        $this->get(route('riunioni.ammissioni', $this->riunione))->assertSee('Scheda conservata come «Non ammesso».')->assertSee('Scheda eliminata.')->assertSee('comunica tu l\'esito e il motivo', false);
        $this->get(route('richieste-iscrizione.index'))->assertSee('Scheda conservata (Non ammesso)')->assertSee('l\'esito va comunicato a mano', false);
    }

    public function test_senza_una_scelta_la_scheda_su_carta_resta_e_quella_dal_sito_no(): void
    {
        $carta = $this->domanda($this->scheda('Alfa'));
        $sito = RichiestaIscrizione::factory()->conSocio($this->scheda('Beta'))->create(['associazione_id' => $this->associazione->id, 'created_at' => '2027-03-01 10:00:00']);
        $this->delibera([$carta->id => $this->respinto(), $sito->id => $this->respinto()])->assertSessionHasNoErrors();
        $this->assertSame(Socio::STATO_NON_AMMESSO, $carta->fresh()->socio?->stato);
        $this->assertNull($sito->fresh()->socio_id);
    }

    public function test_rifiuto_singolo_e_scheda_diventata_attiva(): void
    {
        $sito = RichiestaIscrizione::factory()->conSocio($this->scheda('Alfa'))->create(['associazione_id' => $this->associazione->id]);
        $this->post(route('richieste-iscrizione.rifiuta', $sito), ['motivo' => 'No', 'conserva' => '1'])->assertSessionHas('success');
        $this->assertSame(Socio::STATO_NON_AMMESSO, $sito->fresh()->socio?->stato);

        // Attivata a mano con la domanda aperta: il rifiuto non elimina un socio
        $attivo = $this->scheda('Beta');
        $domanda = $this->domanda($attivo);
        $attivo->update(['stato' => Socio::STATO_ATTIVO]);
        $this->post(route('richieste-iscrizione.rifiuta', $domanda), ['motivo' => 'No'])->assertSessionHas('error');
        $this->assertSame(Socio::STATO_ATTIVO, $attivo->fresh()->stato);
        $this->assertTrue($domanda->fresh()->isInAttesa());
    }

    public function test_senza_il_permesso_di_eliminare_i_soci_la_scheda_resta(): void
    {
        $singola = $this->domanda($this->scheda('Alfa'));
        $inSeduta = $this->domanda($this->scheda('Beta'));
        $sito = RichiestaIscrizione::factory()->conSocio($this->scheda('Gamma'))->create(['associazione_id' => $this->associazione->id]);
        $segretario = $this->utente('segretario');
        Role::findByName('segretario')->revokePermissionTo('soci.delete');
        $this->entra($segretario);
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('data-solo-conserva="1"', false);

        // Anche chiedendo di eliminarla
        $this->post(route('richieste-iscrizione.rifiuta', $singola), ['motivo' => 'No', 'conserva' => '0'])->assertSessionHas('success');
        $this->delibera([$inSeduta->id => $this->respinto(['conserva' => '0'])])->assertSessionHasNoErrors();
        foreach ([$singola, $inSeduta] as $domanda) {
            $this->assertSame(Socio::STATO_NON_AMMESSO, $domanda->fresh()->socio?->stato);
        }
        // La scheda nata dal sito si elimina con la domanda, come sempre
        $this->post(route('richieste-iscrizione.rifiuta', $sito), ['motivo' => 'No'])->assertSessionHas('success');
        $this->assertNull($sito->fresh()->socio_id);
    }

    public function test_chi_non_e_ammesso_non_e_un_socio(): void
    {
        $fuori = $this->scheda('Alfa', ['stato' => Socio::STATO_NON_AMMESSO, 'password_hash' => 'x']);
        $dentro = $this->scheda('Beta', ['stato' => Socio::STATO_ATTIVO]);
        $this->assertSame([$dentro->id], array_map(fn (array $r) => $r['socio']->id, app(LibroSociService::class)->righe()));
        $this->assertSame([$dentro->id], (new SociFilter(['tessera_stato' => 'all'], $this->associazione))->build()->pluck('soci.id')->all());
        $this->assertSame([$fuori->id], (new SociFilter(['status' => Socio::STATO_NON_AMMESSO], $this->associazione))->build()->pluck('soci.id')->all());
        // Né nel bilancio sociale, nella dashboard, nelle statistiche o in un gruppo
        $this->assertSame(1, app(BilancioSocialeService::class)->calcola($this->associazione->fresh(), 2027)['persone']['soci_fine_anno']);
        $this->assertSame(1, app(StatisticheAnnualiService::class)->metriche(2027)['nuovi_soci']);
        $this->get(route('dashboard'))->assertOk()->assertSee('Ada Beta')->assertDontSee('Ada Alfa');
        $gruppo = GruppoDinamico::query()->create(['associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Tutte le Ada', 'filtri_json' => ['nome' => 'Ada']]);
        $this->assertFalse($gruppo->contiene($fuori));
        $this->assertTrue($gruppo->contiene($dentro));

        $this->assertFalse($fuori->puoAccedereAreaSoci());
        $this->assertFalse($fuori->partecipaAllaVitaSociale());
        $this->assertFalse((bool) $fuori->fresh()->cessazione_da_registrare);

        // Lo stato non si sceglie a mano, ma chi ce l'ha può tornare «In Attesa»
        $this->get(route('soci.create'))->assertOk()->assertDontSee('Non ammesso');
        $this->get(route('soci.edit', $fuori))->assertOk()->assertSee('Non ammesso');
        $dati = fn (Socio $s, string $stato): array => ['nome' => $s->nome, 'cognome' => $s->cognome, 'email' => $s->email, 'data_iscrizione' => '2027-03-19', 'stato' => $stato];
        $this->put(route('soci.update', $dentro), $dati($dentro, Socio::STATO_NON_AMMESSO))->assertSessionHasErrors('stato');
        $this->put(route('soci.update', $fuori), $dati($fuori, Socio::STATO_NON_AMMESSO))->assertSessionDoesntHaveErrors('stato');
        $this->put(route('soci.update', $fuori), $dati($fuori, Socio::STATO_IN_ATTESA))->assertSessionDoesntHaveErrors('stato');
        $this->post(route('soci.azioni-blocco'), ['azione' => 'stato', 'valore' => Socio::STATO_NON_AMMESSO, 'soci_ids' => [$dentro->id]])->assertSessionHasErrors('valore');
        $this->assertSame(Socio::STATO_ATTIVO, $dentro->fresh()->stato);
    }

    public function test_ricorso_accolto_riporta_la_scheda_in_attesa(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 60]);
        $domanda = $this->domanda($this->scheda('Alfa'));
        $this->post(route('richieste-iscrizione.rifiuta', $domanda), ['motivo' => 'No', 'conserva' => '1']);
        $ricorsi = app(RicorsoIscrizioneService::class);
        $ricorsi->chiedi($domanda->fresh(), null);
        $ricorsi->decidi($domanda->fresh(), RichiestaIscrizione::RICORSO_ACCOLTO, '2027-03-20');
        $this->assertSame(Socio::STATO_IN_ATTESA, $domanda->fresh()->socio->stato);
    }

    public function test_ricorso_a_mano_di_chi_non_ha_un_email(): void
    {
        IscrizioniSettings::per($this->associazione)->aggiorna(['ricorso_giorni' => 60]);
        $domanda = $this->domanda($this->scheda('Alfa', ['email' => null]));
        $this->post(route('richieste-iscrizione.rifiuta', $domanda), ['motivo' => 'No', 'conserva' => '1'])->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'ricorso entro il 19/05/2027'));
        $this->get(route('richieste-iscrizione.index'))->assertSee('Ricorso arrivato a mano o per posta');

        $invia = fn (string $giorno): TestResponse => $this->post(route('richieste-iscrizione.ricorso.ricevuto', $domanda), ['ricevuto_il' => $giorno, 'motivi' => 'Ho i requisiti']);
        // Scritto a giugno: vale il giorno in cui è arrivato
        Carbon::setTestNow('2027-06-10 10:00:00');
        $invia('2027-03-19')->assertSessionHasErrors('ricevuto_il');
        $invia('2027-06-11')->assertSessionHasErrors('ricevuto_il');
        $invia('2027-05-20')->assertSessionHasErrors('motivi');
        $invia('2027-05-19')->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2027-05-19', $domanda->fresh()->ricorso_chiesto_il->timezone('Europe/Rome')->toDateString());
        $invia('2027-05-18')->assertSessionHasErrors('motivi');
        $this->post(route('richieste-iscrizione.ricorso.esito', $domanda), ['esito' => RichiestaIscrizione::RICORSO_ACCOLTO, 'data' => '2027-06-10'])
            ->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'comunicalo tu'));
        $this->assertSame(Socio::STATO_IN_ATTESA, $domanda->fresh()->socio->stato);
    }

    public function test_email_aggiunta_dopo_la_domanda(): void
    {
        $socio = $this->scheda('Alfa', ['email' => null]);
        $domanda = $this->domanda($socio);
        $socio->update(['email' => 'alfa@example.org']);
        $this->delibera([$domanda->id => ['esito' => 'ammesso']])->assertSessionHasNoErrors();
        Notification::assertSentTimes(IscrizioneApprovataNotification::class, 1);
        $this->assertFalse($domanda->fresh()->esitoDaComunicare());
    }

    public function test_conservazione_segnala_e_cancella_solo_dopo_conferma(): void
    {
        $mai = fn (string $cognome, array $dati = []): Socio => tap($this->scheda($cognome, ['stato' => Socio::STATO_NON_AMMESSO]), fn (Socio $s) => RichiestaIscrizione::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'account_id' => null, 'socio_id' => $s->id, 'stato' => RichiestaIscrizione::STATO_RIFIUTATA, 'presentata_il' => '2026-01-10', 'gestita_at' => '2026-02-01 10:00:00']));
        $scaduta = $mai('Alfa');
        $mai('Beta', ['gestita_at' => '2026-12-01 10:00:00']);
        $mai('Gamma', ['ricorso_chiesto_il' => '2026-02-10 10:00:00']);
        $conRichiesta = $mai('Delta');
        RichiestaInteressato::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $conRichiesta->id, 'richiedente' => 'Ada Delta', 'tipo' => 'accesso', 'ricevuta_il' => '2027-03-01', 'scade_il' => '2027-04-01']);
        $this->scheda('Epsilon', ['stato' => Socio::STATO_ATTIVO]);
        RegolaConservazione::query()->create(['associazione_id' => $this->associazione->id, 'categoria' => 'schede_non_ammessi', 'mesi' => 6]);

        // Il controllo programmato segnala e basta
        $this->artisan('privacy:controlla-conservazione')->assertSuccessful();
        $this->assertSame(1, AttivitaAdmin::query()->where('titolo', 'Dati oltre il tempo di conservazione')->count());
        $this->assertModelExists($scaduta);

        $conservazione = app(Conservazione::class);
        $anteprima = $conservazione->anteprima($this->associazione->id);
        $this->assertSame(['Ada Alfa'], array_column($anteprima['schede_non_ammessi']['righe'], 'nome'));
        $this->assertSame('non ammesso il 01/02/2026', $anteprima['schede_non_ammessi']['righe'][0]['dettaglio']);
        $this->assertSame(1, $conservazione->applica($this->associazione->id, $anteprima)['schede_non_ammessi']);
        $this->assertNull(Socio::withTrashed()->find($scaduta->id));
        $this->assertSame(4, Socio::query()->count());
        // Nel registro delle modifiche resta solo di quale associazione era, nessun dato della persona
        $righe = DB::table('activity_log')->where('subject_id', $scaduta->id)->get(['attribute_changes', 'properties']);
        $this->assertNotEmpty($righe);
        $this->assertSame([['old' => ['associazione_id' => $this->associazione->id]]], $righe->map(fn (object $r): array => json_decode($r->attribute_changes, true))->unique()->values()->all());
        $this->assertSame([], $righe->pluck('properties')->filter()->all());
    }

    public function test_dati_personali_di_chi_non_ha_un_account(): void
    {
        $socio = $this->scheda('Alfa');
        $this->domanda($socio);
        $domande = app(DatiPersonali::class)->socio($socio)['domande_iscrizione'];
        $this->assertCount(1, $domande);
        $this->assertStringContainsString('2027-02-10', (string) json_encode($domande));
    }

    public function test_permessi_e_altra_associazione(): void
    {
        $socio = $this->scheda('Alfa');
        $domanda = $this->domanda($socio);
        $altro = $this->scheda('Beta');

        // Vede le richieste ma non le gestisce
        $this->entra($this->utente('tesoriere'));
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertDontSee('Domande presentate su carta');
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$altro->id => '2027-02-10']])->assertForbidden();
        $this->delete(route('richieste-iscrizione.cartacee.togli', $domanda))->assertForbidden();

        // Chi segue una sede non registra domande per un'altra
        $sede = $this->sede('Nord');
        $segretario = $this->utente('segretario', ['limitato_sedi' => true]);
        $segretario->sedi()->attach($sede->id);
        $altro->update(['sede_id' => $this->sede('Sud')->id]);
        $this->entra($segretario);
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$altro->id => '2027-02-10']])->assertSessionHas('error');

        $loro = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $loro->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $this->entra($estraneo);
        $this->post(route('richieste-iscrizione.cartacee'), ['date' => [$altro->id => '2027-02-10']])->assertSessionHas('error');
        $this->delete(route('richieste-iscrizione.cartacee.togli', $domanda))->assertNotFound();
        $this->assertSame(1, RichiestaIscrizione::query()->withoutGlobalScopes()->count());
    }
}
