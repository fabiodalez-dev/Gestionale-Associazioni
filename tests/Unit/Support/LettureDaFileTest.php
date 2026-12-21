<?php

namespace Tests\Unit\Support;

use App\Support\LettureDaFile;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\TestCase;

/**
 * Lettura dei codici da un file del lettore (issue #66, usata da #64).
 */
class LettureDaFileTest extends TestCase
{
    public function test_toglie_il_bom_e_divide_crlf_cr_e_lf(): void
    {
        $this->assertSame(
            [1 => 'ATT-000001', 2 => 'ATT-000002', 3 => 'ATT-000003', 4 => 'ATT-000004'],
            LettureDaFile::daTesto("\xEF\xBB\xBFATT-000001\r\nATT-000002\rATT-000003\nATT-000004")
        );
    }

    public function test_salta_le_righe_vuote_e_fa_trim_mantenendo_il_numero_di_riga(): void
    {
        $this->assertSame(
            [2 => 'A1', 5 => 'B2'],
            LettureDaFile::daTesto("\n  A1  \n\n   \n\tB2\n")
        );
    }

    public function test_csv_con_punto_e_virgola_prende_la_prima_colonna(): void
    {
        $this->assertSame(
            [1 => 'codice', 2 => 'ATT-000001', 3 => 'PRN-ABC'],
            LettureDaFile::daTesto("codice;ora\nATT-000001;12:00\nPRN-ABC;12:01\n", true)
        );
    }

    public function test_csv_con_virgola_e_virgolette(): void
    {
        $this->assertSame(
            [1 => 'ATT;1', 2 => 'ATT-000002'],
            LettureDaFile::daTesto("\"ATT;1\",\"12,00\"\n\"ATT-000002\",x\n", true)
        );
    }

    public function test_txt_non_divide_sulle_virgole(): void
    {
        $this->assertSame([1 => 'A,B'], LettureDaFile::daTesto("A,B\n"));
    }

    public function test_file_caricato_csv_e_txt(): void
    {
        $csv = UploadedFile::fake()->createWithContent('letture.csv', "\xEF\xBB\xBFATT-1;x\r\nATT-2;y\r\n");
        $this->assertSame([1 => 'ATT-1', 2 => 'ATT-2'], LettureDaFile::codici($csv));

        $txt = UploadedFile::fake()->createWithContent('letture.txt', "ATT-1;x\n");
        $this->assertSame([1 => 'ATT-1;x'], LettureDaFile::codici($txt));
    }
}
