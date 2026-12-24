<?php

namespace App\Services\Esportazione;

use App\Jobs\PreparaEsportazione;
use App\Models\Associazione;
use App\Models\DiscussioneMessaggio;
use App\Models\Esportazione;
use App\Models\Utente;
use App\Notifications\Struttura\EsportazioneNotification;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Update\UpdateService;
use App\Support\CellaSicura;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * Prepara l'archivio completo un pezzo alla volta: una tabella per volta in
 * JSON e CSV, poi i file, divisi in più ZIP se sono tanti. Ogni giro si ferma
 * dopo qualche decina di secondi e rimette in coda il resto, così regge anche
 * il cron di un hosting condiviso.
 */
class EsportaAssociazione
{
    /** Formato dell'archivio, controllato quando si importa. */
    public const FORMATO = 1;

    private const SECONDI_PER_GIRO = 40;

    /** Byte di file in ogni ZIP. */
    private const BYTE_PER_PARTE = 300 * 1024 * 1024;

    private const ELENCO_FILE = 'dati/file.jsonl';

    public function __construct(private readonly MappaDati $mappa, private readonly UpdateService $versione) {}

    public function avvia(Associazione $associazione, Utente $utente): Esportazione
    {
        $esportazione = DB::transaction(function () use ($associazione, $utente): Esportazione {
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            if (Esportazione::query()->where('associazione_id', $associazione->id)->inPreparazione()->exists()) {
                throw ValidationException::withMessages(['esportazione' => 'C\'è già un archivio in preparazione.']);
            }

            return Esportazione::query()->create([
                'associazione_id' => $associazione->id, 'utente_id' => $utente->id, 'richiesta_da' => $utente->nome_completo, 'stato' => 'in_coda',
                'avanzamento' => ['omesse' => $this->mappa->omesse($utente), 'righe' => [], 'file' => null],
            ]);
        });
        PreparaEsportazione::dispatch($esportazione->id)->onQueue(StampaMassivaInCoda::CODA);

        return $esportazione;
    }

    /** Fa un pezzo di lavoro. Vero quando l'archivio è pronto. */
    public function prosegui(Esportazione $esportazione): bool
    {
        $inizio = microtime(true);
        // Chi l'ha chiesto deve poterlo ancora fare, con gli stessi permessi
        $utente = $esportazione->utente;
        if ($utente === null || ! $utente->attivo || $utente->cannot('esportaTutto', $esportazione->associazione()->firstOrFail())
            || array_diff($this->mappa->omesse($utente), $esportazione->avanzamento['omesse'] ?? []) !== []) {
            $this->fallita($esportazione);

            return true;
        }
        $esportazione->update(['stato' => 'in_corso']);
        while (! $this->passo($esportazione)) {
            if (microtime(true) - $inizio > self::SECONDI_PER_GIRO) {
                return false;
            }
        }

        $this->disco()->deleteDirectory($esportazione->cartella().'/dati');
        $this->disco()->deleteDirectory($esportazione->cartella().'/csv');
        $esportazione->update(['stato' => 'pronta', 'scade_il' => now()->addHours(Esportazione::ORE)]);
        $this->manda($utente, new EsportazioneNotification($esportazione->associazione()->firstOrFail(), 'pronta'));

        return true;
    }

    public function fallita(Esportazione $esportazione): void
    {
        $this->disco()->deleteDirectory($esportazione->cartella());
        $esportazione->update(['stato' => 'errore', 'parti' => null]);
        if ($esportazione->utente !== null) {
            $this->manda($esportazione->utente, new EsportazioneNotification($esportazione->associazione()->firstOrFail(), 'errore'));
        }
    }

