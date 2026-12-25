<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Riga del registro delle azioni esterne: chi, quando, quale azione, quanti
 * soci (non quali) ed esito. Del gettone si salva solo l'impronta. Si elimina
 * dopo 90 giorni.
 */
class AzioneEsternaChiamata extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use MassPrunable;

    public const GIORNI = 90;

    protected $hidden = ['gettone_hash'];

    protected $table = 'azioni_esterne_chiamate';

    protected $attributes = [
        'stato' => 'in_corso',
    ];

    protected $fillable = [
        'associazione_id',
        'azione_id',
        'utente_id',
        'azione_nome',
        'origine',
        'numero_soci',
        'stato',
        'codice_http',
        'errore',
        'gettone_hash',
        'gettone_scade_il',
    ];

    protected function casts(): array
    {
        return [
            'numero_soci' => 'integer',
            'codice_http' => 'integer',
            'gettone_scade_il' => 'datetime',
            'gettone_usato_il' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<AzioneEsterna, $this>
     */
    public function azione(): BelongsTo
    {
        return $this->belongsTo(AzioneEsterna::class, 'azione_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('created_at', '<', now()->subDays(self::GIORNI));
    }
}
