<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * Un PDF archiviato di un registro ufficiale. Un registro lungo ha più parti
 * con lo stesso «lotto», ognuna col suo codice di verifica (#384). Il file non
 * si rigenera mai: si scarica quello salvato.
 */
class RegistroArchiviato extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use InteractsWithMedia;

    public const PROTOCOLLO = 'protocollo';

    public const LIBRO_SOCI = 'libro_soci';

    public const VOLONTARI = 'volontari';

    public const TIPI = [self::PROTOCOLLO => 'Registro di protocollo', self::LIBRO_SOCI => 'Libro soci', self::VOLONTARI => 'Registro dei volontari'];

    public const COLLEZIONE = 'registro';

    protected $table = 'registri_archiviati';

    protected $fillable = ['associazione_id', 'tipo', 'anno', 'lotto', 'parte', 'parti', 'righe', 'contenuto', 'archiviato_da'];

    protected function casts(): array
    {
        return ['anno' => 'integer', 'parte' => 'integer', 'parti' => 'integer', 'righe' => 'integer'];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::COLLEZIONE)->useDisk('media_private')->singleFile();
    }

    /** @return BelongsTo<Utente, $this> */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'archiviato_da');
    }

    /** @return MorphOne<DocumentoVerificabile, $this> */
    public function verifica(): MorphOne
    {
        return $this->morphOne(DocumentoVerificabile::class, 'origine');
    }

    /** «Registro di protocollo 2025», «Libro soci». */
    public function getTitoloAttribute(): string
    {
        return trim((self::TIPI[$this->tipo] ?? 'Registro').' '.$this->anno);
    }

    public function nomeFile(): string
    {
        return str_replace('_', '-', $this->tipo).($this->anno !== null ? '-'.$this->anno : '')
            .'-archiviato-'.OraItaliana::di($this->created_at)?->format('Ymd').($this->parti > 1 ? '-parte-'.$this->parte : '').'.pdf';
    }
}
