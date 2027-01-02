<?php

namespace App\Services\Esportazione;

use App\Models\Utente;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\HasMedia;

/**
 * Dove stanno i dati di un'associazione. Ogni tabella del database è
 * dell'associazione (associazione_id), legata a una che lo è, oppure esclusa
 * con un motivo: una prova fallisce se una tabella nuova non è in nessuno dei
 * tre gruppi, o se una colonna segreta non è stata valutata.
 */
class MappaDati
{
    /** Tabelle senza associazione_id: colonna e tabella a cui sono legate. */
    public const COLLEGATE = [
        'corso_requisiti' => ['corso_id', 'corsi'],
        'mansione_requisiti' => ['mansione_id', 'mansioni'],
        'socio_mansioni' => ['socio_id', 'soci'],
        'socio_tags' => ['socio_id', 'soci'],
        'utente_sedi' => ['utente_id', 'utenti'],
        'valori_campi_personalizzati' => ['socio_id', 'soci'],
    ];

    private const CREDENZIALI = 'credenziali e collegamenti con servizi esterni, da configurare di nuovo';

    private const TECNICA = 'dati tecnici dell\'installazione';

    public const ESCLUSE = [
        'api_keys' => self::CREDENZIALI,
        'payment_gateway_settings' => self::CREDENZIALI,
        'smtp_settings' => self::CREDENZIALI,
        'spazi_backup' => self::CREDENZIALI,
        'webhook_uscita' => self::CREDENZIALI,
        'webhook_consegne' => self::CREDENZIALI,
        'azioni_esterne' => self::CREDENZIALI,
        'azioni_esterne_chiamate' => self::CREDENZIALI,
        'pagamenti_satispay' => self::CREDENZIALI,
        'calendario_feed_tokens' => self::CREDENZIALI,
        'link_accesso' => self::CREDENZIALI,
        'iscrizioni_push' => self::CREDENZIALI,
        'passkey_soci' => self::CREDENZIALI,
        'personal_access_tokens' => self::CREDENZIALI,
        'password_reset_tokens' => self::CREDENZIALI,
        'segnalazioni_safeguarding' => 'segnalazioni riservate, le legge solo il responsabile safeguarding',
        'activity_log' => 'registro delle modifiche, legato a questa installazione',
        'accessi' => 'registro degli accessi, legato a questa installazione',
        'sessioni_staff' => 'dispositivi da cui entra lo staff, legati a questa installazione',
        'notifications' => 'avvisi già mostrati agli utenti',
        'preferenze_riepilogo' => 'scelta personale di ogni utente, si riaccende dal profilo',
        'email_queue' => 'email ancora da inviare',
        // Importata altrove, l'associazione rispedirebbe gli stessi messaggi
        'comunicazioni_programmate' => 'invii programmati, da programmare di nuovo',
        'iscrizioni_da_confermare' => 'domande di iscrizione non ancora confermate, si cancellano dopo 48 ore',
        'tag_associazioni' => 'tag del super admin, legati a questa installazione',
        'associazione_tag' => 'tag del super admin, legati a questa installazione',
        'ambiti_plugin' => 'scelta del super admin, legata a questa installazione',
        'importazioni' => self::TECNICA,
        'importazioni_errori' => self::TECNICA,
        'esportazioni' => self::TECNICA,
        'esecuzioni_backup' => self::TECNICA,
        'richieste_registrazione' => self::TECNICA,
        'cache' => self::TECNICA,
        'cache_locks' => self::TECNICA,
        'failed_jobs' => self::TECNICA,
        'health_check_result_history_items' => self::TECNICA,
        'job_batches' => self::TECNICA,
        'jobs' => self::TECNICA,
        'migrations' => self::TECNICA,
        'monitored_scheduled_task_log_items' => self::TECNICA,
        'monitored_scheduled_tasks' => self::TECNICA,
        'sessions' => self::TECNICA,
        'update_logs' => self::TECNICA,
        'permissions' => self::TECNICA,
        'roles' => self::TECNICA,
        'role_has_permissions' => self::TECNICA,
        // I ruoli degli utenti escono per nome in utenti_ruoli
        'model_has_roles' => self::TECNICA,
        'model_has_permissions' => self::TECNICA,
        // I file escono con il loro elenco
        'media' => self::TECNICA,
    ];

