<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Iscrizione di un ospite in attesa della conferma dell'email
 * (FormIscrizioneService::preparaConfermaOspite / confermaOspite).
 *
 * Scope di tenant come ogni tabella con associazione_id (nel flusso pubblico
 * il tenant arriva dallo slug); le query del servizio filtrano comunque
 * esplicitamente per associazione_id. dati_form è lo snapshot validato del
 * modulo, cifrato; scaduta (scade_at) la riga non vale più ed è eliminabile.
 *
 * Modalità ASD/SSD (fase 5): firma e certificato medico del modulo restano
 * su disco privato nella cartella() della riga; `allegati` (cifrato) ne
 * tiene percorsi e dati di contorno. Eliminando la riga come modello
 * (scadenza, prune, pulizia in preparaConfermaOspite) la cartella va via
 * con lei; alla conferma i file passano al socio e la cartella si svuota
 * dopo il commit (AllegatiIscrizione).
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

    protected function casts(): array
    {
        return [
            'dati_form' => 'encrypted:array',
            'allegati' => 'encrypted:array',
            'scade_at' => 'datetime',
        ];
    }

    /** Cartella dei file parcheggiati, sul disco privato local. */
    public const CARTELLA_ALLEGATI = 'iscrizioni-in-sospeso';

    protected static function booted(): void
    {
        // I file parcheggiati seguono la riga (le delete() via query non
        // passano di qui: chi le usa pulisce da sé)
        static::deleted(function (self $pendente): void {
            Storage::disk('local')->deleteDirectory(self::cartellaPer($pendente->associazione_id, $pendente->id));
        });
    }

    public static function cartellaPer(string $associazioneId, string $id): string
    {
        return self::CARTELLA_ALLEGATI.'/'.$associazioneId.'/'.$id;
    }

    public function cartella(): string
    {
        return self::cartellaPer($this->associazione_id, $this->id);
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
