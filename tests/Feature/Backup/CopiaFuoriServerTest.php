<?php

namespace Tests\Feature\Backup;

use App\Models\Associazione;
use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Models\Utente;
use App\Services\Backup\FuoriServer\ApriSpazio;
use App\Services\Backup\FuoriServer\SpazioEsterno;
use App\Services\Backup\FuoriServer\SpazioFlysystem;
use App\Services\Backup\FuoriServer\SpazioSftp;
use AsyncAws\S3\S3Client;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use League\Flysystem\Ftp\FtpAdapter;
use Mockery\MockInterface;
use phpseclib4\Net\SFTP;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Backup\Events\BackupWasSuccessful;
use Tests\TestCase;
use ZipArchive;

/** Copia dei backup su uno spazio esterno, con un disco finto al posto del server. */
class CopiaFuoriServerTest extends TestCase
{
    use RefreshDatabase;

    private const MODULO = ['tipo' => 'sftp', 'host' => 'sftp.example.com', 'utente' => 'gestionale', 'segreto' => 'pass-dello-spazio', 'cartella' => 'copie', 'copie' => 2, 'password' => 'Password-di-prova-1', 'codice' => '123456'];

    private Utente $super;

    private Filesystem $fuori;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->fuori = Storage::fake('fuori');
        config(['backup.backup.name' => 'Prova', 'backup.backup.password' => 'segreta', 'installer.lock_file' => sys_get_temp_dir().'/non-installato-'.uniqid()]);
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturn(true));
        $this->super = Utente::factory()->superAdmin()->create(['password_hash' => 'Password-di-prova-1']);
        $this->super->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
    }

    /** Al posto del server vero risponde un disco finto. */
    private function collega(?SpazioEsterno $spazio = null, string $chiave = 'QUJD'): void
    {
        $this->mock(ApriSpazio::class, function (MockInterface $m) use ($spazio, $chiave): void {
            $m->shouldReceive('chiaveHost')->andReturn($chiave);
            $m->shouldReceive('apri')->andReturnUsing(fn (SpazioBackup $s): SpazioEsterno => $spazio ?? new SpazioFlysystem(Storage::disk('fuori')->getDriver(), $s->cartella()));
        });
    }

    private function acceso(int $copie = 2): SpazioBackup
    {
        return SpazioBackup::query()->create(['tipo' => 's3', 'copie' => $copie, 'attivo' => true, 'dati' => [
            'host' => 's3.example.com', 'porta' => 443, 'utente' => 'chiave', 'password' => 'segreto-s3', 'cartella' => '', 'tls' => true, 'bucket' => 'copie', 'regione' => 'eu',
        ]]);
    }

    private function archivio(string $nome, bool $cifrato = true): void
    {
        Storage::disk('local')->makeDirectory('Prova');
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path('Prova/'.$nome), ZipArchive::CREATE);
        $zip->addFromString('documento.txt', 'contenuto');
        if ($cifrato) {
            $zip->setEncryptionName('documento.txt', ZipArchive::EM_AES_256, 'segreta');
        }
        $zip->close();
        event(new BackupWasSuccessful('local', 'Prova'));
    }

    /** Un server che accetta il collegamento ma perde i dati. */
    private function spazioRotto(): SpazioEsterno
    {
        return new class implements SpazioEsterno
        {
            /** @var array<string, int> */
            public array $file = [];

            public function scrivi(string $nome, $flusso): void
            {
                $this->file[$nome] = 1;
            }

            public function elenco(): array
            {
                return $this->file;
            }

            public function elimina(string $nome): void
            {
                unset($this->file[$nome]);
            }
        };
    }

    public function test_dai_dati_alla_copia_con_impronta_confermata(): void
    {
        $this->collega();
        $this->actingAs($this->super);

        $this->put(route('backup.fuori.update'), self::MODULO)->assertSessionHasNoErrors()->assertSessionHas('success');
        $spazio = SpazioBackup::query()->sole();
        $this->assertFalse($spazio->attivo);
        $this->assertSame(22, $spazio->dati['porta']);
        $this->assertStringNotContainsString('pass-dello-spazio', (string) DB::table('spazi_backup')->value('dati'));

        // La prima prova non manda la password: mostra l'impronta
        $this->post(route('backup.fuori.prova'))->assertSessionHas('warning');
        $impronta = 'SHA256:'.rtrim(base64_encode(hash('sha256', 'ABC', true)), '=');
        $this->get(route('backup.index'))->assertOk()->assertSee($impronta)->assertDontSee('pass-dello-spazio');
        $this->assertFalse($spazio->refresh()->attivo);

        $this->post(route('backup.fuori.impronta'), ['impronta' => $impronta])->assertSessionHas('success');
        $this->post(route('backup.fuori.prova'))->assertSessionHas('success');
        $this->assertTrue($spazio->refresh()->attivo);
        $this->assertSame([], $this->fuori->allFiles(), 'Il file di prova si toglie');

        $this->archivio('2027-01-01-02-00-00.zip');
        $this->assertSame([], $this->fuori->allFiles(), 'Il backup non aspetta la copia');
        $this->get(route('backup.index'))->assertSee('Copia fuori dal server in attesa');
        Artisan::call('backup:copia-fuori');

        $this->assertSame(['copie/gestionale-'.substr($spazio->id, 0, 8).'/2027-01-01-02-00-00.zip'], $this->fuori->allFiles());
        $this->assertSame(Storage::disk('local')->get('Prova/2027-01-01-02-00-00.zip'), $this->fuori->get($this->fuori->allFiles()[0]));
        $this->get(route('backup.index'))->assertSee('Copiato fuori dal server');
    }

    public function test_impronta_sbagliata_o_cambiata(): void
    {
        $this->collega();
        $this->actingAs($this->super)->put(route('backup.fuori.update'), self::MODULO);
        $this->post(route('backup.fuori.impronta'), ['impronta' => 'SHA256:altra'])->assertSessionHas('error');
        $this->post(route('backup.fuori.prova'));
        $this->post(route('backup.fuori.impronta'), ['impronta' => 'SHA256:altra'])->assertSessionHas('error');
        $spazio = SpazioBackup::query()->sole();
        $this->assertNull($spazio->chiave_host);

        $spazio->update(['chiave_host' => 'VECCHIA']);
        $this->post(route('backup.fuori.prova'))->assertSessionHas('warning', fn (string $testo): bool => str_contains($testo, 'diversa da quella confermata'));
        $this->assertFalse($spazio->refresh()->attivo);
        $this->assertSame('VECCHIA', $spazio->chiave_host);
    }

    public function test_senza_password_degli_archivi_non_si_accende_e_non_si_copia(): void
    {
        $this->collega();
        $spazio = $this->acceso();
        $this->archivio('2027-01-01-02-00-00.zip');
        config(['backup.backup.password' => null]);

        Artisan::call('backup:copia-fuori');
        $this->assertSame([], $this->fuori->allFiles());
        $this->assertStringContainsString('password degli archivi', (string) EsecuzioneBackup::query()->sole()->copia_errore);

        $spazio->update(['attivo' => false]);
        $this->actingAs($this->super)->post(route('backup.fuori.prova'))->assertSessionHas('error');
        $this->assertFalse($spazio->refresh()->attivo);
        $this->get(route('backup.index'))->assertSee('fuori dal server vanno solo backup cifrati')->assertDontSee('id="host"', false);
    }

    public function test_un_archivio_non_cifrato_non_esce(): void
    {
        $this->collega();
        $this->acceso();
        $this->archivio('2027-01-01-02-00-00.zip', cifrato: false);

        Artisan::call('backup:copia-fuori');

        $this->assertSame([], $this->fuori->allFiles());
        $this->assertStringContainsString('non è cifrato', (string) EsecuzioneBackup::query()->sole()->copia_errore);
    }

    public function test_se_la_copia_non_riesce_il_backup_resta_e_si_puo_riprovare(): void
    {
        $rotto = $this->spazioRotto();
        $this->collega($rotto);
        $this->acceso();
        $this->archivio('2027-01-01-02-00-00.zip');

        Artisan::call('backup:copia-fuori');
        $riga = EsecuzioneBackup::query()->sole();
        $this->assertSame(EsecuzioneBackup::IN_CODA, $riga->copia_stato);
        $this->assertSame([], $rotto->elenco(), 'Mezza copia non resta fuori');
        Artisan::call('backup:copia-fuori');
        Artisan::call('backup:copia-fuori');

        $riga->refresh();
        $this->assertSame([EsecuzioneBackup::RIUSCITO, EsecuzioneBackup::FALLITO], [$riga->stato, $riga->copia_stato]);
        Storage::disk('local')->assertExists('Prova/2027-01-01-02-00-00.zip');
        $this->actingAs($this->super)->get(route('backup.index'))->assertSee('non è arrivata intera')->assertSee('Riprova la copia');
        $this->get(route('dashboard'))->assertOk()->assertSee('non è stato copiato fuori dal server');

        // A copia spenta l'avviso non serve più
        SpazioBackup::query()->sole()->update(['attivo' => false]);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('non è stato copiato fuori dal server');
        SpazioBackup::query()->sole()->update(['attivo' => true]);

        $this->collega();
        $this->post(route('backup.fuori.riprova', $riga))->assertSessionHas('success');
        Artisan::call('backup:copia-fuori');
        $this->assertSame(EsecuzioneBackup::RIUSCITO, $riga->refresh()->copia_stato);
        $this->assertCount(1, $this->fuori->allFiles());
    }

    public function test_un_lavoro_fermato_dal_server_non_riparte_all_infinito(): void
    {
        $this->collega();
        $this->acceso();
        $this->archivio('2027-01-01-02-00-00.zip');
        $riga = EsecuzioneBackup::query()->sole();
        $riga->update(['copia_tentativi' => 3]);

        Artisan::call('backup:copia-fuori');

        $this->assertSame(EsecuzioneBackup::FALLITO, $riga->refresh()->copia_stato);
        $this->assertSame([], $this->fuori->allFiles());
    }

    public function test_tiene_solo_le_ultime_copie_e_non_tocca_altri_file(): void
    {
        $this->collega();
        $cartella = $this->acceso(2)->cartella();
        foreach (['2026-12-01-02-00-00.zip', '2026-12-02-02-00-00.zip', '2026-12-03-02-00-00-solo-database.zip', 'foto.zip'] as $nome) {
            $this->fuori->put($cartella.'/'.$nome, 'x');
        }
        $this->fuori->put('gestionale-altra/2026-12-01-02-00-00.zip', 'x');
        $this->archivio('2027-01-01-02-00-00.zip');

        Artisan::call('backup:copia-fuori');

        $attesi = [
            $cartella.'/2026-12-02-02-00-00.zip', $cartella.'/2026-12-03-02-00-00-solo-database.zip', $cartella.'/2027-01-01-02-00-00.zip',
            $cartella.'/foto.zip', 'gestionale-altra/2026-12-01-02-00-00.zip',
        ];
        $this->assertEqualsCanonicalizing($attesi, $this->fuori->allFiles());
    }

    public function test_la_password_salvata_non_va_a_un_altro_server(): void
    {
        $this->actingAs($this->super)->put(route('backup.fuori.update'), self::MODULO);
        SpazioBackup::query()->sole()->update(['chiave_host' => 'QUJD', 'attivo' => true]);

        $this->put(route('backup.fuori.update'), ['segreto' => '', 'host' => 'altro.example.com'] + self::MODULO)->assertSessionHasErrors('segreto');
        $this->put(route('backup.fuori.update'), ['segreto' => '', 'copie' => 5] + self::MODULO)->assertSessionHasNoErrors();
        $spazio = SpazioBackup::query()->sole();
        $this->assertSame(['pass-dello-spazio', 5, 'QUJD', false], [$spazio->dati['password'], $spazio->copie, $spazio->chiave_host, $spazio->attivo]);

        // Un altro server ha un'altra impronta: quella vecchia non vale più
        $this->put(route('backup.fuori.update'), ['host' => 'altro.example.com'] + self::MODULO)->assertSessionHasNoErrors();
        $this->assertNull($spazio->refresh()->chiave_host);
    }

    public function test_dati_non_validi(): void
    {
        $this->actingAs($this->super);
        foreach (['host' => 'https://sftp.example.com/x', 'cartella' => '../altrove', 'copie' => 0, 'tipo' => 'http', 'password' => 'sbagliata'] as $campo => $valore) {
            $this->put(route('backup.fuori.update'), [$campo => $valore] + self::MODULO)->assertSessionHasErrors($campo === 'password' ? 'codice' : $campo);
        }
        $this->put(route('backup.fuori.update'), ['tipo' => 's3'] + self::MODULO)->assertSessionHasErrors(['bucket', 'regione']);
        $this->assertDatabaseCount('spazi_backup', 0);
    }

    public function test_solo_il_super_admin(): void
    {
        $this->acceso();
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $riga = EsecuzioneBackup::query()->create(['stato' => EsecuzioneBackup::RIUSCITO, 'copia_stato' => EsecuzioneBackup::FALLITO]);
        $this->actingAs($admin)->withSession(['associazione_id' => $associazione->id]);

        $this->put(route('backup.fuori.update'), self::MODULO)->assertForbidden();
        foreach (['prova', 'impronta', 'spegni'] as $azione) {
            $this->post(route('backup.fuori.'.$azione))->assertForbidden();
        }
        $this->post(route('backup.fuori.riprova', $riga))->assertForbidden();
        $this->assertTrue(SpazioBackup::query()->sole()->attivo);
        $this->assertSame(EsecuzioneBackup::FALLITO, $riga->refresh()->copia_stato);
    }

    public function test_se_cambia_la_chiave_dell_applicazione_i_dati_si_riscrivono(): void
    {
        $this->collega();
        $spazio = $this->acceso();
        $altra = new Encrypter(random_bytes(32), 'AES-256-CBC');
        DB::table('spazi_backup')->update(['dati' => $altra->encryptString('{"host":"s3.example.com"}')]);
        $this->archivio('2027-01-01-02-00-00.zip');

        $this->actingAs($this->super)->get(route('backup.index'))->assertOk()->assertSee('non si leggono più')->assertSee('2027-01-01-02-00-00.zip');
        $dati = ['tipo' => 's3', 'host' => 's3.example.com', 'utente' => 'chiave', 'bucket' => 'copie', 'regione' => 'eu'] + self::MODULO;
        $this->put(route('backup.fuori.update'), ['segreto' => ''] + $dati)->assertSessionHasErrors('segreto');
        $this->put(route('backup.fuori.update'), ['segreto' => 'nuovo-segreto'] + $dati)->assertSessionHasNoErrors();

        // Stessa riga, quindi stessa cartella: le copie vecchie si ritrovano
        $nuovo = SpazioBackup::query()->sole();
        $this->assertSame([$spazio->id, 'nuovo-segreto', false], [$nuovo->id, $nuovo->dati['password'], $nuovo->attivo]);
        $this->get(route('backup.index'))->assertOk()->assertDontSee('non si leggono più');
    }

    public function test_con_s3_l_attesa_basta_a_mandare_l_archivio(): void
    {
        $this->assertSame(30, ApriSpazio::attesaS3(5));
        // 5 GB a 2 Mbit/s sono più di cinque ore
        $this->assertGreaterThan(5 * 3600, ApriSpazio::attesaS3(5_000_000_000));
    }

    public function test_spenta_non_copia(): void
    {
        $this->collega();
        $this->acceso();
        $this->archivio('2027-01-01-02-00-00.zip');
        $this->actingAs($this->super)->post(route('backup.fuori.spegni'))->assertSessionHas('success');
        $this->archivio('2027-01-02-02-00-00.zip');

        Artisan::call('backup:copia-fuori');

        $this->assertSame([], $this->fuori->allFiles());
        $this->assertDatabaseMissing('esecuzioni_backup', ['copia_stato' => EsecuzioneBackup::IN_CODA]);
    }

    /** @return array<string, array{0: string}> */
    public static function indirizziInterni(): array
    {
        return ['questo server' => ['127.0.0.1'], 'nome locale' => ['localhost'], 'rete privata' => ['10.0.0.5'], 'metadati del cloud' => ['169.254.169.254'], 'rete del provider' => ['100.64.0.1'], 'ipv6 locale' => ['::1'], 'ipv4 dentro ipv6' => ['::ffff:10.0.0.5']];
    }

    #[DataProvider('indirizziInterni')]
    public function test_non_si_collega_alla_rete_interna(string $host): void
    {
        $spazio = $this->acceso();
        foreach (['ftp', 'sftp', 's3'] as $tipo) {
            $spazio->fill(['tipo' => $tipo, 'dati' => ['host' => $host] + $spazio->dati]);
            try {
                $this->app->make(ApriSpazio::class)->apri($spazio);
                $this->fail('Collegamento non rifiutato: '.$tipo);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('non è un indirizzo pubblico', $e->getMessage());
            }
        }
    }

    public function test_sftp_non_manda_la_password_a_un_server_con_un_altra_chiave(): void
    {
        if (! class_exists(SFTP::class)) {
            $this->markTestSkipped('Serve phpseclib 4.');
        }
        $sftp = $this->createMock(SFTP::class);
        $sftp->method('getServerPublicHostKey')->willReturn('ssh-ed25519 QUJD');
        $sftp->expects($this->once())->method('login')->with('utente', 'password')->willReturn(true);
        $spazio = new SpazioSftp($sftp, 'copie');
        $spazio->accedi('QUJD', 'utente', 'password');

        $this->expectExceptionMessage('non è quella confermata');
        $spazio->accedi('QUJE', 'utente', 'password');
    }

    public function test_ftp_e_s3_si_aprono_con_le_librerie_installate(): void
    {
        if (! class_exists(FtpAdapter::class) || ! class_exists(S3Client::class) || ! extension_loaded('ftp')) {
            $this->markTestSkipped('Servono gli adattatori di Flysystem.');
        }
        $spazio = $this->acceso();
        // Un IP pubblico: si costruisce il client, il collegamento parte solo alla prima operazione
        foreach (['ftp', 's3'] as $tipo) {
            $spazio->fill(['tipo' => $tipo, 'dati' => ['host' => '8.8.8.8'] + $spazio->dati]);
            $this->assertInstanceOf(SpazioFlysystem::class, $this->app->make(ApriSpazio::class)->apri($spazio));
        }
    }
}
