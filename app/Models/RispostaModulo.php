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

    public const NUOVA = 'nuova';

    public const VERIFICATA = 'verificata';

    public const PROTOCOLLATA = 'protocollata';

    /** A che punto è l'associazione con una segnalazione. */
    public const STATI = [self::NUOVA => 'Nuova', 'in_verifica' => 'In verifica', self::VERIFICATA => 'Verificata', self::PROTOCOLLATA => 'Protocollata', 'archiviata' => 'Archiviata'];

    /** Quelle di cui l'associazione risponde: solo i loro punti si esportano. */
    public const VERIFICATE = [self::VERIFICATA, self::PROTOCOLLATA];

    protected $table = 'moduli_risposte';

    protected $fillable = ['associazione_id', 'modulo_id', 'socio_id', 'dati', 'informativa', 'elimina_il', 'stato', 'nota_interna', 'progetto_id', 'protocollo_id'];

    protected $attributes = ['stato' => self::NUOVA];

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

    /** @return BelongsTo<Progetto, $this> */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /** @return BelongsTo<RegistrazioneProtocollo, $this> */
    public function protocollo(): BelongsTo
    {
        return $this->belongsTo(RegistrazioneProtocollo::class, 'protocollo_id');
    }

    /** Si può ancora registrare in protocollo: mai fatto, o la registrazione è stata annullata. */
    public function daProtocollare(): bool
    {
        return $this->protocollo === null || $this->protocollo->annullata_il !== null;
    }

    /** @return list<string> i punti sulla mappa indicati nella risposta */
    public function punti(): array
    {
        return array_values(array_filter(array_map(fn (array $v): ?string => $v['tipo'] === 'coordinate' && filled($v['valore']) ? (string) $v['valore'] : null, $this->dati ?? [])));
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
