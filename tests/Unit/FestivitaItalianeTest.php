<?php

namespace Tests\Unit;

use App\Support\FestivitaItaliane;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Festività nazionali calcolate da regole (#34).
 */
class FestivitaItalianeTest extends TestCase
{
    public function test_pasqua_nota_in_anni_campione(): void
    {
        $attese = [
            1900 => '1900-04-15', 1913 => '1913-03-23', 1943 => '1943-04-25', 1954 => '1954-04-18',
            1961 => '1961-04-02', 2000 => '2000-04-23', 2008 => '2008-03-23', 2011 => '2011-04-24',
            2019 => '2019-04-21', 2024 => '2024-03-31', 2025 => '2025-04-20', 2026 => '2026-04-05',
            2027 => '2027-03-28', 2038 => '2038-04-25', 2049 => '2049-04-18', 2100 => '2100-03-28',
        ];

        foreach ($attese as $anno => $data) {
            $this->assertSame($data, FestivitaItaliane::pasquaMeeus($anno)->toDateString(), "Pasqua {$anno} (Meeus)");
            $this->assertSame($data, FestivitaItaliane::pasqua($anno)->toDateString(), "Pasqua {$anno}");
        }
    }

    public function test_pasqua_dal_1900_al_2100_sempre_di_domenica_tra_22_marzo_e_25_aprile(): void
    {
        for ($anno = 1900; $anno <= 2100; $anno++) {
            $pasqua = FestivitaItaliane::pasquaMeeus($anno);

            $this->assertTrue($pasqua->isSunday(), "Pasqua {$anno} non è domenica");
            $this->assertGreaterThanOrEqual("{$anno}-03-22", $pasqua->toDateString());
            $this->assertLessThanOrEqual("{$anno}-04-25", $pasqua->toDateString());

            if (function_exists('easter_days')) {
                $this->assertSame(
                    CarbonImmutable::create($anno, 3, 21)->addDays(easter_days($anno))->toDateString(),
                    $pasqua->toDateString(),
                    "Pasqua {$anno}: Meeus e easter_days() non coincidono",
                );
            }
        }
    }

    public function test_festivita_del_2026(): void
    {
        $this->assertSame([
            '2026-01-01' => 'Capodanno',
            '2026-01-06' => 'Epifania',
            '2026-04-05' => 'Pasqua',
            '2026-04-06' => 'Lunedì dell\'Angelo',
            '2026-04-25' => 'Festa della Liberazione',
            '2026-05-01' => 'Festa del Lavoro',
            '2026-06-02' => 'Festa della Repubblica',
            '2026-08-15' => 'Ferragosto',
            '2026-10-04' => 'San Francesco d\'Assisi e Santa Caterina da Siena',
            '2026-11-01' => 'Ognissanti',
            '2026-12-08' => 'Immacolata Concezione',
            '2026-12-25' => 'Natale',
            '2026-12-26' => 'Santo Stefano',
        ], FestivitaItaliane::del(2026));
    }

    public function test_ogni_regola_ha_il_suo_anno_di_inizio(): void
    {
        $this->assertArrayNotHasKey('2025-10-04', FestivitaItaliane::del(2025), 'Il 4 ottobre è festivo solo dal 2026');
        $this->assertArrayHasKey('2027-10-04', FestivitaItaliane::del(2027));

        $this->assertArrayNotHasKey('1990-06-02', FestivitaItaliane::del(1990), 'Il 2 giugno è stato sospeso dal 1977 al 2000');
        $this->assertArrayHasKey('2001-06-02', FestivitaItaliane::del(2001));
        $this->assertArrayNotHasKey('1980-01-06', FestivitaItaliane::del(1980), 'L\'Epifania è stata sospesa dal 1978 al 1985');

        $this->assertSame('Ferragosto', FestivitaItaliane::del(2030)['2030-08-15'] ?? null);
        $this->assertArrayNotHasKey('2030-08-16', FestivitaItaliane::del(2030));
    }
}
