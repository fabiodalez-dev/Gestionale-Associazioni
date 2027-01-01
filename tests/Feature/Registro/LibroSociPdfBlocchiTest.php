<?php

namespace Tests\Feature\Registro;

use App\Http\Controllers\Registro\LibroSociController;
use App\Http\Controllers\Rinnovi\StampaMassivaTessereController;
use App\Jobs\CompletaStampaMassivaTessere;
use App\Jobs\RenderBloccoTessere;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Rinnovi\StampaMassivaTesserePronta;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Registro\LibroSociService;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Rinnovi\StampaMassivaTessereService;
use App\Services\Tessere\FormatoStampaTessera;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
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

        // App non installata per il cron di riserva (niente lock): la stampa
        // in coda non dipende da un installed.lock rimasto nella cartella
        config(['installer.lock_file' => sys_get_temp_dir().'/stampa_non_installata_'.uniqid().'.lock']);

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
        $anno = (int) OraItaliana::oggi()->year;
        $adesso = now()->toDateTimeString();
        $righe = [];

        // Un solo raw() come modello: il numero della factory è unico solo fino a 9999
        $modello = Tessera::factory()->raw(['socio_id' => $sociIds[0], 'associazione_id' => $this->associazione->id]);
        foreach ($sociIds as $i => $socioId) {
            $righe[] = [
                'socio_id' => $socioId,
                'numero_tessera' => $anno.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            ] + $modello + ['id' => (string) Str::uuid(), 'created_at' => $adesso, 'updated_at' => $adesso];
        }

        foreach (array_chunk($righe, 200) as $blocco) {
            DB::table('tessere')->insert($blocco);
        }

        return $anno;
    }

    /**
     * Cartelle dei lotti presenti fra i temporanei.
     *
     * @return list<string>
     */
    private function lotti(): array
    {
        $radice = storage_path('app/'.PdfABlocchi::CARTELLA_TMP);

        return File::isDirectory($radice) ? File::directories($radice) : [];
    }

    /**
     * Cancella la cartella del lotto del job, come la pulizia dei temporanei.
     */
    private function cancellaLottoDelJob(JobProcessing $evento): void
    {
        $job = unserialize($evento->job->payload()['data']['command']);
        $this->assertTrue($job instanceof RenderBloccoTessere || $job instanceof CompletaStampaMassivaTessere);
        File::deleteDirectory((string) app(StampaMassivaInCoda::class)->cartella($job->lotto));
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

    public function test_oltre_la_soglia_la_stampa_di_2000_tessere_va_in_coda_a_blocchi(): void
    {
        $this->assertSame(500, StampaMassivaTessereController::MAX_TESSERE);
        Bus::fake();

        $ids = $this->popolaSoci(2000);
        $anno = $this->creaTessere($ids);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]))
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $messaggio) => str_contains($messaggio, '2000') && str_contains($messaggio, 'in coda'));

        $blocchi = array_fill(0, 2000 / StampaMassivaTessereService::TESSERE_PER_BLOCCO, RenderBloccoTessere::class);
        Bus::assertChained([...$blocchi, CompletaStampaMassivaTessere::class]);
    }

    public function test_la_stampa_in_coda_produce_lo_zip_e_lo_scarica_solo_chi_l_ha_chiesta(): void
    {
        Notification::fake();
        $ids = $this->popolaSoci(StampaMassivaTessereService::TESSERE_PER_BLOCCO + 20);
        $this->creaTessere($ids);
        $tessere = Tessera::query()->withoutGlobalScopes()->orderBy('numero_tessera')->pluck('id')->all();

        // Coda sync nei test: la catena gira subito
        $lotto = app(StampaMassivaInCoda::class)->avvia($this->associazione, $this->admin, $tessere);

        $url = null;
        Notification::assertSentTo($this->admin, StampaMassivaTesserePronta::class, function (StampaMassivaTesserePronta $notifica) use (&$url, $lotto, $tessere) {
            $url = $notifica->url;

            return $notifica->lotto === $lotto && $notifica->tessere === count($tessere);
        });
        $this->assertNotNull($url);

        $risposta = $this->actingAs($this->admin)->get($url);
        $risposta->assertOk();
        $this->assertSame(['parte-001.pdf', 'parte-002.pdf'], $this->nomiNelloZip($risposta));

        // Senza firma, o da un altro utente, niente download
        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva.scarica', ['lotto' => $lotto]))->assertForbidden();
        $altro = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $altro->assignRole('admin_associazione');
        $this->actingAs($altro)->get($url)->assertNotFound();

        File::deleteDirectory((string) app(StampaMassivaInCoda::class)->cartella($lotto));
    }

    public function test_il_formato_scelto_arriva_ai_job_della_stampa_in_coda(): void
    {
        Bus::fake();
        $lottiPrima = $this->lotti();
        $ids = $this->popolaSoci(StampaMassivaTessereController::MAX_TESSERE + 100);
        $anno = $this->creaTessere($ids);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno, 'formato' => 'cr80']))
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $messaggio) => str_contains($messaggio, 'in coda'));

        $blocchi = (StampaMassivaTessereController::MAX_TESSERE + 100) / StampaMassivaTessereService::TESSERE_PER_BLOCCO;
        Bus::assertDispatched(RenderBloccoTessere::class, function (RenderBloccoTessere $primo) use ($blocchi) {
            $catena = array_map(fn (string $job) => unserialize($job), $primo->chained);
            $render = array_values(array_filter($catena, fn ($job) => $job instanceof RenderBloccoTessere));

            return $primo->formato === FormatoStampaTessera::CR80->value
                && count($render) === $blocchi - 1
                && collect($render)->every(fn (RenderBloccoTessere $job) => $job->formato === FormatoStampaTessera::CR80->value);
        });

        $nuovi = array_values(array_diff($this->lotti(), $lottiPrima));
        $this->assertCount(1, $nuovi);
        $this->assertSame(FormatoStampaTessera::CR80->value, app(StampaMassivaInCoda::class)->manifesto(basename($nuovi[0]))['formato'] ?? null);

        File::deleteDirectory($nuovi[0]);
    }

    /**
     * I job della stampa vanno sulla coda dedicata, che il cron di riserva
     * dal web non elabora: un blocco supera il tempo di una richiesta.
     * Senza cron attivo la stampa in coda viene rifiutata invece di restare
     * ferma per sempre.
     */
    public function test_la_stampa_in_coda_usa_la_coda_dedicata_e_senza_cron_viene_rifiutata(): void
    {
        Bus::fake();
        $lottiPrima = $this->lotti();
        $ids = $this->popolaSoci(StampaMassivaTessereController::MAX_TESSERE + 100);
        $anno = $this->creaTessere($ids);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]))
            ->assertRedirect()
            ->assertSessionHas('success', fn (string $messaggio) => str_contains($messaggio, 'in coda'));
        Bus::assertDispatched(RenderBloccoTessere::class, fn (RenderBloccoTessere $primo) => $primo->queue === StampaMassivaInCoda::CODA
            && $primo->chainQueue === StampaMassivaInCoda::CODA);
        $nuovi = array_values(array_diff($this->lotti(), $lottiPrima));
        array_map(fn (string $cartella) => File::deleteDirectory($cartella), $nuovi);

        // App installata e scheduler muto: niente coda, avviso
        $lock = sys_get_temp_dir().'/stampacoda_'.uniqid().'.lock';
        file_put_contents($lock, 'installata');
        config(['installer.lock_file' => $lock]);
        Cache::forget('health:checks:schedule:latestHeartbeatAt');
        Bus::fake();
        try {
            $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]))
                ->assertRedirect()
                ->assertSessionHas('warning', fn (string $messaggio) => str_contains($messaggio, 'cron'));
        } finally {
            File::delete($lock);
        }
        Bus::assertNothingDispatched();
        $this->assertSame([], array_values(array_diff($this->lotti(), $lottiPrima)));
    }

    public function test_un_blocco_in_coda_si_stampa_nel_formato_del_lotto(): void
    {
        $ids = $this->popolaSoci(3);
        $this->creaTessere($ids);
        $tessere = Tessera::query()->withoutGlobalScopes()->orderBy('numero_tessera')->pluck('id')->map(fn ($id) => (string) $id)->all();
        $coda = app(StampaMassivaInCoda::class);
        $lotto = basename(app(PdfABlocchi::class)->nuovaCartella());

        dispatch_sync(new RenderBloccoTessere($this->associazione->id, $tessere, $lotto, 1, FormatoStampaTessera::CR80->value));
        dispatch_sync(new RenderBloccoTessere($this->associazione->id, $tessere, $lotto, 2, FormatoStampaTessera::A4_10->value));

        $cr80 = (string) File::get($coda->cartella($lotto).'/parte-001.pdf');
        $this->assertSame(3, preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $cr80));
        $this->assertSame(1, preg_match('#/MediaBox\s*\[\s*([\d.\-]+)\s+([\d.\-]+)\s+([\d.]+)\s+([\d.]+)\s*\]#', $cr80, $m));
        $this->assertEqualsWithDelta(FormatoStampaTessera::CR80_LARGHEZZA_PT, (float) $m[3] - (float) $m[1], 0.5);
        $this->assertEqualsWithDelta(FormatoStampaTessera::CR80_ALTEZZA_PT, (float) $m[4] - (float) $m[2], 0.5);

        $a4da10 = (string) File::get($coda->cartella($lotto).'/parte-002.pdf');
        $this->assertSame(1, preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $a4da10), 'Tre tessere stanno in un solo foglio da 10');

        File::deleteDirectory((string) $coda->cartella($lotto));
    }

    public function test_oltre_il_tetto_della_coda_la_stampa_viene_rifiutata(): void
    {
        Bus::fake();
        $lottiPrima = $this->lotti();
        $ids = $this->popolaSoci(StampaMassivaTessereController::MAX_TESSERE_IN_CODA + 1);
        $anno = $this->creaTessere($ids);

        $this->actingAs($this->admin)->get(route('tessere.stampa-massiva', ['anno' => $anno]))
            ->assertRedirect(route('tessere.index', ['anno' => $anno]))
            ->assertSessionHas('warning', fn (string $messaggio) => str_contains($messaggio, (string) (StampaMassivaTessereController::MAX_TESSERE_IN_CODA + 1))
                && str_contains($messaggio, 'al massimo '.StampaMassivaTessereController::MAX_TESSERE_IN_CODA));

        Bus::assertNothingDispatched();
        $this->assertSame($lottiPrima, $this->lotti());
    }

    public function test_se_un_blocco_fallisce_arriva_l_avviso_di_stampa_non_riuscita(): void
    {
        Notification::fake();
        $this->mock(StampaMassivaTessereService::class)
            ->shouldReceive('renderizzaBlocco')->once()->andThrow(new \RuntimeException('dompdf in errore'));

        $lottiPrima = $this->lotti();

        try {
            // Coda sync nei test: il job fallito rilancia l'eccezione dopo il catch della catena
            app(StampaMassivaInCoda::class)->avvia($this->associazione, $this->admin, [(string) Str::uuid()]);
            $this->fail('Il blocco doveva fallire');
        } catch (\RuntimeException $e) {
            $this->assertSame('dompdf in errore', $e->getMessage());
        }

        Notification::assertSentTo($this->admin, StampaMassivaTesserePronta::class, fn (StampaMassivaTesserePronta $notifica) => $notifica->url === null && $notifica->tessere === 0);
        Notification::assertSentToTimes($this->admin, StampaMassivaTesserePronta::class, 1);
        $this->assertSame('Stampa massiva delle tessere non riuscita', (new StampaMassivaTesserePronta('x', null, 0))->toMail($this->admin)->subject);

        foreach (array_diff($this->lotti(), $lottiPrima) as $cartella) {
            File::deleteDirectory($cartella);
        }
    }

    public function test_se_la_cartella_del_lotto_non_c_e_piu_arriva_l_avviso_di_stampa_non_riuscita(): void
    {
        Notification::fake();
        $ids = $this->popolaSoci(StampaMassivaTessereService::TESSERE_PER_BLOCCO + 20);
        $this->creaTessere($ids);
        $tessere = Tessera::query()->withoutGlobalScopes()->orderBy('numero_tessera')->pluck('id')->all();

        // La pulizia dei temporanei cancella il lotto prima che la coda lo smaltisca
        // (per esempio con il cron di queue:work fermo per più di un giorno)
        Queue::before(function (JobProcessing $evento): void {
            $this->cancellaLottoDelJob($evento);
        });

        app(StampaMassivaInCoda::class)->avvia($this->associazione, $this->admin, $tessere);

        Notification::assertSentToTimes($this->admin, StampaMassivaTesserePronta::class, 1);
        Notification::assertSentTo($this->admin, StampaMassivaTesserePronta::class, fn (StampaMassivaTesserePronta $notifica) => $notifica->url === null);
    }

    public function test_se_il_lotto_sparisce_prima_dello_zip_arriva_l_avviso_di_stampa_non_riuscita(): void
    {
        Notification::fake();
        $ids = $this->popolaSoci(20);
        $this->creaTessere($ids);
        $tessere = Tessera::query()->withoutGlobalScopes()->pluck('id')->all();

        Queue::before(function (JobProcessing $evento): void {
            if ($evento->job->resolveName() === CompletaStampaMassivaTessere::class) {
                $this->cancellaLottoDelJob($evento);
            }
        });

        app(StampaMassivaInCoda::class)->avvia($this->associazione, $this->admin, $tessere);

        Notification::assertSentToTimes($this->admin, StampaMassivaTesserePronta::class, 1);
        Notification::assertSentTo($this->admin, StampaMassivaTesserePronta::class, fn (StampaMassivaTesserePronta $notifica) => $notifica->url === null);
    }

    public function test_un_blocco_in_coda_resta_entro_la_memoria_di_un_blocco(): void
    {
        $ids = $this->popolaSoci(StampaMassivaTessereService::TESSERE_PER_BLOCCO);
        $this->creaTessere($ids);
        $tessere = Tessera::query()->withoutGlobalScopes()->pluck('id')->all();
        $percorso = tempnam(sys_get_temp_dir(), 'blocco');

        gc_collect_cycles();
        $base = memory_get_usage(true);
        memory_reset_peak_usage();
        $limitePrecedente = ini_set('memory_limit', (string) ($base + 128 * 1024 * 1024));

        try {
            app(StampaMassivaTessereService::class)->renderizzaBlocco($this->associazione, $tessere, $percorso);
            $incremento = memory_get_peak_usage(true) - $base;
        } finally {
            ini_set('memory_limit', (string) $limitePrecedente);
        }

        $this->assertStringStartsWith('%PDF', (string) file_get_contents($percorso));
        $this->assertLessThan(64 * 1024 * 1024, $incremento, 'Picco di un blocco della stampa in coda');
        unlink($percorso);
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
