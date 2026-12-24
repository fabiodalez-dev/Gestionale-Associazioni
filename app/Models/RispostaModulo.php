<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Risposta a un modulo online. Con ogni valore si tiene la domanda com'era,
 * così il modulo può cambiare. Le risposte non finiscono nel registro attività.
 */
class RispostaModulo extends Model implements HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasUuids;

    protected $table = 'moduli_risposte';

    protected $fillable = ['associazione_id', 'modulo_id', 'socio_id', 'dati', 'informativa', 'elimina_il'];

    /** dati: id del campo => etichetta, tipo, valore. */
    protected function casts(): array
    {
        return ['dati' => 'array', 'elimina_il' => 'datetime'];
    }

    /** @return BelongsTo<ModuloOnline, $this> */
    public function modulo(): BelongsTo
    {
        return $this->belongsTo(ModuloOnline::class, 'modulo_id');
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    public function testo(string $campo): string
    {
        $voce = $this->dati[$campo] ?? null;
        $valore = $voce['valore'] ?? null;

        return match (true) {
            $valore === null || $valore === '' => '',
            $voce['tipo'] === 'checkbox' => $valore ? 'Sì' : 'No',
            $voce['tipo'] === 'date' => Carbon::parse($valore)->format('d/m/Y'),
            default => (string) $valore,
        };
    }

    /** File caricato o immagine della firma di un campo. */
    public function file(string $campo): ?Media
    {
        return $this->getMedia(self::COLLEZIONE_ALLEGATI)->first(fn (Media $m): bool => $m->getCustomProperty('campo') === $campo);
    }
}
