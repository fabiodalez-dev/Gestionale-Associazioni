<?php

namespace Database\Factories;

use App\Models\Quota;
use App\Models\Socio;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Quota>
 */
class QuotaFactory extends Factory
{
    protected $model = Quota::class;

    public function definition(): array
    {
        return [
            'socio_id' => Socio::factory(),
            // Stessa associazione del socio (coerenza multi-tenant)
            'associazione_id' => function (array $attributes) {
                return Socio::withoutGlobalScopes()->find($attributes['socio_id'])->associazione_id;
            },
            'anno' => (int) OraItaliana::oggi()->year,
            'importo' => fake()->randomFloat(2, 10, 100),
            'data_scadenza' => OraItaliana::giorno()->endOfYear()->toDateString(),
            'data_pagamento' => null,
            'stato' => Quota::STATO_DA_PAGARE,
            'tipo' => 'Tesseramento',
        ];
    }

    public function pagata(): static
    {
        return $this->state(fn (array $attributes) => [
            'stato' => Quota::STATO_PAGATA,
            'data_pagamento' => OraItaliana::oggi()->toDateString(),
            'metodo_pagamento' => fake()->randomElement(['contanti', 'bonifico', 'carta']),
        ]);
    }

    public function scaduta(): static
    {
        return $this->state(fn (array $attributes) => [
            'anno' => (int) now()->subYear()->year,
            'data_scadenza' => OraItaliana::giorno()->subMonths(2)->toDateString(),
        ]);
    }
}
