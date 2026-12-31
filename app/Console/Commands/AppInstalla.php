<?php

namespace App\Console\Commands;

use App\Http\Requests\Installer\AdminRequest;
use App\Services\Installer\InstallerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Installazione da riga di comando, per i container e chi non può o non vuole
 * lasciare aperta la pagina /install: tabelle nel database già configurato (se
 * è vuoto), prima associazione, super admin e lock. Un .env che non c'è non lo crea.
 *
 * La password si digita, oppure arriva dalla variabile INSTALLA_PASSWORD: non è
 * un'opzione, resterebbe nella cronologia del terminale e nell'elenco dei processi.
 */
class AppInstalla extends Command
{
    protected $signature = 'app:installa
        {--associazione= : Nome dell\'associazione}
        {--email-associazione= : Email dell\'associazione}
        {--nome= : Nome di chi amministra}
        {--cognome= : Cognome di chi amministra}
        {--email= : Email con cui accede}';

    protected $description = 'Prepara il database e crea il super admin, senza la pagina di installazione';

    public function handle(InstallerService $installer): int
    {
        if (blank(config('app.key'))) {
            $this->error('Manca APP_KEY. Generane una con «php artisan key:generate --show» e mettila nella configurazione.');

            return self::FAILURE;
        }
        if ($installer->adminExists()) {
            $installer->markInstalled();
            $this->info('L\'app è già installata: nessuna modifica.');

            return self::SUCCESS;
        }

        // Prima i dati, poi il database: un errore di battitura non lascia l'installazione a metà
        $dati = $this->dati();
        $validatore = Validator::make($dati, (new AdminRequest)->merge($dati)->rules(), (new AdminRequest)->messages());
        if ($validatore->fails()) {
            foreach ($validatore->errors()->all() as $errore) {
                $this->error($errore);
            }

            return self::FAILURE;
        }

        try {
            // Se la pagina /install è aperta, lo step dell'amministratore resta chiuso
            // a chi passa di lì mentre qui si creano le tabelle (o se ci si ferma a metà)
            $installer->segnaWizardInCorso();
            if (! $installer->databaseReady()) {
                $nostre = $installer->tabelleDaSovrascrivere(Schema::getTableListing(schemaQualified: false));
                if ($nostre !== []) {
                    $this->error('Nel database ci sono già tabelle con gli stessi nomi ('.implode(', ', array_slice($nostre, 0, 5)).'…): serve un database vuoto.');

                    return self::FAILURE;
                }
                $this->line('Creo le tabelle…');
                /** @var array{host: string, port: int|string, database: string, username: string, password: ?string} $connessione */
                $connessione = config('database.connections.mysql');
                $installer->installaSchema($connessione);
            }

            if ($installer->adminExists()) {
                $this->error('Nel frattempo qualcun altro ha completato l\'installazione: controlla chi è con «php artisan admin:recupera-accesso».');

                return self::FAILURE;
            }
            $installer->createAdmin($dati);
        } catch (Throwable $e) {
            report($e);
            $this->error('Installazione non riuscita: '.$e->getMessage());

            return self::FAILURE;
        }
        $installer->markInstalled();
        $installer->collegaStorage();

        $this->info('Installazione completata. Accedi da '.rtrim((string) config('app.url'), '/').'/login con '.$dati['email'].'.');
        if (blank(config('backup.backup.password'))) {
            $this->warn('Gli archivi di backup non sono cifrati: imposta BACKUP_ARCHIVE_PASSWORD e conservala fuori dal server.');
        } else {
            $this->line('Conserva fuori dal server APP_KEY e BACKUP_ARCHIVE_PASSWORD: senza, i backup non si possono usare.');
        }

        return self::SUCCESS;
    }

    /** @return array{associazione_nome: string, associazione_email: string, nome: string, cognome: string, email: string, password: string, password_confirmation: string} */
    private function dati(): array
    {
        $email = $this->valore('email', 'Email con cui accedi');
        $dati = [
            'associazione_nome' => $this->valore('associazione', 'Nome dell\'associazione'),
            'associazione_email' => $this->valore('email-associazione', 'Email dell\'associazione'),
            'nome' => $this->valore('nome', 'Il tuo nome'),
            'cognome' => $this->valore('cognome', 'Il tuo cognome'),
            'email' => mb_strtolower($email),
        ];
        $password = (string) getenv('INSTALLA_PASSWORD');

        return $dati + ($password !== ''
            ? ['password' => $password, 'password_confirmation' => $password]
            : ['password' => (string) $this->secret('Password'), 'password_confirmation' => (string) $this->secret('Ripeti la password')]);
    }

    private function valore(string $opzione, string $domanda): string
    {
        return trim((string) ($this->option($opzione) ?: $this->ask($domanda)));
    }
}
