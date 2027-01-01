<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Donazione;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use LogicException;

/**
 * File delle erogazioni liberali per il 730 precompilato, tracciato EON00
 * dell'Agenzia delle entrate (specifiche del 25 ottobre 2023, valide
 * dall'anno 2023): record di 1.800 caratteri, uno di testa, uno per
 * donatore, uno per rimborso di anni precedenti, uno di coda.
 */
class TracciatoErogazioni
{
    public const ORDINARIO = '0';

    public const SOSTITUTIVO = '1';

    public const ANNULLAMENTO = '2';

    public function __construct(private readonly RiepilogoDonazioni $riepilogo) {}

    /**
     * @return list<string>
     */
    public function mancanti(Associazione $associazione): array
    {
        $manca = [];
        if (preg_match('/^\d{11}$/', (string) $associazione->codice_fiscale) !== 1) {
            $manca[] = "Codice fiscale dell'associazione, di 11 cifre.";
        }
        foreach (['citta' => 'Comune', 'provincia' => 'Provincia', 'email' => 'Email'] as $campo => $nome) {
            if (blank($associazione->{$campo})) {
                $manca[] = $nome." dell'associazione.";
            }
        }

        return $manca;
    }

    /**
     * Importi in euro interi per codice fiscale: solo mezzi tracciabili e
     * donazioni senza opposizione.
     *
     * @return Collection<array-key, int<1, max>>
     */
    public function erogazioni(string $associazioneId, int $anno): Collection
    {
        return $this->riepilogo->donatori($associazioneId, $anno)
            ->flatMap(fn (array $d) => $d['donazioni'])
            // L'opposizione vale per la donazione su cui è stata espressa
            ->filter(fn (Donazione $d) => self::personaFisica($d->donatore_codice_fiscale) && $d->isTracciabile() && ! $d->no_precompilata)
            ->groupBy('donatore_codice_fiscale')
            ->map(fn (Collection $sue) => self::euroInteri($sue))
            ->reject(fn (int $importo) => $importo <= 0);
    }

    /**
     * Rimborsi fatti nell'anno di donazioni di anni precedenti.
     *
     * @return Collection<int, array{codice_fiscale: string, anno: int, importo: int<1, max>}>
     */
    public function rimborsi(string $associazioneId, int $anno): Collection
    {
        return Donazione::allTenants()->where('associazione_id', $associazioneId)->pagate()
            ->whereYear('rimborsata_il', $anno)->where('pagata_at', '<', OraItaliana::anno($anno)[0])
            ->where('no_precompilata', false)->whereNotNull('donatore_codice_fiscale')->get()
            ->filter(fn (Donazione $d) => $d->isTracciabile() && self::personaFisica($d->donatore_codice_fiscale))
            ->groupBy(fn (Donazione $d) => $d->donatore_codice_fiscale.'|'.OraItaliana::di($d->pagata_at)?->year)
            ->map(fn (Collection $sue, string $chiave) => ['codice_fiscale' => explode('|', $chiave)[0], 'anno' => (int) explode('|', $chiave)[1], 'importo' => self::euroInteri($sue)])
            ->reject(fn (array $r) => $r['importo'] <= 0)->values();
    }

    /**
     * Euro interi, troncati. Si somma in centesimi: con i decimali 0,10 + 0,70
     * + 0,20 può dare 0,99… e perdere un euro.
     *
     * @param  Collection<int, Donazione>  $donazioni
     */
    private static function euroInteri(Collection $donazioni): int
    {
        return intdiv($donazioni->sum(fn (Donazione $d) => ScorporoIva::inCentesimi($d->importo)), 100);
    }

    public function genera(Associazione $associazione, int $anno, string $invio = self::ORDINARIO, string $protocollo = ''): string
    {
        $dati = $associazione->datiDonazioni();
        $testa = 'EON00'.$invio
            .($invio === self::ORDINARIO ? str_repeat(' ', 17) : str_pad($protocollo, 17, '0', STR_PAD_LEFT))
            .self::testo($associazione->codice_fiscale, 11)
            .self::testo($associazione->nome, 60)
            .self::testo($associazione->citta, 40)
            .self::testo($associazione->provincia, 2)
            .' '
            .(in_array($dati->tipologia, ['6', '7'], true) ? ($dati->requisiti ? '1' : '0') : ' ')
            .$dati->tipologia
            .sprintf('%04d', $anno)
            .str_repeat(' ', 17)
            .str_pad(mb_substr(Str::ascii((string) $associazione->email), 0, 100), 100);

        $righe = [self::riga('0'.$testa)];
        if ($invio !== self::ANNULLAMENTO) {
            foreach ($this->erogazioni($associazione->id, $anno) as $codice => $importo) {
                $righe[] = self::riga('1'.self::testo((string) $codice, 16).sprintf('%09d', $importo));
            }
            foreach ($this->rimborsi($associazione->id, $anno) as $rimborso) {
                $righe[] = self::riga('2'.self::testo($rimborso['codice_fiscale'], 16).sprintf('%04d%09d', $rimborso['anno'], $rimborso['importo']));
            }
        }
        $righe[] = self::riga('9'.$testa);

        return implode('', $righe);
    }

    private static function personaFisica(?string $codice): bool
    {
        return preg_match('/^[A-Z]{6}[A-Z0-9]{10}$/', (string) $codice) === 1;
    }

    private static function testo(?string $valore, int $lunghezza): string
    {
        return str_pad(substr(strtoupper(Str::ascii(trim((string) $valore))), 0, $lunghezza), $lunghezza);
    }

    private static function riga(string $contenuto): string
    {
        $riga = str_pad($contenuto, 1797)."A\r\n";
        if (strlen($riga) !== 1800) {
            throw new LogicException('Record del tracciato erogazioni di '.strlen($riga).' caratteri invece di 1800.');
        }

        return $riga;
    }
}
