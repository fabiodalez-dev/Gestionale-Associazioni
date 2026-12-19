<?php

namespace Database\Factories;

use App\Models\Corso;
use App\Models\PianoCorso;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PianoCorso>
 */
class PianoCorsoFactory extends Factory
{
    protected $model = PianoCorso::class;

    public function definition(): array
    {
        return [
            'associazione_id' => fn (array $attributi) => Corso::query()->withoutGlobalScopes()->find($attributi['corso_id'])?->associazione_id,
            'corso_id' => Corso::factory(),
            'tipo' => PianoCorso::TIPO_MENSILE,
            'nome' => null,
            'importo' => '40.00',
            'rate' => null,
            'attivo' => true,
        ];
    }
}
