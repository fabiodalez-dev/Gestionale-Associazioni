<?php

namespace App\Services\Piattaforma;

use App\Http\Requests\Piattaforma\RegistrazioneAssociazioneRequest;
use App\Mail\Piattaforma\EsitoRegistrazioneMail;
use App\Mail\Piattaforma\NuovaRichiestaRegistrazioneMail;
use App\Mail\Piattaforma\TentativoRegistrazioneMail;
use App\Mail\Piattaforma\VerificaEmailRegistrazioneMail;
use App\Models\Associazione;
use App\Models\RichiestaRegistrazione;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\Accesso\CambioCariche;
use App\Services\Accesso\InvitoStaff;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * Iscrizione delle associazioni alla piattaforma: registrazione della
 * richiesta, conferma dell'email dell'amministratore, approvazione (crea
 * associazione, sede principale e primo amministratore), rifiuto, avvisi.
 *
 * Nessuna richiesta produce effetti finché chi la invia non conferma di
 * controllare l'email indicata: senza conferma non arriva al super admin,
 * non attiva nulla (nemmeno in modalità automatica) e non occupa email o codici.
 */
class RegistrazioneAssociazioni
{
    public const ORE_VALIDITA_LINK = 48;

    /** Falso se l'ultima approvazione doveva mandare un invito e non c'è riuscita. */
    public bool $invitoPartito = true;

    /**
     * Salva la richiesta e invia il link di conferma all'amministratore.
     *
     * Se l'email dell'amministratore è già di un account della piattaforma (o di
     * una richiesta confermata ancora in attesa) la richiesta NON viene creata:
     * il titolare dell'indirizzo riceve un avviso e chi ha compilato il modulo
     * vede la stessa pagina di una richiesta accettata (null come ritorno).
     *
     * @param  array<string, mixed>  $dati  dati validati del modulo pubblico
     */
    public function registra(array $dati, ?string $ip): ?RichiestaRegistrazione
    {
        $adminEmail = Str::lower($dati['admin_email']);
        // Con «Solo SSO» il modulo non la chiede: si entra dall'invito
        $password = (string) ($dati['admin_password'] ?? Str::random(40));

        if ($this->emailAdminOccupata($adminEmail)) {
            // Stesso costo di una richiesta vera (hash della password), così i tempi
            // di risposta non distinguono i due casi
            Hash::make($password);

            if (RateLimiter::hit(RegistrazioneAssociazioneRequest::chiaveLimite($adminEmail), 86400) <= RegistrazioneAssociazioneRequest::INVII_PER_INDIRIZZO) {
                $this->invia($adminEmail, new TentativoRegistrazioneMail);
            }
            Log::info('Registrazione associazione: email dell\'amministratore già in uso, nessuna richiesta creata', ['ip' => $ip]);

            return null;
        }

        $hash = bcrypt($password);
        $richiesta = RichiestaRegistrazione::create([
            'stato' => RichiestaRegistrazione::STATO_IN_ATTESA,
            'nome' => $dati['nome'],
            'email' => Str::lower($dati['email']),
            'tipo' => $dati['tipo'] ?? null,
            'codice_fiscale' => isset($dati['codice_fiscale']) ? Str::upper($dati['codice_fiscale']) : null,
            'partita_iva' => $dati['partita_iva'] ?? null,
            'telefono' => $dati['telefono'] ?? null,
            'citta' => $dati['citta'] ?? null,
            'provincia' => isset($dati['provincia']) ? Str::upper($dati['provincia']) : null,
            'numero_soci_stimato' => $dati['numero_soci_stimato'] ?? null,
            'messaggio' => $dati['messaggio'] ?? null,
            'admin_nome' => $dati['admin_nome'],
            'admin_cognome' => $dati['admin_cognome'] ?? null,
            'admin_email' => Str::lower($dati['admin_email']),
            'admin_password_hash' => isset($dati['admin_password']) ? $hash : RichiestaRegistrazione::SENZA_PASSWORD,
            'ip' => $ip,
            'privacy_accettata_at' => now(),
        ]);

        // Controllo atomico: hit() incrementa e restituisce il nuovo valore, quindi
        // invii simultanei non superano il limite (la validazione dà solo il messaggio)
        $invii = RateLimiter::hit(RegistrazioneAssociazioneRequest::chiaveLimite($richiesta->admin_email), 86400);
        if ($invii <= RegistrazioneAssociazioneRequest::INVII_PER_INDIRIZZO) {
            $this->invia($richiesta->admin_email, new VerificaEmailRegistrazioneMail($richiesta, $this->linkVerifica($richiesta)));
        }

        return $richiesta;
    }

    /**
     * L'email dell'amministratore appartiene già a un utente o a una richiesta
     * confermata in attesa? (le richieste mai confermate non occupano l'email)
     */
    public function emailAdminOccupata(string $email): bool
    {
        return Utente::query()->withoutGlobalScopes()->where('email', $email)->exists()
            || RichiestaRegistrazione::query()
                ->where('stato', RichiestaRegistrazione::STATO_IN_ATTESA)
                ->whereNotNull('email_verificata_at')
                ->where('admin_email', $email)
                ->exists();
    }

    public function linkVerifica(RichiestaRegistrazione $richiesta): string
    {
        return URL::temporarySignedRoute('registrazione.verifica', now()->addHours(self::ORE_VALIDITA_LINK), ['richiesta' => $richiesta->id]);
    }

