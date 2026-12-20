<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Models\Utente;
use App\Services\Asd\RiepilogoCompensi;
use App\Settings\AsdSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\DatiIstruttori;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 4 — riepilogo annuale dei compensi per anno solare,
 * soglie configurabili (5.000 e 15.000 € di default, avviso dall'80%),
 * stato rispetto alle soglie ed export CSV.
 */
class RiepilogoCompensiTest extends TestCase
{
    use DatiIstruttori;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $tesoriere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-01-15 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->tesoriere = $this->utenteCon('tesoriere', $this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function compenso(Istruttore $istruttore, float $importo, string $dal, string $al, ?string $pagatoIl): CompensoIstruttore
    {
        return CompensoIstruttore::query()->withoutGlobalScopes()->create([
            'associazione_id' => $istruttore->associazione_id,
            'istruttore_id' => $istruttore->id,
            'periodo_dal' => $dal,
            'periodo_al' => $al,
            'importo_ore' => $importo,
            'importo_totale' => $importo,
            'data_pagamento' => $pagatoIl,
            'metodo' => $pagatoIl !== null ? 'bonifico' : null,
        ]);
    }

    /**
     * @return list<array{etichetta: string, importo: float}>
     */
    private function soglie(): array
    {
        return Associazione::query()->findOrFail($this->associazione->id)->asd()->compensi_soglie;
    }

    public function test_le_soglie_partono_dai_valori_predefiniti_e_si_normalizzano(): void
    {
        $this->assertSame([
            ['etichetta' => 'Soglia contributi previdenziali', 'importo' => 5000.0],
            ['etichetta' => 'Soglia fiscale', 'importo' => 15000.0],
        ], $this->associazione->asd()->compensi_soglie);
        $this->assertSame(80, $this->associazione->asd()->compensi_percentuale_avviso);

        $this->associazione->asd()->aggiorna(['compensi_soglie' => [
            ['etichetta' => ' Seconda ', 'importo' => '30000,50'],
            ['etichetta' => 'Prima', 'importo' => 5000],
            ['etichetta' => '', 'importo' => 100],
            ['etichetta' => 'Senza importo', 'importo' => null],
            ['etichetta' => 'Negativa', 'importo' => -1],
            'non una riga',
        ]]);

        $this->assertSame([
            ['etichetta' => 'Prima', 'importo' => 5000.0],
            ['etichetta' => 'Seconda', 'importo' => 30000.5],
        ], Associazione::query()->find($this->associazione->id)->asd()->compensi_soglie);

        $troppe = array_map(fn (int $i) => ['etichetta' => "S{$i}", 'importo' => $i * 100], range(1, 8));
        $this->associazione->asd()->aggiorna(['compensi_soglie' => $troppe]);
        $this->assertCount(AsdSettings::MASSIMO_SOGLIE_COMPENSI, $this->associazione->asd()->compensi_soglie);
    }

    public function test_configurazione_salva_le_soglie_e_le_lascia_se_assenti(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $base = [
            'attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6,
        ];

        $this->entraCome($admin)->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('Compensi degli istruttori')
            ->assertSee('name="compensi_soglie[0][etichetta]"', false)
            ->assertSee('Fatele verificare al consulente');

        $this->post(route('configurazioni.asd'), $base + ['compensi_soglie' => [
            ['etichetta' => 'Soglia A', 'importo' => '15000'],
            ['etichetta' => '', 'importo' => ''],
        ]])->assertSessionHasNoErrors();
        $this->assertSame([['etichetta' => 'Soglia A', 'importo' => 15000.0]], $this->soglie());

        // Riga incompleta: errore di validazione, nulla salvato
        $this->post(route('configurazioni.asd'), $base + ['compensi_soglie' => [['etichetta' => 'Senza importo', 'importo' => '']]])
            ->assertSessionHasErrors('compensi_soglie.0.importo');
        $this->assertSame('Soglia A', $this->soglie()[0]['etichetta']);

        // Form senza la sezione (versione precedente): restano
        $this->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame([['etichetta' => 'Soglia A', 'importo' => 15000.0]], $this->soglie());

        // Righe tutte vuote: soglie tolte
        $this->post(route('configurazioni.asd'), $base + ['compensi_soglie' => [['etichetta' => '', 'importo' => '']]])->assertSessionHasNoErrors();
        $this->assertSame([], $this->soglie());
    }

    public function test_anno_solare_per_data_di_pagamento(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->compenso($istruttore, 100, '2025-12-01', '2025-12-31', '2025-12-31');
        $this->compenso($istruttore, 200, '2026-12-01', '2026-12-31', '2026-12-31');
        $this->compenso($istruttore, 400, '2026-12-01', '2026-12-31', '2027-01-01');
        $this->compenso($istruttore, 800, '2026-12-15', '2026-12-31', null);
        $this->compenso($istruttore, 1600, '2027-01-01', '2027-01-10', null);

        $riepilogo = app(RiepilogoCompensi::class);
        $impostazioni = $this->associazione->asd();

        $r2026 = $riepilogo->anno($this->associazione->id, 2026, $impostazioni)->first();
        $this->assertSame([200.0, 800.0, 2], [$r2026['pagato'], $r2026['da_pagare'], $r2026['compensi']]);
        $r2027 = $riepilogo->anno($this->associazione->id, 2027, $impostazioni)->first();
        $this->assertSame([400.0, 1600.0], [$r2027['pagato'], $r2027['da_pagare']]);
        $r2025 = $riepilogo->anno($this->associazione->id, 2025, $impostazioni)->first();
        $this->assertSame([100.0, 0.0], [$r2025['pagato'], $r2025['da_pagare']]);
        $this->assertTrue($riepilogo->anno($this->associazione->id, 2024, $impostazioni)->isEmpty());
    }

    public function test_stato_rispetto_alle_soglie(): void
    {
        $this->associazione->asd()->aggiorna(['compensi_soglie' => [['etichetta' => 'Soglia mille', 'importo' => 1000]]]);
        $sotto = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Asotto']);
        $vicina = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Bvicina']);
        $inAttesa = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Cattesa']);
        $superata = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Dsuperata']);
        $this->compenso($sotto, 500, '2026-01-01', '2026-01-31', '2026-02-01');
        $this->compenso($vicina, 800, '2026-01-01', '2026-01-31', '2026-02-01');
        $this->compenso($inAttesa, 600, '2026-01-01', '2026-01-31', '2026-02-01');
        $this->compenso($inAttesa, 500, '2026-02-01', '2026-02-28', null);
        $this->compenso($superata, 1000.01, '2026-01-01', '2026-01-31', '2026-02-01');

        $stati = app(RiepilogoCompensi::class)->anno($this->associazione->id, 2026, $this->associazione->asd())
            ->mapWithKeys(fn (array $r) => [$r['istruttore']->cognome => $r['soglie'][0]['stato']])->all();
        $this->assertSame([
            'Asotto' => RiepilogoCompensi::STATO_SOTTO,
            'Bvicina' => RiepilogoCompensi::STATO_VICINA,
            'Cattesa' => RiepilogoCompensi::STATO_VICINA,
            'Dsuperata' => RiepilogoCompensi::STATO_SUPERATA,
        ], $stati);

        $this->entraCome($this->tesoriere)->get(route('compensi-istruttori.index', ['anno' => 2026]))->assertOk()
            ->assertSee('Soglia mille')
            ->assertSee('data-stato-soglia="superata"', false)
            ->assertSee('data-stato-soglia="vicina"', false)
            ->assertSee('data-stato-soglia="sotto"', false)
            ->assertSee('€ 1.000,01');
    }

    public function test_senza_soglie_nessun_confronto(): void
    {
        // Elenco vuoto salvato dall'associazione: nessun avviso
        $this->associazione->asd()->aggiorna(['compensi_soglie' => []]);
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->compenso($istruttore, 99999, '2026-01-01', '2026-01-31', '2026-02-01');

        $riga = app(RiepilogoCompensi::class)->anno($this->associazione->id, 2026, $this->associazione->asd())->first();
        $this->assertSame([], $riga['soglie']);

        $this->entraCome($this->tesoriere)->get(route('compensi-istruttori.index', ['anno' => 2026]))->assertOk()
            ->assertSee('Nessuna soglia configurata')
            ->assertDontSee('data-stato-soglia', false);
        // Anno di default: quello solare in corso
        $this->get(route('compensi-istruttori.index'))->assertOk()->assertSee('Compensi 2027')->assertSee('Nessun compenso nel 2027');
    }

    public function test_export_csv_dei_compensi_dell_anno(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione, ['nome' => 'Ivo', 'cognome' => 'Csv', 'codice_fiscale' => 'CSVVIO80A01H501U']);
        $this->compenso($istruttore, 123.45, '2026-11-01', '2026-11-30', '2026-12-05');
        $this->compenso($istruttore, 10, '2025-11-01', '2025-11-30', '2025-12-05');

        $risposta = $this->entraCome($this->tesoriere)->get(route('compensi-istruttori.export', ['anno' => 2026]));
        $risposta->assertOk();
        $csv = $risposta->streamedContent();
        $this->assertStringContainsString('Cognome;Nome;"Codice fiscale"', $csv);
        $this->assertStringContainsString('Csv;Ivo;CSVVIO80A01H501U', $csv);
        $this->assertStringContainsString('123,45', $csv);
        $this->assertStringContainsString('05/12/2026;Bonifico', $csv);
        $this->assertStringNotContainsString('05/12/2025', $csv);
    }

    public function test_soglie_predefinite_avvisano_con_confronto_stretto(): void
    {
        $vicino = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Avicino']);
        $esatto = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Besatto']);
        $oltre = $this->nuovoIstruttore($this->associazione, ['cognome' => 'Coltre']);
        $this->compenso($vicino, 4000, '2026-01-01', '2026-01-31', '2026-02-01');
        $this->compenso($esatto, 5000, '2026-01-01', '2026-01-31', '2026-02-01');
        $this->compenso($oltre, 15000.01, '2026-01-01', '2026-01-31', '2026-02-01');

        $stati = app(RiepilogoCompensi::class)->anno($this->associazione->id, 2026, $this->associazione->asd())
            ->mapWithKeys(fn (array $r) => [$r['istruttore']->cognome => array_column($r['soglie'], 'stato')])->all();

        $this->assertSame([
            'Avicino' => [RiepilogoCompensi::STATO_VICINA, RiepilogoCompensi::STATO_SOTTO],
            // 5.000 esatti: la soglia non è superata (confronto stretto)
            'Besatto' => [RiepilogoCompensi::STATO_VICINA, RiepilogoCompensi::STATO_SOTTO],
            'Coltre' => [RiepilogoCompensi::STATO_SUPERATA, RiepilogoCompensi::STATO_SUPERATA],
        ], $stati);

        $this->entraCome($this->tesoriere)->get(route('compensi-istruttori.index', ['anno' => 2026]))->assertOk()
            ->assertSee('Soglia contributi previdenziali')
            ->assertSee('oltre il 80% della soglia')
            ->assertDontSee('Nessuna soglia configurata');
    }

    public function test_percentuale_di_avviso_configurabile(): void
    {
        $istruttore = $this->nuovoIstruttore($this->associazione);
        $this->compenso($istruttore, 4000, '2026-01-01', '2026-01-31', '2026-02-01');
        $riepilogo = app(RiepilogoCompensi::class);

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];
        $this->entraCome($admin)->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('name="compensi_percentuale_avviso"', false);
        $this->post(route('configurazioni.asd'), $base + ['compensi_percentuale_avviso' => 90])->assertSessionHasNoErrors();
        $impostazioni = Associazione::query()->findOrFail($this->associazione->id)->asd();
        $this->assertSame(90, $impostazioni->compensi_percentuale_avviso);
        // 4.000 è l'80% di 5.000: sotto il 90%
        $this->assertSame(RiepilogoCompensi::STATO_SOTTO, $riepilogo->anno($this->associazione->id, 2026, $impostazioni)->first()['soglie'][0]['stato']);

        // Form senza il campo: resta quella salvata; fuori intervallo: errore
        $this->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame(90, Associazione::query()->findOrFail($this->associazione->id)->asd()->compensi_percentuale_avviso);
        $this->post(route('configurazioni.asd'), $base + ['compensi_percentuale_avviso' => 0])->assertSessionHasErrors('compensi_percentuale_avviso');
        $this->post(route('configurazioni.asd'), $base + ['compensi_percentuale_avviso' => 101])->assertSessionHasErrors('compensi_percentuale_avviso');
    }

    public function test_la_migration_da_le_soglie_predefinite_a_chi_le_aveva_vuote(): void
    {
        $this->associazione->asd()->aggiorna(['compensi_soglie' => []]);
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra, ['compensi_soglie' => [['etichetta' => 'Propria', 'importo' => 7000]]]);
        $this->assertSame([], Associazione::query()->findOrFail($this->associazione->id)->asd()->compensi_soglie);

        $migration = require database_path('migrations/2026_12_20_100000_soglie_compensi_predefinite_asd.php');
        $migration->up();

        $this->assertSame(AsdSettings::COMPENSI_SOGLIE_DEFAULT, Associazione::query()->findOrFail($this->associazione->id)->asd()->compensi_soglie);
        $this->assertSame([['etichetta' => 'Propria', 'importo' => 7000.0]], Associazione::query()->findOrFail($altra->id)->asd()->compensi_soglie);
    }

    public function test_percentuale_di_avviso_in_centesimi_senza_errori_di_arrotondamento(): void
    {
        $riepilogo = app(RiepilogoCompensi::class);

        // 5000,60 × 90% = 4500,54 (in virgola mobile 4500,5400000000009)
        $this->assertSame(RiepilogoCompensi::STATO_VICINA, $riepilogo->stato(4500.54, 0, 5000.60, 90));
        $this->assertSame(RiepilogoCompensi::STATO_SOTTO, $riepilogo->stato(4500.53, 0, 5000.60, 90));
        // Superata solo oltre l'importo
        $this->assertSame(RiepilogoCompensi::STATO_VICINA, $riepilogo->stato(5000.60, 0, 5000.60, 90));
        $this->assertSame(RiepilogoCompensi::STATO_SUPERATA, $riepilogo->stato(5000.61, 0, 5000.60, 90));
        $this->assertSame(RiepilogoCompensi::STATO_VICINA, $riepilogo->stato(100, 4900.61, 5000.60, 90));
    }
}
