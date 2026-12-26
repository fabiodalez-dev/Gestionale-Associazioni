<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\VolontarioRegistro;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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

    /**
     * La scheda a cui legare un'iscrizione già scritta: chi era nel registro
     * prima di avere una scheda, o un collegamento sbagliato. Vuoto = nessuna.
     */
    public function socioDa(string $numeroSocio, VolontarioRegistro $volontario, ?string $codiceFiscale): ?string
    {
        // Anche nel cestino: chi salva senza toccare il numero non deve perdere il collegamento
        if ($numeroSocio === (string) $volontario->socio()->withoutGlobalScopes()->value('numero_socio')) {
            return $volontario->socio_id;
        }
        if ($numeroSocio === '') {
            return null;
        }
        $socio = Socio::query()->where('numero_socio', $numeroSocio)->first();
        $errore = match (true) {
            $socio === null => 'Nessun socio con questo numero.',
            $codiceFiscale !== null && filled($socio->codice_fiscale) && strtoupper((string) $socio->codice_fiscale) !== $codiceFiscale => 'Il codice fiscale di questo socio è diverso: controlla il numero.',
            default => null,
        };
        if ($errore !== null) {
            throw ValidationException::withMessages(['numero_socio' => $errore]);
        }

        return $socio->id;
    }

    /**
     * Un socio ha una sola iscrizione attiva: due conterebbero due volte per
     * l'assicurazione. Una che era già attiva con la stessa scheda si può
     * comunque correggere: può venire dall'unione di due schede.
     */
    public function unaSolaAttiva(?string $socioId, ?string $cessatoIl, ?VolontarioRegistro $volontario = null): void
    {
        $attiva = fn (?string $fine): bool => $fine === null || $fine > today()->toDateString();
        if ($socioId === null || ! $attiva($cessatoIl)
            || ($volontario !== null && $volontario->socio_id === $socioId && $attiva($volontario->cessato_il?->toDateString()))) {
            return;
        }
        $altra = VolontarioRegistro::query()->attivi()->where('socio_id', $socioId)->when($volontario !== null, fn ($q) => $q->whereKeyNot($volontario?->id))->first();
        if ($altra !== null) {
            throw ValidationException::withMessages(['numero_socio' => "Questo socio è già nel registro con il n. {$altra->numero}."]);
        }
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
