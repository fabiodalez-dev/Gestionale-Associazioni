<?php

namespace App\Services\Banca;

use DOMDocument;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as DataExcel;
use Throwable;

/**
 * Legge l'estratto conto scaricato dalla banca: XML ISO 20022 (CAMT.053),
 * CSV o Excel. Nei fogli cerca da sola la riga delle intestazioni, perché
 * ogni banca ne usa di diverse e mette prima i dati del conto.
 *
 * @phpstan-type Riga array{data: string, importo: float, descrizione: string}
 */
class LetturaEstrattoConto
{
    /** Righe iniziali in cui cercare le intestazioni. */
    private const RIGHE_INTESTAZIONE = 40;

    private const COLONNE = [
        'data' => ['data contabile', 'data operazione', 'data registrazione', 'data movimento', 'data contab', 'data', 'date', 'booking date'],
        'importo' => ['importo', 'importo eur', 'importo in euro', 'importo euro', 'amount', 'movimento'],
        'entrate' => ['accrediti', 'accredito', 'avere', 'entrate', 'entrata', 'importo avere', 'credito'],
        'uscite' => ['addebiti', 'addebito', 'dare', 'uscite', 'uscita', 'importo dare', 'debito'],
    ];

    private const DESCRIZIONI = ['descrizione', 'causale', 'dettagli', 'dettaglio', 'operazione', 'descrizione operazione', 'descrizione estesa', 'descrizione completa', 'description', 'note', 'beneficiario', 'ordinante', 'controparte'];

    /**
     * @return list<Riga>
     */
    public function leggi(string $percorso, string $estensione): array
    {
        $righe = match (strtolower($estensione)) {
            'xml' => $this->camt((string) file_get_contents($percorso)),
            'csv', 'txt' => $this->foglio($this->csv((string) file_get_contents($percorso))),
            default => $this->foglio($this->excel($percorso)),
        };
        if ($righe === []) {
            throw new InvalidArgumentException('Nel file non ci sono movimenti.');
        }

        return $righe;
    }

    /**
     * @return list<Riga>
     */
    private function camt(string $xml): array
    {
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('Il file XML non è un estratto conto CAMT.053.');
        }
        $precedente = libxml_use_internal_errors(true);
        $documento = new DOMDocument;
        $letto = $xml !== '' && $documento->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($precedente);
        if (! $letto || ! str_contains((string) $documento->documentElement?->namespaceURI, 'camt.05')) {
            throw new InvalidArgumentException('Il file XML non è un estratto conto CAMT.053.');
        }

        $xpath = new DOMXPath($documento);
        $testo = fn (string $percorso, DOMNode $nodo): string => trim((string) $xpath->evaluate("string($percorso)", $nodo));
        $righe = [];
        foreach ($xpath->query("//*[local-name()='Ntry']") ?: [] as $voce) {
            $data = substr($testo("*[local-name()='BookgDt']/*", $voce) ?: $testo("*[local-name()='ValDt']/*", $voce), 0, 10);
            $importo = (float) $testo("*[local-name()='Amt']", $voce);
            if (self::data($data) === null || $importo === 0.0) {
                continue;
            }
            // Uno storno ha il segno opposto a quello del movimento che annulla, già in CdtDbtInd
            $uscita = $testo("*[local-name()='CdtDbtInd']", $voce) === 'DBIT';
            $parti = [];
            foreach ($xpath->query(".//*[local-name()='RltdPties']/*[local-name()='".($uscita ? 'Cdtr' : 'Dbtr')."']//*[local-name()='Nm'] | .//*[local-name()='Ustrd'] | *[local-name()='AddtlNtryInf']", $voce) ?: [] as $nodo) {
                $parti[] = trim($nodo->textContent);
            }
            $righe[] = ['data' => $data, 'importo' => $uscita ? -$importo : $importo, 'descrizione' => self::descrizione($parti)];
        }

