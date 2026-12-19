<?php

namespace Database\Factories;

use App\Models\Associazione;
use App\Models\CentroEstivo;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CentroEstivo>
 */
class CentroEstivoFactory extends Factory
{
    protected $model = CentroEstivo::class;

    public function definition(): array
    {
        return [
            'associazione_id' => Associazione::factory(),
            'nome' => 'Centro estivo '.fake()->randomElement(['ragazzi', 'bambini', 'sportivo', 'in città']),
            'anno' => now()->year,
            'descrizione' => null,
            'attivo' => true,
        ];
    }
}
