<?php

namespace Tests\Feature\Admin;

use App\Models\UpdateLog;
use App\Services\Update\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use ZipArchive;

/**
 * Flusso completo dell'updater (come quello di Pinakes) su una radice finta
 * in una cartella temporanea: copia, preserve, orfani, versione, rollback,
 * lock, manutenzione. Backup DB e comandi post-installazione sono sostituiti
 * da un doppio di prova.
 */
class UpdateServiceFlussoTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $pacchetto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/updater_root_'.uniqid();
        $this->creaAppFinta($this->root, '0.1.0');
        $this->pacchetto = sys_get_temp_dir().'/updater_pacchetto_'.uniqid().'.zip';
        $this->creaPacchetto($this->pacchetto, '0.2.0');
        config(['update.min_free_bytes' => 1024]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        @unlink($this->pacchetto);
        parent::tearDown();
    }

    public function test_aggiornamento_da_pacchetto_copia_preserva_e_pulisce(): void
    {
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertSame('0.2.0', $esito['versione']);
        $this->assertSame('0.2.0', trim((string) file_get_contents($this->root.'/VERSION')));

        // File nuovi e aggiornati
        $this->assertFileExists($this->root.'/app/nuovo.php');
        $this->assertSame('v2', file_get_contents($this->root.'/app/comune.php'));
        $this->assertFileExists($this->root.'/vendor/nuovo/lib.php');
        // Orfani rimossi nelle cartelle di codice
        $this->assertFileDoesNotExist($this->root.'/app/vecchio.php');
        $this->assertFileDoesNotExist($this->root.'/vendor/dismesso/lib.php');
        // Preservati: .env, storage, upload
        $this->assertSame('APP_KEY=mia', file_get_contents($this->root.'/.env'));
        $this->assertSame('dati', file_get_contents($this->root.'/storage/app/dati.txt'));
        $this->assertSame('foto', file_get_contents($this->root.'/public/uploads/foto.jpg'));
        // Nei percorsi preservati i file nuovi del pacchetto arrivano (es. un
        // .htaccess di protezione), quelli esistenti non vengono toccati
        $this->assertFileExists($this->root.'/storage/.htaccess-del-pacchetto');
        $this->assertSame('dati', file_get_contents($this->root.'/storage/app/dati.txt'));
        // Manutenzione tolta, lock libero, area di lavoro pulita
        $this->assertFileDoesNotExist($this->root.'/storage/framework/down');
        $this->assertFalse($updater->inCorso());
        $this->assertSame([], File::directories($this->root.'/storage/app/updates'));

        $this->assertDatabaseHas('update_logs', ['from_version' => '0.1.0', 'to_version' => '0.2.0', 'stato' => 'completato', 'backup_path' => 'finto']);
        $this->assertSame(1, $updater->postInstallazioneEseguita);
    }

    public function test_i_plugin_installati_restano_e_si_riprovano_a_manutenzione_finita(): void
    {
        File::ensureDirectoryExists($this->root.'/plugins/mio/src');
        File::put($this->root.'/plugins/mio/src/PluginProvider.php', 'del plugin');
        File::put($this->root.'/plugins/.htaccess', 'mio');
        $z = new ZipArchive;
        $z->open($this->pacchetto);
        $z->addFromString('gestionale-associazioni/plugins/.htaccess', 'del pacchetto');
        $z->close();
        // Al posto di artisan: scrive con che comando è partito, se il sito era ancora fermo e se l'aggiornamento era ancora aperto
        File::put($this->root.'/storage/app/plugin.json', '{}');
        $artisan = '<?php file_put_contents(__DIR__."/storage/app/partito.txt", $argv[1].(is_file(__DIR__."/storage/framework/down") ? " in manutenzione" : "").(glob(__DIR__."/storage/app/updates/filebackup_*") ? " con la copia dei file" : ""));';
        $z->open($this->pacchetto);
        $z->addFromString('gestionale-associazioni/artisan', $artisan);
        $z->close();

        $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertSame('del plugin', File::get($this->root.'/plugins/mio/src/PluginProvider.php'));
        $this->assertSame('mio', File::get($this->root.'/plugins/.htaccess'));
        $this->assertSame('plugin:verifica', File::get($this->root.'/storage/app/partito.txt'));
    }

    public function test_se_la_verifica_dei_plugin_fallisce_l_aggiornamento_resta_valido(): void
    {
        File::put($this->root.'/storage/app/plugin.json', '{}');
        $z = new ZipArchive;
        $z->open($this->pacchetto);
        $z->addFromString('gestionale-associazioni/artisan', '<?php exit(1);');
        $z->close();

        $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertDatabaseHas('update_logs', ['to_version' => '0.2.0', 'stato' => 'completato']);
    }

    public function test_se_l_aggiornamento_torna_indietro_i_plugin_restano(): void
    {
        File::ensureDirectoryExists($this->root.'/plugins/mio');
        File::put($this->root.'/plugins/mio/plugin.json', 'del plugin');
        $z = new ZipArchive;
        $z->open($this->pacchetto);
        $z->addFromString('gestionale-associazioni/plugins/.htaccess', 'del pacchetto');
        $z->close();
        $updater = new UpdateServiceDiProva($this->root);
        $updater->fallisciPostInstallazione = true;

        $this->assertFalse($updater->applicaAggiornamento('0.0.0', null, $this->pacchetto)['success']);

        $this->assertDatabaseHas('update_logs', ['stato' => 'rollback']);
        $this->assertSame('del plugin', File::get($this->root.'/plugins/mio/plugin.json'));
    }

    public function test_file_dismessi_via_solo_se_identici_a_quelli_distribuiti(): void
    {
        File::ensureDirectoryExists($this->root.'/public');
        file_put_contents($this->root.'/public/robots.txt', "User-agent: *\nDisallow:\n");
        file_put_contents($this->root.'/public/altro.txt', 'personale');
        config(['update.obsolete_files' => [
            'public/robots.txt' => [hash('sha256', "User-agent: *\nDisallow:\n")],
            'public/altro.txt' => [hash('sha256', 'distribuito')],
        ]]);

        $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertFileDoesNotExist($this->root.'/public/robots.txt');
        $this->assertSame('personale', file_get_contents($this->root.'/public/altro.txt'));
    }

    public function test_versione_richiesta_diversa_da_quella_del_pacchetto_scaricato_viene_rifiutata_prima_di_copiare(): void
    {
        config(['update.github.owner' => 'o', 'update.github.repo' => 'gestionale-associazioni', 'update.github.token' => null]);
        $byte = (string) file_get_contents($this->pacchetto);
        Http::fake([
            'api.github.com/repos/o/gestionale-associazioni/releases/tags/v0.3.0' => Http::response(['tag_name' => 'v0.3.0', 'assets' => [
                ['name' => 'gestionale-associazioni-v0.3.0.zip', 'browser_download_url' => 'https://github.com/o/p.zip', 'digest' => 'sha256:'.hash('sha256', $byte), 'size' => strlen($byte)],
            ]]),
            'github.com/*' => Http::response($byte, 200),
        ]);
        $updater = new UpdateServiceDiProva($this->root);

        // La release dice 0.3.0 ma il pacchetto dentro dichiara 0.2.0
        $esito = $updater->applicaAggiornamento('0.3.0');

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('dichiara la versione 0.2.0', (string) $esito['error']);
        $this->assertFileExists($this->root.'/app/vecchio.php');
        $this->assertSame('0.1.0', trim((string) file_get_contents($this->root.'/VERSION')));
        $this->assertDatabaseHas('update_logs', ['stato' => 'fallito']);
    }

    public function test_pacchetto_senza_i_file_essenziali_viene_rifiutato(): void
    {
        $zip = sys_get_temp_dir().'/updater_rotto_'.uniqid().'.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE);
        $z->addFromString('gestionale-associazioni/VERSION', "0.2.0\n");
        $z->addFromString('gestionale-associazioni/app/x.php', '<?php');
        $z->close();

        try {
            $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $zip);
            $this->assertFalse($esito['success']);
            $this->assertStringContainsString('Pacchetto non valido', (string) $esito['error']);
            $this->assertFileExists($this->root.'/app/vecchio.php');
        } finally {
            @unlink($zip);
        }
    }

    public function test_zip_con_percorsi_fuori_dalla_radice_viene_rifiutato(): void
    {
        $zip = sys_get_temp_dir().'/updater_slip_'.uniqid().'.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE);
        $z->addFromString('../fuori.php', '<?php');
        $z->close();

        try {
            $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $zip);
            $this->assertFalse($esito['success']);
            $this->assertStringContainsString('Percorso non valido', (string) $esito['error']);
        } finally {
            @unlink($zip);
        }
    }

    public function test_errore_dopo_la_copia_ripristina_i_file_e_segna_rollback(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $updater->fallisciPostInstallazione = true;

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('migrate fallita', (string) $esito['error']);
        // Com'era prima
        $this->assertSame('0.1.0', trim((string) file_get_contents($this->root.'/VERSION')));
        $this->assertFileExists($this->root.'/app/vecchio.php');
        $this->assertFileDoesNotExist($this->root.'/app/nuovo.php');
        $this->assertSame('v1', file_get_contents($this->root.'/app/comune.php'));
        $this->assertFileExists($this->root.'/vendor/dismesso/lib.php');
        $this->assertFileDoesNotExist($this->root.'/vendor/nuovo/lib.php');
        $this->assertSame('dati', file_get_contents($this->root.'/storage/app/dati.txt'));
        $this->assertFileDoesNotExist($this->root.'/storage/framework/down');
        $this->assertDatabaseHas('update_logs', ['stato' => 'rollback']);
        $this->assertFalse($updater->inCorso());
    }

    public function test_opcache_svuotata_dopo_la_copia_e_prima_della_post_installazione(): void
    {
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertSame(['copia', 'opcache', 'post'], $updater->sequenza);
        // Il ripiego con opcache_invalidate riceve i .php copiati nella radice
        $file = $updater->fileOpcache[0];
        $this->assertContains($this->root.'/app/nuovo.php', $file);
        $this->assertContains($this->root.'/vendor/nuovo/lib.php', $file);
        $this->assertNotContains($this->root.'/VERSION', $file);
        $this->assertNotContains($this->root.'/storage/app/dati.txt', $file);
    }

    public function test_opcache_svuotata_di_nuovo_dopo_il_rollback(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $updater->fallisciPostInstallazione = true;

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertFalse($esito['success']);
        $this->assertSame(['copia', 'opcache', 'post', 'ripristino', 'opcache'], $updater->sequenza);
        $this->assertSame($updater->fileOpcache[0], $updater->fileOpcache[1]);
    }

    public function test_svuota_opcache_reale_non_lancia_eccezioni_e_registra_l_esito(): void
    {
        Log::spy();
        $metodo = new \ReflectionMethod(UpdateService::class, 'svuotaOpcache');

        // In CLI OPcache di norma è spenta (opcache.enable_cli=0): nessuna
        // eccezione, esito nel log con la nota sulla cache del web server
        $esito = $metodo->invoke(new UpdateService($this->root), [$this->root.'/app/comune.php', $this->root.'/non-esiste.php']);

        $this->assertIsString($esito);
        $this->assertStringContainsString('OPcache', $esito);
        $this->assertStringContainsString('riga di comando', $esito, 'In CLI la cache di PHP-FPM non viene toccata: va detto');
        Log::shouldHaveReceived('info')->once()->with(\Mockery::on(fn ($m): bool => is_string($m) && str_contains($m, 'OPcache') && str_contains($m, 'riga di comando')));
    }

    public function test_post_installazione_allinea_lo_schema_subito_dopo_migrate(): void
    {
        $updater = new UpdateServiceComandiRegistrati($this->root);

        (new \ReflectionMethod(UpdateService::class, 'postInstallazione'))->invoke($updater);

        $comandi = array_map(fn (array $a): string => implode(' ', $a), $updater->comandi);
        $migrate = array_search('migrate --force --no-interaction', $comandi, true);
        $this->assertNotFalse($migrate);
        $this->assertSame('app:allinea-schema', $comandi[$migrate + 1] ?? null);
        $this->assertSame('optimize:clear', $comandi[0]);
        // Template email intatti portati ai nuovi predefiniti, dopo le migration
        $this->assertGreaterThan($migrate, array_search('app:sincronizza-template-email', $comandi, true));
    }

    public function test_allineamento_fallito_non_annulla_l_aggiornamento(): void
    {
        $updater = new UpdateServiceComandiRegistrati($this->root);
        $updater->fallisce = 'app:allinea-schema';

        (new \ReflectionMethod(UpdateService::class, 'postInstallazione'))->invoke($updater);

        $this->assertContains(['app:aggiorna-permessi'], $updater->comandi, 'Dopo l\'allineamento fallito si prosegue');
    }

    public function test_rollback_fallito_lascia_il_sito_in_manutenzione_e_indica_il_backup(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $updater->fallisciPostInstallazione = true;
        $updater->fallisciRipristino = true;

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('ripristino dei file è fallito', (string) $esito['error']);
        $this->assertStringContainsString('filebackup_', (string) $esito['error']);
        $this->assertFileExists($this->root.'/storage/framework/down', 'Con file misti il sito non deve tornare online');
        $this->assertDatabaseHas('update_logs', ['stato' => 'fallito']);
        // Il backup dei file resta sul disco per il ripristino manuale
        $this->assertNotEmpty(glob($this->root.'/storage/app/updates/filebackup_*'));
    }

    public function test_pacchetto_locale_con_versione_piu_vecchia_viene_rifiutato(): void
    {
        File::put($this->root.'/VERSION', "0.5.0\n");
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto); // dichiara 0.2.0

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('non si torna indietro', (string) $esito['error']);
        $this->assertFileExists($this->root.'/app/vecchio.php');
        $this->assertSame('0.5.0', trim((string) file_get_contents($this->root.'/VERSION')));
    }

    public function test_release_github_con_versione_piu_vecchia_viene_rifiutata_prima_di_scaricare(): void
    {
        config(['update.github.owner' => 'o', 'update.github.repo' => 'gestionale-associazioni', 'update.github.token' => null]);
        Http::fake();
        File::put($this->root.'/VERSION', "0.5.0\n");
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('v0.2.0');

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('non si torna indietro', (string) $esito['error']);
        Http::assertNothingSent();
        $this->assertSame('0.5.0', trim((string) file_get_contents($this->root.'/VERSION')));
        $this->assertFileExists($this->root.'/app/vecchio.php');
        $this->assertDatabaseHas('update_logs', ['from_version' => '0.5.0', 'to_version' => '0.2.0', 'stato' => 'fallito']);
        $this->assertFalse($updater->inCorso());
    }

    public function test_pacchetto_con_collegamento_simbolico_viene_rifiutato(): void
    {
        $zip = sys_get_temp_dir().'/updater_link_'.uniqid().'.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE);
        $p = 'gestionale-associazioni/';
        foreach (['VERSION' => "0.2.0\n", 'artisan' => '<?php', 'bootstrap/app.php' => '<?php', 'public/index.php' => '<?php', 'vendor/autoload.php' => '<?php'] as $nome => $contenuto) {
            $z->addFromString($p.$nome, $contenuto);
        }
        // Voce dichiarata come symlink (S_IFLNK negli attributi esterni UNIX)
        // che punta fuori dal pacchetto
        $z->addFromString($p.'storage/app/link', '../../../../.env');
        $z->setExternalAttributesIndex((int) $z->locateName($p.'storage/app/link'), ZipArchive::OPSYS_UNIX, (0120777 << 16));
        $z->close();

        try {
            $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $zip);
            $this->assertFalse($esito['success']);
            $this->assertStringContainsString('collegamento simbolico', (string) $esito['error']);
            $this->assertStringContainsString('storage/app/link', (string) $esito['error']);
            $this->assertFileExists($this->root.'/app/vecchio.php');
            $this->assertSame('0.1.0', trim((string) file_get_contents($this->root.'/VERSION')));
            $this->assertSame([], File::directories($this->root.'/storage/app/updates'), 'Nessuna estrazione lasciata sul disco');
        } finally {
            @unlink($zip);
        }
    }

    public function test_la_scansione_dopo_l_estrazione_trova_un_collegamento_simbolico_reale(): void
    {
        $dir = sys_get_temp_dir().'/updater_scan_'.uniqid();
        File::ensureDirectoryExists($dir.'/pacchetto/vendor/lib');
        File::put($dir.'/pacchetto/vendor/lib/a.php', '<?php');
        File::put($dir.'/fuori.txt', 'segreto');

        try {
            $updater = new UpdateServiceDiProva($this->root);
            $this->assertNull($updater->primoLinkSimbolico($dir.'/pacchetto'));

            symlink($dir.'/fuori.txt', $dir.'/pacchetto/vendor/lib/link.txt');
            $this->assertSame('vendor/lib/link.txt', $updater->primoLinkSimbolico($dir.'/pacchetto'));
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_nome_file_con_due_punti_consecutivi_e_ammesso_ma_il_segmento_padre_no(): void
    {
        // "..": solo come segmento di percorso è pericoloso; dentro un nome di file è legittimo
        $zip = sys_get_temp_dir().'/updater_punti_'.uniqid().'.zip';
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE);
        $p = 'gestionale-associazioni/';
        foreach (['VERSION' => "0.2.0\n", 'artisan' => '<?php', 'bootstrap/app.php' => '<?php', 'public/index.php' => '<?php', 'vendor/autoload.php' => '<?php', 'vendor/lib/file..js' => '//'] as $nome => $contenuto) {
            $z->addFromString($p.$nome, $contenuto);
        }
        $z->close();

        try {
            $esito = (new UpdateServiceDiProva($this->root))->applicaAggiornamento('0.0.0', null, $zip);
            $this->assertTrue($esito['success'], (string) $esito['error']);
            $this->assertFileExists($this->root.'/vendor/lib/file..js');
        } finally {
            @unlink($zip);
        }
    }

    public function test_lock_impedisce_due_aggiornamenti_insieme(): void
    {
        File::ensureDirectoryExists($this->root.'/storage/framework');
        $h = fopen($this->root.'/storage/framework/aggiornamento.lock', 'c');
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB));

        $updater = new UpdateServiceDiProva($this->root);
        $this->assertTrue($updater->inCorso());
        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        flock($h, LOCK_UN);
        fclose($h);

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('già in corso', (string) $esito['error']);
        $this->assertSame(0, UpdateLog::query()->count());
    }

    public function test_durante_l_aggiornamento_il_file_di_manutenzione_e_leggibile_da_laravel(): void
    {
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        // FileBasedMaintenanceMode::data() fa json_decode(..., true) con tipo
        // di ritorno array: un numero (il vecchio marcatore time()) dava 500
        // a ogni richiesta invece della pagina di manutenzione
        $dati = json_decode((string) $updater->manutenzioneDuranteIlPost, true);
        $this->assertIsArray($dati);
        $this->assertSame(503, $dati['status']);
        $this->assertSame(60, $dati['retry']);
        $this->assertFileDoesNotExist($this->root.'/storage/framework/down');
    }

    public function test_il_marcatore_illeggibile_di_un_vecchio_update_interrotto_viene_riscritto(): void
    {
        // Il vecchio updater scriveva time() nel file: artisan down, trovando
        // il sito già giù, non lo riscrive e Laravel risponderebbe 500
        $marker = $this->root.'/storage/framework/down';
        File::ensureDirectoryExists(dirname($marker));
        File::put($marker, '1762380000');
        $updater = new UpdateServiceDiProva($this->root);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertTrue($esito['success'], (string) $esito['error']);
        $this->assertIsArray(json_decode((string) $updater->manutenzioneDuranteIlPost, true));
        $this->assertFileDoesNotExist($marker);
    }

    public function test_manutenzione_scaduta_viene_riconosciuta_e_sbloccata(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $marker = $this->root.'/storage/framework/down';
        File::ensureDirectoryExists(dirname($marker));
        File::put($marker, '1');
        $this->assertFalse($updater->manutenzioneScaduta(), 'Appena accesa non è scaduta');

        touch($marker, time() - 3600);
        $this->assertTrue($updater->manutenzioneScaduta());
        $this->assertTrue($updater->sbloccaManutenzione());
        $this->assertFileDoesNotExist($marker);
        $this->assertFalse($updater->sbloccaManutenzione());
    }

    public function test_requisiti_segnalano_cartella_non_scrivibile(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $this->assertTrue($updater->requisiti()['ok']);

        chmod($this->root.'/vendor', 0555);
        try {
            $req = $updater->requisiti();
            $this->assertFalse($req['ok']);
            $riga = collect($req['righe'])->firstWhere('nome', 'Cartella vendor/');
            $this->assertFalse($riga['ok']);
        } finally {
            chmod($this->root.'/vendor', 0755);
        }
    }

    public function test_senza_php_cli_il_preflight_si_ferma_prima_di_backup_e_copia(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $updater->senzaPhpCli = true;

        $riga = collect($updater->requisiti()['righe'])->firstWhere('nome', 'PHP da riga di comando');
        $this->assertFalse($riga['ok']);
        $this->assertStringContainsString('UPDATE_PHP_BINARY', $riga['attuale']);

        $esito = $updater->applicaAggiornamento('0.0.0', null, $this->pacchetto);

        $this->assertFalse($esito['success']);
        $this->assertStringContainsString('PHP da riga di comando', (string) $esito['error']);
        $this->assertFalse($updater->backupDatabaseEseguito);
        $this->assertSame('0.1.0', trim((string) file_get_contents($this->root.'/VERSION')));
        $this->assertFileExists($this->root.'/app/vecchio.php');
    }

    public function test_la_prova_a_secco_non_segnala_nulla_quando_tutto_e_scrivibile(): void
    {
        $updater = new UpdateServiceDiProva($this->root);
        $estratto = $this->root.'/storage/app/updates/estratto';
        $z = new ZipArchive;
        $z->open($this->pacchetto);
        $z->extractTo($estratto);
        $z->close();

        $this->assertSame([], $updater->destinazioniNonScrivibili($estratto.'/gestionale-associazioni'));
    }

    // ------------------------------------------------------------------

    private function creaAppFinta(string $root, string $versione): void
    {
        foreach (['app', 'bootstrap/cache', 'public/uploads', 'vendor/dismesso', 'storage/app', 'storage/framework', 'config'] as $d) {
            File::ensureDirectoryExists($root.'/'.$d);
        }
        File::put($root.'/VERSION', $versione."\n");
        File::put($root.'/artisan', '<?php');
        File::put($root.'/bootstrap/app.php', '<?php');
        File::put($root.'/public/index.php', '<?php');
        File::put($root.'/vendor/autoload.php', '<?php');
        File::put($root.'/vendor/dismesso/lib.php', '<?php');
        File::put($root.'/app/vecchio.php', '<?php');
        File::put($root.'/app/comune.php', 'v1');
        File::put($root.'/.env', 'APP_KEY=mia');
        File::put($root.'/storage/app/dati.txt', 'dati');
        File::put($root.'/public/uploads/foto.jpg', 'foto');
        File::put($root.'/public/storage', 'link');
    }

    private function creaPacchetto(string $zip, string $versione): void
    {
        $z = new ZipArchive;
        $z->open($zip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $p = 'gestionale-associazioni/';
        $z->addFromString($p.'VERSION', $versione."\n");
        $z->addFromString($p.'artisan', '<?php');
        $z->addFromString($p.'bootstrap/app.php', '<?php');
        $z->addFromString($p.'public/index.php', '<?php');
        $z->addFromString($p.'public/uploads/altro.jpg', 'non deve sovrascrivere');
        $z->addFromString($p.'vendor/autoload.php', '<?php');
        $z->addFromString($p.'vendor/nuovo/lib.php', '<?php');
        $z->addFromString($p.'app/nuovo.php', '<?php');
        $z->addFromString($p.'app/comune.php', 'v2');
        $z->addFromString($p.'.env.example', 'APP_KEY=');
        $z->addFromString($p.'storage/.htaccess-del-pacchetto', 'deny');
        $z->addFromString($p.'storage/app/dati.txt', 'sovrascritto');
        $z->close();
    }
}

