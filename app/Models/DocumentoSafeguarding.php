<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;

/**
 * Modello organizzativo o codice di condotta contro abusi, violenze e
 * discriminazioni (art. 16 D.Lgs. 39/2021).
 */
class DocumentoSafeguarding extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPI = ['modello' => 'Modello organizzativo e di controllo', 'codice' => 'Codice di condotta'];

    protected $table = 'documenti_safeguarding';

    protected $fillable = [
        'associazione_id',
        'tipo',
        'adottato_il',
        'rivedere_entro',
        'pubblicato_il',
    ];

    protected function casts(): array
    {
        return [
            'adottato_il' => 'date',
            'rivedere_entro' => 'date',
            'pubblicato_il' => 'date',
        ];
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        // Solo l'ultima versione di ogni documento: le altre sono già sostituite
        return self::query()->orderByDesc('adottato_il')->orderByDesc('created_at')->get()->unique('tipo')
            ->filter(fn (self $d) => $d->rivedere_entro?->betweenIncluded($dal, $al) ?? false)
            ->map(fn (self $d) => ['titolo' => 'Revisione: '.(self::TIPI[$d->tipo] ?? $d->tipo), 'dettaglio' => 'Safeguarding', 'data' => $d->rivedere_entro, 'url' => route('safeguarding.index')])
            ->values()->all();
    }
}
