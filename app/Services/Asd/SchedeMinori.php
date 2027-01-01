<?php

namespace App\Services\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\MovimentoIngresso;
use App\Models\SchedaMinore;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Moduli\CodiceFirmaNotification;
use App\Settings\CorsiSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Schede dei minori: le compila e le firma il tutore, chi segue il minore ne
 * vede solo gli avvisi e chi lo può ritirare, la segreteria tutto ma con un
 * permesso apposta. Si cancellano da sole quando non servono più.
 */
class SchedeMinori
{
    /** Dopo un anno la scheda va scritta di nuovo; un mese dopo si cancella. */
    public const MESI_VALIDITA = 12;

    /** Giorni di attesa prima di cancellare, anche dopo la fine dei corsi. */
    public const GIORNI_ATTESA = 30;

    private const MINUTI_CODICE = 10;

    private const TENTATIVI = 5;

    private const CODICI_AL_GIORNO = 5;

    public function attive(?Associazione $associazione): bool
    {
        return $associazione?->corsi() !== null && $associazione->impostazioni(CorsiSettings::class)->schede_minori;
    }

    /** Spenta la funzione, una scheda già scritta si può ancora vedere e cancellare. */
    public function raggiungibile(Socio $socio): bool
    {
        return $this->attive($socio->associazione) || $this->scheda($socio) !== null;
    }

