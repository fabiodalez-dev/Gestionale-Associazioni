<?php

namespace App\Services\Backup;

use App\Models\EsecuzioneBackup;
use App\Services\Sistema\StatoCron;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/** Gli archivi di backup presenti sul server: quelli pianificati e quelli fatti prima di un aggiornamento. */
class ArchiviBackup
{
    /** Giorni senza un backup completo oltre i quali la dashboard avvisa. */
    private const GIORNI = 3;

    /** In fondo al nome degli archivi con il solo database. */
    public const SOLO_DATABASE = 'solo-database';

    public function __construct(private readonly StatoCron $cron) {}

    /** @return list<array{nome: string, percorso: string, byte: int, data: CarbonImmutable, completo: bool}> dal più recente */
    public function elenco(): array
    {
        $archivi = [];
        // La seconda cartella è dei dump fatti in PHP dall'aggiornamento
        foreach ([(string) config('backup.backup.name'), basename((string) config('update.db_backup_path'))] as $cartella) {
            foreach ($this->disco()->files($cartella) as $percorso) {
                if (preg_match('/\.(zip|sql|gz)$/i', $percorso) === 1) {
                    $archivi[] = [
                        'nome' => basename($percorso),
                        'percorso' => $percorso,
                        'byte' => $this->disco()->size($percorso),
                        'data' => CarbonImmutable::createFromTimestamp($this->disco()->lastModified($percorso)),
                        'completo' => str_ends_with($percorso, '.zip') && ! str_ends_with($percorso, '-'.self::SOLO_DATABASE.'.zip') && ! $this->conSoloDump($percorso),
                    ];
                }
            }
        }
        usort($archivi, fn (array $a, array $b): int => [$b['data'], $b['nome']] <=> [$a['data'], $a['nome']]);

        return $archivi;
    }

    /**
     * Archivi e tentativi non riusciti, insieme, dal più recente.
     *
     * @return list<array{data: CarbonImmutable, nome: ?string, byte: int, completo: bool, errore: ?string, esecuzione: ?EsecuzioneBackup}>
     */
    public function storia(): array
    {
        $righe = EsecuzioneBackup::query()->whereIn('stato', [EsecuzioneBackup::RIUSCITO, EsecuzioneBackup::FALLITO])->latest('finito_il')->limit(200)->get();
        $riuscite = $righe->where('stato', EsecuzioneBackup::RIUSCITO)->keyBy('file');
        $storia = array_map(fn (array $a): array => [
            'data' => $a['data'], 'nome' => $a['nome'], 'byte' => $a['byte'], 'completo' => $a['completo'], 'errore' => $riuscite->get($a['nome'])?->errore, 'esecuzione' => $riuscite->get($a['nome']),
        ], $this->elenco());
        foreach ($righe->where('stato', EsecuzioneBackup::FALLITO)->take(20) as $riga) {
            $storia[] = ['data' => CarbonImmutable::instance($riga->finito_il ?? $riga->created_at ?? now()), 'nome' => null, 'byte' => 0, 'completo' => true, 'errore' => $riga->errore, 'esecuzione' => null];
        }
        usort($storia, fn (array $a, array $b): int => $b['data'] <=> $a['data']);

        return $storia;
    }

    /** Quando è stato fatto l'archivio completo più recente ancora sul server. */
    public function ultimoCompleto(): ?CarbonImmutable
    {
        foreach ($this->elenco() as $archivio) {
            if ($archivio['completo']) {
                return $archivio['data'];
            }
        }

        return null;
    }

    /** Che cosa dire in dashboard se manca un backup completo recente, null se è tutto a posto. */
    public function avviso(): ?string
    {
        if (! config('backup.pianificato_attivo')) {
            return null;
        }

        $limite = now()->subDays(self::GIORNI);
        $ultimo = $this->ultimoCompleto();
        if ($ultimo !== null) {
            return $ultimo->lt($limite) ? 'L\'ultimo backup completo riuscito è del '.$ultimo->timezone('Europe/Rome')->format('d/m/Y').'.' : null;
        }

        // Appena installato si lascia il tempo di fare il primo
        return $this->cron->installataIl()?->lt($limite) === true ? 'Non c\'è ancora nessun backup completo.' : null;
    }

    /**
     * Fino alla 0.14.0 il backup fatto dall'aggiornamento non aveva niente nel
     * nome: si riconosce da ciò che contiene. I dump sono i primi dell'archivio,
     * quindi basta guardare l'ultimo file.
     */
    private function conSoloDump(string $percorso): bool
    {
        return Cache::remember('backup-solo-dump:'.sha1($percorso.'|'.$this->disco()->size($percorso)), now()->addDays(10), function () use ($percorso): bool {
            $zip = new ZipArchive;
            if ($zip->open($this->disco()->path($percorso), ZipArchive::RDONLY) !== true) {
                return false;
            }
            $ultimo = (string) $zip->getNameIndex($zip->numFiles - 1);
            $zip->close();

            return str_starts_with($ultimo, 'db-dumps/');
        });
    }

    private function disco(): Filesystem
    {
        return Storage::disk('local');
    }
}
