<?php

namespace Tests\Unit\Support;

use App\Support\Telefono;
use PHPUnit\Framework\TestCase;

class TelefonoTest extends TestCase
{
    public function test_i_formati_dello_stesso_cellulare_coincidono(): void
    {
        foreach (['333 12 34 567', '+393331234567', '3331234567', '+39 333-123.4567', '0039 333 1234567', '(+39) 333/1234567'] as $formato) {
            $this->assertSame('3331234567', Telefono::normalizza($formato), $formato);
        }
    }

    public function test_i_fissi_mantengono_lo_zero_iniziale(): void
    {
        $this->assertSame('0612345678', Telefono::normalizza('06 1234 5678'));
        $this->assertSame('0612345678', Telefono::normalizza('+39 06 1234 5678'));
        $this->assertSame('049123456', Telefono::normalizza('+39 049 123456'));
    }

    public function test_un_numero_che_inizia_per_39_senza_prefisso_resta_intero(): void
    {
        $this->assertSame('3912345678', Telefono::normalizza('391 234 5678'));
        $this->assertSame('393123', Telefono::normalizza('393123'));
    }

    public function test_vuoto_o_senza_cifre_diventa_null(): void
    {
        $this->assertNull(Telefono::normalizza(null));
        $this->assertNull(Telefono::normalizza(''));
        $this->assertNull(Telefono::normalizza(' - '));
    }
}
