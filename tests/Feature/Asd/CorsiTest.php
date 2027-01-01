<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\CarnetService;
use App\Services\Asd\CorsiService;
use App\Services\Asd\EsitoScalo;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 3 — corsi e centri estivi: anagrafica, lezioni come eventi
 * collegati, piani di abbonamento, iscrizioni con capienza e lista d'attesa,
 * quote di categoria corso/centro estivo, permessi, isolamento, area soci,
 * merge dei duplicati ed export GDPR.
 */
class CorsiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = $this->utente('admin_associazione');
        $this->socio = $this->socio('Anna', 'Velista');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utente(string $ruolo, ?Associazione $associazione = null): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function socio(string $nome, string $cognome): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => $nome,
            'cognome' => $cognome,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    private function come(Utente $utente): self
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function corso(array $attributi = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Vela base',
            'stato' => Corso::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mensile',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'durata_mesi' => 1,
            'prezzo' => 40,
        ]);
    }

    public function test_modalita_spenta_rotte_404_e_niente_menu(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $corso = $this->corso();

        $this->come($this->admin)->get(route('corsi.index'))->assertNotFound();
        $this->get(route('corsi.show', $corso))->assertNotFound();
        $this->get(route('carnet.index'))->assertNotFound();
        $this->get(route('piani-abbonamento.index'))->assertNotFound();
        $this->get('/dashboard')->assertOk()->assertDontSee(route('corsi.index'), false);
        $this->get(route('soci.show', $this->socio))->assertOk()->assertDontSee('Corsi e carnet');
    }

    public function test_crud_del_corso(): void
    {
        $this->come($this->admin)->get('/dashboard')->assertOk()
            ->assertSee(route('corsi.index'), false)
            ->assertSee(route('carnet.index'), false)
            ->assertSee(route('piani-abbonamento.index'), false);
        $this->get(route('corsi.create'))->assertOk();

        $this->post(route('corsi.store'), [
            'nome' => 'Centro estivo 2027',
            'tipo' => Corso::TIPO_CENTRO_ESTIVO,
            'disciplina' => 'Multisport',
            'stagione' => 2027,
            'data_inizio' => '2027-06-14',
            'data_fine' => '2027-07-30',
            'capienza' => 30,
            'eta_min' => 6,
            'eta_max' => 12,
            'certificato_richiesto' => 'non_agonistico',
            'stato' => 'attivo',
        ])->assertSessionHasNoErrors();
        $corso = Corso::query()->withoutGlobalScopes()->sole();
        $this->assertTrue($corso->isCentroEstivo());
        $this->assertSame(Quota::CATEGORIA_CENTRO_ESTIVO, $corso->categoriaQuota());

        $this->get(route('corsi.index'))->assertOk()->assertSee('Centro estivo 2027');
        $this->get(route('corsi.index', ['cerca' => 'nuoto']))->assertOk()->assertDontSee('Centro estivo 2027');
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('Genera lezioni');
        $this->get(route('corsi.edit', $corso))->assertOk();

        $this->put(route('corsi.update', $corso), ['nome' => 'Campus estivo', 'tipo' => 'centro_estivo', 'certificato_richiesto' => 'nessuno', 'stato' => 'archiviato'])
            ->assertRedirect(route('corsi.show', $corso));
        $this->assertSame('Campus estivo', $corso->fresh()->nome);

        $this->post(route('corsi.store'), ['nome' => '', 'tipo' => 'gita', 'certificato_richiesto' => 'x', 'stato' => 'attivo', 'eta_min' => 10, 'eta_max' => 5])
            ->assertSessionHasErrors(['nome', 'tipo', 'certificato_richiesto', 'eta_max']);

        $this->delete(route('corsi.destroy', $corso))->assertRedirect(route('corsi.index'));
        $this->assertSoftDeleted('corsi', ['id' => $corso->id]);
    }

    public function test_genera_lezioni_settimanali_nascoste_dall_elenco_eventi(): void
    {
        $corso = $this->corso(['capienza' => 12]);

        $this->come($this->admin)->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-11-16 18:30',
            'ora_fine' => '20:00',
            'fino_al' => '2026-12-07',
            'luogo' => 'Darsena',
        ])->assertRedirect(route('corsi.show', $corso))->assertSessionHas('success', 'Create 4 lezioni.');

        $lezioni = Evento::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->orderBy('data_evento')->get();
        $this->assertCount(4, $lezioni);
        $this->assertSame('2026-12-07 18:30', $lezioni->last()->data_evento->format('Y-m-d H:i'));
        $this->assertTrue($lezioni->first()->isLezione());
        $this->assertTrue((bool) $lezioni->first()->solo_soci);
        $this->assertSame(12, $lezioni->first()->capienza);
        $this->assertSame(1, $lezioni->pluck('serie_id')->unique()->count());

        $this->post(route('corsi.lezioni.store', $corso), ['prima_lezione' => '2026-11-16 18:30', 'ora_fine' => '20', 'fino_al' => '2030-01-01'])
            ->assertSessionHasErrors(['ora_fine', 'fino_al']);

        // Elenco eventi: lezioni nascoste, visibili con l'interruttore
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale', 'data_evento' => '2026-11-20 20:00']);
        $this->get(route('eventi.index'))->assertOk()->assertSee('Cena sociale')->assertDontSee('Vela base')->assertSee('Mostra le lezioni dei corsi');
        $this->get(route('eventi.index', ['lezioni' => 1]))->assertOk()->assertSee('Cena sociale')->assertSee('Vela base');
    }

    public function test_senza_lezioni_l_elenco_eventi_resta_come_prima(): void
    {
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena sociale']);

        $this->come($this->admin)->get(route('eventi.index'))->assertOk()->assertSee('Cena sociale')->assertDontSee('Mostra le lezioni dei corsi');
    }

    public function test_piani_di_abbonamento(): void
    {
        $corso = $this->corso();
        $this->come($this->admin)->get(route('piani-abbonamento.index'))->assertOk();

        $this->post(route('piani-abbonamento.store'), ['_form' => 'piano', 'nome' => '10 ingressi', 'tipo' => 'carnet', 'ingressi' => 10, 'validita_giorni' => 60, 'prezzo' => '75.50', 'corso_id' => $corso->id, 'attivo' => '1'])
            ->assertSessionHasNoErrors();
        $carnet = PianoAbbonamento::query()->withoutGlobalScopes()->where('tipo', 'carnet')->sole();
        $this->assertSame(10, $carnet->ingressi);

        $this->post(route('piani-abbonamento.store'), ['_form' => 'piano', 'nome' => 'Settimana', 'tipo' => 'periodo', 'validita_giorni' => 7, 'prezzo' => 90])
            ->assertSessionHasNoErrors();
        $settimana = PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Settimana')->sole();
        $this->assertSame('2026-11-16', $settimana->fineDa(Carbon::parse('2026-11-10'), 1)->toDateString());
        $this->assertSame('2026-11-23', $settimana->fineDa(Carbon::parse('2026-11-10'), 2)->toDateString());
        $this->assertSame('2027-02-09', $this->piano(['durata_mesi' => 3])->fineDa(Carbon::parse('2026-11-10'), 1)->toDateString());

        // Carnet senza ingressi, periodo con ingressi, mesi e giorni insieme
        $this->post(route('piani-abbonamento.store'), ['_form' => 'piano', 'nome' => 'X', 'tipo' => 'carnet', 'prezzo' => 1])->assertSessionHasErrors('ingressi');
        $this->post(route('piani-abbonamento.store'), ['_form' => 'piano', 'nome' => 'X', 'tipo' => 'periodo', 'ingressi' => 3, 'durata_mesi' => 1, 'prezzo' => 1])->assertSessionHasErrors('ingressi');
        $this->post(route('piani-abbonamento.store'), ['_form' => 'piano', 'nome' => 'X', 'tipo' => 'periodo', 'durata_mesi' => 1, 'validita_giorni' => 7, 'prezzo' => 1])->assertSessionHasErrors();

        $this->put(route('piani-abbonamento.update', $carnet), ['_form' => 'piano', '_piano_id' => $carnet->id, 'nome' => '12 ingressi', 'tipo' => 'carnet', 'ingressi' => 12, 'prezzo' => 90])->assertSessionHasNoErrors();
        $this->assertSame(12, $carnet->fresh()->ingressi);

        $this->delete(route('piani-abbonamento.destroy', $settimana))->assertSessionHas('success', 'Piano eliminato.');
        $this->assertSoftDeleted('piani_abbonamento', ['id' => $settimana->id]);
    }

    public function test_importi_delle_iscrizioni_solo_con_il_permesso_sulle_quote(): void
    {
        $corso = $this->corso();
        $piano = $this->piano(['prezzo' => 987.65]);
        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), [
            '_form' => 'iscrizione_corso', 'corso_id' => $corso->id, 'piano_id' => $piano->id, 'periodi' => 1, 'genera_quota' => '1',
        ])->assertSessionHasNoErrors();
        Role::findOrCreate('solo_corsi_test', 'web')->syncPermissions(['soci.view', 'corsi.view']);
        $senzaQuote = $this->utente('solo_corsi_test');

        // L'etichetta della quota esiste solo accanto all'importo dell'iscrizione
        foreach ([route('corsi.show', $corso), route('soci.show', [$this->socio, 'tab' => 'sport'])] as $url) {
            $this->come($this->admin)->get($url)->assertOk()->assertSee('Da pagare</span>', false);
            $this->come($senzaQuote)->get($url)->assertOk()->assertSee('Velista')->assertDontSee('Da pagare</span>', false);
        }
    }

    public function test_iscrizione_con_piano_a_periodo_crea_la_quota_del_corso(): void
    {
        $corso = $this->corso(['stagione' => 2026, 'certificato_richiesto' => 'non_agonistico']);
        $piano = $this->piano(['corso_id' => $corso->id]);

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), [
            '_form' => 'iscrizione_corso', 'corso_id' => $corso->id, 'piano_id' => $piano->id, 'periodi' => 3, 'genera_quota' => '1',
        ])->assertRedirect(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']))
            ->assertSessionHas('success', 'Anna Velista iscritto al corso «Vela base».')
            // Il corso chiede il certificato e il socio non ce l'ha: avviso, non blocco
            ->assertSessionHas('warning', fn (string $w) => str_starts_with($w, 'Il corso richiede il certificato medico.'));

        $iscrizione = IscrizioneCorso::query()->withoutGlobalScopes()->sole();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $iscrizione->stato);
        $this->assertSame('2027-02-09', $iscrizione->data_fine?->toDateString());
        $quota = Quota::allTenants()->findOrFail($iscrizione->quota_id);
        $this->assertSame(Quota::CATEGORIA_CORSO, $quota->categoria);
        $this->assertSame('120.00', $quota->importo);
        $this->assertSame(2026, $quota->anno);
        $this->assertSame($iscrizione->getMorphClass(), $quota->riferimento_type);
        $this->assertSame($iscrizione->id, $quota->riferimento_id);
        $this->assertSame('2026-12-10', $quota->data_scadenza?->toDateString());

        // Doppio invio: rifiutato, nessuna seconda quota
        $this->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id])
            ->assertSessionHasErrors('socio_id');
        $this->assertSame(1, IscrizioneCorso::query()->withoutGlobalScopes()->count());
        $this->assertSame(1, Quota::allTenants()->count());

        // Con certificato valido nessun avviso
        $altro = $this->socio('Luca', 'Remo');
        $this->certificato($altro);
        $this->post(route('soci.iscrizioni-corso.store', $altro), ['corso_id' => $corso->id])->assertSessionMissing('warning');
    }

    public function test_avviso_del_certificato_solo_a_chi_vede_i_documenti(): void
    {
        $corso = $this->corso(['certificato_richiesto' => 'agonistico']);
        $this->certificato($this->socio);

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id])
            ->assertSessionHas('warning', 'Il corso richiede il certificato agonistico: quello del socio non lo è.');

        // Chi gestisce i corsi senza vedere i documenti (permessi personalizzati)
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles([]);
        $operatore->givePermissionTo(['soci.view', 'corsi.view', 'corsi.create']);
        $this->assertFalse($operatore->can('documenti.view'));
        $altro = $this->socio('Luca', 'Remo');
        $this->come($operatore)->post(route('soci.iscrizioni-corso.store', $altro), ['corso_id' => $corso->id])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('warning');
    }

    public function test_iscrizione_a_un_centro_estivo_con_carnet_e_senza_quota(): void
    {
        $estivo = $this->corso(['tipo' => Corso::TIPO_CENTRO_ESTIVO, 'nome' => 'Campus']);
        $settimana = $this->piano(['durata_mesi' => null, 'validita_giorni' => 7, 'prezzo' => 100]);
        $servizio = app(CorsiService::class);

        $iscrizione = $servizio->iscrivi($estivo, $this->socio, $settimana, Carbon::parse('2027-06-14'), 2);
        $this->assertSame(Quota::CATEGORIA_CENTRO_ESTIVO, Quota::allTenants()->findOrFail($iscrizione->quota_id)->categoria);
        $this->assertSame('2027-06-27', $iscrizione->data_fine?->toDateString());

        // Senza quota
        $senza = $servizio->iscrivi($estivo, $this->socio('Luca', 'Remo'), $settimana, generaQuota: false);
        $this->assertNull($senza->quota_id);

        // Piano carnet generico: carnet legato al corso e quota di categoria carnet
        $corso = $this->corso();
        $carnetPiano = $this->piano(['tipo' => 'carnet', 'durata_mesi' => null, 'ingressi' => 8, 'prezzo' => 64]);
        $conCarnet = $servizio->iscrivi($corso, $this->socio, $carnetPiano);
        $carnet = Carnet::query()->withoutGlobalScopes()->sole();
        $this->assertSame($corso->id, $carnet->corso_id);
        $this->assertSame($carnet->quota_id, $conCarnet->quota_id);
        $this->assertSame(Quota::CATEGORIA_CARNET, Quota::allTenants()->findOrFail($carnet->quota_id)->categoria);

        // Piano di un altro corso e corso archiviato: rifiutati
        $altro = $this->corso(['nome' => 'Altro']);
        $pianoDiAltro = $this->piano(['corso_id' => $altro->id]);
        try {
            $servizio->iscrivi($corso, $this->socio('Sara', 'Onda'), $pianoDiAltro);
            $this->fail('Piano di un altro corso accettato');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('piano_id', $e->errors());
        }
        $archiviato = $this->corso(['stato' => Corso::STATO_ARCHIVIATO]);
        $this->expectException(ValidationException::class);
        $servizio->iscrivi($archiviato, $this->socio);
    }

    public function test_capienza_lista_d_attesa_e_promozione(): void
    {
        // Il corso comincia a gennaio: al ritiro il periodo non è iniziato
        $corso = $this->corso(['capienza' => 1, 'data_inizio' => '2027-01-11', 'data_fine' => '2027-05-31']);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $secondo = $this->socio('Luca', 'Remo');

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);
        $this->post(route('soci.iscrizioni-corso.store', $secondo), ['corso_id' => $corso->id, 'piano_id' => $piano->id])
            ->assertSessionHas('success', "Il corso «Vela base» è al completo: Luca Remo è in lista d'attesa.");

        $primaIscr = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->sole();
        $attesa = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->sole();
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $attesa->stato);
        $this->assertNull($attesa->quota_id);
        $this->assertSame(1, Quota::allTenants()->count());

        // Dalla lista d'attesa a un posto pieno: rifiutato
        $this->put(route('corsi.iscrizioni.update', [$corso, $attesa]), ['stato' => 'attiva'])->assertSessionHasErrors('stato');

        // Il primo si ritira: la sua quota non pagata va via, il secondo
        // passa al corso e nasce la sua quota
        $this->put(route('corsi.iscrizioni.update', [$corso, $primaIscr]), ['stato' => 'ritirata'])
            ->assertSessionHas('success', 'Iscrizione aggiornata. Eliminata 1 quota non pagata di periodi non ancora cominciati; restano quelle pagate, quelle scadute, quelle di periodi già cominciati e quelle con un pagamento in corso.'
                ." Luca Remo passa dalla lista d'attesa al corso.");
        $attesa->refresh();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $attesa->stato);
        $this->assertNotNull($attesa->quota_id);
        $this->assertSame(Quota::CATEGORIA_CORSO, Quota::allTenants()->findOrFail($attesa->quota_id)->categoria);

        // Iscrizione di un altro corso dall'URL sbagliato: 404
        $altro = $this->corso(['nome' => 'Altro']);
        $this->put(route('corsi.iscrizioni.update', [$altro, $attesa]), ['stato' => 'sospesa'])->assertNotFound();
        $this->delete(route('corsi.iscrizioni.destroy', [$altro, $attesa]))->assertNotFound();

        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('Remo Luca')->assertSee('Velista Anna');
        // Con la quota l'iscrizione non si elimina; senza (il ritiro ha
        // tolto quella non pagata del primo), sì
        $this->delete(route('corsi.iscrizioni.destroy', [$corso, $attesa]))->assertSessionHasErrors('iscrizione');
        $this->assertSame(2, IscrizioneCorso::query()->withoutGlobalScopes()->count());
        $this->assertNull($primaIscr->fresh()->quota_id);
        $this->delete(route('corsi.iscrizioni.destroy', [$corso, $primaIscr]))->assertSessionHas('success', 'Iscrizione eliminata.');
        $this->assertSame(1, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_permessi_dei_ruoli(): void
    {
        $corso = $this->corso();
        $dati = ['nome' => 'Nuovo', 'tipo' => 'corso', 'certificato_richiesto' => 'nessuno', 'stato' => 'bozza'];

        // Segretario: gestisce
        $this->come($this->utente('segretario'))->get(route('corsi.index'))->assertOk();
        $this->post(route('corsi.store'), $dati)->assertSessionHasNoErrors()->assertRedirect();

        // Consigliere: sola lettura
        $this->come($this->utente('consigliere'))->get(route('corsi.index'))->assertOk();
        $this->get(route('carnet.index'))->assertOk();
        $this->post(route('corsi.store'), $dati)->assertForbidden();
        $this->put(route('corsi.update', $corso), $dati)->assertForbidden();
        $this->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id])->assertForbidden();
        $this->post(route('piani-abbonamento.store'), ['nome' => 'X', 'tipo' => 'periodo', 'durata_mesi' => 1, 'prezzo' => 1])->assertForbidden();

        // Volontario: niente corsi né menu
        $this->come($this->utente('volontario'))->get(route('corsi.index'))->assertForbidden();
        $this->get(route('carnet.index'))->assertForbidden();
        $this->get('/dashboard')->assertOk()->assertDontSee(route('corsi.index'), false);

        $this->assertSame(2, Corso::query()->withoutGlobalScopes()->count());
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $corso = $this->corso(['nome' => 'Corso riservato']);
        $piano = $this->piano(['nome' => 'Piano riservato']);
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);
        $adminAltra = $this->utente('admin_associazione', $altra);
        $socioAltra = Socio::factory()->create(['associazione_id' => $altra->id]);

        $this->come($adminAltra)->get(route('corsi.index'))->assertOk()->assertDontSee('Corso riservato');
        $this->get(route('piani-abbonamento.index'))->assertOk()->assertDontSee('Piano riservato');
        $this->get(route('corsi.show', $corso))->assertNotFound();
        $this->delete(route('corsi.destroy', $corso))->assertNotFound();
        $this->post(route('soci.iscrizioni-corso.store', $socioAltra), ['corso_id' => $corso->id])->assertSessionHasErrors('corso_id');
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_area_soci_mostra_i_carnet_solo_con_la_modalita_attiva(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci('password123')->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => 'Carnet piscina',
            'ingressi_totali' => 10, 'ingressi_residui' => 4, 'data_acquisto' => '2026-11-01', 'data_scadenza' => '2027-01-31',
        ]);
        Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => 'Carnet vecchio',
            'ingressi_totali' => 10, 'ingressi_residui' => 2, 'data_acquisto' => '2025-11-01', 'data_scadenza' => '2026-01-31',
        ]);

        $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))->assertOk()
            ->assertSee('I tuoi carnet')->assertSee('Carnet piscina')->assertSee('31/01/2027')->assertDontSee('Carnet vecchio');

        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))->assertOk()->assertDontSee('I tuoi carnet');
    }

    public function test_merge_dei_duplicati_ed_export_dati_personali(): void
    {
        $corsoA = $this->corso(['nome' => 'A']);
        $corsoB = $this->corso(['nome' => 'B']);
        $duplicato = $this->socio('Anna', 'Velista');
        $servizio = app(CorsiService::class);
        $servizio->iscrivi($corsoA, $this->socio);
        $servizio->iscrivi($corsoA, $duplicato);
        $servizio->iscrivi($corsoB, $duplicato);
        Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $duplicato->id, 'nome' => 'Carnet dup',
            'ingressi_totali' => 5, 'ingressi_residui' => 5, 'data_acquisto' => '2026-11-01',
        ]);

        $esito = app(MergeSociService::class)->merge($this->socio, $duplicato, $this->admin);

        // Corso B spostato, corso A unito (un'iscrizione sola, del principale)
        $this->assertSame(2, $esito['iscrizioni_corso']);
        $this->assertSame(1, $esito['carnet']);
        $this->assertContains('1 iscrizioni ai corsi unite: il principale era già iscritto agli stessi corsi (le quote restano collegate al corso).', $esito['avvisi']);
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $duplicato->id)->count());
        $this->assertEqualsCanonicalizing([$corsoA->id, $corsoB->id], IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->pluck('corso_id')->all());
        $this->assertSame(1, Carnet::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());

        $dati = app(DatiPersonali::class)->socio($this->socio->fresh());
        $this->assertEqualsCanonicalizing(['A', 'B'], array_column($dati['iscrizioni_corso'], 'corso'));
        $this->assertArrayNotHasKey('quota_id', $dati['iscrizioni_corso'][0]);
        $this->assertSame('Carnet dup', $dati['carnet'][0]['nome']);
        $this->assertCount(0, $dati['carnet'][0]['movimenti']);
    }

    /**
     * Pullfrog su #84: chi passa dalla lista d'attesa al corso è coperto dal
     * giorno della promozione, per i periodi chiesti all'iscrizione, e paga
     * esattamente quei periodi; al check-in della lezione il carnet non scala.
     */
    public function test_promozione_dalla_lista_d_attesa_copre_dal_giorno_della_promozione(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $secondo = $this->socio('Luca', 'Remo');

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);
        $this->post(route('soci.iscrizioni-corso.store', $secondo), ['corso_id' => $corso->id, 'piano_id' => $piano->id, 'periodi' => 2])
            ->assertSessionHasNoErrors();
        $attesa = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->sole();
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $attesa->stato);
        $this->assertSame(2, $attesa->periodi);
        $this->assertSame('2026-11-10', $attesa->data_inizio->toDateString());

        // Due mesi dopo (oltre i due periodi chiesti) il primo si ritira
        Carbon::setTestNow('2027-01-20 10:00:00');
        $primaIscr = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->sole();
        $this->put(route('corsi.iscrizioni.update', [$corso, $primaIscr]), ['stato' => 'ritirata'])->assertSessionHasNoErrors();

        $attesa->refresh();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $attesa->stato);
        $this->assertSame('2027-01-20', $attesa->data_inizio->toDateString());
        $this->assertSame('2027-03-19', $attesa->data_fine->toDateString());
        $this->assertSame('80.00', Quota::allTenants()->findOrFail($attesa->quota_id)->importo, 'Pagati i due periodi coperti');

        // Lezione nel periodo coperto: abbonamento, il carnet non scala
        $carnet = Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $secondo->id, 'nome' => '10 ingressi',
            'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2027-01-01', 'data_scadenza' => '2027-12-31',
        ]);
        $lezione = Evento::factory()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'data_evento' => '2027-02-24 18:00:00', 'solo_soci' => true,
        ]);
        $esito = app(CarnetService::class)->scalaPerLezione($secondo, $lezione);
        $this->assertSame(EsitoScalo::NON_NECESSARIO, $esito->esito);
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);

        // Promozione prima dell'inizio del corso: la copertura parte dall'inizio del corso
        $futuro = $this->corso(['nome' => 'Vela estate', 'capienza' => 1, 'data_inizio' => '2027-06-01']);
        $pianoEstate = $this->piano(['corso_id' => $futuro->id]);
        $terzo = $this->socio('Sara', 'Onda');
        $this->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $futuro->id, 'piano_id' => $pianoEstate->id])->assertSessionHasNoErrors();
        $this->post(route('soci.iscrizioni-corso.store', $terzo), ['corso_id' => $futuro->id, 'piano_id' => $pianoEstate->id])->assertSessionHasNoErrors();
        $occupante = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $futuro->id)->where('socio_id', $this->socio->id)->sole();
        $this->put(route('corsi.iscrizioni.update', [$futuro, $occupante]), ['stato' => 'ritirata']);
        $promossa = IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $futuro->id)->where('socio_id', $terzo->id)->sole();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $promossa->stato);
        $this->assertSame('2027-06-01', $promossa->data_inizio->toDateString());
        $this->assertSame('2027-06-30', $promossa->data_fine->toDateString());
    }

    public function test_la_lista_d_attesa_salta_chi_non_e_stato_ammesso(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $carnet = $this->piano(['corso_id' => $corso->id, 'nome' => '10 ingressi', 'tipo' => 'carnet', 'ingressi' => 10]);
        $respinto = $this->socio('Luca', 'Remo');
        $terzo = $this->socio('Sara', 'Onda');
        $this->come($this->admin);
        foreach ([$this->socio, $respinto, $terzo] as $socio) {
            $this->post(route('soci.iscrizioni-corso.store', $socio), ['corso_id' => $corso->id, 'piano_id' => $carnet->id])->assertSessionHasNoErrors();
        }
        $di = fn (Socio $socio): IscrizioneCorso => IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->sole();
        $respinto->forceFill(['stato' => Socio::STATO_NON_AMMESSO])->save();

        // Il posto va a chi viene dopo, e il ritiro non si blocca
        $this->put(route('corsi.iscrizioni.update', [$corso, $di($this->socio)]), ['stato' => 'ritirata'])->assertSessionHasNoErrors();
        $this->assertSame([IscrizioneCorso::STATO_RITIRATA, IscrizioneCorso::STATO_LISTA_ATTESA, IscrizioneCorso::STATO_ATTIVA], [$di($this->socio)->stato, $di($respinto)->stato, $di($terzo)->stato]);

        // Con un posto libero e solo il respinto in lista non passa nessuno, nemmeno a mano
        $this->put(route('corsi.iscrizioni.update', [$corso, $di($terzo)]), ['stato' => 'ritirata'])->assertSessionHasNoErrors();
        $this->put(route('corsi.iscrizioni.update', [$corso, $di($respinto)]), ['stato' => 'attiva'])->assertSessionHasErrors('stato');
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $di($respinto)->stato);
        $this->assertSame(0, Carnet::query()->withoutGlobalScopes()->where('socio_id', $respinto->id)->count() + Quota::allTenants()->where('socio_id', $respinto->id)->count());
    }

    /**
     * Pullfrog su #84: eliminare un'iscrizione che occupava un posto lo
     * passa al primo in lista d'attesa, come un ritiro; eliminare chi era
     * in attesa non promuove nessuno.
     */
    public function test_eliminare_un_iscrizione_attiva_promuove_la_lista_d_attesa(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $secondo = $this->socio('Luca', 'Remo');
        $terzo = $this->socio('Sara', 'Onda');

        // Il primo è inserito per errore e senza quota: si può eliminare
        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id, 'genera_quota' => '0']);
        $this->post(route('soci.iscrizioni-corso.store', $secondo), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);
        $this->post(route('soci.iscrizioni-corso.store', $terzo), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);

        // Eliminare il terzo (in attesa) non libera posti
        $delTerzo = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $terzo->id)->sole();
        $this->delete(route('corsi.iscrizioni.destroy', [$corso, $delTerzo]))->assertSessionHas('success', 'Iscrizione eliminata.');
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->sole()->stato);

        $primaIscr = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->sole();
        $this->delete(route('corsi.iscrizioni.destroy', [$corso, $primaIscr]))
            ->assertSessionHas('success', "Iscrizione eliminata. Luca Remo passa dalla lista d'attesa al corso.");

        $promossa = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $secondo->id)->sole();
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $promossa->stato);
        $this->assertNotNull($promossa->quota_id);
        $this->assertSame(1, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    /**
     * CodeRabbit su #90: un'iscrizione con la quota non si elimina, così la
     * quota (pagata o no) resta legata al corso, per esempio nella base dei
     * compensi degli istruttori. Si segna come ritirata.
     */
    public function test_iscrizione_con_quota_non_si_elimina_e_la_quota_resta_del_corso(): void
    {
        $corso = $this->corso();
        $piano = $this->piano(['corso_id' => $corso->id]);
        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);
        $iscrizione = IscrizioneCorso::query()->withoutGlobalScopes()->sole();
        $quota = Quota::allTenants()->findOrFail($iscrizione->quota_id);
        $quota->forceFill(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-11-10'])->save();

        $this->delete(route('corsi.iscrizioni.destroy', [$corso, $iscrizione]))
            ->assertSessionHasErrors(['iscrizione' => 'L\'iscrizione ha una quota: segnala come ritirata, oppure elimina prima la quota dalle quote.']);
        $this->assertNotNull($iscrizione->fresh());
        $this->assertSame($iscrizione->id, $quota->fresh()->riferimento_id);

        // Ritirata: l'iscrizione e il legame della quota con il corso restano
        $this->put(route('corsi.iscrizioni.update', [$corso, $iscrizione]), ['stato' => 'ritirata'])->assertSessionHasNoErrors();
        $this->assertSame(IscrizioneCorso::STATO_RITIRATA, $iscrizione->fresh()->stato);
        $this->assertSame($iscrizione->id, $quota->fresh()->riferimento_id);
    }
}
