<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Models\Utente;
use App\Services\Backup\ArchiviBackup;
use App\Services\Backup\RegistroBackup;
use App\Services\Sistema\CronDiRiserva;
use App\Support\SpazioDisco;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Pagina «Backup» (/backup), solo per il super admin: un archivio contiene i
 * dati di tutte le associazioni. Per scaricarlo si chiedono ogni volta
 * password e codice.
 */
class BackupController extends Controller
{
    use ConfermaIdentita;

    private const GUIDA = 'https://github.com/fabiodalez-dev/Gestionale-Associazioni/blob/main/docs/BACKUP.md';

    public function __construct(private readonly ArchiviBackup $archivi) {}

    public function index(Request $request, RegistroBackup $registro, CronDiRiserva $cron, SpazioDisco $disco): View
    {
        $utente = $this->superAdmin($request);
        $chiave = $request->session()->get('chiave_sftp');
        $registro->chiudiInterrotti();

        $archivi = $this->archivi->elenco();

        return view('backup.index', [
            'storia' => $this->archivi->storia(),
            'archivi' => $archivi,
            'pocoSpazio' => $this->pocoSpazio($archivi, $disco->libero(Storage::disk('local')->path(''))),
            'avviso' => $this->archivi->avviso(),
            'inAttesa' => EsecuzioneBackup::query()->inAttesa()->latest()->first(),
            'senzaCron' => $cron->necessario(),
            'cifrati' => filled(config('backup.backup.password')),
            'verificaAttiva' => $utente->two_factor_secret !== null && $utente->two_factor_confirmed_at !== null,
            'guida' => self::GUIDA,
            'spazio' => SpazioBackup::query()->first(),
            'impronta' => is_string($chiave) ? BackupFuoriServerController::improntaDi($chiave) : null,
        ]);
    }

    public function store(Request $request, RegistroBackup $registro, CronDiRiserva $cron): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        // Un backup può durare minuti: lo esegue solo il cron vero, mai una richiesta web
        if ($cron->necessario()) {
            return redirect()->route('backup.index')->with('error', 'Per fare il backup serve il cron, che non risulta attivo. Configuralo e riprova.');
        }
        if (! $registro->richiedi($utente)) {
            return redirect()->route('backup.index')->with('error', 'C\'è già un backup in attesa o in corso.');
        }
        activity('accessi')->causedBy($utente)->event('backup')->log('Backup chiesto dalla pagina');

        return redirect()->route('backup.index')->with('success', 'Backup in coda: parte entro un minuto o due. Ricarica la pagina per vedere l\'esito.');
    }

    public function scarica(Request $request): BinaryFileResponse
    {
        $utente = $this->superAdmin($request);
        $archivi = array_column($this->archivi->elenco(), null, 'nome');
        // Si sceglie dall'elenco: dal browser non arriva mai un percorso
        $nome = $request->validate(['file' => ['required', 'string', Rule::in(array_keys($archivi))]], ['file.in' => 'Questo backup non c\'è più: scegline un altro.'])['file'];
        $this->confermaIdentita($request, $utente);
        activity('accessi')->causedBy($utente)->event('scaricato')->withProperties(['file' => $nome, 'byte' => $archivi[$nome]['byte']])->log('Backup scaricato');

        return response()->download(Storage::disk('local')->path($archivi[$nome]['percorso']), $nome);
    }

    /**
     * Mentre si crea, l'archivio occupa il doppio: la copia provvisoria e quella finale.
     *
     * @param  list<array{nome: string, percorso: string, byte: int, data: CarbonImmutable, completo: bool}>  $archivi
     */
    private function pocoSpazio(array $archivi, ?float $libero): ?string
    {
        $servono = 2 * max([0, ...array_column(array_filter($archivi, fn (array $a): bool => $a['completo']), 'byte')]);

        return $libero === null || $libero >= $servono ? null
            : 'Sul disco restano '.Number::fileSize($libero, 1).' liberi e il prossimo backup ne chiede circa '.Number::fileSize($servono, 1).': senza spazio non si riesce a farlo. Libera spazio o tieni gli archivi fuori dal server.';
    }

    private function superAdmin(Request $request): Utente
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $utente->isSuperAdmin(), 403);

        return $utente;
    }
}
