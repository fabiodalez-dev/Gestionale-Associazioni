<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documento a livello di associazione (statuti, regolamenti, verbali scansionati...).
 *
 * Il file fisico è gestito con spatie/medialibrary (collezione 'file', disk privato):
 * niente accesso anonimo per URL come nel legacy — il download passa da una rotta
 * autenticata con Policy oppure da un link firmato temporaneo (miglioramento 16).
 * `nome_file`/`percorso_file` restano valorizzati per compatibilità con i dati migrati.
 */
class Documento extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use InteractsWithMedia;
    use SoftDeletes;

    public const COLLEZIONE_FILE = 'file';

    public const ESTENSIONI_PERMESSE = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'jpg', 'jpeg', 'png'];

    /**
     * Categorie ammesse sulla pagina Trasparenza del mini-sito (addendum
     * "Convocazioni assemblee + Trasparenza"); 'bilancio' è mostrata per prima.
     */
    public const CATEGORIE_PUBBLICHE = ['bilancio', 'statuto', 'regolamento', 'verbale', 'altro'];

    private const TIPI_APRIBILI = ['application/pdf', 'image/jpeg', 'image/png'];

    protected $table = 'documenti';

    public const UPDATED_AT = null;

    protected $fillable = [
        'associazione_id',
        'nome_file',
        'percorso_file',
        'descrizione',
        'categoria',
        'pubblico',
        'categoria_pubblica',
        'visibile_ai_soci',
        'dimensione_kb',
        'caricato_da',
    ];

    /** Tre livelli con due colonne: chi è pubblico lo vedono già tutti, quindi non è «per i soci». */
    protected static function booted(): void
    {
        static::saving(function (self $documento): void {
            if ($documento->pubblico) {
                $documento->visibile_ai_soci = false;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'pubblico' => 'boolean',
            'visibile_ai_soci' => 'boolean',
            'dimensione_kb' => 'integer',
        ];
    }

    /** Percorso del file sul disco privato, null se non c'è più. */
    public function percorsoAssoluto(): ?string
    {
        $percorso = $this->getFirstMedia(self::COLLEZIONE_FILE)?->getPath()
            ?? ($this->percorso_file !== '' ? Storage::disk('local')->path($this->percorso_file) : null);

        return $percorso !== null && is_file($percorso) ? $percorso : null;
    }

    /**
     * Tipo letto dal contenuto, se il browser può mostrare il file senza
     * rischi: PDF e immagini. Il resto si scarica.
     */
    public function tipoApribile(): ?string
    {
        $percorso = $this->percorsoAssoluto();
        $tipo = $percorso === null ? null : File::mimeType($percorso);

        return in_array($tipo, self::TIPI_APRIBILI, true) ? $tipo : null;
    }

    /**
     * Documenti pubblicati sulla pagina Trasparenza del mini-sito.
     *
     * @param  Builder<Documento>  $query
     * @return Builder<Documento>
     */
    public function scopePubblici(Builder $query): Builder
    {
        return $query->where('pubblico', true);
    }

    /**
     * Documenti che un socio legge nella sua area: quelli per i soci e quelli pubblici.
     *
     * @param  Builder<Documento>  $query
     * @return Builder<Documento>
     */
    public function scopePerSoci(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('visibile_ai_soci', true)->orWhere('pubblico', true));
    }

    /** Il file dal disco privato. I permessi li controlla chi chiama. */
    public function scarica(): BinaryFileResponse|StreamedResponse
    {
        $media = $this->getFirstMedia(self::COLLEZIONE_FILE);

        if ($media !== null) {
            return response()->download($media->getPath(), $this->nome_file);
        }

        // Record migrati dal legacy, senza media
        if ($this->percorso_file !== '' && Storage::disk('local')->exists($this->percorso_file)) {
            return Storage::disk('local')->download($this->percorso_file, $this->nome_file);
        }

        abort(404, 'File non trovato.');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE_FILE)
            ->useDisk('local')
            ->singleFile();
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function caricatoDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'caricato_da');
    }
}
