<?php

namespace App\Console\Commands;

use App\Services\Sistema\ComuniItalianiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Rigenera resources/data/comuni.json (issue #60) da file locali, senza
 * scaricare nulla: il dataset viaggia con il codice e a runtime non ci sono
 * chiamate esterne.
 *
 * --sorgente  CSV dei comuni (separatore ";" o ","), per esempio l'elenco
 *             ISTAT "Elenco-comuni-italiani.csv" così come si scarica
 *             (https://www.istat.it/storage/codici-unita-amministrative/
 *             Elenco-comuni-italiani.csv), da cui viene il dataset incluso. Colonne riconosciute per
 *             nome: "Denominazione in italiano"/nome/comune, "Sigla
 *             automobilistica"/sigla/provincia, "Codice Catastale del
 *             comune"/codice_catastale, e facoltativa cap. Senza sorgente si
 *             parte dal dataset attuale (il file di output), così --cap e
 *             --geonames aggiungono solo CAP; se manca, dai comuni in vigore
 *             di database/data/codici-catastali.csv.
 * --cap       CSV facoltativo con codice_catastale e cap (una riga per CAP o
 *             più CAP separati da spazio, virgola o ";"; gli intervalli tipo
 *             00118-00199 vengono espansi).
 *
 * --geonames File dei CAP italiani di GeoNames (IT.txt dentro
 *             https://download.geonames.org/export/zip/IT.zip, licenza
 *             CC BY 4.0): righe separate da tabulazione con CAP, località e
 *             sigla della provincia. Le località si abbinano ai comuni per
 *             nome e sigla, poi per solo nome se non è ambiguo (province
 *             cambiate, es. Sud Sardegna); le frazioni senza un comune
 *             omonimo si scartano.
 *
 * I CAP già presenti nel comuni.json attuale si conservano per i comuni a cui
 * la nuova sorgente non ne assegna.
 */
class ComuniAggiorna extends Command
{
    protected $signature = 'app:comuni-aggiorna
        {--sorgente= : CSV locale dei comuni (predefinito: il dataset attuale)}
        {--cap= : CSV locale con codice_catastale e cap}
        {--geonames= : File IT.txt dei CAP di GeoNames}
        {--output= : File da scrivere (predefinito: resources/data/comuni.json)}';

    /**
     * Province che hanno ricevuto comuni da altre, con le sigle precedenti
     * che GeoNames può ancora usare: Sud Sardegna (2016) e i passaggi di
     * Sappada (BL → UD), Montecopiolo e Sassofeltrio (PU → RN), Torre de'
     * Busi (LC → BG).
     *
     * @var array<string, list<string>>
     */
    private const PROVINCE_PRECEDENTI = [
        'SU' => ['CA', 'CI', 'VS', 'NU', 'OR'],
        'UD' => ['BL'],
        'RN' => ['PU'],
        'BG' => ['LC'],
    ];

    /** Nomi ufficiali ISTAT (chiave compatta) → nome usato da GeoNames. */
    private const ALIAS_GEONAMES = [
        'reggiodicalabria' => 'reggiocalabria',
        'reggionellemilia' => 'reggioemilia',
        // GeoNames ha "Calliano" (AT, 14031); il Calliano di TN resta distinto
        // perché il primo abbinamento confronta anche la sigla
        'callianomonferrato' => 'calliano',
    ];

    /**
     * CAP che GeoNames ha sbagliati o incompleti, per codice catastale: la
     * lista sostituisce quella trovata. Montecopiolo e Sassofeltrio hanno
     * i CAP di Rimini dal 6 dicembre 2021; Modena usa anche il 41123.
     */
    private const CAP_CORRETTI = [
        'F478' => ['47868'],
        'I460' => ['47869'],
        'F257' => ['41121', '41122', '41123', '41124', '41125', '41126'],
    ];

    protected $description = 'Rigenera il dataset locale dei comuni italiani (nome, sigla, codice catastale, CAP)';

    public function handle(): int
    {
        $output = (string) ($this->option('output') ?: ComuniItalianiService::percorsoPredefinito());
        $sorgente = $this->option('sorgente');
        $capUtente = [];

        // Un aggiornamento alla volta: il dataset attuale è la base del
        // successivo, e due esecuzioni parallele perderebbero CAP
        File::ensureDirectoryExists(storage_path('framework'));
        $blocco = fopen(storage_path('framework/comuni-aggiorna.lock'), 'c');
        if ($blocco === false || ! flock($blocco, LOCK_EX | LOCK_NB)) {
            $this->error('Un altro app:comuni-aggiorna è in corso: riprovare al termine.');

            return self::FAILURE;
        }

        $comuni = match (true) {
            is_string($sorgente) && $sorgente !== '' => $this->leggiSorgente($sorgente),
            is_readable($output) => $this->leggiDataset($output),
            default => $this->leggiCatastali(database_path('data/codici-catastali.csv')),
        };

        if ($comuni === null) {
            return self::FAILURE;
        }

        $capFile = $this->option('cap');
        if (is_string($capFile) && $capFile !== '') {
            $cap = $this->leggiCap($capFile);
            if ($cap === null) {
                return self::FAILURE;
            }
            $capUtente = $cap;
            $sconosciuti = [];
            foreach ($cap as $codice => $elenco) {
                if (isset($comuni[$codice])) {
                    $comuni[$codice]['cap'] = array_values(array_unique(array_merge($comuni[$codice]['cap'], $elenco)));
                } else {
                    $sconosciuti[] = $codice;
                }
            }
            if ($sconosciuti !== []) {
                $this->warn('Codici catastali non presenti nel dataset, CAP ignorati: '.implode(', ', array_slice($sconosciuti, 0, 20)).(count($sconosciuti) > 20 ? '…' : ''));
            }
        }

        $geonames = $this->option('geonames');
        if (is_string($geonames) && $geonames !== '') {
            $cap = $this->leggiGeonames($geonames, $comuni);
            if ($cap === null) {
                return self::FAILURE;
            }
            foreach ($cap as $codice => $elenco) {
                $comuni[$codice]['cap'] = array_values(array_unique(array_merge($comuni[$codice]['cap'], $elenco)));
            }
        }

        // CAP del dataset attuale per i comuni rimasti senza
        $attuale = is_readable($output) ? json_decode((string) file_get_contents($output), true) : null;
        foreach (is_array($attuale) ? $attuale : [] as $voce) {
            $codice = $voce['codice_catastale'] ?? null;
            if (is_string($codice) && isset($comuni[$codice]) && $comuni[$codice]['cap'] === [] && is_array($voce['cap'] ?? null)) {
                $comuni[$codice]['cap'] = array_values($voce['cap']);
            }
        }

        // Le correzioni sostituiscono i CAP di GeoNames, non quelli dati con --cap
        foreach (self::CAP_CORRETTI as $codice => $elenco) {
            if (isset($comuni[$codice])) {
                $comuni[$codice]['cap'] = array_values(array_unique(array_merge($elenco, $capUtente[$codice] ?? [])));
            }
        }

        foreach ($comuni as &$comune) {
            sort($comune['cap']);
        }
        unset($comune);

        $elenco = array_values($comuni);
        usort($elenco, fn ($a, $b) => strcmp(ComuniItalianiService::normalizza($a['nome']), ComuniItalianiService::normalizza($b['nome'])) ?: strcmp((string) $a['sigla'], (string) $b['sigla']));

        File::ensureDirectoryExists(dirname($output));
        $righe = array_map(fn (array $c) => json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $elenco);
        // Scrittura atomica: chi legge il file non vede mai un JSON a metà
        $temporaneo = $output.'.'.getmypid().'.tmp';
        File::put($temporaneo, "[\n".implode(",\n", $righe)."\n]\n");
        if (! rename($temporaneo, $output)) {
            @unlink($temporaneo);
            $this->error("Impossibile scrivere {$output}");

            return self::FAILURE;
        }

        $conCap = count(array_filter($elenco, fn ($c) => $c['cap'] !== []));
        $this->info(sprintf('Scritto %s: %d comuni, %d con CAP.', $output, count($elenco), $conCap));

        return self::SUCCESS;
    }

    /**
     * @return array<string, array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>|null
     */
    private function leggiDataset(string $percorso): ?array
    {
        $voci = json_decode((string) file_get_contents($percorso), true);
        if (! is_array($voci) || $voci === []) {
            $this->error("Dataset non leggibile: {$percorso}. Indicare --sorgente.");

            return null;
        }

        $comuni = [];
        foreach ($voci as $voce) {
            if (! is_array($voce)) {
                continue;
            }
            $codice = strtoupper((string) ($voce['codice_catastale'] ?? ''));
            if (! preg_match('/^[A-Z]\d{3}$/', $codice) || ! filled($voce['nome'] ?? null)) {
                continue;
            }
            $comuni[$codice] = [
                'nome' => (string) $voce['nome'],
                'sigla' => is_string($voce['sigla'] ?? null) && $voce['sigla'] !== '' ? $voce['sigla'] : null,
                'codice_catastale' => $codice,
                'cap' => array_values(array_filter((array) ($voce['cap'] ?? []), fn ($c) => is_string($c) && preg_match('/^\d{5}$/', $c))),
            ];
        }

        if ($comuni === []) {
            $this->error("Nessun comune valido in {$percorso}: il file resta com'è. Indicare --sorgente con l'elenco ISTAT.");

            return null;
        }

        return $comuni;
    }

    /**
     * @return array<string, array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>|null
     */
    private function leggiCatastali(string $percorso): ?array
    {
        $righe = $this->leggiCsv($percorso);
        if ($righe === null) {
            return null;
        }

        $comuni = [];
        foreach ($righe as $riga) {
            if (($riga['stato'] ?? '') !== 'attivo') {
                continue;
            }
            $codice = strtoupper((string) ($riga['codice_catastale'] ?? ''));
            $comuni[$codice] = [
                'nome' => (string) $riga['nome'],
                'sigla' => ($riga['provincia'] ?? '') !== '' ? (string) $riga['provincia'] : null,
                'codice_catastale' => $codice,
                'cap' => [],
            ];
        }

        return $comuni;
    }

    /**
     * @return array<string, array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>|null
     */
    private function leggiSorgente(string $percorso): ?array
    {
        $righe = $this->leggiCsv($percorso);
        if ($righe === null) {
            return null;
        }

        $comuni = [];
        foreach ($righe as $riga) {
            $nome = $this->valore($riga, ['denominazione in italiano', 'denominazione italiana', 'denominazione', 'nome', 'comune']);
            $codice = strtoupper($this->valore($riga, ['codice catastale del comune', 'codice catastale', 'codice_catastale', 'belfiore']));
            if ($nome === '' || ! preg_match('/^[A-Z]\d{3}$/', $codice)) {
                continue;
            }
            $sigla = strtoupper($this->valore($riga, ['sigla automobilistica', 'sigla', 'provincia', 'sigla_provincia']));
            $comuni[$codice] = [
                'nome' => $nome,
                'sigla' => preg_match('/^[A-Z]{2}$/', $sigla) ? $sigla : null,
                'codice_catastale' => $codice,
                'cap' => self::cap($this->valore($riga, ['cap'])),
            ];
        }

        if ($comuni === []) {
            $this->error('Nessun comune riconosciuto: servono almeno le colonne del nome e del codice catastale.');

            return null;
        }

        return $comuni;
    }

    /**
     * @return array<string, list<string>>|null
     */
    private function leggiCap(string $percorso): ?array
    {
        $righe = $this->leggiCsv($percorso);
        if ($righe === null) {
            return null;
        }

        $cap = [];
        foreach ($righe as $riga) {
            $codice = strtoupper($this->valore($riga, ['codice catastale del comune', 'codice catastale', 'codice_catastale', 'belfiore']));
            if (preg_match('/^[A-Z]\d{3}$/', $codice)) {
                $cap[$codice] = array_merge($cap[$codice] ?? [], self::cap($this->valore($riga, ['cap'])));
            }
        }

        return $cap;
    }

    /**
     * CAP di GeoNames per codice catastale, abbinando la località al comune.
     *
     * @param  array<string, array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>  $comuni
     * @return array<string, list<string>>|null
     */
    private function leggiGeonames(string $percorso, array $comuni): ?array
    {
        if (! is_readable($percorso)) {
            $this->error("File non leggibile: {$percorso}");

            return null;
        }

        // Indici per nome+sigla e per solo nome; i nomi bilingui
        // (Bolzano/Bozen) valgono in entrambe le lingue.
        $perNomeSigla = [];
        $perNome = [];
        foreach ($comuni as $codice => $comune) {
            foreach (explode('/', $comune['nome']) as $parte) {
                $nome = self::chiaveNome($parte);
                $perNomeSigla[$nome.'|'.$comune['sigla']] = $codice;
                $perNome[$nome][$codice] = true;
            }
        }

        $righe = [];
        $handle = fopen($percorso, 'r');
        while ($handle !== false && ($linea = fgets($handle)) !== false) {
            $campi = explode("\t", rtrim($linea, "\r\n"));
            if (count($campi) >= 7 && preg_match('/^\d{5}$/', $campi[1])) {
                $righe[] = [self::chiaveNome($campi[2]), strtoupper($campi[6]), $campi[1]];
            }
        }
        if ($handle !== false) {
            fclose($handle);
        }

        // 1. nome + sigla
        $cap = [];
        $prefissi = [];
        $abbinate = 0;
        foreach ($righe as [$nome, $sigla, $numero]) {
            $codice = $perNomeSigla[$nome.'|'.$sigla] ?? null;
            if ($codice !== null) {
                $cap[$codice][] = $numero;
                $prefissi[$comuni[$codice]['sigla']][substr($numero, 0, 2)] = true;
                $abbinate++;
            }
        }

        // 2. solo nome, per i comuni rimasti senza CAP (provincia cambiata):
        // il nome deve indicare un solo comune e la località deve stare in
        // una provincia da cui la sua è nata, oppure il CAP deve iniziare
        // come quelli già abbinati nella sua provincia. Senza nessuno dei due
        // riscontri si scarta: una frazione omonima di un'altra zona non passa
        foreach ($righe as [$nome, $siglaGeonames, $numero]) {
            $candidati = $perNome[$nome] ?? [];
            if (count($candidati) !== 1) {
                continue;
            }
            $codice = (string) array_key_first($candidati);
            $sigla = $comuni[$codice]['sigla'];
            if (isset($cap[$codice]) && ! isset($cap[$codice]['fallback'])) {
                continue;
            }
            $daProvinciaPrecedente = $sigla !== null && in_array($siglaGeonames, self::PROVINCE_PRECEDENTI[$sigla] ?? [], true);
            $prefissoNoto = $sigla !== null && isset($prefissi[$sigla][substr($numero, 0, 2)]);
            if (! $daProvinciaPrecedente && ! $prefissoNoto) {
                continue;
            }
            $cap[$codice]['fallback'] = true;
            $cap[$codice][] = $numero;
            $abbinate++;
        }

        if ($abbinate === 0) {
            $this->error('Nessuna località abbinata ai comuni: il file non sembra il IT.txt di GeoNames.');

            return null;
        }

        return array_map(function (array $elenco) {
            unset($elenco['fallback']);

            return array_values(array_unique($elenco));
        }, $cap);
    }

    /**
     * Chiave di confronto tra i nomi ISTAT e quelli di GeoNames: normalizzata,
     * senza spazi (Monte Compatri / Montecompatri, Sanremo / San Remo) e
     * con i nomi ufficiali che GeoNames scrive nella forma corrente.
     */
    private static function chiaveNome(string $nome): string
    {
        $chiave = str_replace(' ', '', ComuniItalianiService::normalizza($nome));

        return self::ALIAS_GEONAMES[$chiave] ?? $chiave;
    }

    /**
     * Fine riga con il solo CR (vecchi Mac, alcuni export) → LF, ma solo fuori
     * dalle virgolette: gli a capo dentro un campo quotato restano com'erano,
     * e CRLF non cambia.
     */
    public static function fineRigaCr(string $testo): string
    {
        if (! str_contains($testo, "\r")) {
            return $testo;
        }

        $risultato = '';
        $tra = false;
        $lunghezza = strlen($testo);
        for ($i = 0; $i < $lunghezza; $i++) {
            $c = $testo[$i];
            if ($c === '"') {
                $tra = ! $tra;
            } elseif ($c === "\r" && ! $tra && ($testo[$i + 1] ?? '') !== "\n") {
                $c = "\n";
            }
            $risultato .= $c;
        }

        return $risultato;
    }

    /** @return list<string> */
    public static function cap(string $valore): array
    {
        $cap = [];
        foreach (preg_split('/[\s,;|]+/', trim($valore)) ?: [] as $parte) {
            if (preg_match('/^(\d{5})-(\d{5})$/', $parte, $m) && (int) $m[2] >= (int) $m[1] && (int) $m[2] - (int) $m[1] <= 500) {
                for ($n = (int) $m[1]; $n <= (int) $m[2]; $n++) {
                    $cap[] = str_pad((string) $n, 5, '0', STR_PAD_LEFT);
                }
            } elseif (preg_match('/^\d{5}$/', $parte)) {
                $cap[] = $parte;
            }
        }

        return array_values(array_unique($cap));
    }

    /**
     * @return list<array<string, string>>|null righe indicizzate per intestazione in minuscolo
     */
    private function leggiCsv(string $percorso): ?array
    {
        if (! is_readable($percorso)) {
            $this->error("File non leggibile: {$percorso}");

            return null;
        }

        $testo = (string) file_get_contents($percorso);
        if (! mb_check_encoding($testo, 'UTF-8')) {
            $testo = mb_convert_encoding($testo, 'UTF-8', 'Windows-1252');
        }
        $testo = preg_replace('/^\xEF\xBB\xBF/', '', $testo) ?? $testo;
        if (trim($testo) === '') {
            return [];
        }

        // fgetcsv e non una divisione per righe: l'elenco ISTAT ha
        // intestazioni tra virgolette che vanno a capo
        $testo = ltrim(self::fineRigaCr($testo), "\r\n");
        $primaRiga = strtok($testo, "\r\n") ?: '';
        $separatore = substr_count($primaRiga, ';') > substr_count($primaRiga, ',') ? ';' : ',';
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $testo);
        rewind($stream);

        do {
            $prima = fgetcsv($stream, null, $separatore, '"', '');
        } while ($prima !== false && implode('', array_map('strval', $prima)) === '');
        $intestazioni = array_map(
            fn ($h) => preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $h))),
            $prima ?: [],
        );

        $righe = [];
        while (($valori = fgetcsv($stream, null, $separatore, '"', '')) !== false) {
            if ($valori === [null] || implode('', array_map('strval', $valori)) === '') {
                continue;
            }
            $riga = [];
            foreach ($intestazioni as $i => $intestazione) {
                $riga[$intestazione] = trim((string) ($valori[$i] ?? ''));
            }
            $righe[] = $riga;
        }
        fclose($stream);

        return $righe;
    }

    /**
     * @param  array<string, string>  $riga
     * @param  list<string>  $alias
     */
    private function valore(array $riga, array $alias): string
    {
        foreach ($alias as $nome) {
            if (($riga[$nome] ?? '') !== '') {
                return $riga[$nome];
            }
        }

        return '';
    }
}
