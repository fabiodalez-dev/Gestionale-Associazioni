<?php

namespace Tests\Unit\Support;

use App\Services\Tessere\CodiceCheckin;
use PHPUnit\Framework\TestCase;

/**
 * Classificazione dei codici del check-in in PHP (issue #66), allineata a
 * quella dello scanner in JavaScript.
 */
class CodiceCheckinTest extends TestCase
{
    private const UUID = '0b8f2a6e-1c2d-4e5f-8a9b-0c1d2e3f4a5b';

    public function test_classificazione(): void
    {
        $token = str_repeat('ab', 32);

        $this->assertSame(['tipo' => 'biglietto', 'dati' => ['qr_token' => $token]], CodiceCheckin::classifica('https://x.it/verifica-biglietto/'.strtoupper($token)));
        $this->assertSame(['tipo' => 'biglietto', 'dati' => ['qr_token' => $token]], CodiceCheckin::classifica(strtoupper($token)));
        $this->assertSame(['tipo' => 'biglietto', 'dati' => ['codice' => 'PRN-AB12']], CodiceCheckin::classifica(' prn-ab12 '));
        $this->assertSame(['tipo' => 'tessera', 'dati' => ['tessera_id' => self::UUID]], CodiceCheckin::classifica('https://x.it/verifica-tessera/'.strtoupper(self::UUID).'?signature=abc'));
        $this->assertSame(['tipo' => 'tessera', 'dati' => ['tessera_id' => self::UUID]], CodiceCheckin::classifica('https://x.it/scanner-tessera?t='.self::UUID));
        $this->assertSame(['tipo' => 'tessera', 'dati' => ['tessera_id' => self::UUID]], CodiceCheckin::classifica(strtoupper(self::UUID)));
        $this->assertSame(['tipo' => 'tessera', 'dati' => ['numero_tessera' => '20260012', 'numero_socio' => '20260012']], CodiceCheckin::classifica('20260012'));
        $this->assertNull(CodiceCheckin::classifica('https://example.org/altro'));
        $this->assertNull(CodiceCheckin::classifica('   '));
    }

    public function test_codici_troppo_lunghi_non_riconosciuti_come_dallo_scanner(): void
    {
        // PRN-: max 20 caratteri come CheckinBigliettoRequest
        $this->assertSame('biglietto', CodiceCheckin::classifica('PRN-'.str_repeat('A', 16))['tipo'] ?? null);
        $this->assertNull(CodiceCheckin::classifica('PRN-'.str_repeat('A', 17)));

        // Numero tessera/socio: max 50 caratteri come CheckinTesseraRequest
        $this->assertSame('tessera', CodiceCheckin::classifica(str_repeat('9', 50))['tipo'] ?? null);
        $this->assertNull(CodiceCheckin::classifica(str_repeat('9', 51)));
        $this->assertNull(CodiceCheckin::classifica(str_repeat('è', 51)));
    }

    public function test_chiave_normalizzata_per_i_ripetuti(): void
    {
        $this->assertSame(CodiceCheckin::chiave('PRN-AB12'), CodiceCheckin::chiave('prn-ab12'));
        $this->assertSame(CodiceCheckin::chiave(self::UUID), CodiceCheckin::chiave('https://x.it/verifica-tessera/'.strtoupper(self::UUID)));
        $this->assertSame(CodiceCheckin::chiave(str_repeat('ab', 32)), CodiceCheckin::chiave(str_repeat('AB', 32)));
        $this->assertNotSame(CodiceCheckin::chiave('A-1'), CodiceCheckin::chiave('a-1'));
    }
}
