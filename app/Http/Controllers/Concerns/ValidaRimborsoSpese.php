<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\AllegatiController;
use Illuminate\Http\Request;

/** Spese di un rimborso: stesse regole dall'area soci e dalla segreteria. */
trait ValidaRimborsoSpese
{
    /**
     * @param  array<string, list<mixed>>  $regole
     * @param  array<string, string>  $messaggi
     * @return array<string, mixed>
     */
    protected function validaSpese(Request $request, array $regole, array $messaggi = []): array
    {
        // Le righe lasciate vuote nel modulo non contano
        $request->merge(['voci' => array_values(array_filter((array) $request->input('voci'), fn ($v) => is_array($v) && (filled($v['descrizione'] ?? null) || filled($v['importo'] ?? null))))]);

        return $request->validate($regole + [
            'descrizione' => ['required', 'string', 'max:200'],
            'voci' => ['required', 'array', 'min:1', 'max:30'],
            'voci.*.data' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'voci.*.descrizione' => ['required', 'string', 'max:200'],
            'voci.*.importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999'],
            'voci.*.autocertificata' => ['nullable', 'boolean'],
            'file' => ['array', 'max:10'],
            'file.*' => ['file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:10240'],
        ], $messaggi + ['voci.required' => 'Scrivi almeno una spesa.'], [
            'voci.*.data' => 'data', 'voci.*.descrizione' => 'descrizione', 'voci.*.importo' => 'importo',
        ]);
    }
}
