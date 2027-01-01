<?php

namespace App\Http\Controllers\Concerns;

use App\Http\Controllers\AllegatiController;
use App\Rules\Iban;
use App\Support\OraItaliana;
use Illuminate\Http\Request;

/** Spese di un rimborso: stesse regole dall'area soci e dalla segreteria. */
trait ValidaRimborsoSpese
{
    /**
     * Le righe a chilometri arrivano a parte e tornano fra le voci, senza importo.
     *
     * @param  array<string, list<mixed>>  $regole
     * @param  array<string, string>  $messaggi
     * @return array<string, mixed>
     */
    protected function validaSpese(Request $request, array $regole, array $messaggi = []): array
    {
        // Le righe lasciate vuote nel modulo non contano
        $piene = fn (string $campo, string $numero): array => array_values(array_filter((array) $request->input($campo), fn ($v) => is_array($v) && (filled($v['descrizione'] ?? null) || filled($v[$numero] ?? null))));
        $request->merge(['voci' => $piene('voci', 'importo'), 'viaggi' => $piene('viaggi', 'km')]);

        $dati = $request->validate($regole + self::regoleConto() + [
            'descrizione' => ['required', 'string', 'max:200'],
            'voci' => ['required_without:viaggi', 'array', 'max:30'],
            'voci.*.data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'voci.*.descrizione' => ['required', 'string', 'max:200'],
            'voci.*.importo' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999'],
            'voci.*.autocertificata' => ['nullable', 'boolean'],
            'viaggi' => ['array', 'max:30'],
            'viaggi.*.data' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'viaggi.*.descrizione' => ['required', 'string', 'max:200'],
            'viaggi.*.km' => ['required', 'numeric', 'decimal:0,1', 'gt:0', 'max:9999'],
            'viaggi.*.veicolo' => ['nullable', 'string', 'max:80'],
            'viaggi.*.autocertificata' => ['nullable', 'boolean'],
            'file' => ['array', 'max:10'],
            'file.*' => ['file', 'mimes:'.AllegatiController::ESTENSIONI, 'max:10240'],
        ], $messaggi + ['voci.required_without' => 'Scrivi almeno una spesa.'], [
            'voci.*.data' => 'data', 'voci.*.descrizione' => 'descrizione', 'voci.*.importo' => 'importo',
            'viaggi.*.data' => 'data', 'viaggi.*.descrizione' => 'tratta', 'viaggi.*.km' => 'chilometri', 'viaggi.*.veicolo' => 'veicolo',
        ]);
        $dati['voci'] = [...array_values($dati['voci'] ?? []), ...array_values($dati['viaggi'] ?? [])];

        return $dati;
    }

    /** @return array<string, list<mixed>> */
    protected static function regoleConto(): array
    {
        return ['iban' => ['nullable', 'string', 'max:42', new Iban], 'intestatario_conto' => ['nullable', 'string', 'max:70']];
    }

    /**
     * L'intestatario senza IBAN non serve a niente e non si tiene.
     *
     * @param  array<string, mixed>  $dati
     * @return array{iban: string|null, intestatario_conto: string|null}
     */
    protected static function conto(array $dati): array
    {
        $iban = Iban::pulito($dati['iban'] ?? null);

        return ['iban' => $iban, 'intestatario_conto' => $iban === null ? null : ($dati['intestatario_conto'] ?? null)];
    }
}
