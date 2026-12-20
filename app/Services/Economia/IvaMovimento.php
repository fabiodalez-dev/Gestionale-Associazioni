<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\Quota;
use App\Settings\AsdFiscoSettings;
use App\Support\ScorporoIva;

/**
 * IVA dei movimenti di prima nota (modalità ASD/SSD, issue #83): unico
 * punto in cui si scorpora. Lo chiamano gli eventi creating e updating di Movimento, quindi
 * vale per la prima nota, i movimenti automatici di quote, prenotazioni,
 * donazioni e compensi e ogni altra creazione via Eloquent.
 *
 * Si calcola solo con l'IVA applicabile (modalità attiva, partita IVA e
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
 * È un'istantanea: si ricalcola solo quando cambiano importo, tipo,
 * categoria o natura del movimento, mai quando cambiano la categoria o le
 * impostazioni.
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
        if ($movimento->exists && ! $movimento->isDirty(['importo', 'tipo', 'categoria_id', 'natura'])) {
            return;
        }

        $movimento->forceFill($this->calcola($movimento));
    }

    /**
     * @return array{aliquota_iva: string|null, natura_iva: string|null, imponibile: string|null, imposta: string|null, imposta_detraibile: string|null}
     */
    private function calcola(Movimento $movimento): array
    {
        $associazione = Associazione::query()->find($movimento->associazione_id);

        if ($associazione === null || ! $associazione->ivaApplicabile()) {
            return self::VUOTI;
        }

        $categoria = $movimento->categoria_id !== null
            ? CategoriaMovimento::allTenants()->find($movimento->categoria_id)
            : null;

        $natura = $movimento->natura ?? $categoria->natura ?? AsdFiscoSettings::NATURA_ISTITUZIONALE;
        if ($natura !== AsdFiscoSettings::NATURA_COMMERCIALE) {
            return self::VUOTI;
        }

        $predefinita = $associazione->asdFisco()->aliquota_iva_default;
        [$aliquota, $naturaIva] = $this->aliquota($movimento, $categoria, $predefinita);

        $lordo = ScorporoIva::inCentesimi($movimento->importo);
        ['imponibile' => $imponibile, 'imposta' => $imposta] = ScorporoIva::centesimi($lordo, $aliquota);

        $detraibile = $movimento->tipo === Movimento::TIPO_USCITA
            ? ScorporoIva::detraibile($imposta, $categoria !== null ? (int) $categoria->detraibilita_iva : 100)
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
     * @return array{0: float, 1: string|null} aliquota e codice di esenzione
     */
    private function aliquota(Movimento $movimento, ?CategoriaMovimento $categoria, float $predefinita): array
    {
        if ($movimento->origine_type === (new Quota)->getMorphClass() && $movimento->origine_id !== null) {
            $quota = Quota::allTenants()->find($movimento->origine_id);
            if ($quota !== null) {
                return [$quota->aliquota_iva !== null ? (float) $quota->aliquota_iva : $predefinita, null];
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
