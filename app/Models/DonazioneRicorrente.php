<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Donazione che si ripete ogni mese o ogni anno con un abbonamento Stripe.
 * Ogni addebito riuscito crea una Donazione pagata collegata a questa.
 */
class DonazioneRicorrente extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const STATO_IN_ATTESA = 'in_attesa';

    public const STATO_ATTIVA = 'attiva';

    public const STATO_TERMINATA = 'terminata';

    /** Frequenze con il nome che usa Stripe. */
    public const FREQUENZE = ['month' => 'Ogni mese', 'year' => 'Ogni anno'];

    protected $table = 'donazioni_ricorrenti';

    protected $attributes = [
        'frequenza' => 'month',
        'anonimo' => false,
        'no_precompilata' => false,
        'stato' => self::STATO_IN_ATTESA,
    ];

    protected $fillable = [
        'associazione_id',
        'donatore_nome',
        'donatore_email',
        'donatore_codice_fiscale',
        'importo',
        'frequenza',
        'anonimo',
        'no_precompilata',
        'stato',
        'stripe_subscription_id',
        'terminata_il',
    ];

    protected function casts(): array
    {
        return [
            'importo' => 'decimal:2',
            'anonimo' => 'boolean',
            'no_precompilata' => 'boolean',
            'terminata_il' => 'datetime',
        ];
    }

    /**
     * @return HasMany<Donazione, $this>
     */
    public function donazioni(): HasMany
    {
        return $this->hasMany(Donazione::class, 'ricorrenza_id');
    }
}