    /** Colonne svuotate: chi entra nella nuova installazione sceglie una password nuova. */
    public const SEGRETE = [
        'accounts' => ['password', 'remember_token'],
        // Il testo contiene i link personali di pagamento, rinnovo e disiscrizione
        'email_log' => ['body_html'],
        'beneficiari' => ['token'],
        'feedback_eventi' => ['token'],
        'quote' => ['payment_token', 'payment_token_expires'],
        'soci' => ['email_opt_out_token', 'oidc_issuer', 'oidc_sub', 'oidc_email', 'password_hash', 'password_reset_token', 'password_reset_expires', 'rinnovo_token', 'rinnovo_token_expires'],
        'verbale_firmatari' => ['codice'],
        'utenti' => ['password_hash', 'invito_token', 'invito_scade_at', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'google_sub', 'google_email', 'oidc_issuer', 'oidc_sub', 'oidc_email', 'senza_password', 'obbligo_2fa_dal', 'socio_id', 'socio_impronta'],
    ];

    /** Gruppi di impostazioni con credenziali di servizi esterni. */
    public const IMPOSTAZIONI_ESCLUSE = ['google_calendar', 'sms', 'telegram', 'wallet'];

    /** Tabelle che escono solo per chi ha il permesso di leggerle. */
    public const RISERVATE = [
        'beneficiari' => 'beneficiari.gestire',
        'interventi' => 'beneficiari.gestire',
        'movimenti_ingresso' => 'minori.salute',
        'schede_minore' => 'minori.salute',
        'sinistri' => 'sinistri.gestire',
    ];

    /** Voce di omesse(): le altre abilitazioni escono, restano fuori solo i controlli riservati. */
    public const ABILITAZIONI_RISERVATE = 'abilitazioni riservate';

    /** @var array<string, class-string<Model>>|null */
    private ?array $modelli = null;

    /** @return list<string> tabelle da esportare, in ordine alfabetico */
    public function tabelle(): array
    {
        $tabelle = array_filter($this->tutte(), fn (string $t): bool => ! isset(self::ESCLUSE[$t])
            && ($t === 'associazioni' || isset(self::COLLEGATE[$t]) || Schema::hasColumn($t, 'associazione_id')));
        sort($tabelle);

        return $tabelle;
    }

    /**
     * @api usata dalle prove
     *
     * @return list<string> tabelle di cui nessuno ha deciso cosa fare
     */
    public function dimenticate(): array
    {
        return array_values(array_diff($this->tutte(), $this->tabelle(), array_keys(self::ESCLUSE)));
    }

    /** @return list<string> */
    public function tutte(): array
    {
        return array_map(fn (string $t): string => str_contains($t, '.') ? substr($t, (int) strrpos($t, '.') + 1) : $t, Schema::getTableListing(Schema::getCurrentSchemaName()));
    }

    /**
     * Tabelle riservate, o parti di tabella, che questa persona non può leggere.
     *
     * @return list<string>
     */
    public function omesse(Utente $utente): array
    {
        $omesse = array_keys(array_filter(self::RISERVATE, fn (string $permesso): bool => ! $utente->isSuperAdmin() && ! $utente->isAdminAssociazione() && $utente->cannot($permesso)));
        if (! $utente->isSuperAdmin() && ! $utente->isAdminAssociazione() && $utente->cannot('abilitazioni.riservate')) {
            $omesse[] = self::ABILITAZIONI_RISERVATE;
        }

        return $omesse;
    }

