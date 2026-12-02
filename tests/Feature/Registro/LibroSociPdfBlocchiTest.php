<?php

namespace Tests\Feature\Registro;

use App\Http\Controllers\Registro\LibroSociController;
use App\Http\Controllers\Rinnovi\StampaMassivaTessereController;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Registro\LibroSociService;
use App\Services\Rinnovi\StampaMassivaTessereService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;
use ZipArchive;

class LibroSociPdfBlocchiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
        $this->admin->assignRole('admin_associazione');
    }

    /**
     * Soci inseriti in blocco (senza eventi): servono solo come righe del libro.
     *
     * @return list<string> id dei soci
     */
    private function popolaSoci(int $quanti): array
    {
        $ids = [];
        $righe = [];
        $adesso = now()->toDateTimeString();

        foreach (range(1, $quanti) as $n) {
            $id = (string) Str::uuid();
            $ids[] = $id;
            $righe[] = [
                'id' => $id,
                'associazione_id' => $this->associazione->id,
                'numero_socio' => (string) $n,
                'nome' => 'Nome'.$n,
                'cognome' => 'Cognome'.$n,
                'email' => "socio{$n}@example.com",
                'stato' => Socio::STATO_ATTIVO,
                // Due anni: il cambio di anno cade dentro un blocco
                'data_iscrizione' => ($n <= 700 ? '2025' : '2026').'-01-'.str_pad((string) (($n % 28) + 1), 2, '0', STR_PAD_LEFT),
                'privacy_consenso' => false,
                'created_at' => $adesso,
                'updated_at' => $adesso,
            ];
        }

        foreach (array_chunk($righe, 200) as $blocco) {
            DB::table('soci')->insert($blocco);
        }

        return $ids;
    }

    /**
     * Una tessera dell'anno corrente per ogni socio, inserite in blocco.
     *
     * @param  list<string>  $sociIds
     */
    private function creaTessere(array $sociIds): int
    {
        $anno = (int) now()->year;
        $adesso = now()->toDateTimeString();
        $righe = [];

        foreach ($sociIds as $i => $socioId) {
            $righe[] = Tessera::factory()->raw([
                'socio_id' => $socioId,
                'associazione_id' => $this->associazione->id,
                'numero_tessera' => $anno.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            ]) + ['id' => (string) Str::uuid(), 'created_at' => $adesso, 'updated_at' => $adesso];
        }

        foreach (array_chunk($righe, 200) as $blocco) {
            DB::table('tessere')->insert($blocco);
        }

        return $anno;
    }

    /**
     * @return list<string>
     */
    private function nomiNelloZip(TestResponse $risposta): array
    {
        $base = $risposta->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $base);

        $copia = tempnam(sys_get_temp_dir(), 'zip');
        copy($base->getFile()->getPathname(), $copia);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copia));
        $nomi = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nomi[] = $zip->getNameIndex($i);
            $this->assertStringStartsWith('%PDF', (string) $zip->getFromIndex($i));
        }
        $zip->close();
        unlink($copia);

        return $nomi;
    }

    /**
     * Il processo dei test parte già da circa 70 MB (framework, schema
     * SQLite in memoria): l'export ha a disposizione 128 MB OLTRE quella
     * base, come una richiesta web reale con memory_limit=128M, e il suo
     * picco deve restare quello di un solo blocco, non crescere con i soci.
     */
    public function test_libro_soci_oltre_un_blocco_diventa_uno_zip_di_parti_sotto_128m(): void
    {
        $this->popolaSoci(LibroSociController::PDF_BLOCCO * 2 + 100);
        $this->actingAs($this->admin);

        gc_collect_cycles();
        $base = memory_get_usage(true);
        memory_reset_peak_usage();
        $limitePrecedente = ini_set('memory_limit', (string) ($base + 128 * 1024 * 1024));

        try {
            $risposta = $this->get(route('libro-soci.pdf'));
            $incremento = memory_get_peak_usage(true) - $base;
        } finally {
            ini_set('memory_limit', (string) $limitePrecedente);
        }

        $risposta->assertOk();
        $this->assertSame('application/zip', $risposta->headers->get('content-type'));
        $this->assertSame(['parte-001.pdf', 'parte-002.pdf', 'parte-003.pdf'], $this->nomiNelloZip($risposta));
        $this->assertLessThan(64 * 1024 * 1024, $incremento, 'Picco del rendering: un blocco alla volta');
    }

    public function test_righe_lazy_progressivo_per_anno_attraverso_i_blocchi(): void
    {
        $this->popolaSoci(1100);
        $this->actingAs($this->admin);

        $righe = app(LibroSociService::class)->righeLazy();
        $perAnno = [];
        foreach ($righe as $riga) {
            $perAnno[$riga['anno']][] = $riga['progressivo'];
        }

        $this->assertSame(range(1, 700), $perAnno[2025]);
        $this->assertSame(range(1, 400), $perAnno[2026]);
        $this->assertSame([2025 => 700, 2026 => 400], app(LibroSociService::class)->totaliPerAnno());
        $this->assertSame([2026 => 400], app(LibroSociService::class)->totaliPerAnno(2026));
    }

    public function test_intestazione_dell_anno_che_prosegue_dal_blocco_precedente(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => '2025-03-01']);
        $riga = ['progressivo' => 501, 'anno' => 2025, 'socio' => $socio, 'delibera_numero' => null, 'delibera_data' => null, 'cessazione' => null];

        $html = view('registro.libro-soci.pdf', [
            'righe' => [$riga],
            'anno' => null,
            'associazione' => $this->associazione,
            'totaliPerAnno' => [2025 => 700],
            'annoPrecedente' => 2025,
            'parte' => 2,
            'totaleParti' => 3,
            'generatoIl' => '01/12/2026 10:00',
        ])->render();

        $this->assertStringContainsString('Anno 2025 — 700 iscrizioni (segue)', $html);
        $this->assertStringContainsString('501/2025', $html);
        $this->assertStringContainsString('parte 2 di 3', $html);
    }

    public function test_stampa_tessere_a_blocchi_e_niente_troncamento_silenzioso(): void
    {
        $ids = $this->popolaSoci(StampaMassivaTessereService::TESSERE_PER_BLOCCO + 20);
        $anno = $this->creaTessere($ids);

        DB::enableQueryLog();
        $risposta = $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]));
        $querySoci = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'select * from "soci"'))->count();

        $risposta->assertOk();
        $this->assertSame(['parte-001.pdf', 'parte-002.pdf'], $this->nomiNelloZip($risposta));
        $this->assertLessThanOrEqual(2, $querySoci, 'Soci precaricati per blocco, non una query per tessera');
    }

    public function test_oltre_la_soglia_la_stampa_viene_rifiutata_con_un_avviso(): void
    {
        $this->assertSame(500, StampaMassivaTessereController::MAX_TESSERE);

        $ids = $this->popolaSoci(StampaMassivaTessereController::MAX_TESSERE + 1);
        $anno = $this->creaTessere($ids);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]))
            ->assertRedirect()
            ->assertSessionHas('warning', fn (string $messaggio) => str_contains($messaggio, '501') && str_contains($messaggio, '500'));
    }

    public function test_pulizia_dei_temporanei_vecchi(): void
    {
        $servizio = app(PdfABlocchi::class);
        $vecchia = $servizio->nuovaCartella();
        $recente = $servizio->nuovaCartella();
        touch($vecchia, now()->subHours(PdfABlocchi::ORE_CONSERVAZIONE_TMP + 1)->getTimestamp());

        $this->assertGreaterThanOrEqual(1, $servizio->pulisciTemporanei());
        $this->assertDirectoryDoesNotExist($vecchia);
        $this->assertDirectoryExists($recente);

        File::deleteDirectory($recente);
    }
}
