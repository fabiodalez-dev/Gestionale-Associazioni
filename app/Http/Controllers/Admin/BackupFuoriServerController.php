<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ConfermaIdentita;
use App\Http\Controllers\Controller;
use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Models\Utente;
use App\Services\Backup\FuoriServer\ApriSpazio;
use App\Services\Backup\FuoriServer\CopiaFuoriServer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Dalla pagina «Backup»: dove copiare gli archivi fuori dal server. Solo super admin. */
class BackupFuoriServerController extends Controller
{
    use ConfermaIdentita;

    /** Salva i dati e spegne la copia: si riaccende quando la prova riesce. */
    public function update(Request $request): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $dati = $request->validate([
            'tipo' => ['required', Rule::in([SpazioBackup::FTP, SpazioBackup::SFTP, SpazioBackup::S3])],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.:-]+$/'],
            'porta' => ['nullable', 'integer', 'between:1,65535'],
            'utente' => ['required', 'string', 'max:255'],
            'segreto' => ['nullable', 'string', 'max:1000'],
            'cartella' => ['nullable', 'string', 'max:200', 'regex:#^[A-Za-z0-9._/-]+$#', 'not_regex:/\.\./'],
            'tls' => ['nullable', 'boolean'],
            'bucket' => ['nullable', 'required_if:tipo,s3', 'string', 'max:63', 'regex:/^[A-Za-z0-9.-]+$/'],
            'regione' => ['nullable', 'required_if:tipo,s3', 'string', 'max:50', 'regex:/^[A-Za-z0-9-]+$/'],
            'copie' => ['required', 'integer', 'between:1,60'],
        ], [
            'host.regex' => 'Scrivi solo il nome del server, senza «https://» e senza cartelle.',
            'bucket.required_if' => 'Per S3 serve il nome del bucket.',
            'regione.required_if' => 'Per S3 serve la regione.',
            'cartella.regex' => 'Nella cartella usa solo lettere, numeri, punti, trattini e barre.',
        ], ['segreto' => 'password dello spazio', 'copie' => 'copie da tenere']);
        $this->confermaIdentita($request, $utente);

        $spazio = SpazioBackup::query()->first() ?? new SpazioBackup;
        $nuovi = [
            'host' => strtolower($dati['host']),
            'porta' => (int) ($dati['porta'] ?? [SpazioBackup::FTP => 21, SpazioBackup::SFTP => 22, SpazioBackup::S3 => 443][$dati['tipo']]),
            'utente' => $dati['utente'],
            'password' => (string) ($dati['segreto'] ?? ''),
            'cartella' => (string) ($dati['cartella'] ?? ''),
            'tls' => $request->boolean('tls'),
            'bucket' => (string) ($dati['bucket'] ?? ''),
            'regione' => (string) ($dati['regione'] ?? ''),
        ];
        $leggibile = $spazio->exists && $spazio->leggibile();
        $stessoServer = $leggibile && $spazio->tipo === $dati['tipo'] && $spazio->dati['host'] === $nuovi['host'] && $spazio->dati['porta'] === $nuovi['porta'];
        if ($nuovi['password'] === '') {
            // La password salvata non si manda a un server o a un utente diverso
            if (! $stessoServer || $spazio->dati['utente'] !== $nuovi['utente']) {
                throw ValidationException::withMessages(['segreto' => 'Scrivi la password dello spazio.']);
            }
            $nuovi['password'] = $spazio->dati['password'];
        }
        if ($spazio->exists && ! $leggibile) {
            // Eloquent confronta con i valori di prima, che non si decifrano più. L'id resta: è nel nome della cartella
            SpazioBackup::query()->whereKey($spazio->id)->toBase()->update(['dati' => Crypt::encryptString('[]')]);
            $spazio->refresh();
        }
        $spazio->fill([
            'tipo' => $dati['tipo'], 'dati' => $nuovi, 'copie' => (int) $dati['copie'], 'attivo' => false,
            'chiave_host' => $stessoServer ? $spazio->chiave_host : null,
        ])->save();
        $request->session()->forget('chiave_sftp');
        activity('accessi')->causedBy($utente)->event('backup')->withProperties(['tipo' => $spazio->tipo, 'host' => $nuovi['host']])->log('Spazio esterno dei backup modificato');

        return $this->pagina()->with('success', 'Dati salvati. Ora prova il collegamento: se riesce la copia si accende.');
    }

    public function prova(Request $request, ApriSpazio $apri, CopiaFuoriServer $copia): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $spazio = SpazioBackup::query()->firstOrFail();
        try {
            if ($spazio->tipo === SpazioBackup::SFTP) {
                $chiave = $apri->chiaveHost($spazio);
                if ($chiave !== $spazio->chiave_host) {
                    $request->session()->put('chiave_sftp', $chiave);

                    return $this->pagina()->with('warning', $spazio->chiave_host === null
                        ? 'Il server risponde. Prima di mandare la password controlla la sua impronta.'
                        : 'Il server si presenta con una chiave diversa da quella confermata. Può averla cambiata il fornitore, oppure qualcuno si è messo in mezzo: chiedi prima di confermare.');
                }
            }
            $copia->prova($spazio);
        } catch (Throwable $e) {
            return $this->pagina()->with('error', 'Il collegamento non riesce. '.$copia->spiega($e));
        }
        $spazio->update(['attivo' => true]);
        activity('accessi')->causedBy($utente)->event('backup')->log('Copia dei backup fuori dal server accesa');

        return $this->pagina()->with('success', 'Il collegamento funziona: dal prossimo backup la copia va anche fuori dal server.');
    }

    /** Conferma l'impronta che l'utente ha davanti, non quella che il server dà adesso. */
    public function impronta(Request $request): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        $chiave = $request->session()->pull('chiave_sftp');
        if (! is_string($chiave) || self::improntaDi($chiave) !== $request->input('impronta')) {
            return $this->pagina()->with('error', 'L\'impronta non è più quella mostrata: prova di nuovo il collegamento.');
        }
        SpazioBackup::query()->firstOrFail()->update(['chiave_host' => $chiave]);
        activity('accessi')->causedBy($utente)->event('backup')->withProperties(['impronta' => self::improntaDi($chiave)])->log('Impronta del server dei backup confermata');

        return $this->pagina()->with('success', 'Impronta confermata. Ora prova di nuovo il collegamento.');
    }

    public function spegni(Request $request): RedirectResponse
    {
        $utente = $this->superAdmin($request);
        SpazioBackup::query()->update(['attivo' => false]);
        EsecuzioneBackup::query()->where('copia_stato', EsecuzioneBackup::IN_CODA)->update(['copia_stato' => null]);
        activity('accessi')->causedBy($utente)->event('backup')->log('Copia dei backup fuori dal server spenta');

        return $this->pagina()->with('success', 'Copia fuori dal server spenta. Le copie già fatte restano dove sono.');
    }

    public function riprova(Request $request, EsecuzioneBackup $esecuzione): RedirectResponse
    {
        $this->superAdmin($request);
        if (! SpazioBackup::query()->where('attivo', true)->exists()) {
            return $this->pagina()->with('error', 'La copia fuori dal server è spenta.');
        }
        EsecuzioneBackup::query()->whereKey($esecuzione->id)->where('copia_stato', EsecuzioneBackup::FALLITO)
            ->update(['copia_stato' => EsecuzioneBackup::IN_CODA, 'copia_tentativi' => 0, 'copia_errore' => null]);

        return $this->pagina()->with('success', 'La copia riparte entro dieci minuti.');
    }

    /** Come la mostrano ssh-keygen e i fornitori. */
    public static function improntaDi(string $chiave): string
    {
        return 'SHA256:'.rtrim(base64_encode(hash('sha256', (string) base64_decode($chiave, true), true)), '=');
    }

    private function pagina(): RedirectResponse
    {
        return redirect()->to(route('backup.index').'#fuori-server');
    }

    private function superAdmin(Request $request): Utente
    {
        $utente = $request->user();
        abort_unless($utente instanceof Utente && $utente->isSuperAdmin(), 403);

        return $utente;
    }
}
