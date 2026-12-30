<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Messaggio di una richiesta alla segreteria, con al massimo un allegato. Il testo non va nel registro delle modifiche. */
class MessaggioSegreteria extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasUuids;

    protected $table = 'richieste_segreteria_messaggi';

    protected $fillable = ['associazione_id', 'richiesta_id', 'dalla_segreteria', 'utente_id', 'autore', 'testo'];

    protected function casts(): array
    {
        return ['dalla_segreteria' => 'boolean'];
    }

    /** @return BelongsTo<RichiestaSegreteria, $this> */
    public function richiesta(): BelongsTo
    {
        return $this->belongsTo(RichiestaSegreteria::class, 'richiesta_id');
    }

    /** Quello con cui la richiesta è stata aperta. */
    public function primo(): bool
    {
        return ! self::allTenants()->where('richiesta_id', $this->richiesta_id)->whereKeyNot($this->id)->exists();
    }

    public function allegato(): ?Media
    {
        return $this->getFirstMedia(self::COLLEZIONE_ALLEGATI);
    }
}
