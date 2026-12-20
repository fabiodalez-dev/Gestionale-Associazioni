<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\FirmaModulo;
use App\Models\Quota;
use App\Models\Socio;
use App\Settings\AsdFiscoSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Dati fiscali dell'istantanea di una ricevuta di quota (modalità ASD/SSD,
 * issue #83, fase 6): natura, scorporo dell'IVA, nota per la detrazione,
 * piede e chi ha pagato. Calcolati all'emissione e salvati sulla ricevuta:
 * cambiare le impostazioni dopo non tocca le ricevute già emesse.
 *
 * Con la modalità spenta tutti i campi restano vuoti e la ricevuta si
 * stampa come prima. I testi sono quelli scritti dall'associazione: qui si
 * decide solo quando stamparli.
 */
class NotaFiscaleRicevuta
{
    /**
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante  indicato da chi registra il pagamento
     * @param  ?Associazione  $associazione  già caricata da chi emette, con le impostazioni lette prima
     *                                       (la stessa modalità usata per scegliere la serie)
     * @return array{natura: string|null, aliquota_iva: float|null, imponibile: float|null, imposta: float|null, nota_fiscale: string|null, piede: string|null, pagante_nome: string|null, pagante_codice_fiscale: string|null}
     */
    public function perQuota(Quota $quota, ?Socio $socio, ?array $pagante = null, ?Associazione $associazione = null): array
    {
        $vuoti = [
            'natura' => null, 'aliquota_iva' => null, 'imponibile' => null, 'imposta' => null,
            'nota_fiscale' => null, 'piede' => null, 'pagante_nome' => null, 'pagante_codice_fiscale' => null,
        ];

        $associazione ??= Associazione::query()->find($quota->associazione_id);
        if ($associazione === null || ! $associazione->asd()->attiva) {
            return $vuoti;
        }

        $fisco = $associazione->asdFisco();
        $natura = $quota->natura ?? AsdFiscoSettings::NATURA_ISTITUZIONALE;
        $importo = round((float) $quota->importo, 2);
        $dataPagamento = $quota->data_pagamento ?? today();

        [$nomePagante, $cfPagante] = $this->pagante($socio, $pagante, $dataPagamento);

        $dati = [
            'natura' => $natura,
            'piede' => $fisco->ricevuta_piede,
            'pagante_nome' => $nomePagante,
            'pagante_codice_fiscale' => $cfPagante,
        ] + $vuoti;

        $note = [];

        if ($natura === AsdFiscoSettings::NATURA_COMMERCIALE && $associazione->ivaApplicabile()) {
            $aliquota = $quota->aliquota_iva !== null ? (float) $quota->aliquota_iva : $fisco->aliquota_iva_default;
            $scorporo = self::scorporo($importo, $aliquota);
            $dati['aliquota_iva'] = $aliquota;
            $dati['imponibile'] = $scorporo['imponibile'];
            $dati['imposta'] = $scorporo['imposta'];
        }

        if ($natura === AsdFiscoSettings::NATURA_COMMERCIALE && $fisco->nota_commerciale !== '') {
            $note[] = $fisco->nota_commerciale;
        }

        if ($this->detraibile($fisco, $quota, $socio, $dataPagamento)) {
            $intestatario = $socio !== null ? trim($socio->nome.' '.$socio->cognome) : '';
            $note[] = strtr($fisco->detrazione_testo, [
                '{intestatario}' => $intestatario,
                '{codice_fiscale}' => (string) $socio?->codice_fiscale,
                '{pagante}' => $nomePagante ?? $intestatario,
                '{importo}' => '€ '.number_format($importo, 2, ',', '.'),
                '{anno}' => (string) $dataPagamento->year,
            ]);
        }

        $dati['nota_fiscale'] = $note !== [] ? implode("\n\n", $note) : null;

        return $dati;
    }

    /**
     * Scorporo dell'IVA da un prezzo comprensivo: imponibile arrotondato al
     * centesimo, imposta per differenza così la somma torna sempre al totale.
     *
     * @return array{imponibile: float, imposta: float}
     */
    public static function scorporo(float $totale, float $aliquota): array
    {
        $totale = round($totale, 2);
        $imponibile = round($totale * 100 / (100 + $aliquota), 2);

        return ['imponibile' => $imponibile, 'imposta' => round($totale - $imponibile, 2)];
    }

    /**
     * La nota si stampa con la funzione attiva e un testo, per le categorie
     * scelte, fuori dai metodi esclusi e per soci con l'età prevista alla
     * data del pagamento (data di nascita nota).
     */
    public function detraibile(AsdFiscoSettings $fisco, Quota $quota, ?Socio $socio, CarbonInterface $dataPagamento): bool
    {
        if (! $fisco->detrazione_attiva || $fisco->detrazione_testo === '' || $socio?->data_nascita === null) {
            return false;
        }

        if (! in_array($quota->categoria, $fisco->detrazione_categorie, true)) {
            return false;
        }

        if (in_array((string) $quota->metodo_pagamento, $fisco->detrazione_metodi_esclusi, true)) {
            return false;
        }

        $eta = (int) floor($socio->data_nascita->diffInYears(Carbon::parse($dataPagamento)));

        return $eta >= $fisco->detrazione_eta_min && $eta <= $fisco->detrazione_eta_max;
    }

    /**
     * Chi ha pagato: quello indicato all'incasso; altrimenti, per un socio
     * minorenne alla data del pagamento, il tutore della scheda o chi ha
     * firmato il modulo come tutore. Null = il socio stesso.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $indicato
     * @return array{0: string|null, 1: string|null}
     */
    private function pagante(?Socio $socio, ?array $indicato, CarbonInterface $dataPagamento): array
    {
        $nome = trim((string) ($indicato['nome'] ?? ''));
        if ($nome !== '') {
            $cf = strtoupper(trim((string) ($indicato['codice_fiscale'] ?? '')));

            return [mb_substr($nome, 0, 200), $cf !== '' ? mb_substr($cf, 0, 16) : null];
        }

        if ($socio === null || ! $socio->isMinorenne($dataPagamento)) {
            return [null, null];
        }

        if ($socio->hasTutore()) {
            return [mb_substr((string) $socio->tutore_nome, 0, 200), filled($socio->tutore_codice_fiscale) ? (string) $socio->tutore_codice_fiscale : null];
        }

        $firmatario = FirmaModulo::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->where('in_qualita_di', FirmaModulo::IN_QUALITA_TUTORE)
            ->latest('firmata_at')
            ->value('firmatario_nome');

        return [filled($firmatario) ? mb_substr((string) $firmatario, 0, 200) : null, null];
    }
}
