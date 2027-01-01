<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\PolizzaVolontari;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\VolontarioRegistro;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Registro dei volontari: iscrizione, numero progressivo e confronto con i
 * turni e con chi esce dall'associazione (#381). Nessuna riga nasce da sola:
 * l'iscrizione va comunicata alla compagnia.
 */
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
            'nato_il' => ['nullable', 'date_format:Y-m-d', 'before:'.OraItaliana::oggi()->toDateString(), 'required_without:codice_fiscale'],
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
        $attiva = fn (?string $fine): bool => $fine === null || $fine > OraItaliana::oggi()->toDateString();
        if ($socioId === null || ! $attiva($cessatoIl)
            || ($volontario !== null && $volontario->socio_id === $socioId && $attiva($volontario->cessato_il?->toDateString()))) {
            return;
        }
        $altra = VolontarioRegistro::query()->attivi()->where('socio_id', $socioId)->when($volontario !== null, fn ($q) => $q->whereKeyNot($volontario?->id))->first();
        if ($altra !== null) {
            throw ValidationException::withMessages(['numero_socio' => "Questo socio è già nel registro con il n. {$altra->numero}."]);
        }
    }

    /**
     * Le righe ancora aperte di un socio: anche quelle scritte senza la scheda,
     * se il codice fiscale è il suo.
     *
     * @return Builder<VolontarioRegistro>
     */
    public function aperte(Socio $socio): Builder
    {
        return VolontarioRegistro::query()->attivi()->where(fn (Builder $q) => $q->where('socio_id', $socio->id)
            ->when(filled($socio->codice_fiscale), fn (Builder $c) => $c->orWhere(fn (Builder $s) => $s->whereNull('socio_id')->where('codice_fiscale', strtoupper((string) $socio->codice_fiscale)))));
    }

    /**
     * Quali di questi soci hanno una riga aperta, con una sola lettura del registro.
     *
     * @param  Collection<int, Socio>  $soci
     * @return list<string>
     */
    public function conRigaAperta(Collection $soci): array
    {
        $righe = VolontarioRegistro::query()->attivi()->get(['socio_id', 'codice_fiscale']);
        $schede = $righe->pluck('socio_id')->filter()->flip();
        $codici = $righe->whereNull('socio_id')->pluck('codice_fiscale')->filter()->flip();

        return array_values($soci->filter(fn (Socio $s): bool => $schede->has($s->id) || $codici->has(strtoupper((string) $s->codice_fiscale)))->pluck('id')->all());
    }

    /** Fine attività alla data dell'uscita, mai prima dell'inizio; una fine già più vicina resta. */
    public function chiudi(Socio $socio, string $data): int
    {
        $righe = $this->aperte($socio)->get();
        foreach ($righe as $riga) {
            $fine = max($data, $riga->iniziato_il->toDateString());
            if ($riga->cessato_il === null || $riga->cessato_il->toDateString() > $fine) {
                $riga->update(['cessato_il' => $fine]);
            }
        }

        return $righe->count();
    }

    /**
     * Chi tra questi soci, il giorno del turno, non è nel registro. Solo se
     * l'associazione lo usa e solo per chi può vederlo. Dice quello che risulta
     * nel registro: se la polizza vale lo sa la compagnia.
     *
     * @param  list<string>  $soci
     * @return array<string, string> socio => avviso
     */
    public function perTurno(Turno $turno, array $soci): array
    {
        if ($soci === [] || ! Gate::allows('viewAny', VolontarioRegistro::class)
            || (! VolontarioRegistro::query()->exists() && ! PolizzaVolontari::query()->exists())) {
            return [];
        }

        return $this->scoperti($turno, $soci);
    }

    /**
     * Chi, il giorno del turno, non è ancora coperto. Senza guardare i permessi: serve a
     * decidere se confermare, non va mostrato a chi non legge il registro.
     *
     * @param  list<string>  $soci
     * @return array<string, string> socio => perché
     */
    private function scoperti(Turno $turno, array $soci): array
    {
        $giorno = $turno->data->toDateString();
        $schede = Socio::query()->withoutGlobalScopes()->where('associazione_id', $turno->associazione_id)->whereKey($soci)->get(['id', 'codice_fiscale']);
        $codici = $schede->pluck('codice_fiscale')->filter()->map(fn ($c): string => strtoupper((string) $c))->values()->all();
        $righe = VolontarioRegistro::query()->withoutGlobalScopes()->where('associazione_id', $turno->associazione_id)
            ->where(fn (Builder $q) => $q->whereIn('socio_id', $soci)->orWhere(fn (Builder $s) => $s->whereNull('socio_id')->whereIn('codice_fiscale', $codici)))
            ->whereDate('iniziato_il', '<=', $giorno)
            ->where(fn (Builder $q) => $q->whereNull('cessato_il')->orWhereDate('cessato_il', '>', $giorno))
            ->get(['id', 'socio_id', 'codice_fiscale', 'iniziato_il']);

        $avvisi = [];
        foreach ($schede as $socio) {
            $sue = $righe->filter(fn (VolontarioRegistro $r): bool => $r->socio_id === $socio->id
                || ($r->socio_id === null && filled($socio->codice_fiscale) && $r->codice_fiscale === strtoupper((string) $socio->codice_fiscale)));
            if ($sue->isEmpty()) {
                $avvisi[$socio->id] = 'Non iscritto nel registro dei volontari';
            } elseif ($sue->every(fn (VolontarioRegistro $r): bool => $r->iniziato_il->toDateString() === $giorno)) {
                $avvisi[$socio->id] = 'Iscritto nel registro dei volontari solo dal giorno del turno';
            }
        }

        return $avvisi;
    }

    /**
     * Il turno chiede l'iscrizione nel registro e a questo socio manca? L'assicurazione
     * decorre dalle 24 del giorno dell'iscrizione: chi si iscrive quel giorno non basta.
     */
    public function daVerificarePrima(Turno $turno, string $socioId): bool
    {
        return $turno->richiede_registro_volontari && $this->scoperti($turno, [$socioId]) !== [];
    }

    /** Avviso dopo un'assegnazione, null se non c'è niente da dire. */
    public function avviso(Turno $turno, Socio $socio): ?string
    {
        $avviso = $this->perTurno($turno, [$socio->id])[$socio->id] ?? null;

        return $avviso === null ? null : $socio->nome_completo.': '.lcfirst($avviso).'.';
    }

    /**
     * Soci volontari attivi che non sono nel registro. Con «riga» quando ce n'è
     * una con lo stesso codice fiscale e senza scheda: va collegata, non rifatta.
     *
     * @return Collection<int, array{socio: Socio, riga: VolontarioRegistro|null}>
     */
    public function daIscrivere(): Collection
    {
        $soci = Socio::query()->where('stato', Socio::STATO_ATTIVO)->where('volontario_attivo', true)
            ->whereNotIn('id', VolontarioRegistro::query()->attivi()->whereNotNull('socio_id')->select('socio_id'))
            ->orderBy('cognome')->orderBy('nome')->get(['id', 'nome', 'cognome', 'numero_socio', 'codice_fiscale']);
        $senzaScheda = VolontarioRegistro::query()->attivi()->whereNull('socio_id')->whereNotNull('codice_fiscale')->get()->keyBy('codice_fiscale');

        return $soci->toBase()->map(fn (Socio $s): array => ['socio' => $s, 'riga' => $senzaScheda->get(strtoupper((string) $s->codice_fiscale))]);
    }

    /**
     * Righe senza una fine di chi non è più socio, o ha la scheda nel cestino:
     * può essere rimasto volontario, quindi si controlla e basta. Le righe scritte
     * senza la scheda si riconoscono dal codice fiscale, se nessun socio attuale
     * ha lo stesso (una scheda doppia unita resta nel cestino).
     *
     * @return Collection<int, VolontarioRegistro>
     */
    public function daVerificare(): Collection
    {
        $codici = VolontarioRegistro::query()->whereNull('cessato_il')->whereNull('socio_id')->whereNotNull('codice_fiscale')->pluck('codice_fiscale');
        $usciti = $codici->isEmpty() ? collect() : Socio::query()->withTrashed()->withoutGlobalScope('sede')->whereIn(DB::raw('upper(codice_fiscale)'), $codici)
            ->get(['id', 'stato', 'codice_fiscale', 'deleted_at'])->groupBy(fn (Socio $s): string => strtoupper((string) $s->codice_fiscale))
            ->filter(fn (Collection $soci): bool => $soci->every(fn (Socio $s): bool => $s->trashed() || in_array($s->stato, Socio::STATI_FUORI, true)))->keys();

        return VolontarioRegistro::query()->whereNull('cessato_il')
            ->where(fn (Builder $r) => $r
                ->whereHas('socio', fn (Builder $q) => $q->withoutGlobalScopes()->where(fn (Builder $s) => $s->whereIn('stato', Socio::STATI_FUORI)->orWhereNotNull('soci.deleted_at')))
                ->orWhere(fn (Builder $q) => $q->whereNull('socio_id')->whereIn('codice_fiscale', $usciti)))
            ->orderBy('numero')->get()->toBase();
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