/** Doppio di prova: niente backup spatie né comandi artisan sull'app vera. */
class UpdateServiceDiProva extends UpdateService
{
    public bool $fallisciPostInstallazione = false;

    public bool $fallisciRipristino = false;

    /** Simula PHP-FPM senza un eseguibile CLI rintracciabile (#85). */
    public bool $senzaPhpCli = false;

    public bool $backupDatabaseEseguito = false;

    protected function binarioPhpCli(): ?string
    {
        return $this->senzaPhpCli ? null : parent::binarioPhpCli();
    }

    public int $postInstallazioneEseguita = 0;

    /** @var list<string> ordine di copia, svuotamento OPcache, post-installazione e ripristino */
    public array $sequenza = [];

    /** @var list<list<string>> file passati a ogni svuotaOpcache() */
    public array $fileOpcache = [];

    /** Contenuto del file di manutenzione mentre girano migration e comandi. */
    public ?string $manutenzioneDuranteIlPost = null;

    protected function backupDatabase(): string
    {
        $this->backupDatabaseEseguito = true;

        return 'finto';
    }

    protected function postInstallazione(): void
    {
        $this->sequenza[] = 'post';
        if ($this->fallisciPostInstallazione) {
            throw new \RuntimeException('migrate fallita');
        }
        $this->postInstallazioneEseguita++;
        $this->manutenzioneDuranteIlPost = @file_get_contents($this->rootDiProva().'/storage/framework/down') ?: null;
    }

