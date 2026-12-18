<?php

namespace Database\Factories;

use App\Models\Associazione;
use App\Models\Istruttore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Istruttore>
 */
class IstruttoreFactory extends Factory
{
    protected $model = Istruttore::class;

    public function definition(): array
    {
        return [
            'associazione_id' => Associazione::factory(),
            'socio_id' => null,
            'nome' => fake()->firstName(),
            'cognome' => fake()->lastName(),
            'codice_fiscale' => null,
            'qualifica' => 'Istruttore',
            'disciplina' => fake()->randomElement(['Nuoto', 'Pallavolo', 'Yoga', 'Judo']),
            'tariffa_oraria' => '20.00',
            'attivo' => true,
            'note' => null,
        ];
    }

    public function disattivo(): static
    {
        return $this->state(['attivo' => false]);
    }
}
