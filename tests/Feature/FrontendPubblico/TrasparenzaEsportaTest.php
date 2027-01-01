<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Documento;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Trasparenza scaricabile in CSV e JSON (#76): gli stessi documenti pubblici
 * della pagina, mai quelli riservati o di un altro tenant.
 */
class TrasparenzaEsportaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create(['slug' => 'faro', 'frontend_pubblico_attivo' => true]);
        $altra = Associazione::factory()->create(['slug' => 'altra', 'frontend_pubblico_attivo' => true]);

        Documento::query()->create([
            'associazione_id' => $this->associazione->id, 'nome_file' => 'bilancio-2025.pdf', 'percorso_file' => 'x/b.pdf',
            'descrizione' => 'Rendiconto; approvato "all\'unanimità"', 'pubblico' => true, 'categoria_pubblica' => 'bilancio', 'dimensione_kb' => 120,
        ]);
        Documento::query()->create([
            'associazione_id' => $this->associazione->id, 'nome_file' => 'formula.pdf', 'percorso_file' => 'x/f.pdf',
            'descrizione' => '=HYPERLINK("http://esempio.invalid","clic")', 'pubblico' => true, 'categoria_pubblica' => 'verbale',
        ]);
        Documento::query()->create([
            'associazione_id' => $this->associazione->id, 'nome_file' => 'riservato.pdf', 'percorso_file' => 'x/r.pdf',
            'pubblico' => false,
        ]);
        Documento::query()->create([
            'associazione_id' => $altra->id, 'nome_file' => 'altro-tenant.pdf', 'percorso_file' => 'x/a.pdf',
            'pubblico' => true, 'categoria_pubblica' => 'bilancio',
        ]);
    }

    /**
     * @return list<list<string|null>>
     */
    private function righeCsv(string $csv): array
    {
        return array_map(
            fn ($r) => str_getcsv($r, ';'),
            array_values(array_filter(explode("\n", trim(substr($csv, 3)))))
        );
    }

    public function test_csv_inizia_con_il_bom_e_usa_il_punto_e_virgola(): void
    {
        $csv = $this->get('/a/faro/trasparenza.csv')->assertOk()->assertDownload('trasparenza-faro.csv')->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringStartsWith("\xEF\xBB\xBFcategoria;titolo;descrizione;pubblicato_il;dimensione_kb;url", $csv);
    }

    public function test_intestazione_del_csv_uguale_alle_chiavi_del_json(): void
    {
        $csv = $this->get('/a/faro/trasparenza.csv')->streamedContent();
        $json = $this->getJson('/a/faro/trasparenza.json')->json();

        $intestazione = $this->righeCsv($csv)[0];
        $this->assertSame($intestazione, array_keys($json['documenti'][0]));
        $this->assertSame($intestazione, array_keys($json['campi']));
    }

    public function test_solo_i_documenti_pubblici_del_tenant(): void
    {
        $csv = $this->get('/a/faro/trasparenza.csv')->streamedContent();
        $righe = $this->righeCsv($csv);

        $this->assertCount(3, $righe); // intestazione + 2 documenti pubblici
        $titoli = array_column(array_slice($righe, 1), 1);
        $this->assertEqualsCanonicalizing(['bilancio-2025.pdf', 'formula.pdf'], $titoli);
        $this->assertStringNotContainsString('riservato.pdf', $csv);
        $this->assertStringNotContainsString('altro-tenant.pdf', $csv);

        $json = $this->getJson('/a/faro/trasparenza.json')->assertJsonCount(2, 'documenti')->json();
        $this->assertEqualsCanonicalizing(['bilancio-2025.pdf', 'formula.pdf'], array_column($json['documenti'], 'titolo'));
    }

    public function test_descrizione_che_inizia_con_uguale_neutralizzata_nel_csv(): void
    {
        $csv = $this->get('/a/faro/trasparenza.csv')->streamedContent();
        $riga = collect($this->righeCsv($csv))->firstWhere(1, 'formula.pdf');

        $this->assertSame("'=HYPERLINK(\"http://esempio.invalid\",\"clic\")", $riga[2]);

        // Il testo con ; e virgolette resta intatto
        $bilancio = collect($this->righeCsv($csv))->firstWhere(1, 'bilancio-2025.pdf');
        $this->assertSame('Rendiconto; approvato "all\'unanimità"', $bilancio[2]);
    }

    public function test_json_con_date_iso_campi_documentati_e_allegato(): void
    {
        $risposta = $this->getJson('/a/faro/trasparenza.json')->assertOk();

        $this->assertStringStartsWith('attachment;', (string) $risposta->headers->get('Content-Disposition'));
        $documento = collect($risposta->json('documenti'))->firstWhere('titolo', 'bilancio-2025.pdf');

        $this->assertSame('bilancio', $documento['categoria']);
        $this->assertSame(120, $documento['dimensione_kb']);
        $this->assertSame(OraItaliana::oggi()->toDateString(), $documento['pubblicato_il']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $documento['pubblicato_il']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', (string) $risposta->json('generato_il'));
        $this->assertNotEmpty($risposta->json('campi.pubblicato_il'));
    }

    public function test_link_nella_pagina_e_formati_diversi_rifiutati(): void
    {
        $this->get('/a/faro/trasparenza')
            ->assertOk()
            ->assertSee(route('pubblico.trasparenza.esporta', ['faro', 'csv']), false)
            ->assertSee(route('pubblico.trasparenza.esporta', ['faro', 'json']), false)
            ->assertSee('bilancio-2025.pdf')
            ->assertDontSee('riservato.pdf');
        $this->get('/a/faro/trasparenza.xml')->assertNotFound();
    }
}
