<?php

namespace Tests\Feature\Adempimenti;

use App\Exports\LibroSociExport;
use App\Http\Controllers\Economia\ScadenzarioController;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\Cessazione;
use App\Models\Consenso;
use App\Models\DocumentoSocio;
use App\Models\Istruttore;
use App\Models\NotaSocio;
use App\Models\OpportunitaCrm;
use App\Models\Quota;
use App\Models\RegolaConservazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\Privacy\Conservazione;
use App\Services\Registro\LibroSociService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tempi di conservazione, riduzione dopo conferma e registro delle richieste sui dati. */
class ConservazioneDatiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('media_private');
        Carbon::setTestNow('2027-03-31 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->entra();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entra(?Associazione $associazione = null, string $ruolo = 'admin_associazione'): Utente
    {
        $associazione ??= $this->associazione;
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $utente->syncRoles([$ruolo]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);

        return $utente;
    }

    private function cessato(string $data, string $cognome = 'Rossi', ?Associazione $associazione = null): Socio
    {
        $associazione ??= $this->associazione;
        $socio = Socio::factory()->create([
            'associazione_id' => $associazione->id, 'nome' => 'Anna', 'cognome' => $cognome, 'email' => strtolower($cognome).'@example.com', 'telefono' => '3331234567',
            'indirizzo' => 'Via Roma 1', 'note' => 'nota interna', 'codice_fiscale' => strtoupper(substr(str_pad($cognome, 6, 'X'), 0, 6)).'80A41H501X', 'data_nascita' => '1980-01-01', 'data_iscrizione' => '2010-01-01', 'stato' => 'Radiato',
        ]);
        Cessazione::query()->withoutGlobalScopes()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'tipo' => 'dimissioni', 'data' => $data]);

        return $socio;
    }

    private function regola(string $categoria, int $mesi = 24): void
    {
        RegolaConservazione::query()->updateOrCreate(['categoria' => $categoria], ['mesi' => $mesi]);
    }

    private function applica(): void
    {
        $servizio = app(Conservazione::class);
        $this->post(route('privacy-registri.conservazione.applica'), ['conferma' => '1', 'impronta' => $servizio->impronta($servizio->anteprima($this->associazione->id))])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_senza_regole_non_si_tocca_nulla_e_i_tempi_hanno_un_minimo(): void
    {
        $socio = $this->cessato('2000-01-01');
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('Scegli prima i tempi.')->assertDontSee('Anna Rossi');
        $this->applica();
        $this->assertSame('3331234567', $socio->refresh()->telefono);

        $this->post(route('privacy-registri.conservazione.regole'), ['mesi' => ['soci_cessati' => 6]])->assertSessionHasErrors('mesi.soci_cessati');
        $this->post(route('privacy-registri.conservazione.regole'), ['mesi' => ['soci_cessati' => 24, 'domande_rifiutate' => '']])->assertSessionHasNoErrors();
        $this->assertSame(['soci_cessati' => 24], app(Conservazione::class)->regole($this->associazione->id));
        $this->assertNotNull($socio->refresh()->telefono);
        $this->post(route('privacy-registri.conservazione.regole'), ['mesi' => ['soci_cessati' => '']])->assertSessionHasNoErrors();
        $this->assertSame([], app(Conservazione::class)->regole($this->associazione->id));
    }

    public function test_si_riduce_solo_cio_che_si_e_visto_e_restano_contabilita_e_libro_soci(): void
    {
        $this->regola('soci_cessati');
        $vecchio = $this->cessato('2025-03-30');
        $giusto = $this->cessato('2025-03-31', 'Bianchi');
        $attivo = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo', 'telefono' => '3330000000']);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $vecchio->id, 'importo' => 30]);
        NotaSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $vecchio->id, 'testo' => 'riservata']);
        $documento = DocumentoSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $vecchio->id, 'nome_file' => 'carta.pdf', 'percorso_file' => '', 'tipo_documento' => 'Altro']);
        $file = $documento->addMedia(UploadedFile::fake()->create('carta.pdf', 5, 'application/pdf'))->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);
        $domanda = RichiestaIscrizione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'socio_id' => $vecchio->id, 'stato' => 'approvata', 'dati_form' => ['nome' => 'Anna', 'telefono' => '3338888888']]);
        $vecchio->update(['telefono' => '3339999999']);
        $this->assertStringContainsString('3339999999', (string) DB::table('activity_log')->where('subject_id', $vecchio->id)->pluck('attribute_changes')->implode(' '));

        $pagina = $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('Anna Rossi')->assertDontSee('Anna Bianchi');
        preg_match('/name="impronta" value="(\w+)"/', (string) $pagina->getContent(), $m);
        $this->post(route('privacy-registri.conservazione.applica'), ['impronta' => $m[1]])->assertSessionHasErrors('conferma');
        // Un nome in più da quando si è aperta la pagina: si ricontrolla
        $altro = $this->cessato('2024-01-01', 'Verdi');
        $this->post(route('privacy-registri.conservazione.applica'), ['impronta' => $m[1], 'conferma' => '1'])->assertSessionHasErrors('impronta');
        $this->assertNull($vecchio->refresh()->dati_ridotti_il);

        $this->applica();
        foreach ([$vecchio, $altro] as $socio) {
            $socio->refresh();
            $this->assertNotNull($socio->dati_ridotti_il);
            foreach (['email', 'telefono', 'telefono_normalizzato', 'indirizzo', 'note', 'password_hash'] as $campo) {
                $this->assertNull($socio->getAttribute($campo), $campo);
            }
        }
        $this->assertNull($giusto->refresh()->dati_ridotti_il);
        $this->assertSame('3330000000', $attivo->refresh()->telefono);
        $this->assertSame(0, NotaSocio::query()->count());
        $this->assertSame(0, DocumentoSocio::withTrashed()->count());
        Storage::disk('media_private')->assertMissing($file->getPathRelativeToRoot());
        $this->assertSame('30.00', number_format((float) $quota->refresh()->importo, 2, '.', ''));
        // Né prima né dopo resta traccia dei valori tolti
        $registro = (string) json_encode(DB::table('activity_log')->get());
        $this->assertStringNotContainsString('3339999999', $registro);
        $this->assertStringNotContainsString('riservata', $registro);
        $this->assertSame([], $domanda->refresh()->dati_form);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'conservazione')->count());

        $libro = collect(app(LibroSociService::class)->righe())->map(fn (array $r): array => (new LibroSociExport([]))->map($r))->firstWhere(3, 'Rossi');
        $this->assertSame(['Rossi', 'Anna', 'ROSSIX80A41H501X', '01/01/1980', ''], array_slice($libro, 3, 5));
        $this->assertSame('30/03/2025', $libro[13]);
        $this->get(route('soci.show', $vecchio))->assertOk()->assertSee('Ridotti il 31/03/2027');
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('Nessuno, per ora.');
    }

    public function test_una_richiesta_aperta_o_una_data_mancante_fermano_la_riduzione(): void
    {
        $this->regola('soci_cessati');
        $socio = $this->cessato('2020-01-01');
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Trasferito']);
        $richiesta = RichiestaInteressato::query()->create(['socio_id' => $socio->id, 'tipo' => 'limitazione', 'richiedente' => 'Anna', 'ricevuta_il' => '2027-03-01']);
        $this->get(route('privacy-registri.conservazione'))->assertSee('Un socio cessato non ha')->assertDontSee('Anna Rossi');
        // Una limitazione accolta vale finché non si scrive che è finita
        $dati = ['tipo' => 'limitazione', 'richiedente' => 'Anna', 'socio_id' => $socio->id, 'ricevuta_il' => '2027-03-01', 'chiusa_il' => '2027-03-02', 'esito' => 'accolta'];
        $this->put(route('privacy-registri.richieste.update', $richiesta), $dati)->assertSessionHasNoErrors();
        $this->get(route('privacy-registri.conservazione'))->assertDontSee('Anna Rossi');
        $this->get(route('privacy-registri.richieste.edit', $richiesta))->assertSee('Limitazione finita il');
        $this->put(route('privacy-registri.richieste.update', $richiesta), $dati + ['limitazione_finita_il' => '2027-03-01'])->assertSessionHasErrors('limitazione_finita_il');
        $this->put(route('privacy-registri.richieste.update', $richiesta), $dati + ['limitazione_finita_il' => '2027-03-20'])->assertSessionHasNoErrors();
        $this->get(route('privacy-registri.conservazione'))->assertSee('Anna Rossi');
        // Chi insegna ancora va contattato
        $istruttore = Istruttore::query()->create(['socio_id' => $socio->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'attivo' => true]);
        $this->get(route('privacy-registri.conservazione'))->assertDontSee('Anna Rossi');
        $istruttore->update(['attivo' => false]);
        $this->get(route('privacy-registri.conservazione'))->assertSee('Anna Rossi');
        // Rientrato: non è più cessato
        $socio->update(['stato' => 'Attivo']);
        $this->get(route('privacy-registri.conservazione'))->assertDontSee('Anna Rossi');
    }

    public function test_la_data_di_cessazione_mancante_si_registra_dalla_pagina_delle_cessazioni(): void
    {
        $this->regola('soci_cessati');
        foreach (['Radiato' => 'dimissioni', 'Deceduto' => 'dimissioni'] as $stato => $tipo) {
            $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Pia', 'cognome' => $stato.'x', 'stato' => $stato]);
            $this->get(route('privacy-registri.conservazione'))->assertSee('Un socio cessato non ha');
            $this->get(route('cessazioni.index'))->assertOk()->assertSee($socio->cognome);
            $dati = ['socio_id' => $socio->id, 'tipo' => $tipo, 'data' => '2020-01-01'];
            $this->post(route('cessazioni.store'), $dati)->assertSessionHas('success');
            $this->assertSame($stato, $socio->refresh()->stato);
            $this->get(route('privacy-registri.conservazione'))->assertDontSee('Un socio cessato non ha')->assertSee($socio->cognome);
            // Una volta sola
            $this->post(route('cessazioni.store'), $dati)->assertSessionHas('error');
        }
    }

    public function test_chi_rientra_ed_esce_di_nuovo_aspetta_la_data_nuova(): void
    {
        $this->regola('soci_cessati');
        $socio = $this->cessato('2015-01-01');
        $socio->update(['stato' => 'Attivo']);
        $socio->update(['stato' => 'Radiato']);
        $this->assertTrue($socio->refresh()->cessazione_da_registrare);
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertDontSee('Anna Rossi')->assertSee('Un socio cessato non ha');
        $this->applica();
        $this->assertSame('3331234567', $socio->refresh()->telefono);

        // La data nuova si scrive in Cessazioni, una volta sola
        $dati = ['socio_id' => $socio->id, 'tipo' => 'espulsione', 'data' => '2024-02-01'];
        $this->post(route('cessazioni.store'), $dati)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertFalse($socio->refresh()->cessazione_da_registrare);
        $this->post(route('cessazioni.store'), $dati)->assertSessionHas('error');
        $this->applica();
        $this->assertNotNull($socio->refresh()->dati_ridotti_il);

        // Un'uscita registrata da Cessazioni non lascia niente da scrivere
        $attivo = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo']);
        $this->post(route('cessazioni.store'), ['socio_id' => $attivo->id] + $dati)->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertFalse($attivo->refresh()->cessazione_da_registrare);
        $this->assertTrue($attivo->isCessato());
    }

    public function test_l_aggiornamento_riconosce_chi_era_gia_rientrato_e_uscito_di_nuovo(): void
    {
        $rientrato = $this->cessato('2015-01-01');
        $uscito = $this->cessato('2015-01-01', 'Bianchi');
        $attivo = $this->cessato('2015-01-01', 'Verdi');
        DB::table('soci')->where('id', $attivo->id)->update(['stato' => 'Attivo']);
        foreach ([[$rientrato, '2018-01-10'], [$uscito, '2014-01-10'], [$attivo, '2018-01-10']] as [$socio, $data]) {
            Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'data_emissione' => $data]);
        }
        (require database_path('migrations/2026_12_26_160000_create_conservazione_tables.php'))->segnaRientrati();
        $this->assertSame([true, false, false], [$rientrato->refresh()->cessazione_da_registrare, $uscito->refresh()->cessazione_da_registrare, $attivo->refresh()->cessazione_da_registrare]);
    }

    public function test_si_vuotano_anche_i_recapiti_nelle_altre_schede_e_chi_rientra_ricomincia(): void
    {
        $this->regola('soci_cessati');
        $socio = $this->cessato('2020-01-01');
        $istruttore = Istruttore::query()->create(['socio_id' => $socio->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'codice_fiscale' => 'RSSNNA80A41H501X', 'email' => 'maestra@example.com', 'telefono' => '3337777777', 'attivo' => false]);
        $trattativa = OpportunitaCrm::query()->create(['pipeline' => 'adesioni', 'fase' => 'contatto', 'titolo' => 'Anna', 'email' => 'anna.crm@example.com', 'telefono' => '3336666666', 'socio_id' => $socio->id]);
        $consenso = Consenso::query()->create(['socio_id' => $socio->id, 'chiave' => 'privacy', 'testo' => 'Accetto', 'accettato' => true, 'origine' => 'sito', 'ip' => '192.0.2.7']);
        $this->applica();
        $this->assertSame([null, null, 'RSSNNA80A41H501X'], [$istruttore->refresh()->email, $istruttore->telefono, $istruttore->codice_fiscale]);
        $this->assertSame([null, null], [$trattativa->refresh()->email, $trattativa->telefono]);
        $this->assertNull($consenso->refresh()->ip);
        $this->assertStringNotContainsString('maestra@example.com', (string) json_encode(DB::table('activity_log')->get()));

        // Rientra e cessa di nuovo: la nuova scheda si conta dalla nuova data
        $socio->refresh()->update(['stato' => 'Attivo', 'telefono' => '3335555555', 'email' => 'anna.nuova@example.com']);
        $this->assertNull($socio->refresh()->dati_ridotti_il);
        $this->assertTrue($socio->riceveEmail());
        $this->post(route('cessazioni.store'), ['socio_id' => $socio->id, 'tipo' => 'dimissioni', 'data' => '2027-03-01'])->assertSessionHas('success');
        $this->get(route('privacy-registri.conservazione'))->assertDontSee('cessato il');
        Carbon::setTestNow('2029-03-31 09:00:00');
        $this->get(route('privacy-registri.conservazione'))->assertSee('cessato il 01/03/2027');
    }

    public function test_domande_rifiutate_e_account_mai_piu_usati(): void
    {
        $this->regola('domande_rifiutate', 12);
        $this->regola('account_inutilizzati', 12);
        $account = fn (string $nome, array $dati = []): bool => tap(Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome]))
            ->forceFill($dati + ['created_at' => '2020-01-01 10:00:00', 'ultimo_accesso_at' => '2021-01-01 10:00:00'])->save();
        $fermo = Account::query()->withoutGlobalScopes();
        $account('Fermo');
        $account('Recente', ['ultimo_accesso_at' => '2027-01-01 10:00:00']);
        $account('Nuovo', ['created_at' => '2027-03-01 10:00:00', 'ultimo_accesso_at' => null]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo']);
        $account('Socio', ['socio_id' => $socio->id]);
        $account('Tutore');
        Tutela::query()->forceCreate(['associazione_id' => $this->associazione->id, 'account_id' => (clone $fermo)->where('nome', 'Tutore')->sole()->id, 'socio_id' => $socio->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);

        $domanda = fn (array $dati): RichiestaIscrizione => RichiestaIscrizione::query()->forceCreate($dati + ['associazione_id' => $this->associazione->id, 'stato' => 'rifiutata', 'gestita_at' => '2025-01-01 10:00:00', 'dati_form' => ['nome' => 'Luca', 'cognome' => 'Neri', 'email' => 'luca@example.com'], 'motivo_rifiuto' => 'motivo']);
        $vecchia = $domanda([]);
        $conRicorso = $domanda(['ricorso_chiesto_il' => '2025-01-10 10:00:00', 'ricorso_motivi' => 'perché']);
        $approvata = $domanda(['stato' => 'approvata']);

        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('Luca Neri')->assertSee('Domande di iscrizione rifiutate: 1')->assertSee('Account mai più usati: 1');
        $this->applica();
        $this->assertSame([], $vecchia->refresh()->dati_form);
        $this->assertNull($vecchia->motivo_rifiuto);
        $this->assertSame('Luca', $conRicorso->refresh()->dati_form['nome']);
        $this->assertSame('Luca', $approvata->refresh()->dati_form['nome']);
        $this->assertSame(['Nuovo', 'Recente', 'Socio', 'Tutore'], (clone $fermo)->whereNull('deleted_at')->orderBy('nome')->pluck('nome')->all());
        $this->assertSame(0, array_sum(array_column(app(Conservazione::class)->anteprima($this->associazione->id), 'totale')));
    }

    /** Gli istanti prendono il giorno italiano; le date scritte a mano restano com'erano. */
    public function test_l_elenco_mostra_i_giorni_italiani(): void
    {
        $this->regola('domande_rifiutate', 12);
        $this->regola('account_inutilizzati', 12);
        RichiestaIscrizione::query()->forceCreate(['associazione_id' => $this->associazione->id, 'stato' => 'rifiutata', 'gestita_at' => '2025-01-14 23:30:00', 'motivo_rifiuto' => 'motivo', 'dati_form' => ['nome' => 'Luca', 'cognome' => 'Neri']]);
        foreach (['2021-07-05 22:30:00', null] as $accesso) {
            Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id])->forceFill(['created_at' => '2020-02-09 23:30:00', 'ultimo_accesso_at' => $accesso])->save();
        }
        $this->get(route('privacy-registri.conservazione'))->assertOk()
            ->assertSee('rifiutata il 15/01/2025')->assertSee('ultimo accesso il 06/07/2021')->assertSee('mai entrato, creato il 10/02/2020');

        $this->regola('soci_cessati');
        $this->cessato('2023-05-04');
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertSee('cessato il 04/05/2023');
    }

    public function test_ogni_mese_un_avviso_e_nessuna_cancellazione(): void
    {
        $this->regola('soci_cessati');
        $socio = $this->cessato('2020-01-01');
        $altra = Associazione::factory()->create();
        $altrui = $this->cessato('2020-01-01', 'Altrui', $altra);
        $this->artisan('privacy:controlla-conservazione')->assertSuccessful();
        $this->artisan('privacy:controlla-conservazione')->assertSuccessful();
        $this->assertNotNull($socio->refresh()->telefono);
        $this->assertSame([$this->associazione->id], AttivitaAdmin::query()->withoutGlobalScopes()->pluck('associazione_id')->all());
        $this->applica();
        $this->assertSame('completata', AttivitaAdmin::query()->withoutGlobalScopes()->sole()->stato);
        // L'altra associazione non ha scelto tempi e non si tocca
        $this->assertNotNull($altrui->refresh()->telefono);
    }

    public function test_registro_delle_richieste_con_termine_di_un_mese_e_proroga(): void
    {
        $dati = ['tipo' => 'accesso', 'richiedente' => 'Mario Verdi', 'ricevuta_il' => '2027-01-31'];
        $this->post(route('privacy-registri.richieste.store'), ['ricevuta_il' => '2027-04-01'] + $dati)->assertSessionHasErrors('ricevuta_il');
        $this->post(route('privacy-registri.richieste.store'), $dati)->assertSessionHasNoErrors();
        $r = RichiestaInteressato::query()->sole();
        $this->assertSame('2027-02-28', $r->termine()->toDateString());
        $this->put(route('privacy-registri.richieste.update', $r), $dati + ['prorogata_il' => '2027-02-10'])->assertSessionHasErrors('proroga_motivo');
        $this->put(route('privacy-registri.richieste.update', $r), $dati + ['prorogata_il' => '2027-03-01', 'proroga_motivo' => 'tardi'])->assertSessionHasErrors('prorogata_il');
        $this->put(route('privacy-registri.richieste.update', $r), $dati + ['prorogata_il' => '2027-02-28', 'proroga_motivo' => 'Molti dati'])->assertSessionHasNoErrors();
        $this->assertSame('2027-04-30', $r->refresh()->termine()->toDateString());
        $this->assertSame(['2027-04-30'], array_map(fn (array $s): string => $s['data']->toDateString(), RichiestaInteressato::scadenze(Carbon::parse('2027-04-30'), Carbon::parse('2027-05-30'))));
        $this->assertContains(RichiestaInteressato::class, ScadenzarioController::FONTI['privacy'][1]);

        $this->put(route('privacy-registri.richieste.update', $r), $dati + ['esito' => 'respinta'])->assertSessionHasErrors(['chiusa_il', 'risposta']);
        $this->put(route('privacy-registri.richieste.update', $r), $dati + ['esito' => 'accolta', 'chiusa_il' => '2027-03-30'])->assertSessionHasNoErrors();
        $this->assertSame([], RichiestaInteressato::scadenze(Carbon::parse('2027-01-01'), Carbon::parse('2027-12-30')));
        $this->get(route('privacy-registri.richieste'))->assertOk()->assertSee('Accolta il 30/03/2027');
        $this->get(route('privacy-registri.richieste.edit', $r))->assertOk()->assertSee('Mario Verdi');

        // Il socio collegato resta nel menu anche dal cestino, gli altri eliminati no
        $socio = $this->cessato('2026-01-01');
        $r->update(['socio_id' => $socio->id]);
        $socio->delete();
        $this->cessato('2026-01-01', 'Gialli')->delete();
        $this->get(route('privacy-registri.richieste.edit', $r))->assertOk()->assertSee('<option value="'.$socio->id.'" selected', false)->assertDontSee('Gialli');
        $this->get(route('privacy-registri.richieste'))->assertOk()->assertDontSee($socio->id);
    }

    public function test_altre_associazioni_ruoli_e_sedi(): void
    {
        $this->regola('soci_cessati');
        $socio = $this->cessato('2020-01-01');
        $richiesta = RichiestaInteressato::query()->create(['tipo' => 'accesso', 'richiedente' => 'Mario Verdi', 'ricevuta_il' => '2027-03-01']);
        $vuota = app(Conservazione::class)->impronta([]);

        $altra = Associazione::factory()->create();
        $this->entra($altra);
        $this->get(route('privacy-registri.richieste'))->assertOk()->assertDontSee('Mario Verdi');
        $this->get(route('privacy-registri.richieste.edit', $richiesta))->assertNotFound();
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertDontSee('Anna Rossi');
        $this->post(route('privacy-registri.richieste.store'), ['tipo' => 'accesso', 'richiedente' => 'X', 'ricevuta_il' => '2027-03-01', 'socio_id' => $socio->id])->assertSessionHasErrors('socio_id');

        $limitato = $this->entra();
        // L'amministratore vede sempre tutte le sedi
        $limitato->forceFill(['ruolo' => Utente::RUOLO_OPERATORE, 'limitato_sedi' => true])->save();
        $limitato->sedi()->attach(Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id);
        $this->get(route('privacy-registri.conservazione'))->assertForbidden();
        $this->get(route('privacy-registri.richieste'))->assertForbidden();
        $this->post(route('privacy-registri.conservazione.applica'), ['impronta' => $vuota, 'conferma' => '1'])->assertForbidden();

        // Vede i registri ma non elimina soci: niente elenco e niente riduzione
        $lettore = $this->entra();
        $lettore->syncRoles([]);
        $lettore->givePermissionTo('struttura.view', 'struttura.update', 'soci.view');
        $this->get(route('privacy-registri.conservazione'))->assertOk()->assertDontSee('Anna Rossi');
        $this->post(route('privacy-registri.conservazione.applica'), ['impronta' => $vuota, 'conferma' => '1'])->assertForbidden();
        $this->assertNotNull($socio->refresh()->telefono);
    }
}
