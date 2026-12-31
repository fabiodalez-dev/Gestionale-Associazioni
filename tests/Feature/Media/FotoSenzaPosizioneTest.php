<?php

namespace Tests\Feature\Media;

use App\Models\Associazione;
use App\Models\Documento;
use App\Models\Evento;
use App\Models\Utente;
use App\Support\Media\RiduciImmagine;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * Logo, galleria degli eventi e documenti possono finire sul sito: una foto
 * con il luogo dello scatto si ripulisce, e se non ci si riesce si rifiuta (#465).
 */
class FotoSenzaPosizioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd') || ! extension_loaded('exif') || ! extension_loaded('fileinfo')) {
            $this->markTestSkipped('Servono GD, exif e fileinfo');
        }
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('media_private');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        RiduciImmagine::$estensioni = ['gd', 'exif', 'fileinfo'];

        parent::tearDown();
    }

    /** JPEG con il punto dello scatto nei metadati EXIF. */
    private function foto(string $nome = 'telefono.jpg'): UploadedFile
    {
        $percorso = (string) tempnam(sys_get_temp_dir(), 'posizione');
        imagejpeg(imagecreatetruecolor(60, 40), $percorso);
        $jpeg = (string) file_get_contents($percorso);
        // TIFF minimo: IFD0 con il puntatore al GPS IFD, che dice «N»
        $exif = "Exif\0\0II*\0".pack('V', 8).pack('v', 1).pack('vvVV', 0x8825, 4, 1, 26).pack('V', 0)
            .pack('v', 1).pack('vvV', 0x0001, 2, 2)."N\0\0\0".pack('V', 0);
        file_put_contents($percorso, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2));
        $this->assertSame('N', exif_read_data($percorso)['GPSLatitudeRef'] ?? null);

        return new UploadedFile($percorso, $nome, 'image/jpeg', null, true);
    }

    /** PNG di pochi KB che dichiara più pixel di quanti se ne leggano. */
    private function enorme(bool $conTesto): UploadedFile
    {
        $percorso = (string) tempnam(sys_get_temp_dir(), 'enorme');
        $gd = imagecreate(7100, 7100);
        imagecolorallocate($gd, 255, 255, 255);
        imagepng($gd, $percorso, 9);
        if ($conTesto) {
            $png = (string) file_get_contents($percorso);
            $dati = "tEXtLuogo\0Casa di Ada";
            file_put_contents($percorso, substr($png, 0, 33).pack('N', strlen($dati) - 4).$dati.pack('N', crc32($dati)).substr($png, 33));
        }

        return new UploadedFile($percorso, 'scansione.png', 'image/png', null, true);
    }

    private function assertPulita(?Media $media): void
    {
        $this->assertNotNull($media);
        $this->assertFalse(RiduciImmagine::conMetadati($media->getPath()));
        $this->assertArrayNotHasKey('GPSLatitudeRef', (array) @exif_read_data($media->getPath()));
        $this->assertSame((int) filesize($media->getPath()), (int) $media->size);
    }

    /** Un server senza le librerie per le immagini non ripulisce niente. */
    private function senzaLibrerie(): void
    {
        RiduciImmagine::$estensioni = ['estensione-che-non-esiste'];
    }

    public function test_dal_logo_si_toglie_o_non_si_carica(): void
    {
        $this->post(route('configurazioni.logo'), ['logo_file' => $this->foto()])->assertSessionHasNoErrors();
        $logo = $this->associazione->fresh()->getFirstMedia('logo');
        $this->assertPulita($logo);

        $this->senzaLibrerie();
        $this->post(route('configurazioni.logo'), ['logo_file' => $this->foto()])->assertSessionHasErrors('logo_file');
        // Resta quello di prima; un logo senza dati nascosti passa comunque
        $this->assertSame($logo->id, $this->associazione->fresh()->getFirstMedia('logo')->id);
        $this->post(route('configurazioni.logo'), ['logo_file' => UploadedFile::fake()->image('logo.png', 80, 80)])->assertSessionHasNoErrors();
    }

    /** Dalla pagina delle associazioni il resto si salva, e si dice che il logo no. */
    public function test_il_logo_messo_dal_super_admin_segue_la_stessa_regola(): void
    {
        $this->actingAs(Utente::factory()->superAdmin()->create());
        $dati = ['nome' => 'Nome nuovo', 'email' => 'nuova@example.org'];
        $this->put(route('associazioni.update', $this->associazione), $dati + ['logo_file' => $this->foto()])->assertSessionHasNoErrors();
        $this->assertPulita($logo = $this->associazione->fresh()->getFirstMedia('logo'));

        $this->senzaLibrerie();
        $this->put(route('associazioni.update', $this->associazione), ['nome' => 'Altro nome'] + $dati + ['logo_file' => $this->foto()])->assertSessionHasNoErrors();
        $this->assertSame(['Altro nome', $logo->id], [$this->associazione->fresh()->nome, $this->associazione->fresh()->getFirstMedia('logo')->id]);
        $this->assertStringContainsString('Logo non salvato', (string) json_encode(session()->all()));
    }

    public function test_dalla_galleria_di_un_evento_si_toglie_o_non_si_carica(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $foto = fn () => $evento->fresh()->getMedia(Evento::COLLEZIONE_GALLERIA);

        $this->post(route('eventi.galleria.store', $evento), ['foto' => [$this->foto()]])->assertSessionHasNoErrors();
        $this->assertPulita($foto()->sole());

        // Una sola che non si ripulisce ferma il caricamento, e si dice quale
        $this->senzaLibrerie();
        $this->post(route('eventi.galleria.store', $evento), ['foto' => [UploadedFile::fake()->image('ok.jpg', 80, 60), $this->foto()]])->assertSessionHasErrors('foto.1');
        $this->assertCount(1, $foto());
    }

    public function test_da_un_documento_si_toglie_o_non_si_carica(): void
    {
        $this->post(route('documenti.store'), ['document_file' => $this->foto()])->assertSessionHasNoErrors();
        $this->assertPulita(Documento::query()->sole()->getFirstMedia(Documento::COLLEZIONE_FILE));
        $this->post(route('documenti.store'), ['document_file' => $this->enorme(conTesto: true)])->assertSessionHasErrors('document_file');

        $this->senzaLibrerie();
        $this->post(route('documenti.store'), ['document_file' => $this->foto()])->assertSessionHasErrors('document_file');
        $this->assertSame(1, Documento::query()->count());

        // Un PDF e una scansione grande, senza dati nascosti, passano
        $this->post(route('documenti.store'), ['document_file' => UploadedFile::fake()->create('statuto.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $this->post(route('documenti.store'), ['document_file' => $this->enorme(conTesto: false)])->assertSessionHasNoErrors();
        $this->assertSame(3, Documento::query()->count());
    }

    /** Una foto caricata prima, rimasta con il luogo dello scatto. */
    public function test_un_documento_gia_caricato_si_ripulisce_quando_si_pubblica(): void
    {
        $this->post(route('documenti.store'), ['document_file' => UploadedFile::fake()->image('piazza.jpg', 60, 40)])->assertSessionHasNoErrors();
        $documento = Documento::query()->sole();
        $percorso = $documento->getFirstMedia(Documento::COLLEZIONE_FILE)->getPath();
        copy((string) $this->foto()->getRealPath(), $percorso);

        $this->senzaLibrerie();
        $this->post(route('documenti.trasparenza', $documento), ['categoria_pubblica' => 'verbale'])->assertSessionHas('error');
        $this->post(route('documenti.visibilita', $documento), ['visibile_ai_soci' => 1])->assertSessionHas('error');
        $this->post(route('documenti.link-temporaneo', $documento))->assertSessionHas('error')->assertSessionMissing('link_temporaneo');
        $this->assertSame([false, false], [$documento->fresh()->pubblico, $documento->fresh()->visibile_ai_soci]);

        RiduciImmagine::$estensioni = ['gd', 'exif', 'fileinfo'];
        $this->post(route('documenti.trasparenza', $documento), ['categoria_pubblica' => 'verbale'])->assertSessionHas('success');
        $this->assertTrue($documento->fresh()->pubblico);
        $this->assertPulita($documento->fresh()->getFirstMedia(Documento::COLLEZIONE_FILE));
    }

    /** I documenti del vecchio programma non hanno la riga dei file, solo il percorso. */
    public function test_anche_un_documento_del_vecchio_programma_si_ripulisce(): void
    {
        Storage::disk('local')->put('vecchi/piazza.jpg', (string) file_get_contents((string) $this->foto()->getRealPath()));
        $documento = Documento::create(['associazione_id' => $this->associazione->id, 'nome_file' => 'piazza.jpg', 'percorso_file' => 'vecchi/piazza.jpg', 'dimensione_kb' => 999]);
        $percorso = Storage::disk('local')->path('vecchi/piazza.jpg');
        $this->assertTrue(RiduciImmagine::conMetadati($percorso));

        $this->post(route('documenti.link-temporaneo', $documento))->assertSessionHas('link_temporaneo');
        $this->assertFalse(RiduciImmagine::conMetadati($percorso));
        $this->assertSame((int) ceil(filesize($percorso) / 1024), $documento->fresh()->dimensione_kb);

        // Se il file non c'è più, non c'è niente da togliere e la pubblicazione non si blocca
        Storage::disk('local')->delete('vecchi/piazza.jpg');
        $this->post(route('documenti.trasparenza', $documento), ['categoria_pubblica' => 'verbale'])->assertSessionHas('success');
    }

    /** Una galleria nata prima, con una foto rimasta com'era. */
    private function galleriaVecchia(bool $pubblica): Evento
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'galleria_pubblica' => $pubblica]);
        $evento->addMedia($this->foto())->toMediaCollection(Evento::COLLEZIONE_GALLERIA);

        return $evento->fresh();
    }

    public function test_una_galleria_vecchia_si_ripulisce_prima_di_diventare_pubblica(): void
    {
        $evento = $this->galleriaVecchia(pubblica: false);
        $this->senzaLibrerie();
        $this->post(route('eventi.galleria.visibilita', $evento))->assertSessionHas('error');
        $this->assertFalse($evento->fresh()->galleria_pubblica);

        RiduciImmagine::$estensioni = ['gd', 'exif', 'fileinfo'];
        $this->post(route('eventi.galleria.visibilita', $evento))->assertSessionHas('success');
        $this->assertTrue($evento->fresh()->galleria_pubblica);
        $this->assertPulita($evento->fresh()->getFirstMedia(Evento::COLLEZIONE_GALLERIA));

        // Nasconderla si può sempre
        $this->senzaLibrerie();
        $this->post(route('eventi.galleria.visibilita', $evento))->assertSessionHas('success');
        $this->assertFalse($evento->fresh()->galleria_pubblica);
    }

    public function test_l_aggiornamento_ripulisce_le_foto_gia_pubblicate(): void
    {
        $pubblica = $this->galleriaVecchia(pubblica: true);
        $interna = $this->galleriaVecchia(pubblica: false);
        $this->associazione->addMedia($this->foto('logo.jpg'))->toMediaCollection('logo');
        Storage::disk('local')->put('vecchi/a.jpg', (string) file_get_contents((string) $this->foto()->getRealPath()));
        Documento::create(['associazione_id' => $this->associazione->id, 'nome_file' => 'a.jpg', 'percorso_file' => 'vecchi/a.jpg', 'dimensione_kb' => 999])
            ->forceFill(['pubblico' => true])->save();

        // Senza librerie niente cambia e si dice quali restano da rifare
        $this->senzaLibrerie();
        $this->artisan('app:pulisci-foto')->expectsOutputToContain('da ricaricare a mano: 3')->assertFailed();

        RiduciImmagine::$estensioni = ['gd', 'exif', 'fileinfo'];
        // È il comando che ogni aggiornamento lancia già
        $this->artisan('soci:rielabora-foto')->expectsOutputToContain('Foto pubblicate ripulite: 3')->assertSuccessful();
        $this->assertPulita($pubblica->fresh()->getFirstMedia(Evento::COLLEZIONE_GALLERIA));
        $this->assertPulita($this->associazione->fresh()->getFirstMedia('logo'));
        $this->assertFalse(RiduciImmagine::conMetadati(Storage::disk('local')->path('vecchi/a.jpg')));
        // Quella interna si ripulisce quando si pubblica
        $this->assertTrue(RiduciImmagine::conMetadati($interna->fresh()->getFirstMedia(Evento::COLLEZIONE_GALLERIA)->getPath()));

        $this->artisan('app:pulisci-foto')->expectsOutputToContain('ripulite: 0, da ricaricare a mano: 0')->assertSuccessful();
    }

    public function test_una_foto_che_non_si_legge_non_passa_per_pulita(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root legge tutto');
        }
        $percorso = $this->galleriaVecchia(pubblica: true)->getFirstMedia(Evento::COLLEZIONE_GALLERIA)->getPath();
        // Il file, o la cartella che lo contiene: da fuori sembrerebbe che non ci sia
        foreach ([$percorso => 0600, dirname($percorso) => 0700] as $chiuso => $permessi) {
            chmod($chiuso, 0000);
            clearstatcache();
            try {
                $this->artisan('app:pulisci-foto')->expectsOutputToContain('il file non si può leggere')->assertFailed();
            } finally {
                chmod($chiuso, $permessi);
                clearstatcache();
            }
        }

        // Lo stesso per un documento del vecchio programma, che ha solo il percorso
        Storage::disk('local')->put('vecchi/a.jpg', (string) file_get_contents((string) $this->foto()->getRealPath()));
        Documento::create(['associazione_id' => $this->associazione->id, 'nome_file' => 'a.jpg', 'percorso_file' => 'vecchi/a.jpg', 'dimensione_kb' => 9])->forceFill(['pubblico' => true])->save();
        $vecchi = Storage::disk('local')->path('vecchi');
        chmod($vecchi, 0000);
        clearstatcache();
        try {
            $this->artisan('app:pulisci-foto')->expectsOutputToContain('Documento ')->assertFailed();
        } finally {
            chmod($vecchi, 0700);
            clearstatcache();
        }

        // Un file che manca davvero non è un errore: non c'è niente da ripulire
        unlink($percorso);
        $this->artisan('app:pulisci-foto')->assertSuccessful();
    }

    public function test_ripulita_da_un_altro_utente_la_foto_resta_di_chi_serve_il_sito(): void
    {
        if (! function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            // Senza essere root si può solo verificare che proprietario, gruppo e permessi non cambino
            $foto = $this->galleriaVecchia(pubblica: true)->getFirstMedia(Evento::COLLEZIONE_GALLERIA)->getPath();
            $prima = [fileowner($foto), filegroup($foto), fileperms($foto)];
            $this->artisan('app:pulisci-foto')->assertSuccessful();
            clearstatcache();
            $this->assertSame($prima, [fileowner($foto), filegroup($foto), fileperms($foto)]);

            return;
        }
        $foto = $this->galleriaVecchia(pubblica: true)->getFirstMedia(Evento::COLLEZIONE_GALLERIA)->getPath();
        chown($foto, 33);
        chmod($foto, 0600);
        $this->artisan('app:pulisci-foto')->assertSuccessful();
        clearstatcache();
        $this->assertSame([33, 0600], [fileowner($foto), fileperms($foto) & 0777]);
    }

    public function test_chi_non_puo_cambiare_l_evento_non_fa_elaborare_le_foto(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $foto = $this->foto();
        $prima = hash_file('sha256', (string) $foto->getRealPath());
        $this->seed(RolesSeeder::class);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([]);
        $this->actingAs($utente->fresh())
            ->post(route('eventi.galleria.store', $evento), ['foto' => [$foto]])->assertForbidden();
        $this->assertSame($prima, hash_file('sha256', (string) $foto->getRealPath()));
    }
}
