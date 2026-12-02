<?php

namespace Tests\Unit\Support;

use App\Support\Code128;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Encoder Code 128-B delle etichette (issue #65).
 */
class Code128Test extends TestCase
{
    public function test_tabella_dei_simboli_coerente(): void
    {
        $this->assertCount(107, Code128::PATTERN);
        $this->assertCount(107, array_unique(Code128::PATTERN));

        foreach (Code128::PATTERN as $valore => $pattern) {
            $larghezze = array_map('intval', str_split($pattern));
            // 11 moduli per simbolo, 13 per lo Stop; moduli neri sempre pari
            $this->assertSame($valore === 106 ? 13 : 11, array_sum($larghezze), "Simbolo {$valore}");
            $barre = array_sum(array_filter($larghezze, fn ($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY));
            $this->assertSame(0, $barre % 2, "Simbolo {$valore}");
        }
    }

    public function test_start_b_valori_e_checksum(): void
    {
        // Start B (104) + 'A' (33) * 1 = 137 → 137 mod 103 = 34
        $this->assertSame([104, 33, 34], Code128::simboli('A'));

        // ATT-1: 104 + 33*1 + 52*2 + 52*3 + 13*4 + 17*5 = 534 → 534 mod 103 = 19
        $this->assertSame([104, 33, 52, 52, 13, 17, 19], Code128::simboli('ATT-1'));
    }

    public function test_moduli_con_zone_di_quiete(): void
    {
        $moduli = Code128::moduli('ATT-000001');

        // quiete 10 + (start + 10 caratteri + checksum) * 11 + stop 13 + quiete 10
        $this->assertCount(10 + 12 * 11 + 13 + 10, $moduli);
        $this->assertSame(array_fill(0, 10, false), array_slice($moduli, 0, 10));
        $this->assertSame(array_fill(0, 10, false), array_slice($moduli, -10));
        // Start B = 211214: 2 neri, 1 bianco, 1 nero, 2 bianchi, 1 nero, 4 bianchi
        $this->assertSame([true, true, false, true, false, false, true, false, false, false, false], array_slice($moduli, 10, 11));
        // Lo Stop termina con due moduli neri
        $this->assertSame([true, true], array_slice($moduli, -12, 2));
    }

    public function test_svg(): void
    {
        $svg = Code128::svg('ATT-000001', '40mm', '10mm');

        $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" width="40mm" height="10mm"', $svg);
        $this->assertStringContainsString('viewBox="0 0 165 40"', $svg);
        $this->assertGreaterThan(20, substr_count($svg, '<rect'));
    }

    public function test_rifiuta_caratteri_non_ascii(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Code128::svg('perché');
    }
}
