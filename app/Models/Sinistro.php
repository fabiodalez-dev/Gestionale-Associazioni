<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Infortunio o danno. Dati sulla salute: cifrati, fuori dal registro delle
 * modifiche (che salva i valori in chiaro), dalla ricerca e dalle API.
 */
class Sinistro extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasUuids;

    /** Anni dalla chiusura dopo i quali la scheda si cancella da sola. */
    public const ANNI_CONSERVAZIONE = 10;

    /** Campi cifrati in `dati` => etichetta. */
    public const CAMPI = [
        'persona' => 'Persona',
        'ruolo' => 'In qualità di',
        'nato_il' => 'Data di nascita',
        'recapito' => 'Recapito',
        'luogo' => 'Luogo',
        'attivita' => 'Attività',
        'descrizione' => 'Che cosa è successo',
        'lesioni' => 'Lesioni o danni',
        'soccorsi' => 'Soccorsi prestati',
        'testimoni' => 'Testimoni',
        'copertura' => 'Altra polizza',
        'pratica' => 'Numero della pratica',
        'esito' => 'Esito',
    ];

    public const RUOLI = ['socio' => 'Socio o atleta', 'volontario' => 'Volontario', 'istruttore' => 'Istruttore', 'pubblico' => 'Pubblico', 'altro' => 'Altro'];

    protected $table = 'sinistri';

    protected $fillable = [
        'associazione_id', 'socio_id', 'polizza_id', 'protocollo_id', 'accaduto_il', 'dati', 'denuncia_entro', 'denunciato_il', 'chiuso_il', 'registrato_da',
    ];

    protected $hidden = ['dati'];

    protected function casts(): array
    {
        return [
            'accaduto_il' => 'datetime',
            'dati' => 'encrypted:array',
            'denuncia_entro' => 'date',
            'denunciato_il' => 'date',
            'chiuso_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<PolizzaVolontari, $this>
     */
    public function polizza(): BelongsTo
    {
        return $this->belongsTo(PolizzaVolontari::class, 'polizza_id');
    }

    /**
     * @return BelongsTo<RegistrazioneProtocollo, $this>
     */
    public function protocollo(): BelongsTo
    {
        return $this->belongsTo(RegistrazioneProtocollo::class, 'protocollo_id');
    }

    /** Il numero di protocollo che vale, null se manca o è stato annullato. */
    public function protocolloValido(): ?RegistrazioneProtocollo
    {
        return $this->protocollo?->annullata_il === null ? $this->protocollo : null;
    }

    /** Compagnia o polizza scritta a mano, a cui va la denuncia. */
    public function assicurazione(): ?string
    {
        return $this->polizza === null ? ($this->dati['copertura'] ?? null) : $this->polizza->compagnia.', polizza '.$this->polizza->numero;
    }

    public function stato(): string
    {
        return match (true) {
            $this->chiuso_il !== null => 'Chiuso',
            $this->denunciato_il !== null => 'Denunciato',
            default => 'Da denunciare',
        };
    }

    /** Titolo nella pagina degli allegati: senza il nome della persona. */
    public function getTitoloAttribute(): string
    {
        return 'Fatto del '.$this->accaduto_il->format('d/m/Y');
    }

    /**
     * Ancora da denunciare, con un termine.
     *
     * @param  Builder<Sinistro>  $query
     * @return Builder<Sinistro>
     */
    public function scopeDaDenunciare(Builder $query): Builder
    {
        return $query->whereNull('denunciato_il')->whereNull('chiuso_il')->whereNotNull('denuncia_entro');
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->daDenunciare()
            ->whereDate('denuncia_entro', '>=', Carbon::parse($dal)->toDateString())->whereDate('denuncia_entro', '<=', Carbon::parse($al)->toDateString())->get()
            ->map(fn (self $s) => [
                'titolo' => 'Denuncia di un infortunio all\'assicurazione',
                'dettaglio' => $s->titolo,
                'data' => $s->denuncia_entro,
                'url' => route('infortuni.edit', $s),
            ])->values()->all();
    }
}