    public function scheda(Socio $socio): ?SchedaMinore
    {
        return SchedaMinore::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)->first();
    }

    public function daRinnovare(SchedaMinore $scheda): bool
    {
        return $scheda->aggiornata_il === null || $scheda->aggiornata_il->lt(now()->subMonths(self::MESI_VALIDITA));
    }

    /**
     * Salva quello che ha scritto il tutore. Ogni modifica va firmata di nuovo.
     *
     * @param  array<string, mixed>  $dati
     *
     * @throws ValidationException
     */
    public function salva(Socio $socio, Account $tutore, array $dati): SchedaMinore
    {
        // Senza un codice nuovo la modifica resterebbe senza firma: si ferma prima di salvare
        $gia = $this->scheda($socio);
        if ($gia !== null) {
            $this->controllaCodici($gia);
        }
        $pieni = fn (string $campo): array => array_values(array_filter((array) ($dati[$campo] ?? []), fn ($riga): bool => is_array($riga) && filled($riga['nome'] ?? null)));

        $scheda = SchedaMinore::query()->withoutGlobalScopes()->updateOrCreate(['associazione_id' => $socio->associazione_id, 'socio_id' => $socio->id], [
            'dati' => [
                'avvisi' => $dati['avvisi'] ?? null,
                'note' => $dati['note'] ?? null,
                'contatti' => $pieni('contatti'),
                'autorizzati' => $pieni('autorizzati'),
                'uscita_autonoma' => (bool) ($dati['uscita_autonoma'] ?? false),
            ],
            'aggiornata_il' => now(),
            'compilata_da' => $tutore->nome_completo,
            'consenso_il' => now(),
            'firmata_il' => null,
            'firmata_da' => null,
            'firma_ip' => null,
        ]);
        // Un codice chiesto per la versione di prima non firma questa
        Cache::forget($this->chiave($scheda));

        return $scheda;
    }

    /** @throws ValidationException */
    public function mandaCodice(SchedaMinore $scheda, Account $tutore): void
    {
        $this->controllaCodici($scheda);
        $chiave = $this->chiave($scheda);
        RateLimiter::hit("$chiave:codici", 86400);
        RateLimiter::clear("$chiave:tentativi");
        $codice = sprintf('%06d', random_int(0, 999999));
        Cache::put($chiave, Hash::make($codice), now()->addMinutes(self::MINUTI_CODICE));
        Notification::route('mail', $tutore->email)->notify(new CodiceFirmaNotification($scheda, $codice));
    }

    /** @throws ValidationException */
    private function controllaCodici(SchedaMinore $scheda): void
    {
        if (RateLimiter::tooManyAttempts($this->chiave($scheda).':codici', self::CODICI_AL_GIORNO)) {
            throw ValidationException::withMessages(['codice' => 'Hai già chiesto troppi codici oggi: la scheda resta com\'era. Riprova domani.']);
        }
    }

    /** @throws ValidationException */
    public function firma(SchedaMinore $scheda, Account $tutore, string $codice, Request $request): void
    {
        $chiave = $this->chiave($scheda);
        $atteso = Cache::get($chiave);
        if (! is_string($atteso) || RateLimiter::tooManyAttempts("$chiave:tentativi", self::TENTATIVI)) {
            throw ValidationException::withMessages(['codice' => 'Codice scaduto: chiedine un altro.']);
        }
        RateLimiter::hit("$chiave:tentativi", self::MINUTI_CODICE * 60);
        if (! Hash::check($codice, $atteso)) {
            throw ValidationException::withMessages(['codice' => 'Codice sbagliato.']);
        }
        Cache::forget($chiave);
        $scheda->update(['firmata_il' => now(), 'firmata_da' => $tutore->nome_completo, 'firma_ip' => $request->ip()]);
    }

    /** Il tutore ritira il consenso, o la scheda non serve più. */
    public function elimina(Socio $socio): void
    {
        $this->scheda($socio)?->delete();
    }

    /**
     * Chi può portare via il minore: valore del modulo => nome. Le
     * autorizzazioni valgono solo se il tutore ha firmato la scheda.
     *
     * @return array<string, string>
     */
    public function ritiro(Socio $socio, ?SchedaMinore $scheda): array
    {
        $chi = filled($socio->tutore_nome) ? ['tutore' => $socio->tutore_nome] : [];
        $firmata = $scheda?->firmata_il === null ? [] : $scheda->dati;
        foreach ($firmata['autorizzati'] ?? [] as $i => $persona) {
            $chi["autorizzato-$i"] = $persona['nome'];
        }
        if ($firmata['uscita_autonoma'] ?? false) {
            $chi['autonoma'] = 'Esce da solo';
        }

        return $chi + ['altro' => 'Altra persona'];
    }

    /**
     * Registra entrata o uscita di oggi. All'uscita si dice sempre con chi.
     *
     * @throws ValidationException
     */
    public function registra(Request $request, Socio $socio, string $operatore, ?Evento $lezione = null): MovimentoIngresso
    {
        $ritiro = $this->ritiro($socio, $this->scheda($socio));
        $dati = $request->validate([
            'tipo' => ['required', Rule::in([MovimentoIngresso::ENTRATA, MovimentoIngresso::USCITA])],
            'chi' => ['nullable', 'required_if:tipo,'.MovimentoIngresso::USCITA, Rule::in(array_keys($ritiro))],
            'nome' => ['nullable', 'required_if:chi,altro', 'string', 'max:150'],
        ], attributes: ['chi' => 'chi ritira', 'nome' => 'nome di chi ritira']);
        $uscita = $dati['tipo'] === MovimentoIngresso::USCITA;

        return DB::transaction(function () use ($socio, $dati, $uscita, $ritiro, $operatore, $lezione): MovimentoIngresso {
            Socio::query()->withoutGlobalScopes()->whereKey($socio->id)->lockForUpdate()->first();
            $dentro = $this->movimenti($socio)->where('registrato_il', '>=', OraItaliana::mezzanotte())->first()?->tipo === MovimentoIngresso::ENTRATA;
            if ($dentro !== $uscita) {
                throw ValidationException::withMessages(['tipo' => $uscita ? 'Oggi non risulta entrato, o è già uscito.' : 'Risulta già entrato.']);
            }

            return MovimentoIngresso::query()->create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'evento_id' => $lezione?->id,
                'tipo' => $dati['tipo'],
                'registrato_il' => now(),
                'con_chi' => ! $uscita ? null : ($dati['chi'] === 'altro' ? $dati['nome'].' (non in elenco)' : $ritiro[$dati['chi']]),
                'operatore' => $operatore,
            ]);
        });
    }

    /**
     * Entrate e uscite, le più recenti per prime; $quante null per averle tutte.
     *
     * @return Collection<int, MovimentoIngresso>
     */
    public function movimenti(Socio $socio, ?int $quante = 40): Collection
    {
        return MovimentoIngresso::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)
            ->orderByDesc('registrato_il')->orderByDesc('id')->when($quante !== null, fn (Builder $q) => $q->limit((int) $quante))->get();
    }

    /** Nel registro degli accessi resta chi ha aperto la scheda, una volta al giorno. */
    public function annotaAccesso(Socio $socio, Socio|Utente|Account $chi): void
    {
        if (cache()->add("scheda-minore:{$socio->id}:letta:{$chi->id}", true, OraItaliana::mezzanotte()->addDay())) {
            activity('accessi')->causedBy($chi)->performedOn($socio)->event('consultato')->log('Scheda riservata del minore aperta');
        }
    }

    /**
     * Cancella le schede che non servono più: vecchie di oltre un anno, di chi
     * è diventato maggiorenne o non è più socio, di chi ha finito i corsi. Le
     * entrate e le uscite restano un anno.
     */
    public function cancellaVecchie(): int
    {
        $attesa = now()->subDays(self::GIORNI_ATTESA);
        $corsi = fn () => IscrizioneCorso::query()->withoutGlobalScopes()->select('socio_id');
        $inCorso = $corsi()->where('stato', '!=', IscrizioneCorso::STATO_RITIRATA)
            ->whereIn('corso_id', Corso::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('stato', '!=', Corso::STATO_ARCHIVIATO)
                ->where(fn (Builder $q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', $attesa->toDateString()))->select('id'));
        // Chi viene con un carnet, anche senza iscrizione
        $conCarnet = Carnet::query()->withoutGlobalScopes()->where('stato', Carnet::STATO_ATTIVO)
            ->where(fn (Builder $q) => $q->whereNull('data_scadenza')->orWhereDate('data_scadenza', '>=', $attesa->toDateString()))->select('socio_id');
        $minoriSoci = Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->whereNotIn('stato', Socio::STATI_FUORI)
            ->whereDate('data_nascita', '>', OraItaliana::giorno()->subYearsNoOverflow(18)->toDateString())->select('id');

        $tolte = SchedaMinore::query()->withoutGlobalScopes()->where(fn (Builder $q) => $q
            ->where('aggiornata_il', '<', $attesa->copy()->subMonths(self::MESI_VALIDITA))
            ->orWhereNotIn('socio_id', $minoriSoci)
            ->orWhere(fn (Builder $w) => $w->where('aggiornata_il', '<', $attesa)->whereIn('socio_id', $corsi())->whereNotIn('socio_id', $inCorso)->whereNotIn('socio_id', $conCarnet)))
            ->delete();
        MovimentoIngresso::query()->withoutGlobalScopes()->where('registrato_il', '<', now()->subMonths(self::MESI_VALIDITA))->delete();

        return $tolte;
    }

    private function chiave(SchedaMinore $scheda): string
    {
        return "scheda-minore:{$scheda->id}";
    }
}
