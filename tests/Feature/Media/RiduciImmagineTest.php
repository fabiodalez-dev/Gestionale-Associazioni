<?php

namespace Tests\Feature\Media;

use App\Support\Media\RiduciImmagine;
use Tests\TestCase;

/**
 * Riduzione delle foto prima di addMedia (#72): lato lungo a 2000 px,
 * orientamento EXIF applicato, metadati (GPS compreso) rimossi; immagini
 * piccole senza EXIF e PDF intatti.
 */
class RiduciImmagineTest extends TestCase
{
    /** @var list<string> */
    private array $file = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('gd') || ! extension_loaded('exif') || ! extension_loaded('fileinfo')) {
            $this->markTestSkipped('Servono GD, exif e fileinfo');
        }
    }

    protected function tearDown(): void
    {
        RiduciImmagine::$estensioni = ['gd', 'exif', 'fileinfo'];

        foreach ($this->file as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function test_foto_grande_ridotta_a_2000_px_sul_lato_lungo(): void
    {
        $percorso = $this->immagine(4000, 3000, 'jpg');

        $this->assertTrue(RiduciImmagine::applica($percorso));

        [$larghezza, $altezza, $tipo] = getimagesize($percorso);
        $this->assertSame([2000, 1500, IMAGETYPE_JPEG], [$larghezza, $altezza, $tipo]);
    }

    public function test_un_logo_a_tavolozza_ridotto_tiene_il_fondo_trasparente(): void
    {
        $gd = imagecreate(2400, 600);
        imagecolortransparent($gd, (int) imagecolorallocatealpha($gd, 0, 0, 0, 127));
        imagefilledrectangle($gd, 1200, 0, 2399, 599, (int) imagecolorallocate($gd, 255, 0, 0));
        $this->file[] = $percorso = (string) tempnam(sys_get_temp_dir(), 'logo');
        imagepng($gd, $percorso);

        $this->assertTrue(RiduciImmagine::applica($percorso));

        $ridotta = imagecreatefrompng($percorso);
        $this->assertSame(2000, imagesx($ridotta));
        $this->assertSame(127, imagecolorsforindex($ridotta, imagecolorat($ridotta, 100, 100))['alpha']);
        $this->assertSame(['red' => 255, 'green' => 0, 'blue' => 0, 'alpha' => 0], imagecolorsforindex($ridotta, imagecolorat($ridotta, 1900, 100)));
    }

    public function test_un_file_archiviato_perde_i_metadati_ma_non_i_pixel(): void
    {
        $percorso = $this->immagine(2400, 1200, 'jpg');
        $jpeg = (string) file_get_contents($percorso);
        $xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta/>";
        file_put_contents($percorso, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($xmp) + 2).$xmp.substr($jpeg, 2));
        chmod($percorso, 0644);

        $this->assertTrue(RiduciImmagine::applica($percorso, riduci: false));
        $this->assertFalse(RiduciImmagine::conMetadati($percorso));
        $this->assertSame([2400, 1200], array_slice(getimagesize($percorso), 0, 2));
        // Il server web deve poterlo ancora leggere
        $this->assertSame(0644, fileperms($percorso) & 0777);
        // Senza metadati non si riscrive
        $this->assertFalse(RiduciImmagine::applica($percorso, riduci: false));
    }

    public function test_se_la_copia_non_si_puo_scrivere_resta_il_file_di_prima(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root scrive dappertutto');
        }
        $cartella = sys_get_temp_dir().'/sola-lettura-'.bin2hex(random_bytes(4));
        mkdir($cartella);
        $percorso = $cartella.'/foto.jpg';
        copy(base_path('tests/fixtures/foto-orientation6-gps.jpg'), $percorso);
        $prima = hash_file('sha256', $percorso);
        chmod($percorso, 0444);
        chmod($cartella, 0555);

        try {
            $this->assertFalse(RiduciImmagine::applica($percorso));
            $this->assertSame($prima, hash_file('sha256', $percorso));
        } finally {
            chmod($cartella, 0755);
            unlink($percorso);
            rmdir($cartella);
        }
    }

    public function test_foto_verticale_ridotta_sull_altezza(): void
    {
        $percorso = $this->immagine(1500, 4500, 'jpg');

        RiduciImmagine::applica($percorso);

        $this->assertSame([667, 2000], array_slice(getimagesize($percorso), 0, 2));
    }

    public function test_png_e_webp_grandi_ridotti_nel_loro_formato(): void
    {
        $png = $this->immagine(3000, 1000, 'png');
        $webp = $this->immagine(2400, 2400, 'webp');

        RiduciImmagine::applica($png);
        RiduciImmagine::applica($webp);

        $this->assertSame([2000, 667, IMAGETYPE_PNG], array_slice(getimagesize($png), 0, 3));
        $this->assertSame([2000, 2000, IMAGETYPE_WEBP], array_slice(getimagesize($webp), 0, 3));
    }

    public function test_foto_piccola_senza_exif_resta_invariata(): void
    {
        $percorso = $this->immagine(800, 600, 'jpg');
        $prima = hash_file('sha256', $percorso);

        $this->assertFalse(RiduciImmagine::applica($percorso));

        $this->assertSame($prima, hash_file('sha256', $percorso));
    }

    public function test_exif_e_gps_rimossi_e_orientamento_applicato(): void
    {
        // 800x600 con Orientation=6 (ruotata di 90°) e un blocco GPS
        $percorso = $this->immagine(800, 600, 'jpg', exif: true);
        $this->assertSame('N', exif_read_data($percorso)['GPSLatitudeRef'] ?? null);

        $this->assertTrue(RiduciImmagine::applica($percorso));

        $this->assertStringNotContainsString("Exif\0\0", (string) file_get_contents($percorso));
        // exif_read_data dà false (con un warning) se non trova più l'EXIF
        $this->assertArrayNotHasKey('GPSLatitudeRef', (array) @exif_read_data($percorso));
        // Raddrizzata: ora è verticale
        $this->assertSame([600, 800], array_slice(getimagesize($percorso), 0, 2));
    }

    public function test_oltre_il_tetto_di_pixel_il_file_non_viene_decodificato(): void
    {
        // PNG palettizzato di pochi KB ma 7100x7100 (50,4 MP): decodificarlo
        // in GD costerebbe più di 200 MB fuori dal memory_limit
        $percorso = $this->temporaneo('png');
        $gd = imagecreate(7100, 7100);
        imagecolorallocate($gd, 255, 255, 255);
        imagepng($gd, $percorso, 9);
        imagedestroy($gd);
        $prima = hash_file('sha256', $percorso);
        $this->assertGreaterThan(RiduciImmagine::PIXEL_MASSIMI, 7100 * 7100);

        $this->assertFalse(RiduciImmagine::applica($percorso));

        $this->assertSame($prima, hash_file('sha256', $percorso));
    }

    public function test_senza_l_estensione_exif_la_foto_resta_invariata(): void
    {
        // Senza exif spatie non legge l'orientamento: la ricodifica toglierebbe
        // il tag Orientation=6 senza ruotare i pixel e la foto resterebbe di lato
        RiduciImmagine::$estensioni = ['gd', 'exif-assente', 'fileinfo'];
        $percorso = $this->immagine(4000, 3000, 'jpg', exif: true);
        $prima = hash_file('sha256', $percorso);

        $this->assertFalse(RiduciImmagine::applica($percorso));

        $this->assertSame($prima, hash_file('sha256', $percorso));
        $this->assertSame(6, exif_read_data($percorso)['Orientation'] ?? null);
    }

    public function test_gps_solo_nell_xmp_del_jpeg_rimosso(): void
    {
        $percorso = $this->immagine(800, 600, 'jpg');
        $this->inserisciSegmentoJpeg($percorso, "\xFF\xE1", "http://ns.adobe.com/xap/1.0/\0".$this->xmpConGps());

        $this->assertTrue(RiduciImmagine::applica($percorso));

        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($percorso));
    }

    public function test_gps_nell_xmp_del_png_rimosso(): void
    {
        $percorso = $this->immagine(800, 600, 'png');
        $png = (string) file_get_contents($percorso);
        $dati = "XML:com.adobe.xmp\0\0\0\0\0".$this->xmpConGps();
        $chunk = pack('N', strlen($dati)).'iTXt'.$dati.pack('N', crc32('iTXt'.$dati));
        // subito dopo IHDR (8 byte di firma + 25 di chunk)
        file_put_contents($percorso, substr($png, 0, 33).$chunk.substr($png, 33));
        $this->assertNotFalse(getimagesize($percorso));

        $this->assertTrue(RiduciImmagine::applica($percorso));

        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($percorso));
        $this->assertSame([800, 600, IMAGETYPE_PNG], array_slice(getimagesize($percorso), 0, 3));
    }

    public function test_gps_nell_xmp_del_webp_rimosso(): void
    {
        $percorso = $this->immagine(800, 600, 'webp');
        $webp = (string) file_get_contents($percorso);
        $xmp = $this->xmpConGps();
        $chunk = 'XMP '.pack('V', strlen($xmp)).$xmp.(strlen($xmp) % 2 === 1 ? "\0" : '');
        $corpo = substr($webp, 12).$chunk;
        file_put_contents($percorso, 'RIFF'.pack('V', strlen($corpo) + 4).'WEBP'.$corpo);

        $this->assertTrue(RiduciImmagine::applica($percorso));

        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($percorso));
    }

    public function test_la_parola_exif_fuori_dai_metadati_non_fa_ricodificare(): void
    {
        // Un commento (COM) che contiene "EXIF": non è un blocco di metadati
        $percorso = $this->immagine(800, 600, 'jpg');
        $this->inserisciSegmentoJpeg($percorso, "\xFF\xFE", 'EXIF Exif eXIf');
        $prima = hash_file('sha256', $percorso);

        $this->assertFalse(RiduciImmagine::applica($percorso));

        $this->assertSame($prima, hash_file('sha256', $percorso));
    }

    public function test_png_e_webp_piccoli_senza_metadati_restano_invariati(): void
    {
        foreach (['png', 'webp'] as $formato) {
            $percorso = $this->immagine(800, 600, $formato);
            $prima = hash_file('sha256', $percorso);

            $this->assertFalse(RiduciImmagine::applica($percorso), $formato);
            $this->assertSame($prima, hash_file('sha256', $percorso), $formato);
        }
    }

    public function test_pdf_passa_invariato(): void
    {
        $percorso = $this->temporaneo('pdf');
        file_put_contents($percorso, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
        $prima = hash_file('sha256', $percorso);

        $this->assertFalse(RiduciImmagine::applica($percorso));

        $this->assertSame($prima, hash_file('sha256', $percorso));
    }

    public function test_file_inesistente_non_solleva_errori(): void
    {
        $this->assertFalse(RiduciImmagine::applica(sys_get_temp_dir().'/non-esiste-'.uniqid().'.jpg'));
    }

    private function temporaneo(string $estensione): string
    {
        $percorso = tempnam(sys_get_temp_dir(), 'riduci').'.'.$estensione;
        $this->file[] = $percorso;

        return $percorso;
    }

    private function immagine(int $larghezza, int $altezza, string $formato, bool $exif = false): string
    {
        $percorso = $this->temporaneo($formato);
        $gd = imagecreatetruecolor($larghezza, $altezza);
        imagefilledrectangle($gd, 0, 0, intdiv($larghezza, 2), $altezza, (int) imagecolorallocate($gd, 13, 148, 136));

        match ($formato) {
            'png' => imagepng($gd, $percorso),
            'webp' => imagewebp($gd, $percorso),
            default => imagejpeg($gd, $percorso, 90),
        };
        imagedestroy($gd);

        if ($exif) {
            $jpeg = (string) file_get_contents($percorso);
            $app1 = "Exif\0\0".$this->tiffConOrientamentoEGps();
            file_put_contents($percorso, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($app1) + 2).$app1.substr($jpeg, 2));
        }

        return $percorso;
    }

    /** Segmento JPEG (marker + lunghezza + dati) subito dopo SOI. */
    private function inserisciSegmentoJpeg(string $percorso, string $marker, string $dati): void
    {
        $jpeg = (string) file_get_contents($percorso);
        file_put_contents($percorso, substr($jpeg, 0, 2).$marker.pack('n', strlen($dati) + 2).$dati.substr($jpeg, 2));
    }

    private function xmpConGps(): string
    {
        return '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'
            .'<rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="45,26.0N" exif:GPSLongitude="9,11.0E"/>'
            .'</rdf:RDF></x:xmpmeta>';
    }

    /**
     * TIFF little-endian minimo: IFD0 con Orientation=6 e puntatore al GPS
     * IFD, che contiene GPSLatitudeRef = "N".
     */
    private function tiffConOrientamentoEGps(): string
    {
        $tiff = "II*\0".pack('V', 8);
        // IFD0 a offset 8: 2 voci (2 + 2*12 + 4 = 30 byte), GPS IFD a 38
        $tiff .= pack('v', 2);
        $tiff .= pack('vvVvv', 0x0112, 3, 1, 6, 0);   // Orientation SHORT = 6
        $tiff .= pack('vvVV', 0x8825, 4, 1, 38);      // GPSInfo LONG -> 38
        $tiff .= pack('V', 0);
        // GPS IFD a offset 38: 1 voce
        $tiff .= pack('v', 1);
        $tiff .= pack('vvV', 0x0001, 2, 2)."N\0\0\0";  // GPSLatitudeRef ASCII "N"
        $tiff .= pack('V', 0);

        return $tiff;
    }
}
