<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ChiestaDaUnSocio;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Richiesta di un socio alla segreteria, con i messaggi delle due parti. Chi
 * segue solo alcune sedi vede quelle dei loro soci.
 */
class RichiestaSegreteria extends Model
{
    use BelongsToAssociazione;
    use ChiestaDaUnSocio;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const NUOVA = 'nuova';

    public const IN_CORSO = 'in_corso';

    public const CHIUSA = 'chiusa';

    public const STATI = [
        self::NUOVA => 'Nuova',
        self::IN_CORSO => 'In corso',
        self::CHIUSA => 'Chiusa',
    ];

    public const ARGOMENTI = [
        'quota' => 'Quota e pagamenti',
        'tessera' => 'Tessera',
        'attivita' => 'Corsi, eventi e attività',
        'documenti' => 'Documenti e certificati',
        'dati' => 'I miei dati',
        'altro' => 'Altro',
    ];

    protected $table = 'richieste_segreteria';

    protected $attributes = ['stato' => self::NUOVA, 'da_rispondere' => true, 'da_tutore' => false];

    protected $fillable = [
        'associazione_id', 'socio_id', 'account_id', 'da_tutore', 'richiedente', 'argomento', 'oggetto',
        'stato', 'da_rispondere', 'assegnata_a', 'ultimo_messaggio_il', 'chiusa_il',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['oggetto', 'richiedente', 'ultimo_messaggio_il', 'da_rispondere'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean', 'da_rispondere' => 'boolean', 'ultimo_messaggio_il' => 'datetime', 'chiusa_il' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Uno alla volta: il vincolo del database lascerebbe gli allegati sul disco
        static::deleting(fn (self $richiesta) => $richiesta->messaggi()->withoutGlobalScopes()->get()->each->delete());
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Utente, $this> */
    public function incaricato(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'assegnata_a');
    }

    /** @return HasMany<MessaggioSegreteria, $this> */
    public function messaggi(): HasMany
    {
        return $this->hasMany(MessaggioSegreteria::class, 'richiesta_id')->orderBy('created_at')->orderBy('id');
    }
}
