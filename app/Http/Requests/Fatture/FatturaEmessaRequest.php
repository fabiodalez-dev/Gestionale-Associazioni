<?php

namespace App\Http\Requests\Fatture;

use App\Models\FatturaEmessa;
use App\Services\Fatture\FattureService;
use App\Settings\AsdFiscoSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Bozza di fattura. L'autorizzazione è nel controller (FatturaEmessaPolicy).
 */
class FatturaEmessaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Le righe vuote del modulo non contano
        $righe = array_filter((array) $this->input('righe', []), fn ($r) => is_array($r) && (filled($r['descrizione'] ?? null) || filled($r['prezzo'] ?? null)));
        $this->merge(['righe' => array_values($righe)]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $associazione = (string) session('associazione_id');

        return [
            'tipo' => ['required', Rule::in(array_keys(FatturaEmessa::TIPI))],
            'contatto_esterno_id' => ['required', 'uuid', Rule::exists('contatti_esterni', 'id')->where('associazione_id', $associazione)],
            'fattura_collegata_id' => ['nullable', 'uuid', Rule::requiredIf($this->input('tipo') === FatturaEmessa::TIPO_NOTA_CREDITO), Rule::exists('fatture_emesse', 'id')
                ->where('associazione_id', $associazione)->where('stato', FatturaEmessa::STATO_EMESSA)->where('tipo', FatturaEmessa::TIPO_FATTURA)],
            'data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'scadenza' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:data'],
            'causale' => ['nullable', 'string', 'max:200'],
            'aliquota_iva' => ['required', 'numeric', Rule::in(AsdFiscoSettings::ALIQUOTE_IVA)],
            'natura_iva' => ['nullable', Rule::requiredIf((float) $this->input('aliquota_iva') === 0.0), Rule::in(array_keys(AsdFiscoSettings::NATURE_IVA))],
            'riferimento_normativo' => ['nullable', 'string', 'max:100'],
            'esigibilita' => ['required', Rule::in(array_keys(FatturaEmessa::ESIGIBILITA))],
            'bollo' => ['boolean'],
            'righe' => ['required', 'array', 'min:1', 'max:50'],
            'righe.*.descrizione' => ['required', 'string', 'max:1000'],
            'righe.*.quantita' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999'],
            'righe.*.prezzo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'contatto_esterno_id' => 'cliente', 'fattura_collegata_id' => 'fattura da rettificare', 'natura_iva' => 'natura',
            'righe.*.descrizione' => 'descrizione della riga', 'righe.*.quantita' => 'quantità della riga', 'righe.*.prezzo' => 'prezzo della riga',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function dati(): array
    {
        $dati = $this->validated();
        $conIva = (float) $dati['aliquota_iva'] > 0;
        if ($conIva) {
            $dati['natura_iva'] = null;
            $dati['riferimento_normativo'] = null;
        } else {
            $dati['esigibilita'] = 'I';
        }
        if ($dati['tipo'] === FatturaEmessa::TIPO_FATTURA) {
            $dati['fattura_collegata_id'] = null;
        }

        return ['bollo' => $this->boolean('bollo')] + FattureService::calcola($dati['righe'], (float) $dati['aliquota_iva']) + $dati;
    }
}