        return $righe;
    }

    /**
     * @return list<list<mixed>>
     */
    private function csv(string $contenuto): array
    {
        if (! mb_check_encoding($contenuto, 'UTF-8')) {
            $contenuto = (string) mb_convert_encoding($contenuto, 'UTF-8', 'Windows-1252');
        }
        $contenuto = (string) preg_replace('/^\xEF\xBB\xBF/', '', $contenuto);
        $separatore = collect([';', "\t", ',', '|'])->sortByDesc(fn (string $s) => substr_count(substr($contenuto, 0, 5000), $s))->first();

        $flusso = fopen('php://temp', 'r+');
        if ($flusso === false) {
            throw new InvalidArgumentException('Il file non si legge.');
        }
        fwrite($flusso, $contenuto);
        rewind($flusso);
        $righe = [];
        while (($riga = fgetcsv($flusso, null, $separatore, '"', '')) !== false) {
            $righe[] = $riga;
        }
        fclose($flusso);

        return $righe;
    }

    /**
     * @return list<list<mixed>>
     */
    private function excel(string $percorso): array
    {
        try {
            $lettore = IOFactory::createReaderForFile($percorso, [IOFactory::READER_XLSX, IOFactory::READER_XLS]);
            $lettore->setReadDataOnly(true);
            /** @var list<list<mixed>> $righe */
            $righe = $lettore->load($percorso)->getActiveSheet()->toArray(null, false, false);

            return $righe;
        } catch (Throwable) {
            throw new InvalidArgumentException('Il file non è un foglio Excel leggibile.');
        }
    }

    /**
     * @param  list<list<mixed>>  $righe
     * @return list<Riga>
     */
    private function foglio(array $righe): array
    {
        foreach (array_slice($righe, 0, self::RIGHE_INTESTAZIONE) as $indice => $riga) {
            $colonne = $this->colonne($riga);
            if ($colonne !== null) {
                return $this->movimenti(array_slice($righe, $indice + 1), $colonne);
            }
        }

        throw new InvalidArgumentException('Non trovo le intestazioni: servono una colonna della data e una dell\'importo, oppure entrate e uscite.');
    }

    /**
     * @param  list<mixed>  $riga
     * @return array{data: int, importo: int|null, entrate: int|null, uscite: int|null, descrizioni: list<int>}|null
     */
    private function colonne(array $riga): ?array
    {
        $nomi = array_map(fn (mixed $c) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) (is_scalar($c) ? $c : ''))))), $riga);
        $trova = function (string $campo) use ($nomi): ?int {
            foreach (self::COLONNE[$campo] as $nome) {
                $posizione = array_search($nome, $nomi, true);
                if ($posizione !== false) {
                    return (int) $posizione;
                }
            }

            return null;
        };

        [$data, $importo, $entrate, $uscite] = [$trova('data'), $trova('importo'), $trova('entrate'), $trova('uscite')];
        if ($data === null || ($importo === null && ($entrate === null || $uscite === null))) {
            return null;
        }

        return ['data' => $data, 'importo' => $importo, 'entrate' => $entrate, 'uscite' => $uscite,
            'descrizioni' => array_keys(array_filter($nomi, fn (string $n) => in_array($n, self::DESCRIZIONI, true)))];
    }

    /**
     * @param  list<list<mixed>>  $righe
     * @param  array{data: int, importo: int|null, entrate: int|null, uscite: int|null, descrizioni: list<int>}  $colonne
     * @return list<Riga>
     */
    private function movimenti(array $righe, array $colonne): array
    {
        $movimenti = [];
        foreach ($righe as $riga) {
            // Saldi iniziali e finali, righe vuote e note non hanno una data
            $data = self::data($riga[$colonne['data']] ?? null);
            $importo = $colonne['importo'] !== null
                ? self::numero($riga[$colonne['importo']] ?? null)
                : abs(self::numero($riga[$colonne['entrate']] ?? null)) - abs(self::numero($riga[$colonne['uscite']] ?? null));
            if ($data === null || round($importo, 2) === 0.0) {
                continue;
            }
            $movimenti[] = ['data' => $data, 'importo' => round($importo, 2), 'descrizione' => self::descrizione(array_map(fn (int $c) => trim((string) ($riga[$c] ?? '')), $colonne['descrizioni']))];
        }

        return $movimenti;
    }

    /** @param  array<int, string>  $parti */
    private static function descrizione(array $parti): string
    {
        $testo = (string) preg_replace('/\s+/u', ' ', implode(' ', array_unique(array_filter($parti, fn (string $p) => $p !== ''))));

        return $testo !== '' ? mb_substr($testo, 0, 1000) : 'Movimento senza descrizione';
    }

    private static function data(mixed $valore): ?string
    {
        if (is_int($valore) || is_float($valore)) {
            return $valore > 20000 && $valore < 80000 ? DataExcel::excelToDateTimeObject($valore)->format('Y-m-d') : null;
        }
        $valore = trim((string) (is_scalar($valore) ? $valore : ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $valore, $m) === 1) {
            [$anno, $mese, $giorno] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4}|\d{2})(\s|$)#', $valore, $m) === 1) {
            [$giorno, $mese, $anno] = [(int) $m[1], (int) $m[2], (int) $m[3] + (strlen($m[3]) === 2 ? 2000 : 0)];
        } else {
            return null;
        }

        return checkdate($mese, $giorno, $anno) ? sprintf('%04d-%02d-%02d', $anno, $mese, $giorno) : null;
    }

    /** "1.234,56", "1,234.56", "-12.5" e "12,50-" */
    private static function numero(mixed $valore): float
    {
        if (is_int($valore) || is_float($valore)) {
            return (float) $valore;
        }
        $testo = (string) preg_replace('/[^\d,.\-]/', '', str_replace(['−', '–'], '-', (string) (is_scalar($valore) ? $valore : '')));
        $negativo = str_contains($testo, '-');
        $testo = str_replace('-', '', $testo);
        $virgola = strrpos($testo, ',');
        $punto = strrpos($testo, '.');
        if ($virgola !== false && ($punto === false || $virgola > $punto)) {
            $testo = str_replace(',', '.', str_replace('.', '', $testo));
        } elseif ($virgola === false && $punto !== false && preg_match('/^\d{1,3}(\.\d{3})+$/', $testo) === 1) {
            $testo = str_replace('.', '', $testo);
        } else {
            $testo = str_replace(',', '', $testo);
        }

        return $negativo ? -(float) $testo : (float) $testo;
    }
}