    /**
     * Email confermata: in modalità automatica l'associazione nasce ora,
     * altrimenti la richiesta passa al super admin.
     */
    public function verifica(RichiestaRegistrazione $richiesta): RichiestaRegistrazione
    {
        if (! $richiesta->isInAttesa() || $richiesta->isVerificata()) {
            return $richiesta;
        }

        $richiesta->update(['email_verificata_at' => now()]);

        if (RichiestaRegistrazione::modalita() === 'automatica' && $this->doppione($richiesta) === null) {
            $this->approva($richiesta, null);
        } else {
            // Con dati già in uso anche la modalità automatica passa dal super admin
            $this->avvisaSuperAdmin($richiesta);
        }

        return $richiesta->refresh();
    }

    /**
     * Crea associazione, sede principale e amministratore dalla richiesta.
     */
    public function approva(RichiestaRegistrazione $richiesta, ?Utente $superAdmin): Associazione
    {
        abort_unless($richiesta->isInAttesa(), 409, 'La richiesta è già stata gestita.');
        abort_unless($richiesta->isVerificata(), 409, 'L\'email dell\'amministratore non è stata confermata.');

        $admin = null;
        $associazione = DB::transaction(function () use ($richiesta, $superAdmin, &$admin): Associazione {
            $associazione = Associazione::create([
                'nome' => $richiesta->nome,
                'email' => $richiesta->email,
                'codice_fiscale' => $richiesta->codice_fiscale,
                'partita_iva' => $richiesta->partita_iva,
                'telefono' => $richiesta->telefono,
                'citta' => $richiesta->citta,
                'provincia' => $richiesta->provincia,
                'tipo_scadenza_default' => 'solare',
                'giorni_notifica_scadenza' => 30,
                'attiva' => true,
            ]);

            Sede::create([
                'associazione_id' => $associazione->id,
                'nome' => 'Sede Principale',
                'citta' => $richiesta->citta,
            ]);

            $admin = new Utente([
                'associazione_id' => $associazione->id,
                'nome' => $richiesta->admin_nome,
                'cognome' => $richiesta->admin_cognome ?? '',
                'email' => $richiesta->admin_email,
                'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE,
                'attivo' => true,
            ]);
            // Hash già calcolato all'invio del modulo: la password in chiaro non viene conservata
            $admin->setRawAttributes(array_merge($admin->getAttributes(), ['password_hash' => $richiesta->senzaPassword() ? bcrypt(Str::random(40)) : $richiesta->admin_password_hash]));
            $admin->save();
            $admin->assignRole(Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web'));
            app(CambioCariche::class)->registra($admin, [], $superAdmin);

            $richiesta->update([
                'stato' => RichiestaRegistrazione::STATO_APPROVATA,
                'associazione_id' => $associazione->id,
                'gestita_da' => $superAdmin?->id,
                'gestita_at' => now(),
            ]);

            return $associazione;
        });

        $this->invia($richiesta->admin_email, new EsitoRegistrazioneMail($richiesta->refresh()));
        // Anche se «Solo SSO» è stato spento dopo l'iscrizione: una password non l'ha mai scelta
        $this->invitoPartito = ! $admin instanceof Utente || ! $richiesta->conInvito() || app(InvitoStaff::class)->invia($admin);

        return $associazione;
    }

    /**
     * Dato già usato da un'associazione esistente o da un account, se c'è
     * (due richieste confermate con gli stessi dati, o dati cambiati nel frattempo).
     */
    public function doppione(RichiestaRegistrazione $richiesta): ?string
    {
        $esiste = fn (string $colonna, ?string $valore) => $valore !== null && $valore !== ''
            && Associazione::query()->where($colonna, $valore)->exists();

        return match (true) {
            $esiste('email', $richiesta->email) => 'la stessa email',
            $esiste('codice_fiscale', $richiesta->codice_fiscale) => 'lo stesso codice fiscale',
            $esiste('partita_iva', $richiesta->partita_iva) => 'la stessa partita IVA',
            Utente::query()->withoutGlobalScopes()->where('email', $richiesta->admin_email)->exists() => 'un account con l\'email dell\'amministratore',
            default => null,
        };
    }

    public function rifiuta(RichiestaRegistrazione $richiesta, Utente $superAdmin, ?string $motivo): void
    {
        abort_unless($richiesta->isInAttesa(), 409, 'La richiesta è già stata gestita.');

        $richiesta->update([
            'stato' => RichiestaRegistrazione::STATO_RIFIUTATA,
            'motivo_rifiuto' => $motivo,
            'gestita_da' => $superAdmin->id,
            'gestita_at' => now(),
            // La password non serve più: niente hash conservato senza motivo
            'admin_password_hash' => RichiestaRegistrazione::SENZA_PASSWORD,
        ]);

        $this->invia($richiesta->admin_email, new EsitoRegistrazioneMail($richiesta->refresh()));
    }

    private function avvisaSuperAdmin(RichiestaRegistrazione $richiesta): void
    {
        $configurati = array_filter(array_map('trim', explode(',', (string) config('piattaforma.registrazione_notifica_email'))));
        $destinatari = $configurati !== []
            ? $configurati
            : Utente::query()->withoutGlobalScopes()->where('ruolo', Utente::RUOLO_SUPER_ADMIN)->where('attivo', true)->pluck('email')->all();

        foreach ($destinatari as $email) {
            $this->invia($email, new NuovaRichiestaRegistrazioneMail($richiesta));
        }
    }

    /**
     * L'email è un di più: un problema di invio non blocca l'iscrizione.
     */
    private function invia(string $destinatario, Mailable $mail): void
    {
        try {
            Mail::to($destinatario)->send($mail);
        } catch (\Throwable $e) {
            Log::warning('Email registrazione associazione non inviata: '.$e->getMessage());
        }
    }
}
