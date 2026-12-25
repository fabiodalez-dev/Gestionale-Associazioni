<?php

namespace App\Exports\Economia;

use App\Services\Economia\PrevisioneCassa;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

/**
 * Previsione di cassa: le voci di ogni mese con il saldo a fine mese, poi
 * quelle che non entrano nel conto.
 *
 * @phpstan-import-type Voce from PrevisioneCassa
 * @phpstan-import-type Mese from PrevisioneCassa
 */
class PrevisioneCassaExport implements FromArray, ShouldAutoSize, WithHeadings, WithStrictNullComparison
{
    /** @param array{saldo: int, mesi: list<Mese>, scadute: list<Voce>, senza_data: list<Voce>, ...} $previsione */
    public function __construct(private readonly array $previsione) {}

    /** @return list<string> */
    public function headings(): array
    {
        return ['Mese', 'Fonte', 'Voce', 'Data', 'Entrata prevista (€)', 'Uscita prevista (€)', 'Importo intero (€)', 'Saldo (€)'];
    }

    /** @return list<list<mixed>> */
    public function array(): array
    {
        $righe = [['Oggi', '', 'Saldo dei conti', now('Europe/Rome')->format('d/m/Y'), null, null, null, $this->previsione['saldo'] / 100]];
        foreach ($this->previsione['mesi'] as $mese) {
            $nome = $mese['inizio']->translatedFormat('F Y');
            foreach ($mese['voci'] as $voce) {
                $righe[] = $this->riga($nome, $voce, $voce['centesimi']);
            }
            $righe[] = [$nome, '', 'Totale del mese', '', $mese['entrate'] / 100, $mese['uscite'] / 100, null, $mese['saldo'] / 100];
        }
        foreach (['scadute' => 'Scadute, fuori dal conto', 'senza_data' => 'Senza data, fuori dal conto'] as $gruppo => $nome) {
            foreach ($this->previsione[$gruppo] as $voce) {
                $righe[] = $this->riga($nome, $voce, $voce['pieno']);
            }
        }

        return $righe;
    }

    /**
     * @param  Voce  $voce
     * @return list<mixed>
     */
    private function riga(string $gruppo, array $voce, int $centesimi): array
    {
        return [
            $gruppo, PrevisioneCassa::FONTI[$voce['fonte']], $voce['descrizione'].($voce['numero'] > 1 ? ' ('.$voce['numero'].' voci)' : ''),
            $voce['data']?->format('d/m/Y') ?? '', $centesimi > 0 ? $centesimi / 100 : null, $centesimi < 0 ? -$centesimi / 100 : null, abs($voce['pieno']) / 100, null,
        ];
    }
}
