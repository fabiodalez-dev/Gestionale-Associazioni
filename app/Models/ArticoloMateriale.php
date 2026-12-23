<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Divisa, chiave o altro materiale dato ai soci. `taglie` associa a ogni taglia
 * i pezzi acquistati; senza taglie si usa la chiave vuota.
 */
class ArticoloMateriale extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'articoli_materiale';

    protected $attributes = [
        'da_restituire' => false,
        'archiviato' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'nome',
        'taglie',
        'da_restituire',
        'archiviato',
    ];

    protected function casts(): array
    {
        return [
            'taglie' => 'array',
            'da_restituire' => 'boolean',
            'archiviato' => 'boolean',
        ];
    }

    /**
     * @return HasMany<ConsegnaMateriale, $this>
     */
    public function consegne(): HasMany
    {
        return $this->hasMany(ConsegnaMateriale::class, 'articolo_id');
    }

    /** @return list<string> */
    public function nomiTaglie(): array
    {
        return array_values(array_filter(array_map(strval(...), array_keys($this->taglie ?? [])), fn (string $t) => $t !== ''));
    }

    /**
     * Pezzi per taglia: acquistati, fuori (consegnati e non resi), prenotati
     * e da ordinare per coprire le prenotazioni.
     *
     * @return list<array{taglia: string, acquistati: int, fuori: int, prenotati: int, da_ordinare: int}>
     */
    public function riepilogo(): array
    {
        $fuori = $prenotati = [];
        foreach ($this->consegne as $c) {
            $taglia = (string) $c->taglia;
            if ($c->consegnato_il === null) {
                $prenotati[$taglia] = ($prenotati[$taglia] ?? 0) + $c->quantita;
            } elseif ($c->reso_il === null) {
                $fuori[$taglia] = ($fuori[$taglia] ?? 0) + $c->quantita;
            }
        }

        $righe = [];
        foreach (array_unique([...array_map(strval(...), array_keys($this->taglie ?? [])), ...array_map(strval(...), array_keys($prenotati + $fuori))]) as $taglia) {
            $acquistati = (int) ($this->taglie[$taglia] ?? 0);
            $righe[] = [
                'taglia' => $taglia,
                'acquistati' => $acquistati,
                'fuori' => $fuori[$taglia] ?? 0,
                'prenotati' => $prenotati[$taglia] ?? 0,
                'da_ordinare' => max(0, ($fuori[$taglia] ?? 0) + ($prenotati[$taglia] ?? 0) - $acquistati),
            ];
        }

        return $righe;
    }
}
