<?php

namespace App\Services\Soci;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use robertogallea\LaravelCodiceFiscale\CodiceFiscale;

/**
 * Dati anagrafici ricavati dal codice fiscale (issue #59): data di nascita,
 * sesso, comune o Stato di nascita, provincia e codice catastale.
 *
 * La validazione (carattere di controllo, omocodia) resta della libreria
 * robertogallea/laravel-codicefiscale; qui si decodifica e si cerca il codice
 * catastale nel dataset locale database/data/codici-catastali.csv (comuni in
 * vigore, comuni soppressi e Stati esteri "Z"), senza chiamate remote.
 *
 * Il dataset è ricavato dall'elenco dei codici catastali della libreria (MIT)
 * incrociato con l'elenco ISTAT dei comuni per la sigla della provincia: per
 * i comuni soppressi e per i pochi omonimi in province diverse la sigla non è
 * nota e resta vuota. Gli Stati esteri hanno provincia "EE".
 *
 * Regola generale: il codice fiscale compila solo i campi vuoti e, se un dato
 * scritto a mano non coincide, produce un avviso non bloccante.
 */
class CodiceFiscaleDecoder
{
    public const CAMPI = ['data_nascita', 'sesso', 'luogo_nascita', 'provincia_nascita', 'codice_catastale_nascita'];

    /** @var array<string, array{nome: string, provincia: ?string, stato: string}>|null */
    private static ?array $catastali = null;

    /**
     * Dati ricavati dal codice fiscale, o null se il codice non è valido.
     *
     * @return array{codice_fiscale: string, data_nascita: string, sesso: string, codice_catastale_nascita: string, luogo_nascita: ?string, provincia_nascita: ?string, estero: bool, soppresso: bool}|null
     */
    public function decodifica(?string $codiceFiscale): ?array
    {
        $cf = strtoupper(trim((string) $codiceFiscale));

        if (strlen($cf) !== 16) {
            return null;
        }

        $parser = new CodiceFiscale;

        if (! $parser->tryParse($cf)) {
            return null;
        }

        try {
            $dataNascita = $parser->getBirthdate();
        } catch (\Throwable) {
            return null;
        }

        // La libreria sceglie il secolo solo dall'anno corrente: una data
        // futura vuol dire nato nel secolo precedente
        if ($dataNascita->isFuture()) {
            $dataNascita = $dataNascita->copy()->subYears(100);
        }

        $codice = (string) $parser->getBirthPlace();
        $luogo = $this->luogo($codice);

        return [
            'codice_fiscale' => $cf,
            'data_nascita' => $dataNascita->toDateString(),
            'sesso' => $parser->getGender() === 'F' ? 'F' : 'M',
            'codice_catastale_nascita' => $codice,
            'luogo_nascita' => $luogo['nome'] ?? null,
            'provincia_nascita' => $luogo['provincia'] ?? null,
            'estero' => str_starts_with($codice, 'Z'),
            'soppresso' => ($luogo['stato'] ?? null) === 'soppresso',
        ];
    }

    /**
     * Comune o Stato per codice catastale.
     *
     * @return array{nome: string, provincia: ?string, stato: string}|null
     */
    public function luogo(?string $codiceCatastale): ?array
    {
        $codice = strtoupper(trim((string) $codiceCatastale));

        return $codice === '' ? null : (self::catastali()[$codice] ?? null);
    }

