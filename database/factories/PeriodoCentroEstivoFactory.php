<?php

namespace Database\Factories;

use App\Models\CentroEstivo;
use App\Models\PeriodoCentroEstivo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PeriodoCentroEstivo>
 */
class PeriodoCentroEstivoFactory extends Factory
{
    protected $model = PeriodoCentroEstivo::class;

    public function definition(): array
    {
        $inizio = now()->setDate(now()->year, 6, 15)->startOfWeek();

        return [
            'centro_estivo_id' => CentroEstivo::factory(),
            'associazione_id' => fn (array $attributi) => CentroEstivo::allTenants()->find($attributi['centro_estivo_id'])?->associazione_id,
            'nome' => 'Settimana 1',
            'data_inizio' => $inizio->toDateString(),
            'data_fine' => $inizio->copy()->addDays(4)->toDateString(),
            'posti' => 20,
            'prezzo' => '100.00',
        ];
    }
}
