<?php

namespace App\Services\Soci;

use App\Support\OraItaliana;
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
 * nota e resta vuota. Gli Stati esteri hanno provincia "EE". Il verso opposto,
 * dal luogo al codice, sta in LuoghiNascita.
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
        if ($dataNascita->gt(OraItaliana::oggi())) {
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
     * Campi scritti a mano che non coincidono con il codice fiscale; quelli
     * vuoti o non passati non contano. Nessuno se il codice non è valido.
     *
     * @param  array<string, mixed>  $dati
     * @return list<string>
     */
    public function campiDiversi(array $dati, ?string $codiceFiscale = null): array
    {
        $d = $this->decodifica($codiceFiscale ?? (is_string($dati['codice_fiscale'] ?? null) ? $dati['codice_fiscale'] : null));

        if ($d === null) {
            return [];
        }

        $luoghi = new LuoghiNascita;
        $testo = fn (string $campo): string => is_scalar($dati[$campo] ?? null) ? trim((string) $dati[$campo]) : '';
        $data = $this->data($dati['data_nascita'] ?? null);
        $cognome = CalcoloCodiceFiscale::lettereCognome($testo('cognome'));
        $nome = CalcoloCodiceFiscale::lettereNome($testo('nome'));

        return array_keys(array_filter([
            'cognome' => $cognome !== '' && $cognome !== substr($d['codice_fiscale'], 0, 3),
            'nome' => $nome !== '' && $nome !== substr($d['codice_fiscale'], 3, 3),
            // Il codice ha solo due cifre dell'anno: chi ha più di cent'anni non è un errore
            'data_nascita' => $data !== null && substr($data, 2) !== substr($d['data_nascita'], 2),
            'sesso' => $testo('sesso') !== '' && strtoupper($testo('sesso')) !== $d['sesso'],
            'codice_catastale_nascita' => $testo('codice_catastale_nascita') !== '' && strtoupper($testo('codice_catastale_nascita')) !== $d['codice_catastale_nascita'],
            'luogo_nascita' => $testo('luogo_nascita') !== '' && $d['luogo_nascita'] !== null && ! $luoghi->siChiama($d['codice_catastale_nascita'], $testo('luogo_nascita')),
            // Vale anche la provincia di allora: Prato era in provincia di Firenze
            'provincia_nascita' => $testo('provincia_nascita') !== '' && $d['provincia_nascita'] !== null
                && ! in_array(strtoupper($testo('provincia_nascita')), $luoghi->province($d['codice_catastale_nascita']), true),
        ]));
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

        $testo = fn (string $campo): string => is_scalar($dati[$campo] ?? null) ? trim((string) $dati[$campo]) : '';

        return array_map(fn (string $campo): string => match ($campo) {
            'cognome' => sprintf('Il cognome (%s) non coincide con le lettere del codice fiscale (%s).', $testo($campo), substr($d['codice_fiscale'], 0, 3)),
            'nome' => sprintf('Il nome (%s) non coincide con le lettere del codice fiscale (%s).', $testo($campo), substr($d['codice_fiscale'], 3, 3)),
            'data_nascita' => sprintf(
                'La data di nascita (%s) non coincide con quella del codice fiscale (%s).',
                Carbon::parse($this->data($dati[$campo]))->format('d/m/Y'),
                Carbon::parse($d['data_nascita'])->format('d/m/Y'),
            ),
            'sesso' => sprintf('Il sesso (%s) non coincide con quello del codice fiscale (%s).', strtoupper($testo($campo)), $d['sesso']),
            'codice_catastale_nascita' => sprintf('Il codice catastale di nascita (%s) non coincide con quello del codice fiscale (%s).', strtoupper($testo($campo)), $d[$campo]),
            'luogo_nascita' => sprintf('Il luogo di nascita (%s) non coincide con quello del codice fiscale (%s).', $testo($campo), $d[$campo]),
            default => sprintf('La provincia di nascita (%s) non coincide con quella del codice fiscale (%s).', strtoupper($testo($campo)), $d['provincia_nascita']),
        }, $this->campiDiversi($dati, $d['codice_fiscale']));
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
     * Elenco dei luoghi per codice catastale.
     *
     * @return array<string, array{nome: string, provincia: ?string, stato: string}>
     */
    public static function catastali(): array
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
