<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;

/**
 * Documento PDF mandato a uno o più soci perché lo firmino. L'impronta SHA-256
 * fissa il contenuto al momento dell'invio.
 */
class RichiestaFirma extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'richieste_firma';

    protected $fillable = [
        'associazione_id',
        'titolo',
        'testo',
        'impronta',
        'scade_il',
        'creata_da',
    ];

    protected function casts(): array
    {
        return [
            'scade_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function creata(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'creata_da');
    }

    /**
     * @return HasMany<FirmaDocumento, $this>
     */
    public function firme(): HasMany
    {
        return $this->hasMany(FirmaDocumento::class, 'richiesta_id');
    }

    public function scaduta(): bool
    {
        return $this->scade_il->lt(OraItaliana::giorno());
    }

    /** Contenuto del PDF, null se il file manca o non è più quello inviato. */
    public function contenuto(): ?string
    {
        $file = $this->getFirstMedia(self::COLLEZIONE_ALLEGATI);
        $stream = $file?->stream();
        if (! is_resource($stream)) {
            return null;
        }
        $contenuto = (string) stream_get_contents($stream);
        fclose($stream);

        return hash_equals($this->impronta, hash('sha256', $contenuto)) ? $contenuto : null;
    }
}
