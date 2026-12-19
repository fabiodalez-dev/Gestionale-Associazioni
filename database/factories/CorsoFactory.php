<?php

namespace Database\Factories;

use App\Models\Associazione;
use App\Models\Corso;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Corso>
 */
class CorsoFactory extends Factory
{
    protected $model = Corso::class;

    public function definition(): array
    {
        return [
            'associazione_id' => Associazione::factory(),
            'nome' => 'Corso di '.fake()->randomElement(['nuoto', 'pallavolo', 'yoga', 'judo']),
            'disciplina' => fake()->randomElement(['Nuoto', 'Pallavolo', 'Yoga', 'Judo']),
            'stagione' => '2026/2027',
            'data_inizio' => '2026-10-01',
            'data_fine' => '2027-05-31',
            'istruttore_id' => null,
            'serie_id' => null,
            'posti_massimi' => null,
            'descrizione' => null,
            'attivo' => true,
        ];
    }
}
