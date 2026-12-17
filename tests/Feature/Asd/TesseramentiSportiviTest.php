<?php

namespace Tests\Feature\Asd;

use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — affiliazioni sportive (configurazione, solo admin) e
 * tesseramenti sportivi dei soci: gestione dalla scheda del socio con i
 * permessi delle tessere, elenco per stagione con export, isolamento tra
 * associazioni, merge dei duplicati ed export GDPR.
 */
class TesseramentiSportiviTest extends TestCase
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
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
        $this->socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Giulia',
            'cognome' => 'Atletica',
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(Utente $utente): self
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);

        return $this;
    }

    private function utente(string $ruolo, ?Associazione $associazione = null): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function affiliazione(array $attributi = [], ?Associazione $associazione = null): AffiliazioneSportiva
    {
        return AffiliazioneSportiva::query()->withoutGlobalScopes()->create(array_merge([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'tipo' => 'eps',
            'nome' => 'Unione Italiana Sport Per tutti',
            'sigla' => 'UISP',
            'attiva' => true,
        ], $attributi));
    }

    private function tesseramento(Socio $socio, array $attributi = []): TesseramentoSportivo
    {
        return TesseramentoSportivo::query()->withoutGlobalScopes()->create(array_merge([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'ente_nome' => 'FIPAV',
            'numero_tessera' => 'T-'.substr($socio->id, 0, 6),
            'disciplina' => 'Pallavolo',
            'qualifica_sportiva' => 'atleta',
            'agonista' => false,
            'stagione' => 2026,
        ], $attributi));
    }

    public function test_spenta_le_rotte_rispondono_404_e_il_tab_non_compare(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $affiliazione = $this->affiliazione();

        $this->come($this->admin)->get('/tesseramenti-sportivi')->assertNotFound();
        $this->get('/tesseramenti-sportivi/export')->assertNotFound();
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), ['ente_nome' => 'X', 'qualifica_sportiva' => 'atleta', 'stagione' => 2026])->assertNotFound();
        $this->post(route('configurazioni.asd.affiliazioni.store'), ['tipo' => 'eps', 'nome' => 'X'])->assertNotFound();
        $this->delete(route('configurazioni.asd.affiliazioni.destroy', $affiliazione))->assertNotFound();
        $this->get(route('soci.show', $this->socio))->assertOk()->assertDontSee('id="tab-sport"', false);
        $this->assertSame(0, TesseramentoSportivo::query()->withoutGlobalScopes()->count());
    }

    public function test_crud_dalla_scheda_del_socio(): void
    {
        $affiliazione = $this->affiliazione();

        $this->come($this->admin)->get(route('soci.show', [$this->socio, 'tab' => 'sport']))
            ->assertOk()->assertSee('id="tab-sport"', false)->assertSee('Nessun tesseramento sportivo registrato.');

        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            'affiliazione_id' => $affiliazione->id,
            'ente_nome' => 'ignorato',
            'numero_tessera' => 'UISP-123',
            'disciplina' => 'Ginnastica',
            'qualifica_sportiva' => 'atleta',
            'agonista' => '1',
            'stagione' => 2026,
            'data_inizio' => '2026-09-01',
            'data_scadenza' => '2027-08-31',
        ])->assertRedirect(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']))->assertSessionHasNoErrors();

        $tesseramento = TesseramentoSportivo::query()->sole();
        $this->assertSame('UISP - Unione Italiana Sport Per tutti', $tesseramento->ente_nome);
        $this->assertSame($affiliazione->id, $tesseramento->affiliazione_id);
        $this->assertTrue($tesseramento->agonista);
        $this->assertSame('2027-08-31', $tesseramento->data_scadenza->toDateString());

        $this->get(route('soci.show', [$this->socio, 'tab' => 'sport']))->assertOk()->assertSee('UISP-123')->assertSee('Agonista');

        // Ente scritto a mano, senza affiliazione
        $this->put(route('soci.tesseramenti-sportivi.update', [$this->socio, $tesseramento]), [
            'affiliazione_id' => '',
            'ente_nome' => 'CSI',
            'qualifica_sportiva' => 'tecnico',
            'stagione' => 2026,
        ])->assertSessionHasNoErrors();
        $tesseramento->refresh();
        $this->assertNull($tesseramento->affiliazione_id);
        $this->assertSame('CSI', $tesseramento->ente_nome);
        $this->assertFalse($tesseramento->agonista);

        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $tesseramento]))->assertSessionHas('success');
        $this->assertSame(0, TesseramentoSportivo::query()->count());
    }

    public function test_validazione(): void
    {
        $altra = Associazione::factory()->create();
        $affiliazioneAltrui = $this->affiliazione([], $altra);

        $this->come($this->admin)->from(route('soci.show', $this->socio))->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            '_form' => 'tesseramento_sportivo',
            'affiliazione_id' => $affiliazioneAltrui->id,
            'qualifica_sportiva' => 'presidente',
            'stagione' => 1999,
            'data_inizio' => '2026-09-01',
            'data_scadenza' => '2026-01-01',
        ])->assertSessionHasErrors(['affiliazione_id', 'qualifica_sportiva', 'stagione', 'data_scadenza']);

        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), [
            'qualifica_sportiva' => 'atleta',
            'stagione' => 2026,
        ])->assertSessionHasErrors(['ente_nome' => 'Scegli un\'affiliazione o scrivi il nome dell\'ente.']);

        $this->assertSame(0, TesseramentoSportivo::query()->withoutGlobalScopes()->count());
    }

    public function test_un_tesseramento_di_un_altro_socio_non_si_tocca_dalla_scheda_sbagliata(): void
    {
        $altroSocio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $tesseramento = $this->tesseramento($altroSocio);

        $this->come($this->admin)->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $tesseramento]))->assertNotFound();
        $this->assertModelExists($tesseramento);
    }

    public function test_elenco_per_stagione_ricerca_ed_export(): void
    {
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'stagione']);
        $altroSocio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Nuotatore', 'nome' => 'Marco']);
        $this->tesseramento($this->socio, ['numero_tessera' => 'CORRENTE-1', 'agonista' => true]);
        $this->tesseramento($altroSocio, ['numero_tessera' => 'CORRENTE-2', 'disciplina' => 'Nuoto']);
        $this->tesseramento($this->socio, ['numero_tessera' => 'VECCHIA-1', 'stagione' => 2025]);

        // Ottobre 2026: stagione corrente 2026/27
        $this->come($this->admin)->get('/tesseramenti-sportivi')
            ->assertOk()
            ->assertSee('Tesseramenti sportivi')
            ->assertSee('2026/27')
            ->assertSee('CORRENTE-1')->assertSee('CORRENTE-2')->assertDontSee('VECCHIA-1')
            ->assertSee('di cui 1 agonistici');

        $this->get('/tesseramenti-sportivi?stagione=2025')->assertOk()->assertSee('VECCHIA-1')->assertDontSee('CORRENTE-1');
        $this->get('/tesseramenti-sportivi?cerca=nuoto')->assertOk()->assertSee('CORRENTE-2')->assertDontSee('CORRENTE-1');

        $csv = $this->get('/tesseramenti-sportivi/export?cerca=Atletica')->assertOk()->streamedContent();
        $this->assertStringContainsString('Cognome;Nome', $csv);
        $this->assertStringContainsString('CORRENTE-1', $csv);
        $this->assertStringContainsString('2026/27', $csv);
        $this->assertStringNotContainsString('CORRENTE-2', $csv);
        $this->assertStringNotContainsString('VECCHIA-1', $csv);

        // Menu Sport
        $this->get('/dashboard')->assertOk()->assertSee(route('tesseramenti-sportivi.index'), false);
    }

    public function test_permessi_dei_ruoli(): void
    {
        $tesseramento = $this->tesseramento($this->socio);
        $dati = ['ente_nome' => 'CSI', 'qualifica_sportiva' => 'atleta', 'stagione' => 2026];

        // Operatore: tessere vcud
        $operatore = $this->utente('operatore');
        $this->come($operatore)->get('/tesseramenti-sportivi')->assertOk();
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), $dati)->assertSessionHasNoErrors()->assertRedirect();
        $this->put(route('soci.tesseramenti-sportivi.update', [$this->socio, $tesseramento]), $dati)->assertRedirect();

        // Consigliere: solo lettura
        $consigliere = $this->utente('consigliere');
        $this->come($consigliere)->get('/tesseramenti-sportivi')->assertOk();
        $this->get('/tesseramenti-sportivi/export')->assertOk();
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), $dati)->assertForbidden();
        $this->put(route('soci.tesseramenti-sportivi.update', [$this->socio, $tesseramento]), $dati)->assertForbidden();
        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $tesseramento]))->assertForbidden();

        // Volontario: niente tessere, niente elenco né tab
        $volontario = $this->utente('volontario');
        $this->come($volontario)->get('/tesseramenti-sportivi')->assertForbidden();
        $this->get('/tesseramenti-sportivi/export')->assertForbidden();
        $this->get('/dashboard')->assertOk()->assertDontSee(route('tesseramenti-sportivi.index'), false);

        $this->assertSame(2, TesseramentoSportivo::query()->withoutGlobalScopes()->count());
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);
        $socioAltrui = Socio::factory()->create(['associazione_id' => $altra->id]);
        $tesseramentoAltrui = $this->tesseramento($socioAltrui, ['numero_tessera' => 'ALTRUI-1']);
        $affiliazioneAltrui = $this->affiliazione(['nome' => 'Ente altrui'], $altra);
        $this->tesseramento($this->socio, ['numero_tessera' => 'MIO-1']);

        $this->come($this->admin)->get('/tesseramenti-sportivi')->assertOk()->assertSee('MIO-1')->assertDontSee('ALTRUI-1');
        $this->assertStringNotContainsString('ALTRUI-1', $this->get('/tesseramenti-sportivi/export')->streamedContent());

        $this->post(route('soci.tesseramenti-sportivi.store', $socioAltrui), ['ente_nome' => 'X', 'qualifica_sportiva' => 'atleta', 'stagione' => 2026])->assertNotFound();
        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$socioAltrui, $tesseramentoAltrui]))->assertNotFound();
        $this->delete(route('configurazioni.asd.affiliazioni.destroy', $affiliazioneAltrui))->assertNotFound();
        $this->assertModelExists($tesseramentoAltrui);
        $this->assertModelExists($affiliazioneAltrui);

        // L'admin dell'altra associazione non arriva ai dati di questa
        $adminAltro = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $adminAltro->assignRole('admin_associazione');
        $mio = TesseramentoSportivo::query()->withoutGlobalScopes()->where('numero_tessera', 'MIO-1')->sole();
        $miaAffiliazione = $this->affiliazione(['nome' => 'Ente mio']);
        $this->come($adminAltro)->get('/tesseramenti-sportivi')->assertOk()->assertSee('ALTRUI-1')->assertDontSee('MIO-1');
        $this->put(route('soci.tesseramenti-sportivi.update', [$this->socio, $mio]), ['ente_nome' => 'X', 'qualifica_sportiva' => 'atleta', 'stagione' => 2026])->assertNotFound();
        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $mio]))->assertNotFound();
        $this->put(route('configurazioni.asd.affiliazioni.update', $miaAffiliazione), ['tipo' => 'eps', 'nome' => 'Rubata'])->assertNotFound();
        $this->delete(route('configurazioni.asd.affiliazioni.destroy', $miaAffiliazione))->assertNotFound();
        $this->assertSame('MIO-1', $mio->fresh()->numero_tessera);
        $this->assertSame('Ente mio', $miaAffiliazione->fresh()->nome);
    }

    public function test_affiliazioni_solo_admin_ed_eliminazione_senza_perdere_i_tesseramenti(): void
    {
        $this->come($this->admin)->post(route('configurazioni.asd.affiliazioni.store'), [
            'tipo' => 'fsn',
            'nome' => 'Federazione Italiana Pallavolo',
            'sigla' => 'FIPAV',
            'codice_affiliazione' => '12345',
            'attiva' => '1',
        ])->assertRedirect()->assertSessionHas('success');
        $affiliazione = AffiliazioneSportiva::query()->sole();
        $this->assertSame($this->associazione->id, $affiliazione->associazione_id);

        $this->get(route('configurazioni.index', ['section' => 'asd']))->assertOk();

        $this->put(route('configurazioni.asd.affiliazioni.update', $affiliazione), [
            'tipo' => 'fsn', 'nome' => 'Federazione Italiana Pallavolo', 'sigla' => 'FIPAV', 'attiva' => '0',
        ])->assertSessionHasNoErrors();
        $this->assertFalse($affiliazione->fresh()->attiva);

        $this->post(route('configurazioni.asd.affiliazioni.store'), ['tipo' => 'spa', 'nome' => ''])->assertSessionHasErrors(['tipo', 'nome']);

        $tesseramento = $this->tesseramento($this->socio, ['affiliazione_id' => $affiliazione->id, 'ente_nome' => 'FIPAV - Federazione Italiana Pallavolo']);

        $operatore = $this->utente('operatore');
        $this->come($operatore)->post(route('configurazioni.asd.affiliazioni.store'), ['tipo' => 'eps', 'nome' => 'CSI'])->assertForbidden();
        $this->put(route('configurazioni.asd.affiliazioni.update', $affiliazione), ['tipo' => 'eps', 'nome' => 'CSI'])->assertForbidden();
        $this->delete(route('configurazioni.asd.affiliazioni.destroy', $affiliazione))->assertForbidden();

        $this->come($this->admin)->delete(route('configurazioni.asd.affiliazioni.destroy', $affiliazione))->assertSessionHas('success');
        $this->assertModelMissing($affiliazione);
        $tesseramento->refresh();
        $this->assertNull($tesseramento->affiliazione_id);
        $this->assertSame('FIPAV - Federazione Italiana Pallavolo', $tesseramento->ente_nome);
    }

    public function test_merge_dei_duplicati_sposta_i_tesseramenti(): void
    {
        $duplicato = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->tesseramento($duplicato, ['numero_tessera' => 'DUP-1']);
        $this->tesseramento($this->socio, ['numero_tessera' => 'PRI-1']);

        $esito = app(MergeSociService::class)->merge($this->socio, $duplicato, $this->admin);

        $this->assertSame(1, $esito['tesseramenti_sportivi']);
        $this->assertSame(2, TesseramentoSportivo::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->count());
    }

    public function test_export_dati_personali_include_i_tesseramenti(): void
    {
        $this->tesseramento($this->socio, ['numero_tessera' => 'GDPR-1', 'note' => 'nota interna']);

        $dati = app(DatiPersonali::class)->socio($this->socio->fresh());

        $this->assertCount(1, $dati['tesseramenti_sportivi']);
        $this->assertSame('GDPR-1', $dati['tesseramenti_sportivi'][0]['numero_tessera']);
        $this->assertArrayNotHasKey('note', $dati['tesseramenti_sportivi'][0]);
        $this->assertArrayNotHasKey('affiliazione_id', $dati['tesseramenti_sportivi'][0]);
    }

    /**
     * CodeRabbit su #90: escape vuoto in fputcsv. Un cognome con backslash
     * e virgolette resta in una cella sola (tredici colonne per riga).
     */
    public function test_export_con_virgolette_e_backslash_resta_una_riga_di_tredici_colonne(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Rossi\\";=1+1;X', 'nome' => 'Rita']);
        $this->tesseramento($socio, ['numero_tessera' => 'T-1']);

        $csv = $this->come($this->admin)->get('/tesseramenti-sportivi/export')->assertOk()->streamedContent();

        $righe = array_values(array_filter(preg_split('/\r?\n/', substr($csv, 3)) ?: []));
        $riga = collect($righe)->first(fn (string $r) => str_contains($r, 'T-1'));
        $this->assertNotNull($riga);
        $colonne = str_getcsv($riga, ';', '"', '');
        $this->assertCount(13, $colonne);
        $this->assertSame('Rossi\\";=1+1;X', $colonne[0]);
        $this->assertSame('Rita', $colonne[1]);
        $this->assertSame('T-1', $colonne[7]);
    }
}
