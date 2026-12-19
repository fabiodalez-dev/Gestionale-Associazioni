<?php

namespace Tests\Feature\Struttura;

use App\Exports\SociExport;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\Istruttore;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Registro\LibroSociService;
use App\Services\Soci\SociFilter;
use App\Services\Struttura\AssembleaService;
use App\Settings\CertificatiMediciSettings;
use App\Settings\EnteSettings;
use App\Support\ModalitaSportiva;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Modalità ASD/SSD nelle impostazioni dell'ente (#116, parte della #83): la
 * forma predefinita nasconde i moduli sportivi (rotte 404, menu, riquadri,
 * controlli al check-in) senza cancellare dati; ASD e SSD li mostrano.
 */
class ModalitaSportivaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
    }

    private function forma(string $forma): void
    {
        $this->associazione->ente()->aggiorna(['forma' => $forma]);
    }

    private function checkin(Evento $evento): TestResponse
    {
        $tessera = Tessera::withoutGlobalScopes()->where('socio_id', $this->socio->id)->first()
            ?? Tessera::factory()->create(['socio_id' => $this->socio->id, 'associazione_id' => $this->associazione->id]);

        return $this->actingAs($this->admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $tessera->id]);
    }

    public function test_la_forma_predefinita_non_e_sportiva_asd_e_ssd_si(): void
    {
        $this->assertSame(EnteSettings::FORMA_ETS, $this->associazione->ente()->forma);
        $this->assertFalse($this->associazione->isSportiva());
        $this->assertFalse($this->associazione->isSsd());

        $this->forma(EnteSettings::FORMA_ASD);
        $this->assertTrue($this->associazione->fresh()->isSportiva());
        $this->assertFalse($this->associazione->fresh()->isSsd());

        $this->forma(EnteSettings::FORMA_SSD);
        $this->assertTrue($this->associazione->fresh()->isSportiva());
        $this->assertTrue($this->associazione->fresh()->isSsd());

        // Valore sconosciuto: si torna alla forma predefinita
        $this->forma('cooperativa');
        $this->assertSame(EnteSettings::FORMA_ETS, $this->associazione->fresh()->ente()->forma);

        // Forma di un'associazione, non di tutte
        $this->assertFalse(Associazione::factory()->create()->isSportiva());
        $this->assertTrue(Associazione::factory()->ssd()->create()->isSportiva());
    }

    public function test_la_forma_si_salva_dai_dati_anagrafici_e_resta_se_il_campo_manca(): void
    {
        $dati = ['nome' => $this->associazione->nome, 'email' => $this->associazione->email];

        $this->actingAs($this->admin)
            ->get(route('configurazioni.index', ['section' => 'info']))
            ->assertOk()
            ->assertSee('id="cfg_forma"', false)
            ->assertSee(EnteSettings::FORME[EnteSettings::FORMA_SSD]);

        $this->post(route('configurazioni.info'), $dati + ['forma' => EnteSettings::FORMA_SSD])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertTrue($this->associazione->fresh()->isSsd());

        // Senza il campo la forma non cambia
        $this->post(route('configurazioni.info'), $dati)->assertSessionHasNoErrors();
        $this->assertTrue($this->associazione->fresh()->isSsd());

        $this->post(route('configurazioni.info'), $dati + ['forma' => 'spa'])->assertSessionHasErrors('forma');
        $this->assertTrue($this->associazione->fresh()->isSsd());
    }

    public function test_le_rotte_sportive_rispondono_404_con_la_forma_predefinita(): void
    {
        $istruttore = Istruttore::factory()->create(['associazione_id' => $this->associazione->id]);
        $carnet = Carnet::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'ingressi_totali' => 5]);
        $tesseramento = TesseramentoSportivo::create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id,
            'ente_tipo' => 'EPS', 'ente_nome' => 'UISP', 'stagione' => '2026/2027',
        ]);

        $this->actingAs($this->admin);
        $this->get(route('istruttori.index'))->assertNotFound();
        $this->get(route('istruttori.show', $istruttore))->assertNotFound();
        $this->get(route('istruttori.riepilogo'))->assertNotFound();
        $this->post(route('soci.carnet.store', $this->socio), ['ingressi_totali' => 10])->assertNotFound();
        $this->delete(route('soci.carnet.destroy', [$this->socio, $carnet]))->assertNotFound();
        $this->post(route('soci.tesseramenti-sportivi.store', $this->socio), ['ente_tipo' => 'EPS', 'ente_nome' => 'CSI'])->assertNotFound();
        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $tesseramento]))->assertNotFound();

        // I dati restano
        $this->assertModelExists($carnet);
        $this->assertModelExists($tesseramento);
        $this->assertModelExists($istruttore);

        // Con l'ASD le stesse rotte rispondono
        $this->forma(EnteSettings::FORMA_ASD);
        $this->get(route('istruttori.index'))->assertOk();
        $this->get(route('istruttori.show', $istruttore))->assertOk();
        $this->delete(route('soci.tesseramenti-sportivi.destroy', [$this->socio, $tesseramento]))->assertRedirect();
        $this->assertModelMissing($tesseramento);
    }

    public function test_menu_scheda_socio_e_bacheca_senza_moduli_sportivi(): void
    {
        Carnet::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'ingressi_totali' => 5, 'ingressi_usati' => 4]);
        TesseramentoSportivo::create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id,
            'ente_tipo' => 'EPS', 'ente_nome' => 'Uispetti', 'stagione' => '2026/2027',
        ]);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $bacheca = $this->get(route('dashboard'))->assertOk();
        $bacheca->assertDontSee(route('istruttori.index'), false)
            ->assertDontSee('<!-- widget:certificati-medici -->', false)
            ->assertDontSee('<!-- widget:carnet-in-esaurimento -->', false);

        $scheda = $this->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']))->assertOk();
        $scheda->assertDontSee('id="tab-carnet"', false)
            ->assertDontSee('Carnet in esaurimento')
            ->assertDontSee('Uispetti')
            ->assertDontSee('Tipo di adesione')
            // Il tab Tesseramento resta per rinnovi e storico, il tab chiesto ripiega sull'anagrafica
            ->assertSee('id="tab-tesseramento"', false)
            ->assertSee('id="tab-anagrafica"', false);

        $this->get(route('soci.edit', $this->socio))->assertOk()->assertDontSee('name="tipo_adesione"', false);
        $this->get(route('soci.create'))->assertOk()->assertDontSee('name="tipo_adesione"', false);
        $this->get(route('soci.index'))->assertOk()->assertDontSee('id="ente_tipo"', false);

        $configurazioni = $this->get(route('configurazioni.index', ['section' => 'tesseramento']))->assertOk();
        $configurazioni->assertSee('name="promemoria"', false)
            ->assertDontSee('name="obbligatorio_checkin"', false)
            ->assertDontSee('name="esenzione_sotto_6_anni"', false)
            // La stagione sportiva come scadenza delle tessere resta per tutti (#99)
            ->assertSee('name="mese_inizio_stagione"', false);

        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'richiede_carnet' => true]);
        $this->get(route('eventi.index'))->assertOk()->assertDontSee('name="richiede_carnet"', false);

        // ASD: tutto torna visibile
        $this->forma(EnteSettings::FORMA_ASD);
        $this->get(route('dashboard'))->assertSee(route('istruttori.index'), false)
            ->assertSee('<!-- widget:certificati-medici -->', false)
            ->assertSee('<!-- widget:carnet-in-esaurimento -->', false);
        $this->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'carnet']))
            ->assertSee('id="tab-carnet"', false)
            ->assertSee('Uispetti')
            ->assertSee('Tipo di adesione');
        $this->get(route('soci.edit', $this->socio))->assertSee('name="tipo_adesione"', false);
        $this->get(route('configurazioni.index', ['section' => 'tesseramento']))->assertSee('name="obbligatorio_checkin"', false);
        $this->get(route('eventi.index', ['edit' => $evento->id]))->assertSee('name="richiede_carnet"', false);
    }

    public function test_salvare_i_certificati_senza_la_modalita_non_spegne_il_controllo(): void
    {
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true, 'esenzione_sotto_6_anni' => false]);

        // Il form senza la modalità manda solo i promemoria
        $this->actingAs($this->admin)->post(route('configurazioni.certificati-medici'), ['promemoria' => '15'])
            ->assertSessionHasNoErrors();

        $impostazioni = $this->associazione->fresh()->certificatiMedici();
        $this->assertSame([15], $impostazioni->promemoria);
        $this->assertTrue($impostazioni->obbligatorio_checkin);
        $this->assertFalse($impostazioni->esenzione_sotto_6_anni);
    }

    public function test_check_in_senza_modalita_non_scala_il_carnet_ne_guarda_il_certificato(): void
    {
        $carnet = Carnet::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'ingressi_totali' => 5]);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'richiede_carnet' => true]);

        // Nessun certificato e un evento "con carnet": entra come prima della modalità
        $this->checkin($evento)->assertOk()
            ->assertJson(['success' => true, 'message' => 'Check-in effettuato con successo.'])
            ->assertJsonMissingPath('carnet');
        $this->assertSame(0, $carnet->fresh()->ingressi_usati);
        $this->assertSame(0, CarnetIngresso::withoutGlobalScopes()->count());

        // ASD: il certificato è controllato, e con il certificato si scala il carnet
        $this->forma(EnteSettings::FORMA_ASD);
        $secondo = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'richiede_carnet' => true]);
        $this->checkin($secondo)->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);

        DocumentoSocio::create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id,
            'nome_file' => 'certificato.pdf', 'percorso_file' => 'documenti-soci/test/certificato.pdf',
            'tipo_documento' => DocumentoSocio::TIPO_CERTIFICATO_AGONISTICO,
            'data_scadenza' => now()->addMonth()->toDateString(),
        ]);
        $this->checkin($secondo)->assertOk()->assertJsonPath('carnet.ingressi_rimasti', 4);
        $this->assertSame(1, $carnet->fresh()->ingressi_usati);
    }

    public function test_senza_modalita_nessuno_e_esente_dal_certificato(): void
    {
        $bambino = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_nascita' => now()->subYears(4)->toDateString()]);

        $this->assertFalse($this->associazione->certificatiMedici()->esente($bambino));

        $this->forma(EnteSettings::FORMA_ASD);
        $this->assertTrue(CertificatiMediciSettings::per($this->associazione->fresh())->esente($bambino));
    }

    public function test_senza_modalita_il_tesserato_conta_come_socio_in_libro_soci_e_assemblee(): void
    {
        $this->socio->update(['data_iscrizione' => '2026-02-01']);
        $tesserato = Socio::factory()->create([
            'associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO,
            'data_iscrizione' => '2026-01-15', 'tipo_adesione' => Socio::ADESIONE_TESSERATO,
        ]);
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, 'data_ora' => now()->addWeek()]);

        $this->actingAs($this->admin);
        app(AssembleaService::class)->generaAventiDiritto($riunione);
        $aventi = RiunionePartecipante::query()->where('riunione_id', $riunione->id)->pluck('socio_id')->all();
        $this->assertEqualsCanonicalizing([$this->socio->id, $tesserato->id], $aventi);

        $libro = app(LibroSociService::class);
        $this->assertEqualsCanonicalizing([$this->socio->id, $tesserato->id], collect($libro->righe())->pluck('socio.id')->all());
        $this->assertSame([2026 => 2], $libro->totaliPerAnno());

        // ASD: il solo tesserato esce da entrambi
        $this->forma(EnteSettings::FORMA_ASD);
        app(AssembleaService::class)->generaAventiDiritto($riunione);
        $aventi = RiunionePartecipante::query()->where('riunione_id', $riunione->id)->pluck('socio_id')->all();
        $this->assertSame([$this->socio->id], $aventi);
        $this->assertSame([$this->socio->id], collect($libro->righe())->pluck('socio.id')->all());
    }

    public function test_senza_modalita_filtri_ed_export_ignorano_il_tesseramento_sportivo(): void
    {
        $tesserato = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'tipo_adesione' => Socio::ADESIONE_TESSERATO]);
        $this->actingAs($this->admin);

        $filtro = new SociFilter(['tessera_stato' => 'all', 'tipo_adesione' => Socio::ADESIONE_TESSERATO, 'stagione_sportiva' => '2026/2027']);
        $this->assertFalse($filtro->sportiva());
        $this->assertSame('all', $filtro->params()['tipo_adesione']);
        $this->assertEqualsCanonicalizing([$this->socio->id, $tesserato->id], $filtro->build()->pluck('id')->all());

        $export = new SociExport($filtro);
        $this->assertNotContains('Tipo Adesione', $export->headings());
        $this->assertCount(count($export->headings()), $export->map($tesserato));
        $this->assertCount(count($export->headings()), $export->columnWidths());

        $csv = $this->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all']))->assertOk()->streamedContent();
        $this->assertStringNotContainsString('Tipo Adesione', $csv);

        $this->forma(EnteSettings::FORMA_ASD);
        $filtro = new SociFilter(['tessera_stato' => 'all', 'tipo_adesione' => Socio::ADESIONE_TESSERATO]);
        $this->assertTrue($filtro->sportiva());
        $this->assertSame([$tesserato->id], $filtro->build()->pluck('id')->all());
        $this->assertContains('Tipo Adesione', (new SociExport($filtro))->headings());
    }

    public function test_direttiva_blade_e_tenant_corrente(): void
    {
        $vista = '@sportiva sì @else no @endsportiva';

        $this->assertFalse(ModalitaSportiva::attiva());
        $this->assertSame('no', trim(Blade::render($vista)));

        $this->actingAs($this->admin);
        $this->assertFalse(ModalitaSportiva::attiva());
        $this->assertSame('no', trim(Blade::render($vista)));

        // Cambiare la forma scorda il valore letto nella stessa richiesta
        $this->forma(EnteSettings::FORMA_ASD);
        $this->assertTrue(ModalitaSportiva::attiva());
        $this->assertTrue(ModalitaSportiva::attiva($this->associazione->id));
        $this->assertSame('sì', trim(Blade::render($vista)));
        $this->assertSame('no', trim(Blade::render('@sportiva($altra) sì @else no @endsportiva', ['altra' => Associazione::factory()->create()])));
    }

    public function test_la_migrazione_rende_asd_chi_usa_gia_i_moduli_sportivi(): void
    {
        $nessuna = $this->associazione;
        $conCarnet = Associazione::factory()->create();
        $conIstruttori = Associazione::factory()->create();
        $conTesseramenti = Associazione::factory()->create();
        $conTesserati = Associazione::factory()->create();
        $conControllo = Associazione::factory()->create();
        $conControlloSpento = Associazione::factory()->create();
        $giaSsd = Associazione::factory()->ssd()->create();

        $socioDi = fn (Associazione $a, array $attributi = []) => Socio::factory()->create(['associazione_id' => $a->id, ...$attributi]);
        Carnet::create(['associazione_id' => $conCarnet->id, 'socio_id' => $socioDi($conCarnet)->id, 'ingressi_totali' => 3]);
        Istruttore::factory()->create(['associazione_id' => $conIstruttori->id]);
        TesseramentoSportivo::create(['associazione_id' => $conTesseramenti->id, 'socio_id' => $socioDi($conTesseramenti)->id, 'ente_tipo' => 'EPS', 'ente_nome' => 'UISP']);
        $socioDi($conTesserati, ['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $socioDi($giaSsd, ['tipo_adesione' => Socio::ADESIONE_TESSERATO]);
        $conControllo->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);
        $conControlloSpento->certificatiMedici()->aggiorna(['obbligatorio_checkin' => false]);

        (require database_path('migrations/2026_12_19_150000_forma_ente_asd_per_chi_usa_i_moduli_sportivi.php'))->up();

        $forma = fn (Associazione $a): string => EnteSettings::per($a->fresh())->forma;
        $this->assertSame(EnteSettings::FORMA_ETS, $forma($nessuna));
        $this->assertSame(EnteSettings::FORMA_ASD, $forma($conCarnet));
        $this->assertSame(EnteSettings::FORMA_ASD, $forma($conIstruttori));
        $this->assertSame(EnteSettings::FORMA_ASD, $forma($conTesseramenti));
        $this->assertSame(EnteSettings::FORMA_ASD, $forma($conTesserati));
        $this->assertSame(EnteSettings::FORMA_ASD, $forma($conControllo));
        $this->assertSame(EnteSettings::FORMA_ETS, $forma($conControlloSpento));
        // Una forma già scelta non si tocca
        $this->assertSame(EnteSettings::FORMA_SSD, $forma($giaSsd));

        // Rieseguita non duplica le righe
        (require database_path('migrations/2026_12_19_150000_forma_ente_asd_per_chi_usa_i_moduli_sportivi.php'))->up();
        $this->assertSame(6, DB::table('settings')->where('group', 'ente')->where('name', 'forma')->count());
    }
}
