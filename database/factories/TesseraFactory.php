<?php

namespace Database\Factories;

use App\Models\Socio;
use App\Models\Tessera;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Tessera>
 */
class TesseraFactory extends Factory
{
    protected $model = Tessera::class;

    public function definition(): array
    {
        $anno = (int) OraItaliana::oggi()->year;

        return [
            'socio_id' => Socio::factory(),
            // Stessa associazione del socio (coerenza multi-tenant)
            'associazione_id' => function (array $attributes) {
                return Socio::withoutGlobalScopes()->find($attributes['socio_id'])->associazione_id;
            },
            'numero_tessera' => $anno.str_pad((string) fake()->unique()->numberBetween(1, 9999), 4, '0', STR_PAD_LEFT),
            'anno_validita' => $anno,
            'data_emissione' => OraItaliana::oggi()->toDateString(),
            'data_scadenza' => OraItaliana::giorno()->endOfYear()->toDateString(),
            'tipo_scadenza' => Tessera::TIPO_SCADENZA_SOLARE,
            'stato' => Tessera::STATO_ATTIVA,
        ];
    }

    public function annuale(): static
    {
        return $this->state(fn (array $attributes) => [
            'tipo_scadenza' => Tessera::TIPO_SCADENZA_ANNUALE,
            'data_scadenza' => OraItaliana::giorno()->addYear()->toDateString(),
        ]);
    }

    public function scaduta(): static
    {
        return $this->state(fn (array $attributes) => [
            'anno_validita' => (int) now()->subYear()->year,
            'data_emissione' => OraItaliana::giorno()->subYear()->toDateString(),
            'data_scadenza' => now()->subYear()->endOfYear()->toDateString(),
        ]);
    }
}
