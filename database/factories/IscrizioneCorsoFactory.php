<?php

namespace Database\Factories;

use App\Models\IscrizioneCorso;
use App\Models\PianoCorso;
use App\Models\Socio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Iscrizione senza quote: per le quote si passa da IscrizioneCorsoService.
 *
 * @extends Factory<IscrizioneCorso>
 */
class IscrizioneCorsoFactory extends Factory
{
    protected $model = IscrizioneCorso::class;

    public function definition(): array
    {
        return [
            'piano_id' => PianoCorso::factory(),
            'corso_id' => fn (array $attributi) => PianoCorso::query()->withoutGlobalScopes()->find($attributi['piano_id'])?->corso_id,
            'associazione_id' => fn (array $attributi) => PianoCorso::query()->withoutGlobalScopes()->find($attributi['piano_id'])?->associazione_id,
            'socio_id' => fn (array $attributi) => Socio::factory()->create(['associazione_id' => $attributi['associazione_id']])->id,
            'data_iscrizione' => '2026-10-01',
            'data_ritiro' => null,
            'note' => null,
        ];
    }
}
