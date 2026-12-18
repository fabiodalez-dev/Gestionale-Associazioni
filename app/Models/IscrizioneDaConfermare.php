<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Services\Iscrizioni\AllegatiIscrizione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Iscrizione di un ospite in attesa della conferma dell'email
 * (FormIscrizioneService::preparaConfermaOspite / confermaOspite).
 *
 * Scope di tenant come ogni tabella con associazione_id (nel flusso pubblico
 * il tenant arriva dallo slug); le query del servizio filtrano comunque
 * esplicitamente per associazione_id. dati_form è lo snapshot validato del
 * modulo, cifrato; scaduta (scade_at) la riga non vale più ed è eliminabile.
 * allegati (issue #104) sono i percorsi di firma e certificato parcheggiati
 * sul disco privato: eliminando la riga (scadenza, model:prune) i file
 * vanno via con lei; alla conferma passano alla richiesta.
 *
 * @property string $id
 * @property string $associazione_id
 * @property string $email
 * @property array<string, mixed> $dati_form
 * @property ?array<string, mixed> $allegati
 * @property ?string $ip
 * @property ?string $referral_codice
 * @property Carbon $scade_at
 */
class IscrizioneDaConfermare extends Model
{
    use BelongsToAssociazione;
    use HasUuids;
    use Prunable;

    protected $table = 'iscrizioni_da_confermare';

    protected $fillable = [
        'associazione_id',
        'email',
        'dati_form',
        'allegati',
        'ip',
        'referral_codice',
        'scade_at',
    ];

    /**
     * Righe tolte dall'ultimo delete() del modello: 0 se nel frattempo la
     * conferma ha già consumato la riga (vedi performDeleteOnModel).
     */
    private int $righeEliminate = 0;

    protected function casts(): array
    {
        return [
            'dati_form' => 'encrypted:array',
            'allegati' => 'encrypted:array',
            'scade_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // Solo le eliminazioni del modello: la conferma consuma la riga con
        // una query diretta e i file restano alla richiesta. Se la pulizia
        // delle scadute (o model:prune) ha letto la riga prima che una
        // conferma in corso la consumasse, il suo DELETE non trova nulla ma
        // l'evento parte lo stesso: i file sono già della richiesta
        static::deleted(function (self $pendente): void {
            if ($pendente->righeEliminate > 0) {
                app(AllegatiIscrizione::class)->pulisciDaConfermare($pendente);
            }
        });
    }

    protected function performDeleteOnModel()
    {
        $this->righeEliminate = $this->newModelQuery()->whereKey($this->getKey())->delete();

        $this->exists = false;
    }

    /**
     * @return BelongsTo<Associazione, $this>
     */
    public function associazione(): BelongsTo
    {
        return $this->belongsTo(Associazione::class);
    }

    public function isScaduta(): bool
    {
        return $this->scade_at->isPast();
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->withoutGlobalScopes()->where('scade_at', '<', now());
    }
}
