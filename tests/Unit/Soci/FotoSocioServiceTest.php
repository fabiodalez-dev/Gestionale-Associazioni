<?php

namespace Tests\Unit\Soci;

use App\Services\Soci\FotoNonElaborabileException;
use App\Services\Soci\FotoSocioService;
use GdImage;
use PHPUnit\Framework\TestCase;

/**
 * Issue #48 — FotoSocioService: rotazione EXIF, ritaglio 4:5 a 480 × 600,
 * ricodifica JPEG senza metadati.
 *
 * La fixture è un JPEG 600 × 400 blu con un quadrato rosso 100 × 100
 * nell'angolo in alto a sinistra dei pixel salvati, Orientation=6
 * ("ruota di 90° in senso orario") e una posizione GPS.
 */
class FotoSocioServiceTest extends TestCase
{
    private const FIXTURE = __DIR__.'/../../fixtures/foto-orientation6-gps.jpg';

    /** @var list<string> */
    private array $temporanei = [];

    protected function tearDown(): void
    {
        foreach ($this->temporanei as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function elabora(string $percorso): string
    {
        $risultato = (new FotoSocioService)->elabora($percorso);
        $this->temporanei[] = $risultato;

        return $risultato;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function rgb(GdImage $immagine, int $x, int $y): array
    {
        $c = imagecolorat($immagine, $x, $y);

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function assertRosso(GdImage $immagine, int $x, int $y): void
    {
        [$r, $g, $b] = $this->rgb($immagine, $x, $y);
        $this->assertTrue($r > 200 && $g < 60 && $b < 60, "Pixel ($x,$y) non rosso: $r,$g,$b");
    }

    private function assertBlu(GdImage $immagine, int $x, int $y): void
    {
        [$r, $g, $b] = $this->rgb($immagine, $x, $y);
        $this->assertTrue($b > 200 && $r < 60 && $g < 60, "Pixel ($x,$y) non blu: $r,$g,$b");
    }

    public function test_la_fixture_ha_orientation_6_e_gps(): void
    {
        $exif = exif_read_data(self::FIXTURE);

        $this->assertSame(6, $exif['Orientation']);
        $this->assertArrayHasKey('GPSLatitude', $exif);
    }

    public function test_raddrizza_ritaglia_in_4_5_e_toglie_i_metadati(): void
    {
        $risultato = $this->elabora(self::FIXTURE);

        $info = getimagesize($risultato);
        $this->assertSame([480, 600], [$info[0], $info[1]]);
        $this->assertSame(IMAGETYPE_JPEG, $info[2]);

        // Ruotata di 90° in senso orario: l'angolo rosso (in alto a sinistra nei
        // pixel salvati) finisce in alto a destra. Dopo il ritaglio centrato
        // 400 × 500 e la scala 1,2 occupa x 360-479, y 0-59.
        $immagine = imagecreatefromjpeg($risultato);
        $this->assertRosso($immagine, 470, 10);
        $this->assertRosso($immagine, 380, 45);
        $this->assertBlu($immagine, 10, 10);
        $this->assertBlu($immagine, 470, 120);
        $this->assertBlu($immagine, 10, 590);
        $this->assertBlu($immagine, 470, 590);

        $exif = @exif_read_data($risultato);
        $this->assertTrue($exif === false || (! isset($exif['Orientation']) && ! isset($exif['GPSLatitude'])));
        $this->assertStringNotContainsString("Exif\0\0", (string) file_get_contents($risultato));
    }

    public function test_png_esce_come_jpeg_480_x_600(): void
    {
        $png = tempnam(sys_get_temp_dir(), 'png-');
        $this->temporanei[] = $png;
        $immagine = imagecreatetruecolor(1000, 500);
        imagefill($immagine, 0, 0, (int) imagecolorallocate($immagine, 0, 0, 255));
        imagepng($immagine, $png);

        $risultato = $this->elabora($png);

        $info = getimagesize($risultato);
        $this->assertSame([480, 600, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
    }

    public function test_webp_esce_come_jpeg(): void
    {
        if (! function_exists('imagewebp')) {
            $this->markTestSkipped('GD senza supporto WebP');
        }

        $webp = tempnam(sys_get_temp_dir(), 'webp-');
        $this->temporanei[] = $webp;
        $immagine = imagecreatetruecolor(300, 800);
        imagewebp($immagine, $webp);

        $info = getimagesize($this->elabora($webp));
        $this->assertSame([480, 600, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
    }

    public function test_un_file_che_non_e_un_immagine_viene_rifiutato(): void
    {
        $falso = tempnam(sys_get_temp_dir(), 'txt-');
        $this->temporanei[] = $falso;
        file_put_contents($falso, '<?php echo 1;');

        $this->expectException(FotoNonElaborabileException::class);
        $this->elabora($falso);
    }

    public function test_rifiuta_le_foto_che_non_stanno_nel_memory_limit(): void
    {
        $png = tempnam(sys_get_temp_dir(), 'grande-');
        $this->temporanei[] = $png;
        // Intestazione PNG di 7000 × 7000 senza decodificare nulla: basta a getimagesize
        $ihdr = pack('N', 7000).pack('N', 7000)."\x08\x02\x00\x00\x00";
        file_put_contents($png, "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr)));

        $this->expectException(FotoNonElaborabileException::class);
        (new FotoSocioService(limiteMemoria: memory_get_usage(true) + 200 * 1024 * 1024))->elabora($png);
    }

    public function test_una_foto_da_12_mp_ruotata_sta_in_100_mb_liberi(): void
    {
        // 4000 × 3000 è lo scatto standard di un telefono: con un memory_limit
        // da 128M e una richiesta che usa già 20-30 MB deve passare
        $jpeg = tempnam(sys_get_temp_dir(), 'grande-');
        $this->temporanei[] = $jpeg;
        $immagine = imagecreatetruecolor(4000, 3000);
        imagefill($immagine, 0, 0, (int) imagecolorallocate($immagine, 0, 0, 255));
        imagefilledrectangle($immagine, 0, 0, 499, 499, (int) imagecolorallocate($immagine, 255, 0, 0));
        imagejpeg($immagine, $jpeg, 70);
        imagedestroy($immagine);

        $risultato = (new FotoSocioService(limiteMemoria: memory_get_usage(true) + 100 * 1024 * 1024))->elabora($jpeg);
        $this->temporanei[] = $risultato;

        $info = getimagesize($risultato);
        $this->assertSame([480, 600, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
    }

    public function test_la_riduzione_prima_della_rotazione_non_sposta_il_ritaglio(): void
    {
        // Come la fixture (rosso in alto a sinistra, Orientation=6) ma 3000 × 2000:
        // passa da riduci e il quadrato rosso deve finire comunque in alto a destra
        $piccola = imagecreatefromjpeg(self::FIXTURE);
        $grande = imagecreatetruecolor(3000, 2000);
        imagecopyresampled($grande, $piccola, 0, 0, 0, 0, 3000, 2000, 600, 400);
        $jpeg = tempnam(sys_get_temp_dir(), 'grande-');
        $this->temporanei[] = $jpeg;
        imagejpeg($grande, $jpeg, 90);
        // Riporta il segmento APP1 (EXIF) della fixture nel file grande
        $exif = $this->segmentoApp1((string) file_get_contents(self::FIXTURE));
        $dati = (string) file_get_contents($jpeg);
        file_put_contents($jpeg, substr($dati, 0, 2).$exif.substr($dati, 2));
        $this->assertSame(6, exif_read_data($jpeg)['Orientation']);

        $immagine = imagecreatefromjpeg($this->elabora($jpeg));
        $this->assertRosso($immagine, 470, 10);
        $this->assertBlu($immagine, 10, 10);
        $this->assertBlu($immagine, 10, 590);
    }

    private function segmentoApp1(string $jpeg): string
    {
        $pos = 2;
        while ($pos + 4 <= strlen($jpeg) && $jpeg[$pos] === "\xFF") {
            $marcatore = ord($jpeg[$pos + 1]);
            $lunghezza = unpack('n', substr($jpeg, $pos + 2, 2))[1];
            if ($marcatore === 0xE1) {
                return substr($jpeg, $pos, $lunghezza + 2);
            }
            $pos += $lunghezza + 2;
        }
        $this->fail('La fixture non ha il segmento APP1');
    }
}
