<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Istruttore o tecnico dell'associazione (#103, parte della #83): pagato a
 * ore con una tariffa oraria. Può essere collegato a un socio, da cui prende
 * nome, cognome e codice fiscale se non indicati.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string|null $socio_id
 * @property string $nome
 * @property string $cognome
 * @property string|null $codice_fiscale
 * @property string|null $qualifica
 * @property string|null $disciplina
 * @property string $tariffa_oraria
 * @property bool $attivo
 * @property string|null $note
 * @property-read string $nome_completo
 * @property-read Socio|null $socio
 */
class Istruttore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    protected $table = 'istruttori';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'nome',
        'cognome',
        'codice_fiscale',
        'qualifica',
        'disciplina',
        'tariffa_oraria',
        'attivo',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'tariffa_oraria' => 'decimal:2',
            'attivo' => 'boolean',
        ];
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->cognome.' '.$this->nome);
    }

    /**
     * @param  Builder<Istruttore>  $query
     * @return Builder<Istruttore>
     */
    public function scopeAttivi(Builder $query): Builder
    {
        return $query->where('attivo', true);
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return HasMany<OreIstruttore, $this>
     */
    public function ore(): HasMany
    {
        return $this->hasMany(OreIstruttore::class, 'istruttore_id');
    }
}