    /** Cancella gli archivi scaduti o fermi e le cartelle rimaste senza riga. */
    public function pulisci(): int
    {
        $tolti = 0;
        foreach (Esportazione::query()->withoutGlobalScopes()->where('stato', 'pronta')->where('scade_il', '<=', now())->get() as $esportazione) {
            $this->disco()->deleteDirectory($esportazione->cartella());
            $esportazione->update(['stato' => 'scaduta', 'parti' => null]);
            $tolti++;
        }
        foreach (Esportazione::query()->withoutGlobalScopes()->inPreparazione()->where('updated_at', '<', now()->subDay())->get() as $esportazione) {
            $this->fallita($esportazione);
            $tolti++;
        }
        foreach ($this->disco()->directories('esportazioni') as $cartella) {
            if (! Esportazione::query()->withoutGlobalScopes()->whereKey(basename($cartella))->exists()) {
                $this->disco()->deleteDirectory($cartella);
            }
        }

        return $tolti;
    }

    private function passo(Esportazione $esportazione): bool
    {
        $stato = $esportazione->avanzamento ?? [];
        $restano = array_diff($this->mappa->tabelle(), array_keys($stato['righe']), $stato['omesse']);
        if ($restano !== []) {
            $tabella = reset($restano);
            $stato['righe'][$tabella] = $this->tabella($esportazione, $tabella);
        } elseif ($stato['file'] === null) {
            $this->tabellaRuoli($esportazione);
            $stato['file'] = $this->elencoFile($esportazione, $stato['omesse']);
        } else {
            $parti = $esportazione->parti ?? [];
            $da = (int) array_sum(array_column($parti, 'file'));
            if ($parti !== [] && $da >= $stato['file']['trovati']) {
                return true;
            }
            $parti[] = $this->parte($esportazione, count($parti) + 1, $da);
            $esportazione->parti = $parti;
        }
        $esportazione->avanzamento = $stato;
        $esportazione->save();

        return false;
    }

    private function tabella(Esportazione $esportazione, string $tabella): int
    {
        $colonne = Schema::getColumnListing($tabella);
        $query = $this->mappa->query($tabella, $esportazione->associazione_id, $esportazione->avanzamento['omesse'] ?? []);
        $righe = in_array('id', $colonne, true) ? $query->lazyById(500) : $query->get();

        return $this->scrivi($esportazione, $tabella, $colonne, $righe->map(fn (object $r): array => $this->mappa->riga($tabella, $r)));
    }

    private function tabellaRuoli(Esportazione $esportazione): void
    {
        $ruoli = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_type', (new Utente)->getMorphClass())->whereIn('model_id', $this->mappa->query('utenti', $esportazione->associazione_id)->select('id'))
            ->orderBy('model_id')->get(['model_id as utente_id', 'roles.name as ruolo']);
        $this->scrivi($esportazione, 'utenti_ruoli', ['utente_id', 'ruolo'], $ruoli->map(fn (object $r): array => (array) $r));
    }