    /**
     * Le righe della tabella che sono di questa associazione, senza le omesse.
     *
     * @param  list<string>  $omesse
     */
    public function query(string $tabella, string $associazioneId, array $omesse = []): Builder
    {
        if ($tabella === 'associazioni') {
            return DB::table($tabella)->where('id', $associazioneId);
        }
        if (isset(self::COLLEGATE[$tabella])) {
            [$colonna, $padre] = self::COLLEGATE[$tabella];

            return DB::table($tabella)->whereIn($colonna, $this->query($padre, $associazioneId)->select('id'));
        }

        return DB::table($tabella)->where('associazione_id', $associazioneId)
            ->when($tabella === 'abilitazioni' && in_array(self::ABILITAZIONI_RISERVATE, $omesse, true), fn (Builder $q) => $q->whereNotIn('tipo_id', DB::table('tipi_abilitazione')->where('riservata', true)->select('id')))
            ->when($tabella === 'settings', fn (Builder $q) => $q->whereNotIn('group', self::IMPOSTAZIONI_ESCLUSE));
    }

    /**
     * File caricati nelle tabelle esportate, tranne quelli delle omesse.
     *
     * @param  list<string>  $omesse
     */
    public function media(string $associazioneId, array $omesse): Builder
    {
        return DB::table('media')->where(function (Builder $q) use ($associazioneId, $omesse): void {
            $q->whereRaw('1 = 0');
            foreach ($this->modelli() as $tabella => $classe) {
                if (is_subclass_of($classe, HasMedia::class) && ! in_array($tabella, $omesse, true) && ! isset(self::ESCLUSE[$tabella])) {
                    $q->orWhere(fn (Builder $w) => $w->where('model_type', (new $classe)->getMorphClass())->whereIn('model_id', $this->query($tabella, $associazioneId, $omesse)->select('id')));
                }
            }
        });
    }

    /**
     * Riga pronta per l'archivio: segreti vuoti e colonne cifrate in chiaro,
     * perché la chiave di questa installazione non parte con i dati.
     *
     * @return array<string, mixed>
     */
    public function riga(string $tabella, object $riga): array
    {
        $dati = (array) $riga;
        foreach (self::SEGRETE[$tabella] ?? [] as $colonna) {
            $dati[$colonna] = null;
        }
        // Chi ha risposto a un sondaggio non lo vede nessuno: restano solo le risposte
        if ($tabella === 'risposte_sondaggio') {
            $dati = ['id' => (string) Str::uuid(), 'votante_id' => (string) Str::uuid(), 'created_at' => null, 'updated_at' => null] + $dati;
        }
        foreach ($this->cifrate($tabella) as $colonna) {
            if (is_string($dati[$colonna] ?? null)) {
                try {
                    $dati[$colonna] = Crypt::decryptString($dati[$colonna]);
                } catch (DecryptException) {
                    $dati[$colonna] = null;
                }
            }
        }

        return $dati;
    }

    /** @return list<string> */
    public function cifrate(string $tabella): array
    {
        $classe = $this->modelli()[$tabella] ?? null;

        return $classe === null ? [] : array_keys(array_filter((new $classe)->getCasts(), fn (string $cast): bool => str_starts_with($cast, 'encrypted')));
    }

    /** @return array<string, class-string<Model>> tabella => modello */
    public function modelli(): array
    {
        if ($this->modelli === null) {
            $this->modelli = [];
            foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
                $classe = 'App\\Models\\'.basename($file, '.php');
                if (is_subclass_of($classe, Model::class)) {
                    $this->modelli[(new $classe)->getTable()] = $classe;
                }
            }
        }

        return $this->modelli;
    }

    /**
     * Collegamenti senza vincolo nel database: colonna del tipo => colonna dell'id.
     *
     * @return array<string, string>
     */
    public function coppie(string $tabella): array
    {
        $colonne = Schema::getColumnListing($tabella);
        $coppie = [];
        foreach ($colonne as $colonna) {
            $id = str_ends_with($colonna, '_type') ? substr($colonna, 0, -5).'_id' : '';
            if (in_array($id, $colonne, true)) {
                $coppie[$colonna] = $id;
            }
        }

        return $coppie;
    }
}
