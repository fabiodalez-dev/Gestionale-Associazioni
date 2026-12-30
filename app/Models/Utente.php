<?php

namespace App\Models;

use App\Models\Concerns\HasDefaultActivityLog;
use App\Notifications\Auth\ResetPasswordUtente;
use App\Services\Accesso\SessioniStaff;
use App\Services\Plugin\AmbitiPlugin;
use BackedEnum;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\Traits\HasRoles;

use function Illuminate\Support\enum_value;

/**
 * Account amministrativi (tabella legacy `utenti`).
 *
 * Nota multi-tenancy: questo modello NON usa il global scope BelongsToAssociazione
 * perché è la tabella di autenticazione (i super_admin hanno associazione_id NULL
 * e il lookup di login non deve mai essere filtrato per tenant).
 */
class Utente extends Authenticatable implements HasLocalePreference
{
    use HasApiTokens;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasRoles {
        hasPermissionTo as private permessoDelRuolo;
    }
    use HasUuids;
    use Notifiable;
    use TwoFactorAuthenticatable;

    public const RUOLO_SUPER_ADMIN = 'super_admin';

    public const RUOLO_ADMIN_ASSOCIAZIONE = 'admin_associazione';

    public const RUOLO_OPERATORE = 'operatore';

    public const RUOLI = [
        self::RUOLO_SUPER_ADMIN,
        self::RUOLO_ADMIN_ASSOCIAZIONE,
        self::RUOLO_OPERATORE,
    ];

    /** Collegamento con la propria scheda socio, da togliere (#411). */
    public const SENZA_SOCIO = ['socio_id' => null, 'socio_impronta' => null];

    /** Non è nel database: durante un login, vero se la persona non era mai entrata (AggiornaContestoLogin). */
    public ?bool $primoAccesso = null;

    protected $table = 'utenti';

    protected $fillable = [
        'associazione_id',
        'nome',
        'cognome',
        'email',
        'password_hash',
        'ruolo',
        'attivo',
        'accesso_fino_al',
        'last_login',
    ];

    protected $hidden = [
        'password_hash',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'google_sub',
        'oidc_issuer',
        'oidc_sub',
        'oidc_email',
        'socio_impronta',
    ];

    /** @var list<string> attributi esclusi dall'activity log */
    protected array $activityLogExcept = [
        'password_hash',
        'last_login',
        'invito_token',
        'google_sub',
        'google_email',
        'oidc_issuer',
        'oidc_sub',
        'oidc_email',
        'socio_id',
        'socio_impronta',
    ];

    protected function casts(): array
    {
        return [
            'limitato_sedi' => 'boolean',
            'attivo' => 'boolean',
            'accesso_fino_al' => 'date',
            'accesso_avvisato_per' => 'date',
            'last_login' => 'datetime',
            'password_hash' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'obbligo_2fa_dal' => 'datetime',
            'senza_password' => 'boolean',
            'invito_scade_at' => 'datetime',
        ];
    }

    /**
     * Calendario personale (#38): come i token API, l'URL non sopravvive a
     * cambio o recupero password né alla disattivazione dell'utente.
     */
    protected static function booted(): void
    {
        // Il collegamento con Google o con l'SSO apre il pannello senza password, e
        // quello con la scheda socio apre l'area soci: cadono
        // quando l'account passa di mano (nuova email), viene disattivato o
        // riceve una password da altri (recupero, invito, super admin)
        static::updating(function (self $utente): void {
            if ($utente->isDirty('email') || ($utente->isDirty('attivo') && ! $utente->attivo)
                || ($utente->isDirty('password_hash') && auth('web')->id() !== $utente->id)) {
                $utente->forceFill(array_fill_keys(['google_sub', 'google_email', 'oidc_issuer', 'oidc_sub', 'oidc_email'], null) + self::SENZA_SOCIO);
            }
            if ($utente->isDirty('associazione_id')) {
                $utente->forceFill(self::SENZA_SOCIO);
            }
            if ($utente->isDirty('password_hash')) {
                $utente->senza_password = false;
            }
        });

        // La data di fine riguarda un operatore in quella associazione: un
        // amministratore non ne ha mai una, così nessuno resta chiuso fuori
        static::saving(function (self $utente): void {
            if ($utente->accesso_fino_al !== null && (! $utente->isOperatore() || ($utente->exists && $utente->isDirty('associazione_id')))) {
                $utente->accesso_fino_al = null;
            }
        });

        // L'obbligo del doppio fattore è di un'associazione: in un'altra il conto riparte
        static::updating(function (self $utente): void {
            if ($utente->isDirty('associazione_id')) {
                $utente->obbligo_2fa_dal = null;
            }
        });

        static::updated(function (self $utente): void {
            if ($utente->wasChanged('password_hash') || ($utente->wasChanged('attivo') && ! $utente->attivo)) {
                CalendarioFeedToken::revocaTutti($utente);
                app(SessioniStaff::class)->chiudiDopoRevoca(request(), $utente);
            }
        });
    }

