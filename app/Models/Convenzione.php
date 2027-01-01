<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Convenzione riservata ai soci: chi la offre controlla la tessera dal QR.
 */
class Convenzione extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'convenzioni';

    protected $attributes = [
        'sul_sito' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'nome',
        'vantaggio',
        'descrizione',
        'indirizzo',
        'contatto',
        'sito',
        'dal',
        'al',
        'sul_sito',
    ];

    protected function casts(): array
    {
        return [
            'dal' => 'date',
            'al' => 'date',
            'sul_sito' => 'boolean',
        ];
    }

    /**
     * @param  Builder<Convenzione>  $query
     * @return Builder<Convenzione>
     */
    public function scopeValide(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('dal')->orWhereDate('dal', '<=', OraItaliana::giorno()))
            ->where(fn (Builder $q) => $q->whereNull('al')->orWhereDate('al', '>=', OraItaliana::giorno()));
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereBetween('al', [$dal, $al])->get()
            ->map(fn (self $c) => ['titolo' => 'Scade la convenzione con '.$c->nome, 'dettaglio' => $c->vantaggio, 'data' => $c->al, 'url' => route('convenzioni.edit', $c)])
            ->values()->all();
    }
}
