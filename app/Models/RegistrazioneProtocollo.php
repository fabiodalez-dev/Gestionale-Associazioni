<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Documento registrato nel protocollo. Il numero riparte ogni anno e una
 * registrazione non si elimina: si annulla, e il numero resta.
 */
class RegistrazioneProtocollo extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const VERSI = ['entrata' => 'Entrata', 'uscita' => 'Uscita'];

    public const MEZZI = ['pec' => 'PEC', 'email' => 'Email', 'posta' => 'Posta', 'raccomandata' => 'Raccomandata', 'mano' => 'A mano', 'portale' => 'Portale online'];

    protected $table = 'protocollo';

    protected $fillable = [
        'associazione_id',
        'anno',
        'numero',
        'verso',
        'mezzo',
        'data',
        'corrispondente',
        'oggetto',
        'riferimento',
        'identificativo_messaggio',
        'precedente_id',
        'progetto_id',
        'scadenza_il',
        'evasa_il',
        'annullata_il',
        'motivo_annullo',
        'registrata_da',
    ];

    protected static function booted(): void
    {
        // Termine nuovo: il promemoria riparte
        static::updating(function (self $registrazione): void {
            if ($registrazione->isDirty('scadenza_il')) {
                $registrazione->promemoria_inviato_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'anno' => 'integer',
            'numero' => 'integer',
            'data' => 'date',
            'annullata_il' => 'datetime',
            'scadenza_il' => 'date',
            'evasa_il' => 'datetime',
            'promemoria_inviato_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Utente, $this>
     */
    public function registrata(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'registrata_da');
    }

    /**
     * La registrazione a cui questa risponde o fa seguito.
     *
     * @return BelongsTo<self, $this>
     */
    public function precedente(): BelongsTo
    {
        return $this->belongsTo(self::class, 'precedente_id');
    }

    /** @return HasMany<self, $this> */
    public function seguiti(): HasMany
    {
        return $this->hasMany(self::class, 'precedente_id')->orderBy('anno')->orderBy('numero');
    }

    /** @return BelongsTo<Progetto, $this> */
    public function progetto(): BelongsTo
    {
        return $this->belongsTo(Progetto::class, 'progetto_id');
    }

    /**
     * Con un termine ancora aperto. Lo chiude solo una registrazione valida di
     * verso opposto: un sollecito allo stesso ente non è una risposta.
     *
     * @param  Builder<self>  $query
     */
    public function scopeDaRiscontrare(Builder $query): void
    {
        $query->whereNotNull('scadenza_il')->whereNull('evasa_il')->whereNull('annullata_il')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('protocollo as seguito')->whereColumn('seguito.precedente_id', 'protocollo.id')
                ->whereNull('seguito.annullata_il')->whereColumn('seguito.verso', '!=', 'protocollo.verso'));
    }

    /** Come lo scope, sulle registrazioni già lette con i loro seguiti. */
    public function isDaRiscontrare(): bool
    {
        return $this->scadenza_il !== null && $this->evasa_il === null && $this->annullata_il === null
            && ! $this->seguiti->contains(fn (self $s): bool => $s->annullata_il === null && $s->verso !== $this->verso);
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->daRiscontrare()
            ->whereDate('scadenza_il', '>=', Carbon::parse($dal)->toDateString())->whereDate('scadenza_il', '<=', Carbon::parse($al)->toDateString())->get()
            ->map(fn (self $r) => [
                'titolo' => 'Risposta al protocollo '.$r->numero_completo,
                'dettaglio' => $r->corrispondente.': '.$r->oggetto,
                'data' => $r->scadenza_il,
                'url' => route('protocollo.index', ['anno' => $r->anno, 'cerca' => $r->numero_completo]),
            ])->values()->all();
    }

    /**
     * «0012/2026» in anno e numero, null se non è un numero di protocollo.
     *
     * @return array{anno: int, numero: int}|null
     */
    public static function daNumero(string $testo): ?array
    {
        return preg_match('/^\s*0*(\d{1,9})\s*\/\s*(\d{4})\s*$/', $testo, $m) === 1 ? ['anno' => (int) $m[2], 'numero' => (int) $m[1]] : null;
    }

    /** L'identificativo di un messaggio senza parentesi angolari, uguale per la PEC e per le sue ricevute. */
    public static function identificativo(?string $valore): ?string
    {
        $valore = trim((string) preg_replace('/[\x00-\x20\x7F<>]+/', '', (string) $valore));

        return $valore === '' ? null : mb_substr($valore, 0, 255);
    }

    /**
     * La registrazione dello stesso messaggio, se c'è già: prima quella valida.
     *
     * @param  string|null  $associazione  da indicare dove non c'è una sessione, come nell'API
     */
    public static function conIdentificativo(?string $identificativo, ?string $associazione = null, bool $ancheAnnullate = false): ?self
    {
        return $identificativo === null ? null
            : self::query()->when($associazione !== null, fn ($q) => $q->where('associazione_id', $associazione))
                ->where('identificativo_messaggio', $identificativo)
                ->when(! $ancheAnnullate, fn ($q) => $q->whereNull('annullata_il'))
                ->orderByRaw('annullata_il is not null')->oldest()->first();
    }

    /**
     * Assegna il prossimo numero dell'anno. Va chiamato in una transazione.
     *
     * @param  array<string, mixed>  $dati
     */
    public static function registra(string $associazioneId, array $dati): self
    {
        Associazione::query()->whereKey($associazioneId)->lockForUpdate()->first();
        // L'anno è quello italiano: a Capodanno, per un'ora, il server è ancora in quello prima
        $anno = OraItaliana::adesso()->year;

        return self::query()->create($dati + [
            'associazione_id' => $associazioneId,
            'anno' => $anno,
            'numero' => 1 + (int) self::query()->where('associazione_id', $associazioneId)->where('anno', $anno)->max('numero'),
        ]);
    }

    public function getNumeroCompletoAttribute(): string
    {
        return sprintf('%04d/%d', $this->numero, $this->anno);
    }
}
