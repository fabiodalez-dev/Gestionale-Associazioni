<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Modulo online costruito dall'associazione. */
class ModuloOnline extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    public const PUBBLICO = 'pubblico';

    public const SOCI = 'soci';

    public const INVITO = 'invito';

    public const ACCESSI = [self::PUBBLICO => 'Chiunque', self::SOCI => 'Solo i soci', self::INVITO => 'Solo chi ha il link'];

    /** Tipi dei campi personalizzati più file e firma. */
    public const TIPI = [
        'text' => 'Testo breve', 'textarea' => 'Testo lungo', 'email' => 'Email', 'tel' => 'Telefono', 'number' => 'Numero', 'date' => 'Data',
        'url' => 'Indirizzo web', 'select' => 'Scelta da un elenco', 'checkbox' => 'Casella da spuntare', 'file' => 'File (PDF o foto)', 'firma' => 'Firma',
        'coordinate' => 'Punto sulla mappa (coordinate)',
    ];

    public const MASSIMO_CAMPI = 40;

    public const MASSIMO_FILE = 3;

    protected $table = 'moduli';

    protected $fillable = [
        'associazione_id', 'titolo', 'descrizione', 'campi', 'accesso', 'invito', 'pubblicato', 'aperto_dal', 'aperto_al', 'limite',
        'una_per_socio', 'crea_attivita', 'informativa', 'giorni_conservazione', 'senza_socio', 'istruttoria',
    ];

    protected $hidden = ['invito'];

    /** @var list<string> */
    protected array $activityLogExcept = ['invito'];

    /** campi: elenco di id, etichetta, tipo, opzioni, obbligatorio, aiuto. */
    protected function casts(): array
    {
        return [
            'campi' => 'array', 'pubblicato' => 'boolean', 'aperto_dal' => 'datetime', 'aperto_al' => 'datetime', 'limite' => 'integer',
            'una_per_socio' => 'boolean', 'crea_attivita' => 'boolean', 'giorni_conservazione' => 'integer',
            'senza_socio' => 'boolean', 'istruttoria' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $modulo): void {
            $modulo->invito ??= bin2hex(random_bytes(20));
        });
        // Una alla volta: con le risposte vanno via i loro file
        static::deleting(function (self $modulo): void {
            $modulo->risposte()->withoutGlobalScopes()->get()->each->delete();
        });
    }

    /** @return HasMany<RispostaModulo, $this> */
    public function risposte(): HasMany
    {
        return $this->hasMany(RispostaModulo::class, 'modulo_id');
    }

    /**
     * Quelle da cancellare. Vale il termine accettato con la risposta; se il
     * modulo ora ne ha uno più corto, quello. Senza lo scope dell'associazione.
     *
     * @return HasMany<RispostaModulo, $this>
     */
    public function risposteScadute(): HasMany
    {
        return $this->risposte()->withoutGlobalScopes()
            ->where(fn ($q) => $q->where('elimina_il', '<=', now())->orWhere('created_at', '<', now()->subDays($this->giorni_conservazione)));
    }

    /**
     * Le altre: la pulizia passa una volta al giorno, ma una risposta scaduta
     * non deve uscire già prima.
     *
     * @return HasMany<RispostaModulo, $this>
     */
    public function risposteConservate(): HasMany
    {
        return $this->risposte()->withoutGlobalScopes()
            ->where('elimina_il', '>', now())->where('created_at', '>=', now()->subDays($this->giorni_conservazione));
    }

    /** L'ora italiana scritta, come aperto_dal e aperto_al. */
    public static function adesso(): CarbonImmutable
    {
        return OraItaliana::adesso();
    }

    /**
     * Pubblicati e nel periodo di apertura.
     *
     * @param  Builder<self>  $query
     */
    public function scopeAperti(Builder $query): void
    {
        $adesso = self::adesso();
        $query->where('pubblicato', true)
            ->where(fn (Builder $q) => $q->whereNull('aperto_dal')->orWhere('aperto_dal', '<=', $adesso))
            ->where(fn (Builder $q) => $q->whereNull('aperto_al')->orWhere('aperto_al', '>=', $adesso));
    }

    /** Perché ora non si può compilare, o null. */
    public function chiusoPerche(?Socio $socio): ?string
    {
        $adesso = self::adesso();

        return match (true) {
            ! $this->pubblicato => __('Questo modulo non è attivo.'),
            $this->aperto_dal !== null && $this->aperto_dal->gt($adesso) => __('Questo modulo apre il :quando.', ['quando' => $this->aperto_dal->format('d/m/Y H:i')]),
            $this->aperto_al !== null && $this->aperto_al->lt($adesso) => __('Questo modulo è chiuso.'),
            $this->una_per_socio && $socio !== null && $this->risposte()->withoutGlobalScopes()->where('socio_id', $socio->id)->exists() => __('Hai già risposto a questo modulo.'),
            $this->limite !== null && $this->risposte()->withoutGlobalScopes()->count() >= $this->limite => __('Questo modulo ha raggiunto il numero massimo di risposte.'),
            default => null,
        };
    }

    /** Impronta di quello che si legge inviando: informativa, giorni di conservazione e risposta senza socio. */
    public function condizioni(): string
    {
        return hash('sha256', $this->giorni_conservazione."\n".$this->informativa.($this->senza_socio ? "\nsenza socio" : ''));
    }

    public function haCampo(string $tipo): bool
    {
        return in_array($tipo, array_column($this->campi ?? [], 'tipo'), true);
    }
}
