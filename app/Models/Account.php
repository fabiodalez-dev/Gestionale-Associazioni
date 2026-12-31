<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Notifications\Accounts\ResetPasswordAccount;
use App\Notifications\Accounts\VerificaEmailAccount;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\Privacy\ArchivioDatiPersonali;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Spatie\PersonalDataExport\ExportsPersonalData;
use Spatie\PersonalDataExport\PersonalDataSelection;

/**
 * Account ospite del frontend pubblico (guard 'account').
 *
 * Entità separata dai soci: un visitatore si registra sul mini-sito
 * dell'associazione, prenota eventi e — se l'admin lo collega/promuove —
 * può essere associato a un Socio (socio_id unique, mai automatico).
 */
class Account extends Authenticatable implements ExportsPersonalData, HasLocalePreference, MustVerifyEmail
{
    use BelongsToAssociazione;
    use HasFactory;
    use HasUuids;
    use Notifiable;
    use SoftDeletes;

    protected $table = 'accounts';

    protected $fillable = [
        'associazione_id',
        'nome',
        'cognome',
        'email',
        'password',
        'email_verified_at',
        'telefono',
        'socio_id',
        'attivo',
        'preferenze',
        'privacy_accettata_at',
        'richiesta_socio_at',
        'ultimo_accesso_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Un cambio di password o di verifica email invalida anche i cookie
     * "ricordami" già emessi: senza questo, una sessione ripristinata dal cookie
     * rientrerebbe dopo il cambio e si legherebbe alla credenziale nuova.
     */
    protected static function booted(): void
    {
        static::saving(function (self $account): void {
            if ($account->exists
                && ($account->isDirty('password') || $account->isDirty('email_verified_at'))
                && ! $account->isDirty('remember_token')) {
                $account->remember_token = Str::random(60);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'attivo' => 'boolean',
            'preferenze' => 'array',
            'privacy_accettata_at' => 'datetime',
            'richiesta_socio_at' => 'datetime',
            'ultimo_accesso_at' => 'datetime',
        ];
    }

    /**
     * Verifica email con link firmato tenant-aware
     * (SMTP del tenant se configurato, fallback al mailer di default).
     */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerificaEmailAccount);
    }

    /**
     * Reset password del broker 'accounts' con link verso il tenant.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordAccount($token));
    }

    /** Lingua delle email: quella del socio collegato, o quella scelta nelle preferenze. */
    public function preferredLocale(): string
    {
        $socio = $this->socio_id === null ? null : Socio::allTenants()->find($this->socio_id);

        return LinguaSito::perEmail($this->associazione, $socio->lingua ?? $this->preferenze['lingua'] ?? null);
    }

    public function getNomeCompletoAttribute(): string
    {
        return trim($this->nome.' '.$this->cognome);
    }

    public function isAttivo(): bool
    {
        return (bool) $this->attivo;
    }

    /**
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * @return HasMany<Prenotazione, $this>
     */
    public function prenotazioni(): HasMany
    {
        return $this->hasMany(Prenotazione::class, 'account_id');
    }

    /** @return Builder<Prenotazione> */
    public function prenotazioniVisibili(): Builder
    {
        $sociTutelati = Tutela::attivePer($this)->select('socio_id');

        return Prenotazione::forAssociazione($this->associazione_id)
            ->where(fn ($query) => $query
                ->where(fn ($personali) => $personali->where('account_id', $this->id)->whereNull('socio_tutelato_id'))
                ->when($this->socio_id !== null, fn ($q) => $q->orWhere('socio_tutelato_id', $this->socio_id))
                ->orWhereIn('socio_tutelato_id', $sociTutelati)
                // Prenotazioni fatte dal minore con il proprio account: la
                // policy le mostra già al tutore, l'elenco deve coincidere
                ->orWhere(fn ($dirette) => $dirette->whereNull('socio_tutelato_id')
                    ->whereIn('account_id', Account::forAssociazione($this->associazione_id)
                        ->whereIn('socio_id', $sociTutelati)->select('id'))));
    }

    /**
     * Cancellazione GDPR: anonimizza i dati personali e disattiva l'account
     * (soft delete). Le prenotazioni restano intatte (FK restrictOnDelete,
     * contabilità non toccata): vengono scollegate solo dall'identità.
     */
    public function anonimizza(): void
    {
        // Una richiesta di iscrizione ancora in attesa ha creato un socio
        // preiscritto con i dati in chiaro: va eliminato (definitivamente,
        // come al rifiuto) e la richiesta chiusa senza dati, altrimenti la
        // cancellazione GDPR lascerebbe l'anagrafica nella tabella soci e
        // bloccherebbe una futura iscrizione con la stessa email.
        DB::transaction(function (): void {
            // Lock come in ApprovazioneIscrizioneService::rifiuta: se nel
            // frattempo un admin approva, la richiesta non è più in attesa
            // e non va toccata (il socio è ormai un dato dell'associazione)
            RichiestaIscrizione::withoutGlobalScopes()
                ->where('account_id', $this->id)
                ->where('stato', RichiestaIscrizione::STATO_IN_ATTESA)
                ->lockForUpdate()
                ->get()
                ->each(function (RichiestaIscrizione $richiesta): void {
                    $socioId = $richiesta->socio_id;
                    if ($socioId !== null) {
                        $socio = Socio::withoutGlobalScopes()->withTrashed()->find($socioId);
                        if ($socio !== null && $socio->stato === Socio::STATO_IN_ATTESA) {
                            $socio->forceDelete();
                        }
                    }
                    $richiesta->forceFill([
                        'stato' => RichiestaIscrizione::STATO_RIFIUTATA,
                        'motivo_rifiuto' => 'Account cancellato dall\'interessato',
                        'socio_id' => null,
                        'dati_form' => [],
                        'gestita_at' => now(),
                    ])->save();
                });

            CandidatoSeduta::svuota(RichiestaIscrizione::withoutGlobalScopes()->where('account_id', $this->id));

            // Domande rifiutate: restano stato e date, spariscono i dati e i
            // motivi del ricorso; un ricorso non ancora deciso è ritirato
            RichiestaIscrizione::withoutGlobalScopes()
                ->where('account_id', $this->id)
                ->where('stato', RichiestaIscrizione::STATO_RIFIUTATA)
                ->get()
                ->each(fn (RichiestaIscrizione $richiesta) => $richiesta->forceFill([
                    'dati_form' => [],
                    'ricorso_entro' => null,
                    'ricorso_motivi' => null,
                    'ricorso_chiesto_il' => $richiesta->ricorsoDaDecidere() ? null : $richiesta->ricorso_chiesto_il,
                ])->save());

            RichiestaConsultazione::allTenants()->where('account_id', $this->id)->where('da_tutore', true)->update(['richiedente' => 'Tutore']);
            // Quelle scritte per un minorenne sono parole sue: se ne vanno con gli allegati
            RichiestaSegreteria::allTenants()->withoutGlobalScope('sede')->where('account_id', $this->id)->where('da_tutore', true)->get()->each->delete();
            Appuntamento::allTenants()->withoutGlobalScope('sede')->where('account_id', $this->id)->where('da_tutore', true)->get()->each->delete();
            PostoAuto::allTenants()->where('account_id', $this->id)->where('da_tutore', true)->get()->each->delete();
            PassaggioAuto::allTenants()->where('account_id', $this->id)->where('da_tutore', true)->get()->each->delete();
            RichiestaPrestito::allTenants()->withoutGlobalScope('sede')->where('account_id', $this->id)->where('da_tutore', true)->get()->each->delete();
            RichiestaRecesso::allTenants()->where('account_id', $this->id)->where('da_tutore', true)->update(['richiedente' => null]);
            PresaVisione::allTenants()->where('account_id', $this->id)->update(['confermata_da' => null]);
            Prenotazione::togliPartecipanti(Prenotazione::allTenants()->where('account_id', $this->id));
            Accesso::cancellaDi($this);
            // Un link per la password chiesto e non usato è legato all'email: va tolto finché c'è
            /** @var PasswordBroker $chiavi */
            $chiavi = Password::broker('accounts');
            $chiavi->deleteToken($this);

            $this->forceFill([
                'nome' => 'Account',
                'cognome' => 'Anonimizzato',
                // Mantiene unique(associazione_id, email): l'id è già univoco
                'email' => 'anonimizzato-'.$this->id.'@anonimo.invalid',
                'password' => bin2hex(random_bytes(32)),
                'email_verified_at' => null,
                'telefono' => null,
                'socio_id' => null,
                'attivo' => false,
                'preferenze' => null,
                'remember_token' => null,
            ])->save();

            $this->delete();
        });
    }

    /** Contenuto dell'archivio dei dati personali (spatie/laravel-personal-data-export). */
    public function selectPersonalData(PersonalDataSelection $personalDataSelection): void
    {
        app(ArchivioDatiPersonali::class)->riempi($personalDataSelection, $this);
    }

    public function personalDataExportName(): string
    {
        return 'dati-personali.zip';
    }
}
