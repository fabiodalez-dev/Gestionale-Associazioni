<?php

namespace App\Services\Soci;

/**
 * Dal luogo di nascita al codice catastale (#211), il verso opposto di
 * CodiceFiscaleDecoder e con lo stesso elenco.
 *
 * Lo stesso nome può avere più codici: comuni omonimi, comuni soppressi, comuni
 * rifatti con un codice nuovo (Bellagio è A744 fino al 3/2/2014 e poi M335).
 * Vale il codice in uso alla data di nascita: quando valeva, le province avute
 * nel tempo e gli altri nomi stanno in database/data/validita-catastali.csv,
 * che elenca solo i codici con qualcosa da dire. Le date vengono dall'archivio
 * storico dei comuni di ANPR (Ministero dell'Interno, ANPR_archivio_comuni.csv).
 * Un inizio prima del 1925 è lasciato aperto: spesso segna l'annessione
 * all'Italia, non la nascita del comune. «mai» sono i codici che non si danno:
 * frazioni catastali e Stati che non esistono più.
 */
class LuoghiNascita
{
    public const SCONOSCIUTO = 'luogo_sconosciuto';

    public const AMBIGUO = 'luogo_ambiguo';

    public const ALTRA_DATA = 'luogo_altra_data';

    public const ALTRA_PROVINCIA = 'provincia_diversa';

    /** @var array<string, array{periodi: ?list<array{string, string}>, province: list<string>, nomi: list<string>}>|null */
    private static ?array $validita = null;

    /** @var array<string, list<string>>|null nome confrontabile => codici */
    private static ?array $perNome = null;

    /**
     * Codice del luogo alla data (AAAA-MM-GG), o il motivo per cui non si può dire.
     *
     * @return array{codice: ?string, motivo: ?string}
     */
    public function trova(string $luogo, string $provincia, string $data): array
    {
        [$nome, $sigla] = self::separa($luogo);
        $provincia = strtoupper(trim($provincia)) ?: $sigla;

        $codici = $this->perNome()[$nome] ?? [];
        if ($codici === []) {
            return ['codice' => null, 'motivo' => self::SCONOSCIUTO];
        }

        $inUso = array_values(array_filter($codici, fn (string $codice) => $this->inUso($codice, $data)));
        if ($inUso === []) {
            return ['codice' => null, 'motivo' => self::ALTRA_DATA];
        }

        if ($provincia !== '') {
            $inUso = array_values(array_filter($inUso, fn (string $codice) => in_array($provincia, $this->province($codice), true)));
        }

        return match (count($inUso)) {
            0 => ['codice' => null, 'motivo' => self::ALTRA_PROVINCIA],
            1 => ['codice' => $inUso[0], 'motivo' => null],
            default => ['codice' => null, 'motivo' => self::AMBIGUO],
        };
    }

    /**
     * Sigle delle province che il comune ha avuto: chi è nato a Prato nel 1980
     * ha FI sui documenti, non PO.
     *
     * @return list<string>
     */
    public function province(string $codice): array
    {
        $attuale = CodiceFiscaleDecoder::catastali()[$codice]['provincia'] ?? null;

        return array_values(array_unique(array_filter([$attuale, ...(self::validita()[$codice]['province'] ?? [])])));
    }

    /** Il nome scritto è uno di quelli del luogo con quel codice. */
    public function siChiama(string $codice, string $luogo): bool
    {
        return in_array($codice, $this->perNome()[self::separa($luogo)[0]] ?? [], true);
    }

    /**
     * Tutti i nomi con cui il luogo si trova.
     *
     * @return list<string>
     */
    public function nomi(string $codice): array
    {
        return [CodiceFiscaleDecoder::catastali()[$codice]['nome'] ?? '', ...(self::validita()[$codice]['nomi'] ?? [])];
    }

    private function inUso(string $codice, string $data): bool
    {
        $periodi = self::validita()[$codice]['periodi'] ?? null;

        if ($periodi === null) {
            return true;
        }

        foreach ($periodi as [$dal, $al]) {
            if ($data >= $dal && ($al === '' || $data <= $al)) {
                return true;
            }
        }

        return false;
    }

    /**
     * «Castro (BG)» => nome confrontabile e sigla.
     *
     * @return array{string, string}
     */
    private static function separa(string $luogo): array
    {
        $sigla = preg_match('/\(\s*([a-z]{2})\s*\)\s*\z/i', $luogo, $m, PREG_OFFSET_CAPTURE) === 1 ? strtoupper($m[1][0]) : '';

        return [CodiceFiscaleDecoder::normalizza($sigla === '' ? $luogo : substr($luogo, 0, $m[0][1])), $sigla];
    }

    /** @return array<string, list<string>> */
    private function perNome(): array
    {
        if (self::$perNome !== null) {
            return self::$perNome;
        }

        $perNome = [];
        foreach (array_keys(CodiceFiscaleDecoder::catastali()) as $codice) {
            foreach ($this->nomi($codice) as $nome) {
                $perNome[CodiceFiscaleDecoder::normalizza($nome)][] = $codice;
            }
        }

        return self::$perNome = $perNome;
    }

    /** @return array<string, array{periodi: ?list<array{string, string}>, province: list<string>, nomi: list<string>}> */
    private static function validita(): array
    {
        if (self::$validita !== null) {
            return self::$validita;
        }

        $elenco = [];
        $file = database_path('data/validita-catastali.csv');
        $fh = is_readable($file) ? fopen($file, 'r') : false;

        if ($fh !== false) {
            fgetcsv($fh, null, ',', '"', '');
            while (($riga = fgetcsv($fh, null, ',', '"', '')) !== false) {
                [$codice, $periodi, $province, $nomi] = array_map(strval(...), array_pad($riga, 4, ''));
                $elenco[$codice] = [
                    'periodi' => match ($periodi) {
                        '' => null,
                        'mai' => [],
                        default => array_map(function (string $periodo): array {
                            [$dal, $al] = explode('/', $periodo.'/');

                            return [$dal, $al];
                        }, explode(' ', $periodi)),
                    },
                    'province' => $province === '' ? [] : explode(' ', $province),
                    'nomi' => $nomi === '' ? [] : explode('|', $nomi),
                ];
            }
            fclose($fh);
        }

        return self::$validita = $elenco;
    }
}
