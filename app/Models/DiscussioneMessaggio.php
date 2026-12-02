<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Messaggio di una discussione (issue #13): testo semplice, mostrato con
 * escape e link resi cliccabili, più al massimo tre immagini facoltative
 * (percorsi sul disco privato, servite da una rotta che controlla l'accesso
 * allo spazio). Nascosto dalla moderazione, non cancellato.
 */
class DiscussioneMessaggio extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** Immagini allegabili a un messaggio. */
    public const MAX_ALLEGATI = 3;

    /** Disco privato delle immagini allegate. */
    public const DISCO_ALLEGATI = 'local';

    protected $table = 'discussioni_messaggi';

    protected $fillable = [
        'associazione_id',
        'discussione_id',
        'socio_id',
        'testo',
        'allegati',
        'nascosto_at',
        'nascosto_da',
    ];

    protected static function booted(): void
    {
        // Un messaggio eliminato porta via le sue immagini dal disco privato
        static::deleted(function (self $messaggio): void {
            if ($messaggio->percorsiAllegati() !== []) {
                Storage::disk(self::DISCO_ALLEGATI)->deleteDirectory($messaggio->cartellaAllegati());
            }
        });
    }

    /**
     * Rimuove dal disco le immagini dei messaggi che il cascade del database
     * cancellerà con il socio: i suoi messaggi e quelli (anche di altri) delle
     * discussioni che ha aperto. Il cascade non emette eventi Eloquent.
     */
    public static function eliminaAllegatiDelSocio(Socio $socio): void
    {
        $disco = Storage::disk(self::DISCO_ALLEGATI);

        static::query()
            ->withoutGlobalScopes()
            ->whereNotNull('allegati')
            ->where(fn (Builder $q) => $q
                ->where('socio_id', $socio->id)
                ->orWhereIn('discussione_id', Discussione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->select('id')))
            ->get(['id', 'associazione_id', 'allegati'])
            ->each(function (self $messaggio) use ($disco): void {
                if ($messaggio->percorsiAllegati() !== []) {
                    $disco->deleteDirectory($messaggio->cartellaAllegati());
                }
            });
    }

    protected function casts(): array
    {
        return [
            'nascosto_at' => 'datetime',
            'allegati' => 'array',
        ];
    }

    /**
     * Testo con escape, a capo conservati e link http(s) cliccabili.
     */
    public function testoHtml(): string
    {
        $html = nl2br(e($this->testo));

        return (string) preg_replace(
            '~(https?://[^\s<]+)~i',
            '<a href="$1" target="_blank" rel="noopener nofollow ugc">$1</a>',
            $html,
        );
    }

    /**
     * Percorsi delle immagini allegate (relativi al disco privato).
     *
     * @return list<string>
     */
    public function percorsiAllegati(): array
    {
        return array_values(array_filter((array) $this->allegati, 'is_string'));
    }

    /** Cartella delle immagini del messaggio, dentro quella del tenant. */
    public function cartellaAllegati(): string
    {
        return self::cartellaTenant((string) $this->associazione_id).'/'.$this->id;
    }

    /** Cartella delle immagini delle discussioni di un'associazione. */
    public static function cartellaTenant(string $associazioneId): string
    {
        return 'discussioni/'.$associazioneId;
    }

    /**
     * @param  Builder<DiscussioneMessaggio>  $query
     * @return Builder<DiscussioneMessaggio>
     */
    public function scopeVisibili(Builder $query): Builder
    {
        return $query->whereNull('nascosto_at');
    }

    /**
     * @return BelongsTo<Discussione, $this>
     */
    public function discussione(): BelongsTo
    {
        return $this->belongsTo(Discussione::class, 'discussione_id');
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function autore(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return HasMany<DiscussioneSegnalazione, $this>
     */
    public function segnalazioni(): HasMany
    {
        return $this->hasMany(DiscussioneSegnalazione::class, 'messaggio_id');
    }
}
