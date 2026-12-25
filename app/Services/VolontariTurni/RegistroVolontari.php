<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Iscrizione nel registro dei volontari: dati richiesti e numero progressivo. */
class RegistroVolontari
{
    /** Dall'anagrafica solo i campi lasciati vuoti. */
    public function completa(Request $request, Socio $socio): void
    {
        $request->merge([
            'nome' => $request->input('nome') ?: $socio->nome,
            'cognome' => $request->input('cognome') ?: $socio->cognome,
            'codice_fiscale' => $request->input('codice_fiscale') ?: $socio->codice_fiscale,
            'nato_a' => $request->input('nato_a') ?: $socio->luogo_nascita,
            'nato_il' => $request->input('nato_il') ?: $socio->data_nascita?->toDateString(),
            'residenza' => $request->input('residenza') ?: trim(implode(' ', array_filter([$socio->indirizzo, $socio->cap, $socio->citta, $socio->provincia]))),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function valida(Request $request): array
    {
        $request->merge(['codice_fiscale' => strtoupper((string) preg_replace('/\s+/', '', (string) $request->input('codice_fiscale'))) ?: null]);

        return $request->validate([
            'sezione' => ['required', Rule::in(array_keys(VolontarioRegistro::SEZIONI))],
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'codice_fiscale' => ['nullable', 'string', 'max:16', 'codice_fiscale', 'required_without_all:nato_a,nato_il'],
            'nato_a' => ['nullable', 'string', 'max:150', 'required_without:codice_fiscale'],
            'nato_il' => ['nullable', 'date_format:Y-m-d', 'before:today', 'required_without:codice_fiscale'],
            'residenza' => ['required', 'string', 'max:255'],
            'iniziato_il' => ['required', 'date_format:Y-m-d'],
            'cessato_il' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:iniziato_il'],
        ], ['codice_fiscale.required_without_all' => 'Serve il codice fiscale, o luogo e data di nascita.'], ['iniziato_il' => 'inizio', 'cessato_il' => 'fine']);
    }

    /** @param  array<string, mixed>  $dati */
    public function iscrivi(string $associazioneId, array $dati, ?Socio $socio): VolontarioRegistro
    {
        return DB::transaction(function () use ($associazioneId, $dati, $socio): VolontarioRegistro {
            Associazione::query()->whereKey($associazioneId)->lockForUpdate()->first();
            $numero = 1 + (int) VolontarioRegistro::query()->withoutGlobalScopes()->where('associazione_id', $associazioneId)->max('numero');

            return VolontarioRegistro::create($dati + ['associazione_id' => $associazioneId, 'socio_id' => $socio?->id, 'numero' => $numero]);
        });
    }
}
