<?php

namespace Database\Factories;

use App\Models\Istruttore;
use App\Models\OreIstruttore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OreIstruttore>
 */
class OreIstruttoreFactory extends Factory
{
    protected $model = OreIstruttore::class;

    public function definition(): array
    {
        return [
            'istruttore_id' => Istruttore::factory(),
            'associazione_id' => fn (array $attributi) => Istruttore::allTenants()->find($attributi['istruttore_id'])?->associazione_id,
            'evento_id' => null,
            'data' => now()->toDateString(),
            'ore' => '1.50',
            'tariffa_oraria' => '20.00',
            'descrizione' => null,
        ];
    }
}
