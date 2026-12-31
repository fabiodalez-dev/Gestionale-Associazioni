<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\Quota;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;

/**
 * IVA dei movimenti di prima nota (modalità ASD/SSD, issue #83): unico
 * punto in cui si scorpora. Lo chiamano gli eventi creating (nuovi) e
 * saving (esistenti) di Movimento, quindi vale per la prima nota, i
 * movimenti automatici di quote, prenotazioni, donazioni e compensi e ogni
 * altra scrittura via Eloquent.
 *
 * Si calcola con l'IVA applicabile (modalità attiva, partita IVA e
 * scorporo attivo nelle impostazioni fiscali, come per le ricevute) e per
 * i movimenti di natura commerciale (quella del movimento o, se vuota,
 * della categoria). Aliquota:
 * - incasso di una quota: quella della quota o la predefinita, la stessa
 *   della ricevuta, così imponibile e imposta coincidono;
 * - altrimenti quella della categoria o la predefinita; con l'aliquota 0 e
 *   un codice di esenzione l'imposta è zero.
 * Per le uscite anche l'imposta detraibile, con la percentuale della
 * categoria (100 senza categoria).
 *
 * È un'istantanea di un periodo magari già liquidato:
 * - cambia solo l'importo: si riscorpora con l'aliquota (o il codice) e la
 *   quota detraibile salvate, anche se oggi l'IVA è spenta o la
 *   predefinita è cambiata;
 * - cambiano categoria, natura o tipo: si ricostruisce da categoria e
 *   impostazioni; se il movimento non è più commerciale l'IVA si toglie,
 *   ma non perché oggi l'IVA è spenta (allora restano aliquota e codice
 *   salvati);
 * - un movimento commerciale senza IVA (registrato con l'IVA spenta) la
 *   prende al primo salvataggio con l'IVA applicabile.
 * Cambiare una categoria o le impostazioni non tocca i movimenti salvati.
 */
class IvaMovimento
{
    private const VUOTI = [
        'aliquota_iva' => null,
        'natura_iva' => null,
        'imponibile' => null,
        'imposta' => null,
        'imposta_detraibile' => null,
    ];

    public function applica(Movimento $movimento): void
    {
        $categoria = $movimento->categoria_id !== null
            ? CategoriaMovimento::allTenants()->find($movimento->categoria_id)
            : null;
        $commerciale = ($movimento->natura ?? $categoria->natura ?? AsdFiscoSettings::NATURA_ISTITUZIONALE)
            === AsdFiscoSettings::NATURA_COMMERCIALE;

        if (! $movimento->exists) {
            $movimento->forceFill($commerciale ? ($this->calcola($movimento, $categoria) ?? self::VUOTI) : self::VUOTI);

            return;
        }

        $haIva = $movimento->getOriginal('imponibile') !== null;

        if ($movimento->isDirty(['tipo', 'categoria_id', 'natura'])) {
            if (! $commerciale) {
                $movimento->forceFill(self::VUOTI);

                return;
            }

            $nuovi = $this->calcola($movimento, $categoria);
            if ($nuovi !== null) {
                $movimento->forceFill($nuovi);
            } elseif ($haIva) {
                // IVA oggi non applicabile: resta il trattamento salvato
                $movimento->forceFill($this->riscorpora($movimento, $categoria !== null ? (int) $categoria->detraibilita_iva : 100));
            }

            return;
        }

        if ($haIva) {
            if ($movimento->isDirty('importo')) {
                $movimento->forceFill($this->riscorpora($movimento, $this->percentualeSalvata($movimento, $categoria)));
            }

            return;
        }

        // Commerciale senza IVA: la prende appena l'IVA è applicabile
        if ($commerciale && ($nuovi = $this->calcola($movimento, $categoria)) !== null) {
            $movimento->forceFill($nuovi);
        }
    }

    /**
     * Scorporo da categoria e impostazioni di oggi; null se l'IVA non è
     * applicabile.
     *
     * @return array{aliquota_iva: string, natura_iva: string|null, imponibile: string, imposta: string, imposta_detraibile: string|null}|null
     */
    private function calcola(Movimento $movimento, ?CategoriaMovimento $categoria): ?array
    {
        $associazione = Associazione::query()->find($movimento->associazione_id);

        if ($associazione === null || ! $associazione->ivaApplicabile()) {
            return null;
        }

        // Fattura di un fornitore: l'IVA è quella scritta sul documento, anche
        // con più aliquote o con la ritenuta, che cambiano l'importo pagato
        if ($movimento->origine_type === (new FatturaRicevuta)->getMorphClass()
            && ($fattura = FatturaRicevuta::allTenants()->find($movimento->origine_id)) !== null) {
            return $this->daFatturaRicevuta($movimento, $fattura, $categoria !== null ? (int) $categoria->detraibilita_iva : 100);
        }

        $predefinita = $associazione->asdFisco()->aliquota_iva_default;
        [$aliquota, $naturaIva] = $this->aliquota($movimento, $categoria, $predefinita);

        return $this->scorporo($movimento, $aliquota, $naturaIva, $categoria !== null ? (int) $categoria->detraibilita_iva : 100);
    }

