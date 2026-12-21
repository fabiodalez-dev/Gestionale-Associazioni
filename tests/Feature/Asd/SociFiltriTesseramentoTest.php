<?php

namespace Tests\Feature\Asd;

use App\Exports\Operativita\SociSelezioneExport;
use App\Exports\SociExport;
use App\Models\AffiliazioneSportiva;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Soci\SociFilter;
use App\Support\RiferimentiOrfani;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — elenco soci con la modalità ASD/SSD: filtri per qualifica,
 * federazione/ente (affiliazione) e stagione del tesseramento sportivo, e
 * colonne dei tesseramenti nell'export. Con la modalità spenta filtri e
 * colonne non ci sono.
 */
class SociFiltriTesseramentoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private AffiliazioneSportiva $uisp;

    private AffiliazioneSportiva $fipav;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-10-15 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
        $this->uisp = $this->affiliazione('UISP', 'Unione Italiana Sport Per tutti');
        $this->fipav = $this->affiliazione('FIPAV', 'Federazione Italiana Pallavolo', 'fsn');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function affiliazione(string $sigla, string $nome, string $tipo = 'eps', ?Associazione $associazione = null): AffiliazioneSportiva
    {
        return AffiliazioneSportiva::query()->withoutGlobalScopes()->create([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'tipo' => $tipo,
            'nome' => $nome,
            'sigla' => $sigla,
            'attiva' => true,
        ]);
    }

    private function socio(string $cognome, string $qualifica = Socio::QUALIFICA_SOCIO): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'cognome' => $cognome,
            'qualifica' => $qualifica,
        ]);
    }

    private function tesseramento(Socio $socio, ?AffiliazioneSportiva $affiliazione, int $stagione, array $attributi = []): TesseramentoSportivo
    {
        return TesseramentoSportivo::query()->withoutGlobalScopes()->create(array_merge([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'affiliazione_id' => $affiliazione?->id,
            'ente_nome' => $affiliazione?->etichetta() ?? 'CSI',
            'numero_tessera' => 'T-'.$stagione,
            'disciplina' => 'Pallavolo',
            'qualifica_sportiva' => 'atleta',
            'agonista' => false,
            'stagione' => $stagione,
        ], $attributi));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    private function cognomi(array $params, ?Associazione $associazione = null): array
    {
        return (new SociFilter(['tessera_stato' => 'all'] + $params, $associazione ?? $this->associazione))
            ->build()->pluck('cognome')->sort()->values()->all();
    }

    /**
     * @return list<list<string>>
     */
    private function righeCsv(string $contenuto): array
    {
        $contenuto = (string) preg_replace('/^\xEF\xBB\xBF/', '', $contenuto);

        return array_map(
            fn (string $riga) => str_getcsv($riga, ';', '"', ''),
            array_values(array_filter(preg_split('/\R/', trim($contenuto)))),
        );
    }

    /** Tre soci: Rosswaldi (UISP 2026, FIPAV 2025), Biancardoni (FIPAV 2026), Verdolinz senza tesseramenti. */
    private function scenario(): void
    {
        $rossi = $this->socio('Rosswaldi', Socio::QUALIFICA_TESSERATO);
        $this->tesseramento($rossi, $this->uisp, 2026);
        $this->tesseramento($rossi, $this->fipav, 2025);
        $bianchi = $this->socio('Biancardoni', Socio::QUALIFICA_SOCIO_TESSERATO);
        $this->tesseramento($bianchi, $this->fipav, 2026);
        $this->socio('Verdolinz');
    }

    public function test_filtri_per_affiliazione_e_stagione_sullo_stesso_tesseramento(): void
    {
        $this->scenario();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->assertSame(['Rosswaldi'], $this->cognomi(['affiliazione' => $this->uisp->id]));
        $this->assertSame(['Biancardoni', 'Rosswaldi'], $this->cognomi(['affiliazione' => $this->fipav->id]));
        $this->assertSame(['Biancardoni', 'Rosswaldi'], $this->cognomi(['stagione_sportiva' => '2026']));
        $this->assertSame(['Rosswaldi'], $this->cognomi(['stagione_sportiva' => '2025']));
        // La FIPAV di Rosswaldi è del 2025: nel 2026 ha solo la UISP
        $this->assertSame(['Biancardoni'], $this->cognomi(['affiliazione' => $this->fipav->id, 'stagione_sportiva' => '2026']));
        // Senza tesseramento: in assoluto e nella stagione
        $this->assertSame(['Verdolinz'], $this->cognomi(['affiliazione' => 'nessuna']));
        $this->assertSame(['Biancardoni', 'Verdolinz'], $this->cognomi(['affiliazione' => 'nessuna', 'stagione_sportiva' => '2025']));
        // Con la qualifica
        $this->assertSame(['Rosswaldi'], $this->cognomi(['qualifica' => Socio::QUALIFICA_TESSERATO, 'stagione_sportiva' => '2026']));

        // Valori non previsti non filtrano e non rompono la query
        $this->assertCount(3, $this->cognomi(['affiliazione' => 'inventata', 'stagione_sportiva' => 'x']));
        $this->assertCount(3, $this->cognomi(['affiliazione' => ['x'], 'stagione_sportiva' => ['2026'], 'qualifica' => ['tesserato']]));
        $this->assertCount(3, $this->cognomi(['stagione_sportiva' => '0']));
        $this->assertCount(3, $this->cognomi(['stagione_sportiva' => '1999']));

        // Affiliazione di un'altra associazione: nessun tesseramento la usa qui
        $altrui = $this->affiliazione('CSI', 'Centro Sportivo Italiano', 'eps', Associazione::factory()->create());
        $this->assertSame([], $this->cognomi(['affiliazione' => $altrui->id]));
    }

    public function test_elenco_con_i_filtri_solo_a_modalita_accesa(): void
    {
        $this->scenario();
        $altrui = $this->affiliazione('CSI', 'Centro Sportivo Italiano', 'eps', Associazione::factory()->create());
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->get(route('soci.index', ['tessera_stato' => 'all']))
            ->assertOk()
            ->assertSee('id="affiliazione"', false)
            ->assertSee('id="stagione_sportiva"', false)
            ->assertSee('<option value="'.$this->uisp->id.'"', false)
            ->assertDontSee('<option value="'.$altrui->id.'"', false)
            ->assertSee('<option value="2025"', false);

        $this->get(route('soci.index', ['tessera_stato' => 'all', 'affiliazione' => $this->fipav->id, 'stagione_sportiva' => 2026]))
            ->assertOk()->assertSee('Biancardoni')->assertDontSee('Rosswaldi')->assertDontSee('Verdolinz');

        // Array nei parametri: nessun errore 500, filtro ignorato
        $this->get('/soci?tessera_stato=all&affiliazione[]=x&stagione_sportiva[]=2026&qualifica[]=socio&status[]=Attivo')
            ->assertOk()->assertSee('Biancardoni')->assertSee('Rosswaldi')->assertSee('Verdolinz');

        // Spenta: niente selettori, e un vecchio link non nasconde nessuno
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->get(route('soci.index', ['tessera_stato' => 'all', 'affiliazione' => $this->fipav->id, 'stagione_sportiva' => 2026]))
            ->assertOk()
            ->assertDontSee('id="affiliazione"', false)
            ->assertDontSee('id="stagione_sportiva"', false)
            ->assertSee('Biancardoni')->assertSee('Rosswaldi')->assertSee('Verdolinz');
    }

    public function test_export_con_le_colonne_dei_tesseramenti_e_la_stagione_filtrata(): void
    {
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'stagione']);
        $rossi = $this->socio('Rosswaldi', Socio::QUALIFICA_SOCIO_TESSERATO);
        $this->tesseramento($rossi, $this->uisp, 2026, ['numero_tessera' => 'U-1', 'disciplina' => 'Nuoto']);
        $this->tesseramento($rossi, null, 2026, ['ente_nome' => 'CSI', 'numero_tessera' => null, 'disciplina' => '0']);
        $this->tesseramento($rossi, $this->fipav, 2025, ['numero_tessera' => 'F-9', 'disciplina' => null]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $intestazioni = SociExport::intestazioni(true);
        $this->assertSame(['Qualifica', 'Ente Sportivo', 'N. Tessera Sportiva', 'Disciplina', 'Stagione Sportiva'], array_slice($intestazioni, -5));

        $colonne = function (array $params) use ($intestazioni): array {
            $export = new SociExport(new SociFilter(['tessera_stato' => 'all'] + $params, $this->associazione));
            $this->assertSame($intestazioni, $export->headings());
            $this->assertCount(count($intestazioni), $export->columnWidths());
            $riga = $export->map($export->query()->sole());
            $this->assertCount(count($intestazioni), $riga);

            return array_slice($riga, -5);
        };

        // Tutte le stagioni, dalla più recente; un valore mancante resta "—"
        $this->assertSame([
            'Socio e tesserato',
            'CSI; UISP - Unione Italiana Sport Per tutti; FIPAV - Federazione Italiana Pallavolo',
            '—; U-1; F-9',
            '0; Nuoto; —',
            '2026/27; 2026/27; 2025/26',
        ], $colonne([]));

        // Con la stagione filtrata solo i tesseramenti di quella stagione
        $this->assertSame(['Socio e tesserato', 'FIPAV - Federazione Italiana Pallavolo', 'F-9', '', '2025/26'], $colonne(['stagione_sportiva' => '2025']));

        // CSV in streaming: stesse colonne
        $righe = $this->righeCsv($this->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all', 'stagione_sportiva' => 2026]))
            ->assertOk()->streamedContent());
        $this->assertSame($intestazioni, $righe[0]);
        $this->assertSame('CSI; UISP - Unione Italiana Sport Per tutti', $righe[1][count($intestazioni) - 4]);
        $this->assertStringNotContainsString('F-9', implode(';', $righe[1]));
    }

    public function test_export_a_modalita_spenta_senza_colonne_asd(): void
    {
        $rossi = $this->socio('Rosswaldi', Socio::QUALIFICA_TESSERATO);
        $this->tesseramento($rossi, $this->uisp, 2026);
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->assertNotContains('Ente Sportivo', SociExport::intestazioni());

        $export = new SociExport(new SociFilter(['tessera_stato' => 'all'], $this->associazione));
        $this->assertSame(SociExport::intestazioni(), $export->headings());
        $this->assertCount(count(SociExport::intestazioni()), $export->map($export->query()->sole()));
        $this->assertFalse($export->query()->sole()->relationLoaded('tesseramentiSportivi'));

        $righe = $this->righeCsv($this->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all']))->assertOk()->streamedContent());
        $this->assertSame(SociExport::intestazioni(), $righe[0]);
        $this->assertCount(count(SociExport::intestazioni()), $righe[1]);
    }

    public function test_export_csv_senza_query_per_socio(): void
    {
        foreach (range(1, 30) as $n) {
            $socio = $this->socio(sprintf('Socio%02d', $n), Socio::QUALIFICA_SOCIO_TESSERATO);
            $this->tesseramento($socio, $this->uisp, 2026);
            $this->tesseramento($socio, $this->fipav, 2025);
        }
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $risposta = $this->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all']))->assertOk();

        DB::enableQueryLog();
        $righe = $this->righeCsv($risposta->streamedContent());
        $query = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertCount(31, $righe);
        $this->assertSame(1, $query->filter(fn ($q) => str_contains($q, 'from "tesseramenti_sportivi"'))->count(), 'Tesseramenti precaricati per blocco');
        $this->assertLessThan(15, $query->count(), 'Numero di query indipendente dal numero di soci');
    }

    public function test_export_della_selezione_con_i_tesseramenti(): void
    {
        Excel::fake();
        $rossi = $this->socio('Rosswaldi', Socio::QUALIFICA_TESSERATO);
        $this->tesseramento($rossi, $this->uisp, 2026);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->post(route('soci.azioni-blocco.export'), ['soci_ids' => [$rossi->id]])->assertSessionHasNoErrors();

        // Ora ferma (setUp): il nome del file non dipende dal secondo in cui gira il test
        Excel::assertDownloaded('soci-selezione-20261015-100000.xlsx', function (SociSelezioneExport $export): bool {
            $riga = $export->map($export->query()->sole());

            return $export->headings() === SociExport::intestazioni(true)
                && array_slice($riga, -5, 2) === ['Solo tesserato (atleta)', 'UISP - Unione Italiana Sport Per tutti'];
        });

        // Spenta: le colonne di sempre
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        Excel::fake();
        $this->post(route('soci.azioni-blocco.export'), ['soci_ids' => [$rossi->id]])->assertSessionHasNoErrors();
        Excel::assertDownloaded('soci-selezione-20261015-100000.xlsx', fn (SociSelezioneExport $export): bool => $export->headings() === SociExport::intestazioni());
    }

    public function test_affiliazione_eliminata_nel_link_o_nel_preset_mostra_l_avviso(): void
    {
        $this->scenario();
        $eliminata = $this->affiliazione('CSI', 'Centro Sportivo Italiano');
        $id = $eliminata->id;
        $eliminata->delete();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $this->assertSame(['affiliazione' => [$id]], app(RiferimentiOrfani::class)->mancantiNelPreset($this->associazione->id, ['affiliazione' => $id]));
        $this->assertSame([], app(RiferimentiOrfani::class)->mancantiNelPreset($this->associazione->id, ['affiliazione' => $this->uisp->id]));
        $this->assertSame([], app(RiferimentiOrfani::class)->mancantiNelPreset($this->associazione->id, ['affiliazione' => 'nessuna']));

        $this->get(route('soci.index', ['tessera_stato' => 'all', 'affiliazione' => $id]))
            ->assertOk()
            ->assertSee('data-riferimenti-orfani', false)
            ->assertSee("un'affiliazione sportiva");
        $this->get(route('soci.index', ['tessera_stato' => 'all', 'affiliazione' => $this->uisp->id]))
            ->assertOk()
            ->assertDontSee('data-riferimenti-orfani', false);
    }

    public function test_export_con_l_affiliazione_filtrata_mostra_solo_quei_tesseramenti(): void
    {
        $rossi = $this->socio('Rosswaldi', Socio::QUALIFICA_SOCIO_TESSERATO);
        $this->tesseramento($rossi, $this->uisp, 2026, ['numero_tessera' => 'U-1']);
        $this->tesseramento($rossi, $this->fipav, 2026, ['numero_tessera' => 'F-1']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $export = new SociExport(new SociFilter(['tessera_stato' => 'all', 'affiliazione' => $this->uisp->id, 'stagione_sportiva' => '2026'], $this->associazione));
        $riga = $export->map($export->query()->sole());

        $this->assertSame(['UISP - Unione Italiana Sport Per tutti', 'U-1'], array_slice($riga, -4, 2));
    }

    public function test_vista_globale_del_super_admin_senza_filtri_asd_nascosti(): void
    {
        $this->scenario();
        $superAdmin = Utente::factory()->superAdmin()->create();
        $this->actingAs($superAdmin);

        $filtro = new SociFilter(['tessera_stato' => 'all', 'affiliazione' => $this->uisp->id, 'stagione_sportiva' => '2025', 'qualifica' => Socio::QUALIFICA_TESSERATO]);
        $this->assertSame('all', $filtro->params()['affiliazione']);
        $this->assertSame('all', $filtro->params()['stagione_sportiva']);
        $this->assertSame('all', $filtro->params()['qualifica']);
        $this->assertSame(['Biancardoni', 'Rosswaldi', 'Verdolinz'], $filtro->build()->pluck('cognome')->sort()->values()->all());
    }
}
