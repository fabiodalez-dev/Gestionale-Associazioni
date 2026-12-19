<?php

namespace Database\Factories;

use App\Models\CentroEstivo;
use App\Models\ServizioCentroEstivo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ServizioCentroEstivo>
 */
class ServizioCentroEstivoFactory extends Factory
{
    protected $model = ServizioCentroEstivo::class;

    public function definition(): array
    {
        return [
            'centro_estivo_id' => CentroEstivo::factory(),
            'associazione_id' => fn (array $attributi) => CentroEstivo::allTenants()->find($attributi['centro_estivo_id'])?->associazione_id,
            'nome' => 'Mensa',
            'descrizione' => null,
            'prezzo' => '25.00',
            'per_periodo' => true,
        ];
    }
}
