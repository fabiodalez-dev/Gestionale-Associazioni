<?php

namespace Tests\Feature\Media;

use App\Models\Associazione;
use App\Models\Documento;
use App\Models\DocumentoSocio;
use App\Models\Progetto;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Soci\FotoSocioService;
use App\Support\Media\RiduciImmagine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;

/**
 * Ogni punto di upload che accetta foto le riduce prima di addMedia (#72):
 * una foto del telefono 4000x3000 viene salvata con il lato lungo di
 * RiduciImmagine::LATO_MASSIMO px. La galleria degli eventi è coperta da
 * GalleriaEventoTest.
 */
class RiduzioneUploadTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd') || ! extension_loaded('exif') || ! extension_loaded('fileinfo')) {
            $this->markTestSkipped('Servono GD, exif e fileinfo');
        }

        Storage::fake('local');
        Storage::fake('media_private');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
    }

    public function test_foto_del_socio(): void
    {
        $this->actingAs($this->admin)->post(route('soci.foto.store', $this->socio), [
            'foto' => $this->fotoTelefono(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        // La foto del socio ha la sua elaborazione (FotoSocioService, #48):
        // ritaglio 4:5 a misura di tessera invece della sola riduzione
        $this->assertRidotta(
            $this->socio->fresh()->getFirstMedia(Socio::COLLEZIONE_FOTO),
            [FotoSocioService::LARGHEZZA, FotoSocioService::ALTEZZA],
        );
    }

    public function test_allegato_di_un_progetto(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->post(route('allegati.store', ['progetti', $progetto->id]), [
            'file' => $this->fotoTelefono(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertRidotta($progetto->fresh()->getFirstMedia('allegati'));
    }

    public function test_documento_dalla_scheda_del_socio(): void
    {
        $this->actingAs($this->admin)->post(route('soci.documenti.store', $this->socio), [
            'file' => $this->fotoTelefono(),
            'tipo_documento' => 'altro',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $documento = DocumentoSocio::query()->firstOrFail();
        $this->assertRidotta($documento->getFirstMedia(DocumentoSocio::COLLEZIONE_FILE));
    }

    public function test_documento_del_socio_dall_archivio_documenti(): void
    {
        $this->actingAs($this->admin)->post(route('documenti-socio.store'), [
            'socio_id' => $this->socio->id,
            'document_file' => $this->fotoTelefono(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $documento = DocumentoSocio::query()->firstOrFail();
        $this->assertRidotta($documento->getFirstMedia(DocumentoSocio::COLLEZIONE_FILE));
    }

    public function test_documento_con_la_dimensione_letta_dopo_la_riduzione(): void
    {
        $foto = $this->fotoTelefono();
        $kbOriginali = (int) ceil((int) $foto->getSize() / 1024);

        $this->actingAs($this->admin)->post(route('documenti.store'), [
            'document_file' => $foto,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $documento = Documento::query()->firstOrFail();
        $media = $documento->getFirstMedia(Documento::COLLEZIONE_FILE);
        $this->assertRidotta($media);
        $this->assertSame((int) ceil($media->size / 1024), $documento->dimensione_kb);
        $this->assertLessThan($kbOriginali, $documento->dimensione_kb);
    }

    /**
     * JPEG 4000x3000 con rumore, perché la versione ridotta pesi davvero meno.
     */
    private function fotoTelefono(): UploadedFile
    {
        $percorso = tempnam(sys_get_temp_dir(), 'telefono');
        $gd = imagecreatetruecolor(4000, 3000);
        // Generatore locale: mt_srand() renderebbe uguali i nomi inventati nei test successivi
        $caso = new Randomizer(new Mt19937(72));
        for ($i = 0; $i < 4000; $i++) {
            $x = $caso->getInt(0, 3990);
            $y = $caso->getInt(0, 2990);
            imagefilledrectangle($gd, $x, $y, $x + $caso->getInt(1, 60), $y + $caso->getInt(1, 60), (int) imagecolorallocate($gd, $caso->getInt(0, 255), $caso->getInt(0, 255), $caso->getInt(0, 255)));
        }
        imagejpeg($gd, $percorso, 92);
        imagedestroy($gd);

        return new UploadedFile($percorso, 'telefono.jpg', 'image/jpeg', null, true);
    }

    /**
     * @param  array{0: int, 1: int}  $attese  larghezza e altezza del file salvato
     */
    private function assertRidotta(?Media $media, array $attese = [RiduciImmagine::LATO_MASSIMO, 1500]): void
    {
        $this->assertNotNull($media);

        $contenuto = (string) Storage::disk($media->disk)->get($media->getPathRelativeToRoot());
        $dimensioni = getimagesizefromstring($contenuto);
        $this->assertNotFalse($dimensioni);
        $this->assertSame($attese, [$dimensioni[0], $dimensioni[1]]);
        $this->assertSame(strlen($contenuto), (int) $media->size);
    }
}
