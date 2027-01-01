<?php

namespace Tests\Unit\Support;

use App\Support\TotaleDistinta;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** Il totale di una distinta dice quanto si è mosso e quanto era previsto (#480). */
class TotaleDistintaTest extends TestCase
{
    /** @param array<string, int> $esclusi */
    #[TestWith(['300.00', 300.0, [], '€ 300,00'])]
    #[TestWith(['0.30', 0.1 + 0.2, [], '€ 0,30'])]
    #[TestWith(['300.00', 200.0, ['respinto' => 1, 'annullato' => 0], '€ 200,00 su € 300,00 (1 respinto)'])]
    #[TestWith(['1300.50', 0.0, ['respinto' => 2, 'annullato' => 1], '€ 0,00 su € 1.300,50 (2 respinti, 1 annullato)'])]
    #[TestWith(['300.00', 200.0, [], '€ 200,00 su € 300,00'])]
    public function test_scritto(string $totale, float $effettivo, array $esclusi, string $atteso): void
    {
        $this->assertSame($atteso, TotaleDistinta::scritto($totale, $effettivo, $esclusi));
    }
}
