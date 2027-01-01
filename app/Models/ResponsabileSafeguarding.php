<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

/**
 * Responsabile contro abusi, violenze e discriminazioni (delibera CONI
 * 255/2023). Il suo utente è l'unico a leggere le segnalazioni che riceve.
 */
class ResponsabileSafeguarding extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Mesi di validità del certificato del casellario. */
    private const MESI_CASELLARIO = 6;

    protected $table = 'responsabili_safeguarding';

    protected $fillable = [
        'associazione_id',
        'utente_id',
        'nome',
        'email',
        'telefono',
        'nominato_il',
        'cessato_il',
        'casellario_il',
        'comunicato_il',
    ];

    protected function casts(): array
    {
        return [
            'nominato_il' => 'date',
            'cessato_il' => 'date',
            'casellario_il' => 'date',
            'comunicato_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }

    /**
     * @return HasMany<SegnalazioneSafeguarding, $this>
     */
    public function segnalazioni(): HasMany
    {
        return $this->hasMany(SegnalazioneSafeguarding::class, 'responsabile_id');
    }

    public static function inCarica(string $associazioneId): ?self
    {
        return self::query()->forAssociazione($associazioneId)->whereDate('nominato_il', '<=', OraItaliana::giorno())
            ->where(fn ($q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', OraItaliana::giorno()))
            ->orderByDesc('nominato_il')->orderByDesc('created_at')->first();
    }

    public function casellarioValido(): bool
    {
        return $this->casellario_il !== null && $this->casellario_il->copy()->addMonths(self::MESI_CASELLARIO)->gte($this->nominato_il);
    }
}
