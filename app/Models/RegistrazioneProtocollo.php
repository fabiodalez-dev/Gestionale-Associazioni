<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Documento registrato nel protocollo. Il numero riparte ogni anno e una
 * registrazione non si elimina: si annulla, e il numero resta.
 */
class RegistrazioneProtocollo extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const VERSI = ['entrata' => 'Entrata', 'uscita' => 'Uscita'];

    public const MEZZI = ['pec' => 'PEC', 'email' => 'Email', 'posta' => 'Posta', 'raccomandata' => 'Raccomandata', 'mano' => 'A mano', 'portale' => 'Portale online'];

    protected $table = 'protocollo';

    protected $fillable = [
        'associazione_id',
        'anno',
        'numero',
        'verso',
        'mezzo',
        'data',
        'corrispondente',
        'oggetto',
        'riferimento',
        'annullata_il',
        'motivo_annullo',
        'registrata_da',
    ];

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'numero' => 'integer',
            'data' => 'date',
            'annullata_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function registrata(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }

    /**
     * Assegna il prossimo numero dell'anno. Va chiamato in una transazione.
     *
     * @param  array<string, mixed>  $dati
     */
    public static function registra(string $associazioneId, array $dati): self
    {
        Associazione::query()->whereKey($associazioneId)->lockForUpdate()->first();
        $anno = Carbon::today()->year;

        return self::query()->create($dati + [
            'associazione_id' => $associazioneId,
            'anno' => $anno,
            'numero' => 1 + (int) self::query()->where('anno', $anno)->max('numero'),
        ]);
    }

    public function getNumeroCompletoAttribute(): string
    {
        return sprintf('%04d/%d', $this->numero, $this->anno);
    }
}
