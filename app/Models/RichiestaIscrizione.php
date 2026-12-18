<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Services\Iscrizioni\AllegatiIscrizione;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Richiesta di iscrizione socio inviata dal form pubblico /a/{slug}/iscriviti.
 *
 * Macchina a stati: in_attesa → approvata | rifiutata.
 * In modalità 'diretta' la richiesta nasce già approvata (gestita_da null:
 * nessun intervento admin). dati_form è lo snapshot JSON di tutti i valori
 * inviati; socio_id punta al preiscritto creato dal FormIscrizioneService
 * (null se il socio viene eliminato al rifiuto).
 *
 * Allegati (issue #104, AllegatiIscrizione): firma tracciata a schermo e
 * certificato medico sul disco privato. Il certificato resta qui finché la
 * segreteria non lo registra tra i documenti del socio
 * (certificato_documento_id); la firma resta con la richiesta. Eliminando
 * la richiesta i file vanno via con lei.
 *
 * @property ?string $certificato_percorso
 * @property ?string $certificato_nome_file
 * @property ?string $certificato_tipo
 * @property ?Carbon $certificato_scadenza
 * @property ?string $certificato_documento_id
 * @property ?string $firma_percorso
 * @property ?Carbon $firmata_at
 */
class RichiestaIscrizione extends Model
{
    use BelongsToAssociazione;
    use HasFactory;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_IN_ATTESA = 'in_attesa';

    public const STATO_APPROVATA = 'approvata';

    public const STATO_RIFIUTATA = 'rifiutata';

    protected $table = 'richieste_iscrizione';

    protected $fillable = [
        'associazione_id',
        'account_id',
        'socio_id',
        'stato',
        'dati_form',
        'motivo_rifiuto',
        'gestita_da',
        'gestita_at',
        'delibera_numero',
        'delibera_data',
        'referral_codice',
        'certificato_percorso',
        'certificato_nome_file',
        'certificato_tipo',
        'certificato_scadenza',
        'certificato_documento_id',
        'firma_percorso',
        'firmata_at',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $richiesta): void {
            app(AllegatiIscrizione::class)->elimina($richiesta);
        });
    }

    protected function casts(): array
    {
        return [
            'dati_form' => 'array',
            'gestita_at' => 'datetime',
            'delibera_data' => 'date',
            'certificato_scadenza' => 'date',
            'firmata_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * Il socio preiscritto creato dal form (null dopo un rifiuto con eliminazione).
     *
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * Admin che ha gestito la richiesta (approvazione/rifiuto).
     *
     * @return BelongsTo<Utente, $this>
     */
    /**
     * Socio "ambasciatore" che ha invitato il richiedente con il proprio
     * codice referral (f.23 — piano "Organizzazione 3").
     *
     * @return BelongsTo<Socio, $this>
     */
    public function socioReferente(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'referral_codice', 'codice_referral');
    }

    public function gestore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'gestita_da');
    }

    /**
     * @param  Builder<RichiestaIscrizione>  $query
     * @return Builder<RichiestaIscrizione>
     */
    public function scopeInAttesa(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_IN_ATTESA);
    }

    public function isInAttesa(): bool
    {
        return $this->stato === self::STATO_IN_ATTESA;
    }

    public function isApprovata(): bool
    {
        return $this->stato === self::STATO_APPROVATA;
    }

    public function isRifiutata(): bool
    {
        return $this->stato === self::STATO_RIFIUTATA;
    }

    public function haFirma(): bool
    {
        return filled($this->firma_percorso);
    }

    /** Certificato caricato con la richiesta e non ancora registrato tra i documenti del socio. */
    public function haCertificatoDaRegistrare(): bool
    {
        return filled($this->certificato_percorso);
    }

    /**
     * Documento del socio creato dal certificato della richiesta.
     *
     * @return BelongsTo<DocumentoSocio, $this>
     */
    public function certificatoDocumento(): BelongsTo
    {
        return $this->belongsTo(DocumentoSocio::class, 'certificato_documento_id');
    }
}