    /**
     * @param  list<string>  $colonne
     * @param  iterable<int, array<string, mixed>>  $righe
     */
    private function scrivi(Esportazione $esportazione, string $nome, array $colonne, iterable $righe): int
    {
        $this->disco()->makeDirectory($esportazione->cartella().'/dati');
        $this->disco()->makeDirectory($esportazione->cartella().'/csv');
        // Riscrive da capo: un giro interrotto a metà non lascia righe doppie
        $json = $this->apri($esportazione, "dati/{$nome}.jsonl");
        $csv = $this->apri($esportazione, "csv/{$nome}.csv");
        fwrite($csv, "\xEF\xBB\xBF");
        fputcsv($csv, $colonne, ';', '"', '');
        $quante = 0;
        foreach ($righe as $riga) {
            fwrite($json, json_encode($riga, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            fputcsv($csv, CellaSicura::riga(array_map(fn (string $c): mixed => $riga[$c] ?? null, $colonne)), ';', '"', '');
            $quante++;
        }
        fclose($json);
        fclose($csv);

        return $quante;
    }

    /**
     * Elenco dei file da mettere negli ZIP, con la riga del database a cui sono legati.
     *
     * @param  list<string>  $omesse
     * @return array{trovati: int, mancanti: int}
     */
    private function elencoFile(Esportazione $esportazione, array $omesse): array
    {
        $elenco = $this->apri($esportazione, self::ELENCO_FILE);
        $visti = [];
        $mancanti = 0;
        $aggiungi = function (string $disco, string $percorso, ?array $media) use (&$visti, &$mancanti, $elenco): void {
            if (isset($visti[$disco.'/'.$percorso])) {
                return;
            }
            if (config('filesystems.disks.'.$disco) === null || ! Storage::disk($disco)->exists($percorso)) {
                $mancanti++;

                return;
            }
            $visti[$disco.'/'.$percorso] = true;
            fwrite($elenco, json_encode(['disco' => $disco, 'percorso' => $percorso, 'media' => $media], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        };
        foreach ($this->mappa->media($esportazione->associazione_id, $omesse)->lazyById(500) as $media) {
            $aggiungi($media->disk, $media->id.'/'.$media->file_name, (array) $media);
        }
        // Documenti dell'archivio di prima della libreria dei file
        foreach (['documenti', 'documenti_socio'] as $tabella) {
            foreach ($this->mappa->query($tabella, $esportazione->associazione_id)->whereNotNull('percorso_file')->where('percorso_file', '!=', '')->lazyById(500) as $documento) {
                // Quelli nuovi stanno già sopra, con lo stesso percorso
                if (! isset($visti['media_private/'.$documento->percorso_file]) && ! isset($visti['local/'.$documento->percorso_file])) {
                    $aggiungi('local', $documento->percorso_file, null);
                }
            }
        }
        // Il logo di prima della libreria dei file
        $associazione = $esportazione->associazione()->firstOrFail();
        $logo = ltrim((string) $associazione->logo_url, '/');
        if ($logo !== '' && preg_match('~^https?://|\.\.~i', $logo) !== 1 && $associazione->getFirstMedia(LogoAssociazione::COLLEZIONE) === null) {
            $aggiungi('public', $logo, null);
        }
        // Le immagini delle discussioni stanno nella cartella del loro messaggio
        foreach ($this->mappa->query('discussioni_messaggi', $esportazione->associazione_id)->whereNotNull('allegati')->lazyById(500) as $messaggio) {
            foreach ((array) json_decode((string) $messaggio->allegati, true) as $percorso) {
                if (is_string($percorso) && dirname($percorso) === DiscussioneMessaggio::cartellaTenant($esportazione->associazione_id).'/'.$messaggio->id) {
                    $aggiungi(DiscussioneMessaggio::DISCO_ALLEGATI, $percorso, null);
                }
            }
        }
        fclose($elenco);

        return ['trovati' => count($visti), 'mancanti' => $mancanti];
    }

    /** @return array{nome: string, byte: int, file: int} */
    private function parte(Esportazione $esportazione, int $numero, int $da): array
    {
        $nome = "parte-{$numero}.zip";
        $percorso = $this->disco()->path($esportazione->cartella().'/'.$nome);
        $zip = new ZipArchive;
        if ($zip->open($percorso, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Impossibile creare lo ZIP dell\'archivio.');
        }
        if ($numero === 1) {
            $zip->addFromString('LEGGIMI.txt', $this->leggimi($esportazione));
            $zip->addFromString('manifesto.json', $this->manifesto($esportazione));
            foreach (['dati', 'csv'] as $cartella) {
                foreach ($this->disco()->files($esportazione->cartella().'/'.$cartella) as $file) {
                    $zip->addFile($this->disco()->path($file), $cartella.'/'.basename($file));
                }
            }
        }

        $elenco = fopen($this->disco()->path($esportazione->cartella().'/'.self::ELENCO_FILE), 'r');
        if ($elenco === false) {
            throw new RuntimeException('Elenco dei file dell\'archivio non trovato.');
        }
        $byte = $messi = 0;
        for ($i = 0; ($riga = fgets($elenco)) !== false && $byte < self::BYTE_PER_PARTE; $i++) {
            if ($i < $da) {
                continue;
            }
            $file = json_decode($riga, true, flags: JSON_THROW_ON_ERROR);
            $disco = Storage::disk($file['disco']);
            // Eliminato mentre l'archivio si preparava
            if ($disco->exists($file['percorso'])) {
                $dentro = 'file/'.$file['disco'].'/'.$file['percorso'];
                $zip->addFile($disco->path($file['percorso']), $dentro);
                // Foto e PDF sono già compressi
                $zip->setCompressionName($dentro, ZipArchive::CM_STORE);
                $byte += $disco->size($file['percorso']);
            }
            $messi++;
        }
        fclose($elenco);
        if (! $zip->close()) {
            throw new RuntimeException('Impossibile chiudere lo ZIP dell\'archivio: controlla lo spazio su disco.');
        }

        return ['nome' => $nome, 'byte' => (int) filesize($percorso), 'file' => $messi];
    }

    private function manifesto(Esportazione $esportazione): string
    {
        $stato = $esportazione->avanzamento ?? [];

        return json_encode([
            'formato' => self::FORMATO,
            'versione' => $this->versione->versioneCorrente(),
            'migrazione' => DB::table('migrations')->orderByDesc('migration')->value('migration'),
            'associazione_id' => $esportazione->associazione_id,
            'creato_il' => now()->toIso8601String(),
            'righe' => $stato['righe'],
            'file' => $stato['file'],
            'omesse' => $stato['omesse'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private function leggimi(Esportazione $esportazione): string
    {
        $omesse = $esportazione->avanzamento['omesse'] ?? [];
        $escluse = array_unique(array_values(MappaDati::ESCLUSE));

        return implode("\r\n", [
            'Archivio di '.$esportazione->associazione()->firstOrFail()->nome.', creato il '.now('Europe/Rome')->format('d/m/Y H:i').' da '.$esportazione->richiesta_da.'.',
            '',
            'Contiene i dati personali di soci e altre persone: conservalo cifrato, non mandarlo per email e cancellalo quando non serve più.',
            '',
            'csv/   una tabella per file, da aprire con un foglio di calcolo',
            'dati/  le stesse tabelle in JSON, una riga per record, per importarle in un altro programma',
            'file/  documenti e immagini caricati; se sono tanti continuano nelle altre parti',
            '',
            'Non ci sono password, chiavi e codici di accesso: ogni persona ne sceglierà di nuovi.',
            'Non ci sono neppure:',
            ...array_map(fn (string $motivo): string => '- '.$motivo, $escluse),
            ...($omesse === [] ? [] : ['- dati riservati che chi ha chiesto l\'archivio non può leggere: '.implode(', ', $omesse)]),
        ])."\r\n";
    }

    /** @return resource */
    private function apri(Esportazione $esportazione, string $nome)
    {
        $file = fopen($this->disco()->path($esportazione->cartella().'/'.$nome), 'w');
        if ($file === false) {
            throw new RuntimeException('Impossibile scrivere l\'archivio: controlla lo spazio su disco e i permessi.');
        }

        return $file;
    }

    private function disco(): Filesystem
    {
        return Storage::disk('local');
    }

    /** @param  iterable<int, Utente>  $altri */
    public function avvisa(Associazione $associazione, Utente $chi, iterable $altri): void
    {
        foreach ($altri as $altro) {
            $this->manda($altro, new EsportazioneNotification($associazione, 'chiesta', $chi->nome_completo));
        }
    }

    /** Se la posta non funziona l'avviso resta nel gestionale, e il lavoro e gli altri avvisi vanno avanti. */
    private function manda(Utente $utente, EsportazioneNotification $avviso): void
    {
        rescue(fn () => $utente->notify($avviso));
    }
}