    /** Il gestionale è in italiano, anche quando l'avviso nasce da una pagina del sito in un'altra lingua. */
    public function preferredLocale(): string
    {
        return 'it';
    }

    /**
     * Le cariche sono le stesse in tutte le associazioni: il permesso di un
     * plugin conta solo in quelle in cui il plugin vale, anche per il super admin.
     *
     * @param  string|int|Permission|BackedEnum  $permission
     */
    public function hasPermissionTo($permission, ?string $guardName = null): bool
    {
        if (! $this->permessoDelRuolo($permission, $guardName)) {
            return false;
        }
        $plugin = AmbitiPlugin::pluginDi((string) ($permission instanceof Permission ? $permission->name : enum_value($permission)));

        return $plugin === null || app(AmbitiPlugin::class)->valePer($plugin, $this);
    }

    /**
     * La colonna password legacy si chiama password_hash.
     */
    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getAuthPassword(): string
    {
        return (string) $this->password_hash;
    }

    /** Perché l'utente non può entrare, con la password, con Google o con l'SSO; null se può. */
    public function accessoNegato(): ?string
    {
        return match (true) {
            ! $this->attivo => 'Il tuo account è stato disattivato.',
            $this->accessoScaduto() => 'Il tuo accesso è terminato. Se ti serve ancora, contatta l\'associazione.',
            default => null,
        };
    }

    /**
     * Vero se il nonce dell'invito corrisponde a quello pendente e non scaduto.
     */
    public function invitoValido(?string $nonce): bool
    {
        if (! $this->puoEntrare()) {
            return false;
        }

        // Transizione: link firmati inviati prima dell'introduzione del nonce
        // (nessun invito mai registrato: entrambe le colonne null) restano
        // accettati solo se l'utente non è mai entrato, una sola volta, e al
        // massimo per 7 giorni dalla creazione dell'account (la durata di un
        // invito). Il consumo lascia invito_scade_at valorizzato nel passato,
        // quindi la via si chiude al primo uso; un reinvio la chiude comunque.
        if ($this->invito_token === null && $this->invito_scade_at === null) {
            return ($nonce === null || $nonce === '')
                && $this->last_login === null
                && $this->created_at !== null
                && $this->created_at->copy()->addDays(7)->isFuture();
        }

        return is_string($nonce) && $nonce !== ''
            && is_string($this->invito_token)
            && $this->invito_scade_at !== null && $this->invito_scade_at->isFuture()
            && hash_equals($this->invito_token, hash('sha256', $nonce));
    }

    /**
     * Attributi che chiudono qualsiasi invito pendente o legacy: nessun nonce
     * valido e scadenza nel passato (non null, così la via di transizione
     * senza nonce non si riapre).
     *
     * @return array{invito_token: null, invito_scade_at: Carbon}
     */
    public static function invitoChiuso(): array
    {
        return ['invito_token' => null, 'invito_scade_at' => now()];
    }

    /**
     * Revoca le credenziali vive dell'utente: remember-me e sessioni server
     * (subito con SESSION_DRIVER=database; con gli altri driver decadono alla
     * richiesta successiva, in EnsureUtenteAttivo). Usato alla disattivazione
     * e quando un super admin impone una nuova password.
     */
    public function revocaSessioni(): void
    {
        $this->forceFill(['remember_token' => Str::random(60)])->save();

        // Anche i token API personali: non devono sopravvivere a una revoca
        $this->tokens()->delete();

        $tabella = (string) config('session.table', 'sessions');
        if (config('session.driver') === 'database' && Schema::hasTable($tabella)) {
            DB::table($tabella)->where('user_id', $this->getKey())->delete();
        }
    }

