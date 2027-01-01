<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Persona o nucleo aiutato, non per forza socio. Può essere una persona
 * fragile: nome e recapito sono cifrati e restano fuori dal registro delle
 * modifiche (che salva i valori in chiaro), dalla ricerca e dalle API.
 */
class Beneficiario extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const TIPI = ['persona' => 'Persona', 'nucleo' => 'Nucleo'];

    protected $table = 'beneficiari';

    protected $fillable = ['associazione_id', 'codice', 'tipo', 'componenti', 'dati', 'informativa_il', 'chiuso_il', 'registrato_da'];

    protected $hidden = ['dati', 'token'];

    protected function casts(): array
    {
        return [
            'componenti' => 'integer',
            'dati' => 'encrypted:array',
            'informativa_il' => 'date',
            'chiuso_il' => 'date',
            'ridotto_il' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Intervento, $this>
     */
    public function interventi(): HasMany
    {
        return $this->hasMany(Intervento::class, 'beneficiario_id');
    }

    /** Il codice si legge dentro una transazione che blocca l'associazione. */
    public static function prossimoCodice(string $associazioneId): string
    {
        $ultimo = self::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->where('codice', 'like', 'B-%')->pluck('codice')
            ->map(fn (string $c): int => (int) substr($c, 2))->max();

        return 'B-'.str_pad((string) ((int) $ultimo + 1), 4, '0', STR_PAD_LEFT);
    }

    /** Una tessera nuova: quella di prima smette di valere. */
    public function nuovaTessera(): void
    {
        $this->forceFill(['token' => Str::random(48)])->save();
    }

    /** Toglie i dati della persona e tiene gli interventi per i conteggi. */
    public function riduci(): void
    {
        $this->forceFill([
            'dati' => null, 'token' => null, 'informativa_il' => null,
            'chiuso_il' => $this->chiuso_il ?? OraItaliana::giorno(), 'ridotto_il' => now(),
        ])->save();
    }
}