    /**
     * Nuovo importo con l'aliquota e il codice salvati sul movimento.
     *
     * @return array{aliquota_iva: string, natura_iva: string|null, imponibile: string, imposta: string, imposta_detraibile: string|null}
     */
    private function riscorpora(Movimento $movimento, int $percentuale): array
    {
        $naturaIva = $movimento->getOriginal('natura_iva');

        return $this->scorporo(
            $movimento,
            (float) $movimento->getOriginal('aliquota_iva'),
            is_string($naturaIva) && $naturaIva !== '' ? $naturaIva : null,
            $percentuale,
        );
    }

    /**
     * Percentuale detraibile ricavata dall'istantanea (imposta detraibile su
     * imposta); con imposta zero quella della categoria.
     */
    private function percentualeSalvata(Movimento $movimento, ?CategoriaMovimento $categoria): int
    {
        $imposta = ScorporoIva::inCentesimi($movimento->getOriginal('imposta'));
        $detraibile = $movimento->getOriginal('imposta_detraibile');

        if ($imposta === 0 || $detraibile === null) {
            return $categoria !== null ? (int) $categoria->detraibilita_iva : 100;
        }

        return (int) round(ScorporoIva::inCentesimi($detraibile) * 100 / $imposta);
    }

    /**
     * @return array{aliquota_iva: string, natura_iva: string|null, imponibile: string, imposta: string, imposta_detraibile: string|null}
     */
    private function scorporo(Movimento $movimento, float $aliquota, ?string $naturaIva, int $percentualeDetraibile): array
    {
        $lordo = ScorporoIva::inCentesimi($movimento->importo);
        ['imponibile' => $imponibile, 'imposta' => $imposta] = ScorporoIva::centesimi($lordo, $aliquota);

        $detraibile = $movimento->tipo === Movimento::TIPO_USCITA
            ? ScorporoIva::detraibile($imposta, $percentualeDetraibile)
            : null;

        return [
            'aliquota_iva' => number_format($aliquota, 2, '.', ''),
            'natura_iva' => $naturaIva,
            'imponibile' => self::euro($imponibile),
            'imposta' => self::euro($imposta),
            'imposta_detraibile' => $detraibile !== null ? self::euro($detraibile) : null,
        ];
    }

    /**
     * @return array{aliquota_iva: string, natura_iva: null, imponibile: string, imposta: string, imposta_detraibile: string|null}
     */
    private function daFatturaRicevuta(Movimento $movimento, FatturaRicevuta $fattura, int $percentualeDetraibile): array
    {
        $imposta = ScorporoIva::inCentesimi($fattura->imposta);
        $imponibile = ScorporoIva::inCentesimi($fattura->totale) - $imposta;
        // Con più aliquote si salva quella media, che serve solo a raggruppare
        $aliquota = $fattura->aliquota_iva ?? ($imponibile > 0 ? round($imposta * 100 / $imponibile, 2) : 0);

        return [
            'aliquota_iva' => number_format((float) $aliquota, 2, '.', ''),
            'natura_iva' => null,
            'imponibile' => self::euro($imponibile),
            'imposta' => self::euro($imposta),
            'imposta_detraibile' => $movimento->tipo === Movimento::TIPO_USCITA ? self::euro(ScorporoIva::detraibile($imposta, $percentualeDetraibile)) : null,
        ];
    }

    /**
     * @return array{0: float, 1: string|null} aliquota e codice di esenzione
     */
    private function aliquota(Movimento $movimento, ?CategoriaMovimento $categoria, float $predefinita): array
    {
        if ($movimento->origine_type === (new Quota)->getMorphClass() && $movimento->origine_id !== null) {
            $quota = Quota::allTenants()->find($movimento->origine_id);
            if ($quota !== null) {
                $aliquota = $quota->aliquota_iva !== null ? (float) $quota->aliquota_iva : $predefinita;

                // «Altro» creata a mano: se è esente il codice è quello di «Altre entrate»
                return [$aliquota, $quota->categoria === Quota::CATEGORIA_ALTRO && $aliquota == 0.0 && filled($categoria?->natura_iva) ? (string) $categoria->natura_iva : null];
            }
        }

        // Fatture: l'aliquota è quella del documento. Con la scissione dei
        // pagamenti si incassa solo l'imponibile
        if ($movimento->origine_type === (new FatturaEmessa)->getMorphClass()) {
            $fattura = FatturaEmessa::allTenants()->find($movimento->origine_id);
            if ($fattura !== null) {
                return $fattura->esigibilita === 'S' ? [0.0, null] : [(float) $fattura->aliquota_iva, $fattura->natura_iva];
            }
        }

        if ($categoria === null || $categoria->aliquota_iva === null) {
            return [$predefinita, null];
        }

        $aliquota = (float) $categoria->aliquota_iva;
        $naturaIva = $aliquota == 0.0 && filled($categoria->natura_iva) ? (string) $categoria->natura_iva : null;

        return [$aliquota, $naturaIva];
    }

    private static function euro(int $centesimi): string
    {
        return number_format($centesimi / 100, 2, '.', '');
    }
}
