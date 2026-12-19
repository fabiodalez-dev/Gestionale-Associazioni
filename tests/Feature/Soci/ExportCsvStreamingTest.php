<?php

namespace Tests\Feature\Soci;

use App\Exports\SociExport;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Soci\SociFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class ExportCsvStreamingTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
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

    public function test_export_csv_in_streaming_con_tutti_i_soci_in_ordine_e_a_blocchi(): void
    {
        // Più di un blocco da 500, con cognomi in ordine inverso rispetto all'inserimento
        foreach (range(1, 520) as $n) {
            Socio::factory()->create([
                'associazione_id' => $this->associazione->id,
                'cognome' => sprintf('Cognome%04d', 1000 - $n),
                'numero_socio' => (string) $n,
            ]);
        }
        Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'cognome' => 'Estraneo']);

        $risposta = $this->actingAs($this->admin)->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all']));
        $risposta->assertOk();
        $this->assertInstanceOf(StreamedResponse::class, $risposta->baseResponse);
        $this->assertStringContainsString('.csv', (string) $risposta->headers->get('content-disposition'));

        DB::enableQueryLog();
        $righe = $this->righeCsv($risposta->streamedContent());
        $querySoci = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "soci"'))->count();

        $this->assertSame(SociExport::intestazioni(false), $righe[0]);
        $this->assertCount(521, $righe);
        $cognomi = array_column(array_slice($righe, 1), 1);
        $ordinati = $cognomi;
        sort($ordinati);
        $this->assertSame($ordinati, $cognomi, 'Ordine per cognome mantenuto attraverso i blocchi');
        $this->assertNotContains('Estraneo', $cognomi);
        $this->assertSame(2, $querySoci, 'Due blocchi da 500: le righe non si caricano tutte insieme');
    }

    public function test_export_csv_protegge_dalle_formule(): void
    {
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'cognome' => '=HYPERLINK("http://x")',
            'nome' => '@SOMMA',
            'telefono' => '+39 333 1234567',
        ]);

        $righe = $this->righeCsv(
            $this->actingAs($this->admin)->get(route('soci.export', ['format' => 'csv', 'tessera_stato' => 'all']))->streamedContent()
        );

        $this->assertSame('\'=HYPERLINK("http://x")', $righe[1][1]);
        $this->assertSame("'@SOMMA", $righe[1][2]);
        $this->assertSame('+39 333 1234567', $righe[1][4], 'Un telefono non è una formula');
    }

    public function test_export_xlsx_senza_autosize_e_con_cache_a_blocchi(): void
    {
        $this->assertNotContains(ShouldAutoSize::class, class_implements(SociExport::class));
        $this->assertSame('batch', config('excel.cache.driver'));
        $this->assertNotNull(config('excel.value_binder.default'));

        $larghezze = (new SociExport(new SociFilter([], $this->associazione)))->columnWidths();
        $this->assertCount(count(SociExport::intestazioni(false)), $larghezze);
        $this->assertArrayHasKey('Y', $larghezze);

        Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin)->get(route('soci.export', ['format' => 'xlsx', 'tessera_stato' => 'all']))
            ->assertOk()
            ->assertDownload();
    }
}
