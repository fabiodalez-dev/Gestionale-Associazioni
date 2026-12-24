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
 * Assicurazione dei volontari contro infortuni, malattie e danni a terzi (art.
 * 18 D.Lgs. 117/2017).
 */
class PolizzaVolontari extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const TIPI = ['collettiva' => 'Collettiva', 'numerica' => 'Numerica'];

    public const COPERTURE = ['tutti' => 'Tutti i volontari', 'stabile' => 'Solo non occasionali', 'occasionale' => 'Solo occasionali'];

    protected $table = 'polizze_volontari';

    protected $attributes = [
        'tipo' => 'collettiva',
        'copertura' => 'tutti',
    ];

    protected $fillable = [
        'associazione_id',
        'compagnia',
        'numero',
        'tipo',
        'copertura',
        'persone',
        'dal',
        'al',
        'giorni_denuncia',
    ];

    protected function casts(): array
    {
        return [
            'persone' => 'integer',
            'dal' => 'date',
            'al' => 'date',
            'giorni_denuncia' => 'integer',
        ];
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereBetween('al', [$dal, $al])->get()
            ->map(fn (self $p) => [
                'titolo' => 'Scadenza della polizza dei volontari',
                'dettaglio' => $p->compagnia.', polizza '.$p->numero,
                'data' => $p->al,
                'url' => route('registro-volontari.index'),
            ])->values()->all();
    }
}