    /**
     * Compila dal codice fiscale i soli campi null o vuoti di $dati: quello
     * che l'utente ha scritto non viene mai sovrascritto. Il codice fiscale si
     * prende da $dati['codice_fiscale'] se non è passato.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    public function compila(array $dati, ?string $codiceFiscale = null): array
    {
        $decodificato = $this->decodifica($codiceFiscale ?? (is_string($dati['codice_fiscale'] ?? null) ? $dati['codice_fiscale'] : null));

        if ($decodificato === null) {
            return $dati;
        }

        foreach (self::CAMPI as $campo) {
            $valore = $dati[$campo] ?? null;

            if (($valore === null || (is_string($valore) && trim($valore) === '')) && $decodificato[$campo] !== null) {
                $dati[$campo] = $decodificato[$campo];
            }
        }

        return $dati;
    }

    /**
     * Avvisi non bloccanti sui dati scritti a mano che non coincidono con il
     * codice fiscale. Nessun avviso se il codice non è valido (lo segnala già
     * la validazione) o se i campi sono vuoti.
     *
     * @param  array<string, mixed>  $dati
     * @return list<string>
     */
    public function incoerenze(array $dati, ?string $codiceFiscale = null): array
    {
        $d = $this->decodifica($codiceFiscale ?? (is_string($dati['codice_fiscale'] ?? null) ? $dati['codice_fiscale'] : null));

        if ($d === null) {
            return [];
        }

        $avvisi = [];

        $data = $this->data($dati['data_nascita'] ?? null);
        if ($data !== null && $data !== $d['data_nascita']) {
            $avvisi[] = sprintf(
                'La data di nascita (%s) non coincide con quella del codice fiscale (%s).',
                Carbon::parse($data)->format('d/m/Y'),
                Carbon::parse($d['data_nascita'])->format('d/m/Y'),
            );
        }

        $sesso = strtoupper(trim((string) ($dati['sesso'] ?? '')));
        if ($sesso !== '' && $sesso !== $d['sesso']) {
            $avvisi[] = sprintf('Il sesso (%s) non coincide con quello del codice fiscale (%s).', $sesso, $d['sesso']);
        }

        $codice = strtoupper(trim((string) ($dati['codice_catastale_nascita'] ?? '')));
        if ($codice !== '' && $codice !== $d['codice_catastale_nascita']) {
            $avvisi[] = sprintf('Il codice catastale di nascita (%s) non coincide con quello del codice fiscale (%s).', $codice, $d['codice_catastale_nascita']);
        }

        $luogo = trim((string) ($dati['luogo_nascita'] ?? ''));
        if ($luogo !== '' && $d['luogo_nascita'] !== null && self::normalizza($luogo) !== self::normalizza($d['luogo_nascita'])) {
            $avvisi[] = sprintf('Il luogo di nascita (%s) non coincide con quello del codice fiscale (%s).', $luogo, $d['luogo_nascita']);
        }

        $provincia = strtoupper(trim((string) ($dati['provincia_nascita'] ?? '')));
        if ($provincia !== '' && $d['provincia_nascita'] !== null && $provincia !== $d['provincia_nascita']) {
            $avvisi[] = sprintf('La provincia di nascita (%s) non coincide con quella del codice fiscale (%s).', $provincia, $d['provincia_nascita']);
        }

        return $avvisi;
    }

    /** Nome confrontabile: minuscole, senza accenti, apostrofi, trattini e spazi doppi. */
    public static function normalizza(string $nome): string
    {
        $nome = Str::lower(Str::ascii($nome));
        $nome = preg_replace('/[^a-z0-9]+/', ' ', $nome) ?? $nome;

        return trim($nome);
    }

    private function data(mixed $valore): ?string
    {
        if ($valore instanceof \DateTimeInterface) {
            return Carbon::instance($valore)->toDateString();
        }

        if (! is_string($valore) || trim($valore) === '') {
            return null;
        }

        try {
            return Carbon::parse($valore)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, array{nome: string, provincia: ?string, stato: string}>
     */
    private static function catastali(): array
    {
        if (self::$catastali !== null) {
            return self::$catastali;
        }

        $elenco = [];
        $file = database_path('data/codici-catastali.csv');
        $fh = is_readable($file) ? fopen($file, 'r') : false;

        if ($fh !== false) {
            fgetcsv($fh, null, ',', '"', '');
            while (($riga = fgetcsv($fh, null, ',', '"', '')) !== false) {
                if (count($riga) < 4) {
                    continue;
                }
                $elenco[$riga[0]] = [
                    'nome' => $riga[1],
                    'provincia' => $riga[2] !== '' ? $riga[2] : null,
                    'stato' => $riga[3],
                ];
            }
            fclose($fh);
        }

        return self::$catastali = $elenco;
    }
}
