<?php

namespace App\Http\Controllers\Installer;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Installer\InstallerService;
use App\Services\Sistema\StatoCron;
use App\Support\Sistema\MailerDiPiattaforma;
use App\Support\Sistema\SondaRiscritture;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Prima pagina dopo l'installazione, già autenticata: il wizard si chiude
 * nella stessa richiesta che crea il super admin, quindi quello che prima
 * mostrava lo step finale (esito di storage:link, password dei backup,
 * istruzioni per il cron) sta qui, fuori da /install.
 */
class BenvenutoController extends Controller
{
    public function __invoke(Request $request, InstallerService $installer, SondaRiscritture $sonda, StatoCron $statoCron): View
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $utente->isSuperAdmin(), 403);

        return view('installer.benvenuto', [
            'step' => 3,
            'storageCollegato' => (bool) $request->session()->get(InstallerController::SESSIONE_STORAGE, true),
            // Mostrata una sola volta: il segnale in sessione sparisce alla lettura
            'passwordBackup' => $installer->passwordBackupDaMostrare(),
            'emailDaConfigurare' => MailerDiPiattaforma::daConfigurare(),
            // .htaccess non funzionante: meglio scoprirlo adesso che dai 404.
            // Su APP_URL (scritto dal wizard), come RiscrittureCheck: mai
            // sull'Host della richiesta, che sceglie chi la manda
            'riscritture' => $sonda->verifica((string) config('app.url')),
            // Comando cron con il percorso reale, lo stesso dell'avviso in dashboard (#69)
            'comandoCron' => $statoCron->comando(),
        ]);
    }
}
