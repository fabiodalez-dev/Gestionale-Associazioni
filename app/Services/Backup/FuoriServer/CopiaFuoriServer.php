<?php

namespace App\Services\Backup\FuoriServer;

use App\Models\EsecuzioneBackup;
use App\Models\SpazioBackup;
use App\Services\Backup\ArchiviBackup;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\Ftp\UnableToAuthenticate;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Copia gli archivi cifrati sullo spazio esterno. Lavora dopo il backup, con
 * un comando suo: se la copia non riesce l'archivio sul server resta com'è.
 */
class CopiaFuoriServer
{
    private const TENTATIVI = 3;

    /** I nomi che dà il nostro backup: gli altri file dello spazio non si toccano. */
    private const NOSTRI = '/^\d{4}(-\d{2}){5}(-'.ArchiviBackup::SOLO_DATABASE.')?\.zip$/';

    public function __construct(private readonly ApriSpazio $apri, private readonly ArchiviBackup $archivi) {}

    /** Scrive, rilegge e cancella un file piccolo. Solleva un'eccezione se qualcosa non va. */
    public function prova(SpazioBackup $spazio): void
    {
        $this->serveLaPassword();
        $esterno = $this->apri->apri($spazio);
        $nome = 'prova-'.Str::random(12).'.txt';
        $flusso = fopen('php://temp', 'r+') ?: throw new RuntimeException('Il server non riesce a creare un file temporaneo.');
        fwrite($flusso, 'prova');
        rewind($flusso);
        $esterno->scrivi($nome, $flusso);
        $scritti = $esterno->elenco()[$nome] ?? null;
        $esterno->elimina($nome);
        if ($scritti !== 5) {
            throw new RuntimeException('Il file di prova non è arrivato intero.');
        }
    }

    /** Dal cron: copia i backup in attesa, dal più vecchio. */
    public function esegui(): void
    {
        $spazio = SpazioBackup::query()->where('attivo', true)->first();
        if ($spazio === null) {
            return;
        }
        foreach (EsecuzioneBackup::query()->where('copia_stato', EsecuzioneBackup::IN_CODA)->oldest()->get() as $riga) {
            // Contato prima: se il server ferma il lavoro a metà non si riprova all'infinito
            $riga->increment('copia_tentativi');
            try {
                $this->copia($spazio, $riga);
            } catch (Throwable $e) {
                report($e);
                $riga->update([
                    'copia_stato' => $riga->copia_tentativi >= self::TENTATIVI ? EsecuzioneBackup::FALLITO : EsecuzioneBackup::IN_CODA,
                    'copia_errore' => $this->spiega($e),
                ]);
            }
        }
    }

    /** La causa vera di un errore, in una frase da mostrare. */
    public function spiega(Throwable $e): string
    {
        while ($e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return Str::limit(match (true) {
            $e instanceof UnableToAuthenticate => 'Utente o password non accettati.',
            $e instanceof DecryptException => 'I dati dello spazio non si leggono più: riscrivili nella pagina Backup.',
            default => $e->getMessage(),
        }, 490);
    }

    /** Che cosa dire in dashboard se l'ultima copia non è riuscita. A copia spenta non c'è niente da dire. */
    public function avviso(): ?string
    {
        if (! SpazioBackup::query()->where('attivo', true)->exists()) {
            return null;
        }
        $ultima = EsecuzioneBackup::query()->completi()->whereNotNull('copia_stato')->latest()->value('copia_stato');

        return $ultima === EsecuzioneBackup::FALLITO ? 'L\'ultimo backup non è stato copiato fuori dal server.' : null;
    }

    private function copia(SpazioBackup $spazio, EsecuzioneBackup $riga): void
    {
        if ($riga->copia_tentativi > self::TENTATIVI) {
            // Fuori può esserne rimasto un pezzo
            rescue(fn () => $this->apri->apri($spazio)->elimina((string) $riga->file), report: false);
            throw new RuntimeException('La copia si è interrotta più volte: il server ferma i lavori troppo lunghi.');
        }
        $this->serveLaPassword();
        $archivio = array_column($this->archivi->elenco(), null, 'nome')[$riga->file] ?? throw new RuntimeException('L\'archivio non è più sul server.');
        $percorso = Storage::disk('local')->path($archivio['percorso']);
        $this->serveCifrato($percorso);

        $esterno = $this->apri->apri($spazio, $archivio['byte']);
        $flusso = fopen($percorso, 'rb') ?: throw new RuntimeException('L\'archivio non si legge.');
        try {
            $esterno->scrivi($archivio['nome'], $flusso);
            if (($esterno->elenco()[$archivio['nome']] ?? null) !== $archivio['byte']) {
                throw new RuntimeException('La copia non è arrivata intera: forse lo spazio è pieno.');
            }
        } catch (Throwable $e) {
            // Mezza copia sembrerebbe un backup buono
            rescue(fn () => $esterno->elimina($archivio['nome']), report: false);
            throw $e;
        } finally {
            if (is_resource($flusso)) {
                fclose($flusso);
            }
        }
        $riga->update(['copia_stato' => EsecuzioneBackup::RIUSCITO, 'copia_errore' => null]);
        try {
            $this->togliVecchie($esterno, $spazio->copie, $archivio['nome']);
        } catch (Throwable $e) {
            report($e);
            $riga->update(['copia_errore' => Str::limit('Copia fatta, ma quelle vecchie non si cancellano: '.$this->spiega($e), 490)]);
        }
    }

    /** Tiene le ultime $copie, contando a parte quelle complete e quelle con il solo database. */
    private function togliVecchie(SpazioEsterno $esterno, int $copie, string $appenaFatta): void
    {
        $nomi = array_filter(array_keys($esterno->elenco()), fn (string $nome): bool => preg_match(self::NOSTRI, $nome) === 1);
        rsort($nomi);
        $gruppi = collect($nomi)->groupBy(fn (string $nome): string => str_contains($nome, ArchiviBackup::SOLO_DATABASE) ? 'database' : 'completi');
        foreach ($gruppi as $gruppo) {
            foreach ($gruppo->slice($copie)->reject($appenaFatta) as $nome) {
                $esterno->elimina($nome);
            }
        }
    }

    private function serveLaPassword(): void
    {
        if (blank(config('backup.backup.password'))) {
            throw new RuntimeException('Prima imposta la password degli archivi: fuori dal server vanno solo backup cifrati.');
        }
    }

    /** La password può essere stata impostata dopo questo archivio: si guarda dentro, file per file. */
    private function serveCifrato(string $percorso): void
    {
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('L\'archivio è rovinato: non si apre.');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $voce = $zip->statIndex($i);
                if ($voce === false || (! str_ends_with($voce['name'], '/') && $voce['encryption_method'] === ZipArchive::EM_NONE)) {
                    throw new RuntimeException('L\'archivio non è cifrato: non si manda fuori. Il prossimo backup userà la password.');
                }
            }
        } finally {
            $zip->close();
        }
    }
}
