<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\CompensiService;
use App\Services\Asd\CorsiService;
use App\Services\Asd\OreIstruttoriService;
use App\Services\Privacy\DatiPersonali;
use App\Support\E2e\RotteMobileDati;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — anagrafica degli istruttori, corsi assegnati,
 * istruttore delle lezioni (generazione e sostituzione dalla scheda del
 * corso), merge dei duplicati, export GDPR, dati e2e e tenant con la
 * modalità spenta.
 */
class IstruttoriTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-20 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = $this->utenteCon('admin_associazione', $this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_crud_dell_istruttore(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sara', 'cognome' => 'Socia']);

        $this->entraCome($this->admin)->get(route('istruttori.create'))->assertOk()->assertSee('Sara');
        $this->post(route('istruttori.store'), [
            'cognome' => 'Quarzonelli', 'nome' => 'Maria', 'socio_id' => $socio->id, 'codice_fiscale' => 'rssmra80a41h501x',
            'email' => 'maria@example.test', 'telefono' => '333 123', 'qualifica' => 'Istruttrice di nuoto',
            'tipo_rapporto' => 'collaborazione', 'tipo_compenso' => Istruttore::COMPENSO_ORARIO, 'tariffa_oraria' => '22.50',
            'attivo' => '1', 'note' => 'Brevetto FIN',
        ])->assertSessionHasNoErrors();

        $istruttore = Istruttore::query()->firstOrFail();
        $this->assertSame('RSSMRA80A41H501X', $istruttore->codice_fiscale);
        $this->assertSame($socio->id, $istruttore->socio_id);
        $this->assertSame('22.50', $istruttore->tariffa_oraria);
        $this->assertTrue($istruttore->attivo);

        $this->get(route('istruttori.index'))->assertOk()->assertSee('Quarzonelli')->assertSee('€ 22,50/ora');
        $this->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('Istruttrice di nuoto')
            ->assertSee('Collaborazione coordinata e continuativa')
            ->assertSee(route('soci.show', $socio), false);

        // Tariffa obbligatoria con il compenso a ore o a lezione, percentuale con quello a percentuale
        $this->put(route('istruttori.update', $istruttore), ['cognome' => 'Quarzonelli', 'nome' => 'Maria', 'tipo_rapporto' => 'autonomo', 'tipo_compenso' => Istruttore::COMPENSO_FISSO_LEZIONE, 'attivo' => '1'])
            ->assertSessionHasErrors('tariffa_oraria');
        $this->put(route('istruttori.update', $istruttore), ['cognome' => 'Quarzonelli', 'nome' => 'Maria', 'tipo_rapporto' => 'autonomo', 'tipo_compenso' => Istruttore::COMPENSO_PERCENTUALE, 'attivo' => '1'])
            ->assertSessionHasErrors('percentuale');
        $this->put(route('istruttori.update', $istruttore), ['cognome' => 'Quarzonelli', 'nome' => 'Maria', 'tipo_rapporto' => 'autonomo', 'tipo_compenso' => Istruttore::COMPENSO_PERCENTUALE, 'percentuale' => '12.5', 'attivo' => '0', 'codice_fiscale' => 'CORTO'])
            ->assertSessionHasErrors('codice_fiscale');
        $this->put(route('istruttori.update', $istruttore), ['cognome' => 'Quarzonelli', 'nome' => 'Maria', 'tipo_rapporto' => 'autonomo', 'tipo_compenso' => Istruttore::COMPENSO_PERCENTUALE, 'percentuale' => '12.5', 'attivo' => '0'])
            ->assertSessionHasNoErrors();
        $istruttore->refresh();
        $this->assertSame([Istruttore::COMPENSO_PERCENTUALE, '12.50', false], [$istruttore->tipo_compenso, $istruttore->percentuale, $istruttore->attivo]);
        $this->get(route('istruttori.index'))->assertOk()->assertDontSee('Quarzonelli');
        $this->get(route('istruttori.index', ['stato' => 'non_attivi']))->assertOk()->assertSee('Quarzonelli')->assertSee('12,5%');

        $this->delete(route('istruttori.destroy', $istruttore))->assertRedirect(route('istruttori.index'));
        $this->assertSoftDeleted('istruttori', ['id' => $istruttore->id]);
    }

    public function test_corsi_assegnati_con_tariffe_proprie(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $corso = $this->nuovoCorso($this->associazione);
        $archiviato = $this->nuovoCorso($this->associazione, ['nome' => 'Vecchio corso', 'stato' => Corso::STATO_ARCHIVIATO]);

        $this->entraCome($this->admin)->get(route('istruttori.show', $istruttore))->assertOk()
            ->assertSee('Assegna un corso')
            ->assertSee('Pallavolo under 14')
            ->assertDontSee('Vecchio corso');

        $this->post(route('istruttori.corsi.store', $istruttore), ['corso_id' => $corso->id, 'tariffa_oraria' => '30'])->assertSessionHasNoErrors();
        $this->post(route('istruttori.corsi.store', $istruttore), ['corso_id' => $corso->id])
            ->assertSessionHasErrors(['corso_id' => 'Il corso è già assegnato all\'istruttore.']);
        $assegnazione = CorsoIstruttore::query()->firstOrFail();
        $this->assertSame('30.00', $assegnazione->tariffa_oraria);
        $this->assertSame(30.0, app(OreIstruttoriService::class)->tariffa($istruttore, $corso->id));

        $this->put(route('istruttori.corsi.update', [$istruttore, $assegnazione]), ['tariffa_oraria' => '', 'percentuale' => '15'])->assertSessionHasNoErrors();
        $assegnazione->refresh();
        $this->assertNull($assegnazione->tariffa_oraria);
        $this->assertSame('15.00', $assegnazione->percentuale);
        $this->assertSame(20.0, app(OreIstruttoriService::class)->tariffa($istruttore, $corso->id));

        // Il corso si vede dalla scheda del corso, anche a chi non vede i compensi
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee(route('istruttori.show', $istruttore), false);
        $operatore = $this->utenteCon('operatore', $this->associazione);
        $this->entraCome($operatore)->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('Allenatori Ivo')
            ->assertDontSee(route('istruttori.show', $istruttore), false);

        // Assegnazione di un altro istruttore dalla rotta sbagliata: 404
        $altro = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Altro']);
        $this->entraCome($this->admin)->delete(route('istruttori.corsi.destroy', [$altro, $assegnazione]))->assertNotFound();
        $this->delete(route('istruttori.corsi.destroy', [$istruttore, $assegnazione]))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('corso_istruttore', ['id' => $assegnazione->id]);
        $this->assertNotNull($archiviato->fresh());
    }

    public function test_lezioni_generate_con_l_istruttore_e_sostituzione(): void
    {
        $corso = $this->nuovoCorso($this->associazione);
        $titolare = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Titolare']);
        $supplente = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Supplente']);
        $esterno = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Esterno']);
        $this->assegna($titolare, $corso);
        $this->assegna($supplente, $corso);

        $this->entraCome($this->admin)->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('name="istruttore_id"', false)
            ->assertSee('Tutti gli istruttori del corso');

        $this->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-01 18:00', 'ora_fine' => '19:30', 'fino_al' => '2026-12-15', 'istruttore_id' => $esterno->id,
        ])->assertSessionHasErrors(['istruttore_id' => 'L\'istruttore scelto non è assegnato al corso.']);
        $this->assertSame(0, Evento::query()->count());

        $this->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-01 18:00', 'ora_fine' => '19:30', 'fino_al' => '2026-12-15', 'istruttore_id' => $titolare->id,
        ])->assertSessionHasNoErrors();
        $lezioni = Evento::query()->orderBy('data_evento')->get();
        $this->assertCount(3, $lezioni);
        $this->assertSame([$titolare->id], $lezioni->pluck('istruttore_id')->unique()->values()->all());

        // Sostituzione per una lezione
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezioni[1]]), ['istruttore_id' => $supplente->id])
            ->assertRedirect(route('corsi.show', $corso));
        $this->assertSame($supplente->id, $lezioni[1]->fresh()->istruttore_id);
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezioni[1]]), ['istruttore_id' => $esterno->id])
            ->assertSessionHasErrors('istruttore_id');
        $this->put(route('corsi.lezioni.istruttore', [$corso, $lezioni[2]]), ['istruttore_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($lezioni[2]->fresh()->istruttore_id);

        // Lezione di un altro corso: 404
        $altroCorso = $this->nuovoCorso($this->associazione, ['nome' => 'Altro']);
        $this->put(route('corsi.lezioni.istruttore', [$altroCorso, $lezioni[0]]), ['istruttore_id' => ''])->assertNotFound();

        // Il tab mostra l'istruttore selezionato per lezione
        $this->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('id="istruttore-lezione-'.$lezioni[1]->id.'"', false);

        // Senza istruttore: le lezioni valgono per tutti gli istruttori del corso
        $senza = app(CorsiService::class)->creaLezioni($corso, Carbon::parse('2026-12-02 18:00'), '19:00', Carbon::parse('2026-12-02'));
        $this->assertNull($senza[0]->istruttore_id);
        $this->expectException(ValidationException::class);
        app(CorsiService::class)->creaLezioni($corso, Carbon::parse('2026-12-03 18:00'), '19:00', Carbon::parse('2026-12-03'), null, $esterno->id);
    }

    public function test_senza_istruttori_la_scheda_del_corso_resta_come_prima(): void
    {
        $corso = $this->nuovoCorso($this->associazione);
        $this->lezione($corso, Carbon::parse('2026-12-01 18:00'));

        $this->entraCome($this->admin)->get(route('corsi.show', $corso))->assertOk()
            ->assertSee('Nessuno: si assegnano dalla scheda dell\'istruttore.')
            ->assertDontSee('name="istruttore_id"', false);
    }

    public function test_merge_dei_duplicati_ed_export_dati_personali(): void
    {
        $principale = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $duplicato = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $istruttore = $this->nuovoIstruttore($this->associazione, ['socio_id' => $duplicato->id, 'codice_fiscale' => 'ALLVIO80A01H501Z']);
        app(OreIstruttoriService::class)->registraManuale($istruttore, Carbon::parse('2026-11-10'), 2, note: 'Nota interna');
        app(CompensiService::class)->liquida($istruttore, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $esito = app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $this->assertSame(1, $esito['istruttori']);
        $this->assertSame($principale->id, $istruttore->fresh()->socio_id);

        $dati = app(DatiPersonali::class)->socio($principale->fresh());
        $this->assertCount(1, $dati['istruttore']);
        $this->assertSame('ALLVIO80A01H501Z', $dati['istruttore'][0]['codice_fiscale']);
        $this->assertSame('2.00', $dati['istruttore'][0]['ore'][0]['ore']);
        $this->assertArrayNotHasKey('note', $dati['istruttore'][0]['ore'][0]);
        $this->assertSame('40.00', $dati['istruttore'][0]['compensi'][0]['importo_totale']);
        $this->assertArrayNotHasKey('socio_id', $dati['istruttore'][0]);

        // Il socio eliminato definitivamente lascia la scheda istruttore senza collegamento
        $principale->forceDelete();
        $this->assertNull($istruttore->fresh()->socio_id);
        $this->assertSame(1, CompensoIstruttore::query()->count());
    }

    public function test_dati_e2e_per_le_pagine_con_parametri(): void
    {
        config(['app.e2e_fixtures' => true]);
        $tenant = Associazione::factory()->create(['slug' => 'e2e', 'frontend_pubblico_attivo' => true]);
        Utente::factory()->adminAssociazione()->create(['associazione_id' => $tenant->id]);
        Account::factory()->create(['associazione_id' => $tenant->id, 'email' => RotteMobileDati::ACCOUNT_EMAIL]);

        $this->assertSame(0, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));
        $admin = collect(json_decode(trim(Artisan::output()), true)['aree']['admin'])->keyBy('uri');

        $istruttore = Istruttore::query()->withoutGlobalScopes()->where('associazione_id', $tenant->id)->firstOrFail();
        $compenso = CompensoIstruttore::query()->withoutGlobalScopes()->where('associazione_id', $tenant->id)->firstOrFail();
        $this->assertSame('/istruttori/'.$istruttore->id, $admin['istruttori/{istruttore}']['url']);
        $this->assertSame('/istruttori/'.$istruttore->id.'/edit', $admin['istruttori/{istruttore}/edit']['url']);
        $this->assertSame('/compensi-istruttori/'.$compenso->id, $admin['compensi-istruttori/{compenso}']['url']);
        $this->assertSame(1, CorsoIstruttore::query()->withoutGlobalScopes()->where('istruttore_id', $istruttore->id)->count());

        // Idempotente
        Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']);
        $this->assertSame(1, Istruttore::query()->withoutGlobalScopes()->where('associazione_id', $tenant->id)->count());
    }
}
