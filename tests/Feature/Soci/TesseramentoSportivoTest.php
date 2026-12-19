<?php

namespace Tests\Feature\Soci;

use App\Exports\Operativita\SociSelezioneExport;
use App\Exports\SociExport;
use App\Models\Associazione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\DatiPersonali;
use App\Services\Registro\LibroSociService;
use App\Services\Soci\SociFilter;
use App\Services\Struttura\AssembleaService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Tesseramento sportivo (#100): tipo di adesione sul socio, tesseramenti
 * con ente, numero, disciplina e stagione nella scheda, filtri dell'elenco,
 * colonne dell'export, esclusione dei soli tesserati da assemblea e libro
 * soci, isolamento tra associazioni.
 */
class TesseramentoSportivoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->asd()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(array_merge(['associazione_id' => $this->associazione->id], $attributi));
    }

    private function tesseramento(Socio $socio, array $attributi = []): TesseramentoSportivo
    {
        return TesseramentoSportivo::create(array_merge([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'ente_tipo' => 'EPS',
            'ente_nome' => 'UISP',
            'numero_tessera' => 'U-1',
            'disciplina' => 'Pallavolo',
            'stagione' => '2026/2027',
        ], $attributi));
    }

    public function test_i_soci_nuovi_ed_esistenti_sono_socio_di_default(): void
    {
        $socio = $this->socio();

        $this->assertSame(Socio::ADESIONE_SOCIO, $socio->fresh()->tipo_adesione);
        $this->assertTrue($socio->isSocioAssociativo());
        $this->assertFalse($socio->isTesseratoSportivo());
    }

    public function test_il_tipo_di_adesione_si_salva_dal_form_e_resta_se_il_campo_manca(): void
    {
        $socio = $this->socio(['nome' => 'Lia', 'cognome' => 'Rossi', 'email' => 'lia@example.com']);
        $dati = [
            'nome' => 'Lia', 'cognome' => 'Rossi', 'email' => 'lia@example.com',
            'data_iscrizione' => '2026-01-10', 'stato' => Socio::STATO_ATTIVO,
            'numero_socio' => $socio->numero_socio, 'data_nascita' => '1990-05-04',
        ];

        $this->actingAs($this->admin)
            ->put(route('soci.update', $socio), $dati + ['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->assertSame(Socio::ADESIONE_SOCIO_TESSERATO, $socio->fresh()->tipo_adesione);

        // Senza il campo (API, altri form) il valore non torna a "socio"
        $this->actingAs($this->admin)->put(route('soci.update', $socio), $dati)->assertSessionHasNoErrors();
        $this->assertSame(Socio::ADESIONE_SOCIO_TESSERATO, $socio->fresh()->tipo_adesione);

        $this->actingAs($this->admin)
            ->put(route('soci.update', $socio), $dati + ['tipo_adesione' => 'atleta'])
            ->assertSessionHasErrors('tipo_adesione');
    }

    public function test_aggiunta_modifica_ed_eliminazione_dalla_scheda_con_storico(): void
    {
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('soci.tesseramenti-sportivi.store', $socio), [
                'ente_tipo' => 'fsn',
                'ente_nome' => ' FIPAV ',
                'numero_tessera' => '123456',
                'disciplina' => 'Pallavolo',
                'stagione' => '2026 - 2027',
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('soci.show', [$socio, 'tab' => 'tesseramento']));

        $tesseramento = TesseramentoSportivo::query()->sole();
        $this->assertSame('FSN', $tesseramento->ente_tipo);
        $this->assertSame('FIPAV', $tesseramento->ente_nome);
        $this->assertSame('2026/2027', $tesseramento->stagione);
        $this->assertSame($this->associazione->id, $tesseramento->associazione_id);

        $this->actingAs($this->admin)
            ->get(route('soci.show', [$socio, 'tab' => 'tesseramento']))
            ->assertOk()
            ->assertSee('Tesseramento sportivo')
            ->assertSee('FIPAV')
            ->assertSee('123456');

        $this->actingAs($this->admin)
            ->put(route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]), [
                'ente_tipo' => 'FSN',
                'ente_nome' => 'FIPAV',
                'numero_tessera' => '654321',
                'disciplina' => 'Beach volley',
                'stagione' => '2027/2028',
            ])
            ->assertSessionHasNoErrors();

        $tesseramento->refresh();
        $this->assertSame('654321', $tesseramento->numero_tessera);
        $this->assertSame('Beach volley', $tesseramento->disciplina);

        $this->actingAs($this->admin)
            ->delete(route('soci.tesseramenti-sportivi.destroy', [$socio, $tesseramento]))
            ->assertRedirect();
        $this->assertSame(0, TesseramentoSportivo::query()->count());

        $storico = StoricoAttivitaSocio::query()->where('socio_id', $socio->id)->where('tipo_attivita', 'Tesseramento sportivo')->pluck('descrizione');
        $this->assertCount(3, $storico);
        $this->assertTrue($storico->contains(fn (string $d) => str_starts_with($d, 'Aggiunto tesseramento sportivo: FIPAV (FSN)')));
    }

    public function test_validazione_di_ente_e_stagione(): void
    {
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('soci.tesseramenti-sportivi.store', $socio), [
                'ente_tipo' => 'ALTRO',
                'ente_nome' => '',
                'stagione' => 'stagione nuova',
            ])
            ->assertSessionHasErrors(['ente_tipo', 'ente_nome', 'stagione']);

        $this->assertSame(0, TesseramentoSportivo::query()->count());
    }

    public function test_un_array_nei_campi_testuali_e_un_errore_di_validazione(): void
    {
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('soci.tesseramenti-sportivi.store', $socio), [
                'ente_tipo' => ['EPS'],
                'ente_nome' => ['UISP'],
                'numero_tessera' => ['U-1'],
                'disciplina' => ['Nuoto'],
                'stagione' => ['2026/2027'],
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['ente_tipo', 'ente_nome', 'numero_tessera', 'disciplina', 'stagione']);

        $this->assertSame(0, TesseramentoSportivo::query()->count());
    }

    public function test_numero_di_tessera_e_disciplina_zero_restano(): void
    {
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('soci.tesseramenti-sportivi.store', $socio), [
                'ente_tipo' => 'EPS',
                'ente_nome' => 'UISP',
                'numero_tessera' => ' 0 ',
                'disciplina' => '0',
                'stagione' => '',
            ])
            ->assertSessionHasNoErrors();

        $tesseramento = TesseramentoSportivo::query()->sole();
        $this->assertSame('0', $tesseramento->numero_tessera);
        $this->assertSame('0', $tesseramento->disciplina);
        $this->assertNull($tesseramento->stagione);

        $this->actingAs($this->admin)
            ->get(route('soci.show', [$socio, 'tab' => 'tesseramento']))
            ->assertOk()
            ->assertSeeHtml('<td>0</td>');
    }

    public function test_la_modifica_rifiutata_torna_nel_suo_form_con_i_valori_inviati(): void
    {
        $socio = $this->socio();
        $tesseramento = $this->tesseramento($socio, ['numero_tessera' => 'U-1', 'disciplina' => 'Pallavolo']);
        $scheda = route('soci.show', [$socio, 'tab' => 'tesseramento']);

        $this->actingAs($this->admin)
            ->from($scheda)
            ->put(route('soci.tesseramenti-sportivi.update', [$socio, $tesseramento]), [
                '_modulo' => 'mod-'.$tesseramento->id,
                'ente_tipo' => 'EPS',
                'ente_nome' => '   ',
                'numero_tessera' => 'NUOVO-9',
                'disciplina' => 'Basket',
                'stagione' => '2026/2027',
            ])
            ->assertRedirect($scheda)
            ->assertSessionHasErrors('ente_nome');

        $html = $this->actingAs($this->admin)->get($scheda)->assertOk()->getContent();

        // Il form di modifica riaperto mostra i valori inviati
        $this->assertStringContainsString('class="collapse show" id="modificaTesseramento-'.$tesseramento->id.'"', preg_replace('/\s+/', ' ', $html));
        $this->assertMatchesRegularExpression('/id="mod-'.$tesseramento->id.'-numero_tessera"[^>]*value="NUOVO-9"/', $html);
        $this->assertMatchesRegularExpression('/id="mod-'.$tesseramento->id.'-disciplina"[^>]*value="Basket"/', $html);
        // Il form di aggiunta resta vuoto
        $this->assertMatchesRegularExpression('/id="nuovo-numero_tessera"[^>]*value=""/', $html);
        $this->assertDoesNotMatchRegularExpression('/id="nuovo-disciplina"[^>]*value="Basket"/', $html);
        $this->assertSame('U-1', $tesseramento->fresh()->numero_tessera);
    }

    public function test_export_della_selezione_con_la_stagione_filtrata(): void
    {
        Excel::fake();

        $socio = $this->socio(['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $this->tesseramento($socio, ['ente_nome' => 'UISP', 'stagione' => '2026/2027']);
        $this->tesseramento($socio, ['ente_nome' => 'CSI', 'stagione' => '2025/2026']);

        $ente = fn (SociSelezioneExport $export): string => array_slice($export->map($export->query()->sole()), -4, 1)[0];

        $this->actingAs($this->admin)->post(route('soci.azioni-blocco.export'), [
            'soci_ids' => [$socio->id],
            'stagione_sportiva' => '2026/2027',
        ])->assertSessionHasNoErrors();
        Excel::assertDownloaded(
            'soci-selezione-'.now()->format('Ymd-His').'.xlsx',
            fn (SociSelezioneExport $export) => $ente($export) === 'UISP (EPS)'
        );

        // Senza filtro (o con "tutte") ci sono tutte le stagioni
        foreach ([[], ['stagione_sportiva' => 'all'], ['stagione_sportiva' => '']] as $extra) {
            Excel::fake();
            $this->actingAs($this->admin)->post(route('soci.azioni-blocco.export'), ['soci_ids' => [$socio->id]] + $extra);
            Excel::assertDownloaded(
                'soci-selezione-'.now()->format('Ymd-His').'.xlsx',
                fn (SociSelezioneExport $export) => $ente($export) === 'UISP (EPS); CSI (EPS)'
            );
        }
    }

    public function test_serve_poter_modificare_il_socio(): void
    {
        $this->seed(RolesSeeder::class);
        $socio = $this->socio();
        $tesseramento = $this->tesseramento($socio);

        $soloLettura = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $soloLettura->syncRoles([]);
        $soloLettura->syncPermissions(['soci.view']);

        $this->actingAs($soloLettura)
            ->get(route('soci.show', [$socio, 'tab' => 'tesseramento']))
            ->assertOk()
            ->assertSee('UISP')
            ->assertDontSee('Aggiungi tesseramento');

        $this->actingAs($soloLettura)
            ->post(route('soci.tesseramenti-sportivi.store', $socio), ['ente_tipo' => 'EPS', 'ente_nome' => 'CSI'])
            ->assertForbidden();
        $this->actingAs($soloLettura)
            ->delete(route('soci.tesseramenti-sportivi.destroy', [$socio, $tesseramento]))
            ->assertForbidden();

        $this->assertSame(1, TesseramentoSportivo::query()->count());
    }

    public function test_tesseramento_di_un_altro_socio_o_di_un_altra_associazione_da_404(): void
    {
        $socio = $this->socio();
        $altroSocio = $this->socio();
        $diAltroSocio = $this->tesseramento($altroSocio);

        $altraAssociazione = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altraAssociazione->id]);
        $diAltraAssociazione = $this->tesseramento($estraneo, ['ente_nome' => 'CSI']);

        $this->actingAs($this->admin)
            ->delete(route('soci.tesseramenti-sportivi.destroy', [$socio, $diAltroSocio]))
            ->assertNotFound();
        $this->actingAs($this->admin)
            ->put(route('soci.tesseramenti-sportivi.update', [$estraneo, $diAltraAssociazione]), ['ente_tipo' => 'EPS', 'ente_nome' => 'X'])
            ->assertNotFound();
        $this->actingAs($this->admin)
            ->post(route('soci.tesseramenti-sportivi.store', $estraneo), ['ente_tipo' => 'EPS', 'ente_nome' => 'X'])
            ->assertNotFound();

        // Né gli enti né le stagioni dell'altra associazione finiscono nei filtri
        // (si cerca l'opzione: "CSI" da solo può comparire nel token CSRF)
        $this->actingAs($this->admin)->get('/soci?tessera_stato=all')
            ->assertOk()
            ->assertSee('<option value="UISP"', false)
            ->assertDontSee('<option value="CSI"', false);

        $this->assertSame(2, TesseramentoSportivo::allTenants()->count());
    }

    public function test_filtri_per_tipo_di_adesione_ente_e_stagione(): void
    {
        $fipav = $this->socio(['cognome' => 'Fipavini', 'tipo_adesione' => Socio::ADESIONE_TESSERATO]);
        $this->tesseramento($fipav, ['ente_tipo' => 'FSN', 'ente_nome' => 'FIPAV', 'stagione' => '2026/2027']);
        $this->tesseramento($fipav, ['ente_tipo' => 'EPS', 'ente_nome' => 'UISP', 'stagione' => '2025/2026']);

        $uisp = $this->socio(['cognome' => 'Uispetti', 'tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $this->tesseramento($uisp, ['ente_tipo' => 'EPS', 'ente_nome' => 'UISP', 'stagione' => '2026/2027']);

        $this->socio(['cognome' => 'Solosocio']);

        $cognomi = fn (array $params) => (new SociFilter(['tessera_stato' => 'all'] + $params))
            ->build()->pluck('cognome')->sort()->values()->all();

        $this->actingAs($this->admin);

        $this->assertSame(['Fipavini'], $cognomi(['tipo_adesione' => Socio::ADESIONE_TESSERATO]));
        $this->assertSame(['Fipavini', 'Uispetti'], $cognomi(['ente_tipo' => 'EPS']));
        $this->assertSame(['Fipavini'], $cognomi(['ente_tipo' => 'FSN']));
        $this->assertSame(['Solosocio'], $cognomi(['ente_tipo' => 'nessuno']));
        $this->assertSame(['Fipavini', 'Uispetti'], $cognomi(['ente_sportivo' => 'UISP']));
        $this->assertSame(['Fipavini', 'Uispetti'], $cognomi(['stagione_sportiva' => '2026/2027']));
        // Ente e stagione sullo stesso tesseramento: la UISP di Fipavini è del 2025/2026
        $this->assertSame(['Uispetti'], $cognomi(['ente_sportivo' => 'UISP', 'stagione_sportiva' => '2026/2027']));
        // Valori non previsti non filtrano e non rompono la query
        $this->assertCount(3, $cognomi(['tipo_adesione' => ['x'], 'ente_tipo' => 'ALTRO', 'stagione_sportiva' => ['x']]));

        $this->get('/soci?tessera_stato=all&ente_sportivo=UISP&stagione_sportiva=2026/2027')
            ->assertOk()
            ->assertSee('Uispetti')
            ->assertDontSee('Fipavini')
            ->assertDontSee('Solosocio');
    }

    public function test_export_con_le_colonne_del_tesseramento_e_la_stagione_filtrata(): void
    {
        $socio = $this->socio(['cognome' => 'Sportivi', 'tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $this->tesseramento($socio, ['ente_tipo' => 'FSN', 'ente_nome' => 'FIPAV', 'numero_tessera' => 'F-1', 'disciplina' => 'Pallavolo', 'stagione' => '2026/2027']);
        $this->tesseramento($socio, ['ente_tipo' => 'EPS', 'ente_nome' => 'UISP', 'numero_tessera' => null, 'disciplina' => 'Nuoto', 'stagione' => '2026/2027']);
        $this->tesseramento($socio, ['ente_tipo' => 'CONI', 'ente_nome' => 'CONI', 'numero_tessera' => 'C-9', 'disciplina' => null, 'stagione' => '2025/2026']);

        $intestazioni = SociExport::intestazioni(true);
        $this->assertSame(['Tipo Adesione', 'Ente Sportivo', 'N. Tessera Ente', 'Disciplina', 'Stagione Sportiva'], array_slice($intestazioni, -5));

        $this->actingAs($this->admin);

        $colonne = function (array $params) use ($intestazioni): array {
            $filtro = new SociFilter(['tessera_stato' => 'all'] + $params);
            $riga = SociExport::riga((new SociExport($filtro))->query()->sole(), true);
            $this->assertCount(count($intestazioni), $riga);

            return array_slice($riga, -5);
        };

        // Tutte le stagioni, dalla più recente; il valore mancante resta "—"
        $this->assertSame([
            'Socio e tesserato',
            'FIPAV (FSN); UISP (EPS); CONI',
            'F-1; —; C-9',
            'Pallavolo; Nuoto; —',
            '2026/2027; 2026/2027; 2025/2026',
        ], $colonne([]));

        // Con il filtro per stagione solo i tesseramenti di quella stagione
        $this->assertSame([
            'Socio e tesserato',
            'CONI',
            'C-9',
            '',
            '2025/2026',
        ], $colonne(['stagione_sportiva' => '2025/2026']));

        // Anche il CSV in streaming ha le colonne
        $csv = $this->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all', 'stagione_sportiva' => '2026/2027']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('"Tipo Adesione";"Ente Sportivo"', $csv);
        $this->assertStringContainsString('"FIPAV (FSN); UISP (EPS)"', $csv);
        $this->assertStringNotContainsString('C-9', $csv);
    }

    public function test_il_solo_tesserato_non_e_tra_gli_aventi_diritto_ne_nel_libro_soci(): void
    {
        $socio = $this->socio(['cognome' => 'Socio', 'data_iscrizione' => '2026-02-01']);
        $entrambi = $this->socio(['cognome' => 'Entrambi', 'data_iscrizione' => '2026-03-01', 'tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $tesserato = $this->socio(['cognome' => 'Tesserato', 'data_iscrizione' => '2026-01-15', 'tipo_adesione' => Socio::ADESIONE_TESSERATO]);

        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addWeek(),
        ]);

        $this->actingAs($this->admin);

        app(AssembleaService::class)->generaAventiDiritto($riunione);

        $aventi = RiunionePartecipante::query()->where('riunione_id', $riunione->id)->pluck('socio_id');
        $this->assertEqualsCanonicalizing([$socio->id, $entrambi->id], $aventi->all());

        $libro = app(LibroSociService::class);
        $righe = collect($libro->righe());
        $this->assertEqualsCanonicalizing([$socio->id, $entrambi->id], $righe->pluck('socio.id')->all());
        // Il tesserato non occupa un numero del registro
        $this->assertSame(1, $righe->firstWhere('socio.id', $socio->id)['progressivo']);
        $this->assertSame([2026 => 2], $libro->totaliPerAnno());

        // Chi passa da tesserato a socio entra all'aggiornamento dell'elenco
        $tesserato->update(['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        app(AssembleaService::class)->generaAventiDiritto($riunione);
        $this->assertTrue(RiunionePartecipante::query()->where('riunione_id', $riunione->id)->where('socio_id', $tesserato->id)->exists());
    }

    public function test_il_presente_che_diventa_solo_tesserato_resta_ma_perde_il_voto(): void
    {
        $socio = $this->socio(['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addWeek(),
        ]);

        $this->actingAs($this->admin);

        $servizio = app(AssembleaService::class);
        $servizio->generaAventiDiritto($riunione);
        $partecipante = RiunionePartecipante::query()->where('riunione_id', $riunione->id)->where('socio_id', $socio->id)->sole();
        $this->assertTrue($partecipante->avente_diritto_voto);
        $partecipante->update(['stato' => RiunionePartecipante::STATO_CONFERMATO]);

        $socio->update(['tipo_adesione' => Socio::ADESIONE_TESSERATO]);
        $servizio->generaAventiDiritto($riunione);

        // La presenza registrata resta, il diritto di voto no
        $partecipante->refresh();
        $this->assertSame(RiunionePartecipante::STATO_CONFERMATO, $partecipante->stato);
        $this->assertFalse($partecipante->avente_diritto_voto);

        // Tornato socio, riprende il voto
        $socio->update(['tipo_adesione' => Socio::ADESIONE_SOCIO_TESSERATO]);
        $servizio->generaAventiDiritto($riunione);
        $this->assertTrue($partecipante->fresh()->avente_diritto_voto);
    }

    public function test_eliminazione_definitiva_del_socio_porta_via_i_tesseramenti(): void
    {
        $socio = $this->socio();
        $this->tesseramento($socio);

        $socio->delete();
        $this->assertSame(1, TesseramentoSportivo::allTenants()->count());

        $socio->forceDelete();
        $this->assertSame(0, TesseramentoSportivo::allTenants()->count());
    }

    public function test_unione_dei_duplicati_e_archivio_dei_dati_personali(): void
    {
        $principale = $this->socio();
        $duplicato = $this->socio();
        $this->tesseramento($duplicato, ['ente_nome' => 'CSI', 'numero_tessera' => 'CSI-7']);

        $this->actingAs($this->admin);

        app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        $this->assertSame([$principale->id], TesseramentoSportivo::query()->pluck('socio_id')->all());

        $dati = app(DatiPersonali::class)->socio($principale->fresh());
        $this->assertSame('CSI-7', $dati['tesseramenti_sportivi'][0]['numero_tessera']);
        $this->assertSame(Socio::ADESIONE_SOCIO, $dati['anagrafica']['tipo_adesione']);
    }

    public function test_stagione_corrente_proposta(): void
    {
        $this->assertSame('2026/2027', TesseramentoSportivo::stagioneCorrente(new \DateTimeImmutable('2026-09-01')));
        $this->assertSame('2025/2026', TesseramentoSportivo::stagioneCorrente(new \DateTimeImmutable('2026-08-31')));
        // Mese di inizio configurato dall'associazione
        $this->assertSame('2026/2027', TesseramentoSportivo::stagioneCorrente(new \DateTimeImmutable('2026-07-01'), 7));
        $this->assertSame('2025/2026', TesseramentoSportivo::stagioneCorrente(new \DateTimeImmutable('2026-06-30'), 7));
        $this->assertSame('2026', TesseramentoSportivo::stagioneCorrente(new \DateTimeImmutable('2026-03-01'), 1));
    }
}