    /**
     * Link di recupero password in italiano (Fortify, broker 'utenti').
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordUtente($token));
    }

    /** Account attivo e non oltre la data di fine, compresa. */
    public function puoEntrare(): bool
    {
        return $this->attivo && ! $this->accessoScaduto();
    }

    public function accessoScaduto(): bool
    {
        return $this->isOperatore() && $this->accesso_fino_al !== null
            && $this->accesso_fino_al->toDateString() < now('Europe/Rome')->toDateString();
    }

    /**
     * Come puoEntrare(), per gli elenchi e gli avvisi.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeConAccesso(Builder $query): Builder
    {
        return $query->where('attivo', true)->where(fn (Builder $q) => $q
            ->where('ruolo', '!=', self::RUOLO_OPERATORE)
            ->orWhereNull('accesso_fino_al')
            ->orWhereDate('accesso_fino_al', '>=', now('Europe/Rome')->toDateString()));
    }

    /**
     * Codice fiscale, email e indirizzo di soci, donatori e clienti dentro le
     * pagine economiche: a chi vede i soci e a chi prepara quei documenti.
     * Agli altri (il revisore) restano nomi e importi.
     */
    public function vedeRecapiti(): bool
    {
        return $this->can('viewAny', Socio::class) || $this->can('create', Movimento::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->ruolo === self::RUOLO_SUPER_ADMIN;
    }

    public function isAdminAssociazione(): bool
    {
        return $this->ruolo === self::RUOLO_ADMIN_ASSOCIAZIONE;
    }

    public function isOperatore(): bool
    {
        return $this->ruolo === self::RUOLO_OPERATORE;
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->nome.' '.$this->cognome);
    }

    /** @var list<string>|null */
    private ?array $sediAssegnateCache = null;

    /**
     * Sedi a cui è limitato l'utente (Fase 8, PerimetroSedi). Nessuna = tutte.
     *
     * @return BelongsToMany<Sede, $this>
     */
    public function sedi(): BelongsToMany
    {
        return $this->belongsToMany(Sede::class, 'utente_sedi', 'utente_id', 'sede_id')->withTimestamps();
    }

    /**
     * Id delle sedi assegnate, letti senza passare dagli scope di Sede (che a
     * loro volta dipendono da questo elenco) e memorizzati sull'istanza.
     *
     * @return list<string>
     */
    public function sediAssegnateIds(): array
    {
        return $this->sediAssegnateCache ??= DB::table('utente_sedi')
            ->where('utente_id', $this->getKey())
            ->orderBy('sede_id')
            ->pluck('sede_id')
            ->map(fn ($id) => (string) $id)
            ->all();
    }

    /**
     * Assegna le sedi (solo dell'associazione dell'utente) e aggiorna la cache.
     *
     * @param  list<string>  $sedi
     */
    public function assegnaSedi(array $sedi): void
    {
        $valide = Sede::query()->withoutGlobalScopes()
            ->where('associazione_id', $this->associazione_id)
            ->whereIn('id', $sedi)
            ->pluck('id')
            ->all();

        $this->sedi()->sync($valide);
        // Il limite resta anche se in futuro le sedi assegnate vengono eliminate
        $this->forceFill(['limitato_sedi' => $valide !== []])->save();
        $this->sediAssegnateCache = null;
    }

    /**
     * @return BelongsTo<Associazione, $this>
     */
    public function associazione(): BelongsTo
    {
        return $this->belongsTo(Associazione::class, 'associazione_id');
    }

    /**
     * @return HasMany<SavedFilter, $this>
     */
    public function savedFilters(): HasMany
    {
        return $this->hasMany(SavedFilter::class, 'user_id');
    }

    /**
     * @return HasMany<Documento, $this>
     */
    public function documentiCaricati(): HasMany
    {
        return $this->hasMany(Documento::class, 'caricato_da');
    }

    /**
     * @return HasMany<Scadenza, $this>
     */
    public function scadenzeAssegnate(): HasMany
    {
        return $this->hasMany(Scadenza::class, 'assegnato_a');
    }

    /**
     * @return HasMany<Verbale, $this>
     */
    public function verbaliApprovati(): HasMany
    {
        return $this->hasMany(Verbale::class, 'approvato_da');
    }
}
