<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Documento del fascicolo del singolo socio (estensione §6.1 della spec):
 * stesso storage privato dei documenti associazione (medialibrary),
 * con eventuale data di scadenza del documento (es. certificato medico).
 */
class DocumentoSocio extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use InteractsWithMedia;
    use NelPerimetroSedeTramite;
    use SoftDeletes;

    public const COLLEZIONE_FILE = 'file';

    /** Tipi documento suggeriti (la colonna tipo_documento resta una string libera, f.23). */
    public const TIPI_DOCUMENTO = [
        'certificato_medico' => 'Certificato medico',
        'documento_identita' => 'Documento identità',
        'tessera_sanitaria' => 'Tessera sanitaria',
        'autocertificazione' => 'Autocertificazione',
        'firma_modulo' => 'Firma del modulo di iscrizione',
        'altro' => 'Altro',
    ];

    public const TIPO_CERTIFICATO_MEDICO = 'certificato_medico';

    /** Immagine della firma tracciata sul modulo pubblico (modalità ASD/SSD, fase 5). */
    public const TIPO_FIRMA_MODULO = 'firma_modulo';

    /**
     * Sottotipi del certificato medico (modalità ASD/SSD, issue #83). Per
     * l'esenzione sotto i 6 anni il documento è la dichiarazione caricata;
     * l'esenzione per età si calcola comunque dalla data di nascita.
     */
    public const SOTTOTIPI_CERTIFICATO = [
        'non_agonistico' => 'Non agonistico',
        'agonistico' => 'Agonistico',
        'esenzione_under6' => 'Esenzione (sotto i 6 anni)',
    ];

    public const SOTTOTIPO_ESENZIONE = 'esenzione_under6';

    /** Certificato per l'attività agonistica: niente esenzione per età. */
    public const SOTTOTIPO_AGONISTICO = 'agonistico';

    /** Giorni di preavviso per il promemoria documento in scadenza (f.23). */
    public const GIORNI_PREAVVISO_SCADENZA = 30;

    protected $table = 'documenti_socio';

    protected $fillable = [
        'associazione_id',
        'socio_id',
        'nome_file',
        'percorso_file',
        'descrizione',
        'tipo_documento',
        'sottotipo',
        'data_rilascio',
        'data_scadenza',
        'caricato_da',
        'verificato_at',
        'verificato_da',
    ];

    protected function casts(): array
    {
        return [
            'data_rilascio' => 'date',
            'data_scadenza' => 'date',
            'verificato_at' => 'datetime',
        ];
    }

    /**
     * Un documento caricato dalla segreteria è verificato da chi lo carica.
     * Solo chi passa esplicitamente verificato_at = null (i moduli pubblici,
     * AllegatiIscrizione) crea un documento "da verificare": un certificato
     * così non vale per il controllo al check-in finché qualcuno non lo
     * verifica (CertificatiMedici).
     */
    protected static function booted(): void
    {
        static::creating(function (self $documento): void {
            if (! array_key_exists('verificato_at', $documento->getAttributes())) {
                $documento->verificato_at = now();
                $documento->verificato_da ??= $documento->caricato_da;
            }
        });
    }

    public function isVerificato(): bool
    {
        return $this->verificato_at !== null;
    }

    public function isCertificatoMedico(): bool
    {
        return $this->tipo_documento === self::TIPO_CERTIFICATO_MEDICO;
    }

    public function etichettaSottotipo(): ?string
    {
        return $this->sottotipo !== null ? (self::SOTTOTIPI_CERTIFICATO[$this->sottotipo] ?? $this->sottotipo) : null;
    }

    public function isScaduto(): bool
    {
        return $this->data_scadenza !== null
            && $this->data_scadenza->lt(OraItaliana::giorno());
    }

    public function isInScadenza(int $giorni = self::GIORNI_PREAVVISO_SCADENZA): bool
    {
        return $this->data_scadenza !== null
            && ! $this->isScaduto()
            && $this->data_scadenza->lte(OraItaliana::giorno()->addDays($giorni));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_FILE)
            ->useDisk('local')
            ->singleFile();
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function caricatoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'caricato_da');
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function verificatoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'verificato_da');
    }
}