    private function rootDiProva(): string
    {
        return \Closure::bind(fn (): string => $this->root, $this, UpdateService::class)();
    }

    protected function svuotaOpcache(array $file = []): string
    {
        // La copia è avvenuta se app/nuovo.php è già nella radice
        if ($this->sequenza === []) {
            $this->sequenza[] = is_file($this->rootDiProva().'/app/nuovo.php') ? 'copia' : 'senza-copia';
        }
        $this->sequenza[] = 'opcache';
        $this->fileOpcache[] = $file;

        return 'finto';
    }

    protected function ripristinaFile(string $backupDir): void
    {
        $this->sequenza[] = 'ripristino';
        if ($this->fallisciRipristino) {
            throw new \RuntimeException('disco pieno durante il ripristino');
        }
        parent::ripristinaFile($backupDir);
    }
}

/** Doppio di prova: registra i comandi artisan della post-installazione invece di eseguirli. */
class UpdateServiceComandiRegistrati extends UpdateService
{
    /** @var list<list<string>> */
    public array $comandi = [];

    public ?string $fallisce = null;

    protected function artisanSeparato(array $argomenti): void
    {
        $this->comandi[] = $argomenti;
        if ($this->fallisce === ($argomenti[0] ?? null)) {
            throw new \RuntimeException('php artisan '.implode(' ', $argomenti).' fallito');
        }
    }
}
