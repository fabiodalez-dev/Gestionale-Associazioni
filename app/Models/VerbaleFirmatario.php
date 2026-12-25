<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Firmatario strutturato di un verbale (estensione §6.2 della spec):
 * può essere un socio, un utente admin oppure un nominativo libero,
 * con ruolo nella riunione (Presidente, Segretario, ...) e data firma.
 * Firma con un codice ricevuto via email, oppure su carta: allora lo segna
 * la segreteria. Le firme senza metodo sono di prima del codice: su carta.
 */
class VerbaleFirmatario extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const CON_CODICE = 'codice';

    public const SU_CARTA = 'carta';

    /** Giorni in cui vale il link mandato al firmatario. */
    public const GIORNI_LINK = 30;

    /** @var list<string> */
    protected array $activityLogExcept = ['codice', 'codice_scade_il', 'tentativi', 'codici_oggi', 'codici_il', 'ip', 'user_agent'];

    protected $hidden = ['codice'];

    protected $table = 'verbale_firmatari';

    protected $attributes = [
        'tentativi' => 0,
        'codici_oggi' => 0,
    ];

    protected $fillable = [
        'verbale_id',
        'associazione_id',
        'socio_id',
        'utente_id',
        'nome',
        'ruolo',
        'firmato_at',
        'metodo',
        'impronta',
        'ip',
        'user_agent',
        'invitato_il',
        'codice',
        'codice_scade_il',
        'tentativi',
        'codici_oggi',
        'codici_il',
    ];

    protected function casts(): array
    {
        return [
            'firmato_at' => 'datetime',
            'invitato_il' => 'datetime',
            'codice_scade_il' => 'datetime',
            'tentativi' => 'integer',
            'codici_oggi' => 'integer',
            'codici_il' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(function (VerbaleFirmatario $firmatario): void {
            if ($firmatario->firmato_at !== null) {
                throw ValidationException::withMessages(['verbale' => 'Chi ha già firmato non si toglie: per annullare le firme riapri il verbale.']);
            }
        });
    }

    /**
     * @return BelongsTo<Verbale, $this>
     */
    public function verbale(): BelongsTo
    {
        return $this->belongsTo(Verbale::class, 'verbale_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        // Un verbale mostra tutti i nomi, anche a chi vede solo alcune sedi
        return $this->belongsTo(Socio::class, 'socio_id')->withoutGlobalScope('sede')->withTrashed();
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function utente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'utente_id');
    }

    /**
     * Nominativo da mostrare: socio > utente > nome libero. Dopo la firma con
     * codice resta il nome che aveva quando ha firmato.
     */
    public function getNominativoAttribute(): string
    {
        if ($this->metodo === self::CON_CODICE && filled($this->nome)) {
            return (string) $this->nome;
        }

        if ($this->socio) {
            return trim($this->socio->nome.' '.$this->socio->cognome);
        }

        if ($this->utente) {
            return $this->utente->nome_completo;
        }

        return (string) $this->nome;
    }

    /** Email a cui mandare link e codice; null se non riceve email: firma su carta. */
    public function indirizzo(): ?string
    {
        if ($this->socio !== null) {
            return $this->socio->riceveEmail() ? $this->socio->email : null;
        }

        return $this->utente?->attivo && filled($this->utente->email) ? $this->utente->email : null;
    }

    /** Null finché non ha firmato. */
    public function descrizioneFirma(): ?string
    {
        $quando = $this->firmato_at?->copy()->timezone('Europe/Rome')->format('d/m/Y H:i');

        return match (true) {
            $quando === null => null,
            $this->metodo === self::CON_CODICE => 'Firma con codice il '.$quando,
            default => 'Firmato su carta, registrato il '.$quando,
        };
    }

    public function link(): string
    {
        return $this->indirizzoFirmato('show');
    }

    /** @param  array<string, mixed>  $parametri */
    public function indirizzoFirmato(string $azione, array $parametri = []): string
    {
        return URL::temporarySignedRoute('firma-verbale.'.$azione, $this->invitato_il?->copy()->addDays(self::GIORNI_LINK) ?? now(), ['firmatario' => $this->id] + $parametri);
    }
}
