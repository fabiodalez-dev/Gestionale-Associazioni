<?php

namespace App\Services\VolontariTurni;

use App\Models\Abilitazione;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Istruttore;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Models\Turno;
use App\Models\Utente;
use App\Notifications\VolontariTurni\AbilitazioneInScadenzaNotification;
use App\Notifications\VolontariTurni\AbilitazioniInScadenzaNotification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as Modelli;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;

/**
 * Chi può fare cosa: requisiti di mansioni e corsi confrontati con le
 * abilitazioni valide, e promemoria delle scadenze.
 */
class Abilitazioni
{
    /** Giorni prima della scadenza in cui parte un promemoria. */
    public const PROMEMORIA = [60, 30];

    /** Come si chiama un controllo riservato per chi non può vederlo. */
    public const RISERVATO = 'un controllo riservato';

    /**
     * Requisiti della mansione che mancano nel giorno del turno.
     *
     * @param  list<string>  $soci
     * @return array<string, list<string>> socio => nomi
     */
    public function perTurno(Turno $turno, array $soci): array
    {
        $requisiti = $turno->mansione?->requisiti()->get();
        if ($requisiti === null || $requisiti->isEmpty() || ! Gate::allows('viewAny', Abilitazione::class)) {
            return [];
        }
        $valide = $this->valide('socio_id', $soci, $turno->data->toDateString());
        $mancano = [];
        foreach ($soci as $socio) {
            $mancano[$socio] = $this->mancanti($requisiti, $valide[$socio] ?? []);
        }

        return array_filter($mancano);
    }

    /**
     * Tra questi soci, chi ha tutto quello che la mansione chiede nel giorno del
     * turno. Per le scelte automatiche: non dice a nessuno che cosa manca.
     *
     * @param  list<string>  $soci
     * @return list<string>
     */
    public function idonei(Turno $turno, array $soci): array
    {
        $requisiti = $turno->mansione?->requisiti()->get()->modelKeys() ?? [];
        if ($requisiti === []) {
            return $soci;
        }
        $valide = $this->valide('socio_id', $soci, $turno->data->toDateString());

        return array_values(array_filter($soci, fn (string $socio): bool => array_diff($requisiti, $valide[$socio] ?? []) === []));
    }

    /** Avviso dopo un'assegnazione, null se non manca niente. */
    public function avviso(Turno $turno, Socio $socio): ?string
    {
        return $this->frase($socio->nome_completo, $this->perTurno($turno, [$socio->id])[$socio->id] ?? []);
    }

    /**
     * Requisiti dei corsi che oggi mancano all'istruttore.
     *
     * @param  Collection<int, Corso>  $corsi
     * @return array<string, list<string>> corso => nomi
     */
    public function perIstruttore(Istruttore $istruttore, Collection $corsi): array
    {
        if (! Gate::allows('viewAny', Abilitazione::class)) {
            return [];
        }
        [$campo, $id] = $istruttore->socio_id !== null ? ['socio_id', $istruttore->socio_id] : ['istruttore_id', $istruttore->id];
        $valide = $this->valide($campo, [$id], $this->oggi()->toDateString())[$id] ?? [];
        $mancano = [];
        foreach (Modelli::make($corsi->all())->load('requisiti') as $corso) {
            $mancano[$corso->id] = $this->mancanti($corso->requisiti, $valide);
        }

        return array_filter($mancano);
    }

    /** @param  list<string>  $mancano */
    public function frase(string $persona, array $mancano): ?string
    {
        return $mancano === [] ? null : $persona.(count($mancano) === 1 ? ': manca ' : ': mancano ').implode(', ', $mancano).'.';
    }

    /**
     * Righe della tabella: volontari, istruttori e chi ha già un'abilitazione.
     * Gli istruttori che non sono soci solo per chi può vederli.
     *
     * @return Collection<int, array{persona: Socio|Istruttore, url: string, valide: array<string, Abilitazione>, mancano: list<string>}>
     */
    public function tabella(): Collection
    {
        // Chi ha solo un controllo riservato non deve comparire a chi non può vederlo
        $registrate = Abilitazione::query()->whereNotNull('socio_id')
            ->when(! Gate::allows('riservate', Abilitazione::class), fn (Builder $q) => $q->whereHas('tipo', fn (Builder $t) => $t->where('riservata', false)));
        $soci = Socio::query()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $a) => $a->where('stato', Socio::STATO_ATTIVO)
                    ->where(fn (Builder $x) => $x->where('volontario_attivo', true)->orWhereIn('id', $registrate->select('socio_id'))))
                // Chi insegna conta anche se non è più socio
                ->orWhereIn('id', Istruttore::query()->attivi()->whereNotNull('socio_id')->select('socio_id')))
            ->with(['mansioni.requisiti', 'istruttori' => fn ($q) => $q->where('attivo', true), 'istruttori.assegnazioni.corso.requisiti'])
            ->get(['id', 'associazione_id', 'nome', 'cognome']);
        $esterni = Gate::allows('viewAny', Istruttore::class)
            ? Istruttore::query()->attivi()->with('assegnazioni.corso.requisiti')
                ->where(fn (Builder $q) => $q->whereNull('socio_id')->orWhereHas('socio', fn (Builder $s) => $s->withoutGlobalScope('sede')->onlyTrashed()))->get()
            : new Modelli;

        $oggi = $this->oggi()->toDateString();
        $perSocio = $this->abilitazioni('socio_id', $soci->modelKeys(), $oggi)->groupBy('socio_id');
        $perEsterno = $this->abilitazioni('istruttore_id', $esterni->modelKeys(), $oggi)
            ->concat($this->abilitazioni('socio_id', $esterni->pluck('socio_id')->filter()->values()->all(), $oggi))
            ->groupBy(fn (Abilitazione $a): string => (string) ($a->istruttore_id ?? $a->socio_id));

        return $soci->toBase()
            ->map(fn (Socio $s): array => $this->riga($s, route('abilitazioni.socio', $s), $perSocio->get($s->id), $s->mansioni->pluck('requisiti')->flatten()->merge($s->istruttori->flatMap($this->deiCorsi(...)))))
            ->concat($esterni->toBase()->map(fn (Istruttore $i): array => $this->riga($i, route('abilitazioni.istruttore', $i), $perEsterno->get($i->socio_id ?? $i->id), $this->deiCorsi($i))))
            ->sortBy(fn (array $r) => mb_strtolower($r['persona']->cognome.' '.$r['persona']->nome))
            ->values();
    }

    /**
     * @param  Collection<int, Abilitazione>|null  $abilitazioni
     * @param  Collection<int, TipoAbilitazione>  $requisiti
     * @return array{persona: Socio|Istruttore, url: string, valide: array<string, Abilitazione>, mancano: list<string>}
     */
    private function riga(Socio|Istruttore $persona, string $url, ?Collection $abilitazioni, Collection $requisiti): array
    {
        // Più rinnovi dello stesso tipo: conta quello che scade per ultimo
        $valide = ($abilitazioni ?? collect())
            ->sortBy(fn (Abilitazione $a) => $a->scade_il?->toDateString() ?? '9999')
            ->keyBy('tipo_id')->all();

        return ['persona' => $persona, 'url' => $url, 'valide' => $valide, 'mancano' => $this->mancanti($requisiti, array_keys($valide))];
    }

    /** @return Collection<int, TipoAbilitazione> */
    private function deiCorsi(Istruttore $istruttore): Collection
    {
        return $istruttore->assegnazioni->pluck('corso')->filter()->toBase()->flatMap(fn (Corso $c) => $c->requisiti);
    }

    /**
     * @param  Collection<int, TipoAbilitazione>  $requisiti
     * @param  list<string>  $valide
     * @return list<string>
     */
    private function mancanti(Collection $requisiti, array $valide): array
    {
        $vede = Gate::allows('riservate', Abilitazione::class);

        return $requisiti->toBase()->unique('id')->whereNotIn('id', $valide)
            ->map(fn (TipoAbilitazione $t) => $t->riservata && ! $vede ? self::RISERVATO : $t->nome)
            ->unique()->sort()->values()->all();
    }

    /**
     * @param  list<string>  $persone
     * @return array<string, list<string>> persona => tipi
     */
    private function valide(string $campo, array $persone, string $giorno): array
    {
        return $this->abilitazioni($campo, $persone, $giorno)->groupBy($campo)
            ->map(fn (Collection $a) => $a->pluck('tipo_id')->unique()->values()->all())->all();
    }

    /**
     * @param  array<int, string>  $persone
     * @return Collection<int, Abilitazione>
     */
    private function abilitazioni(string $campo, array $persone, string $giorno): Collection
    {
        return Abilitazione::query()->whereIn($campo, $persone)
            // Le persone sono già quelle che l'utente vede
            ->withoutGlobalScope('sede')
            ->whereDate('conseguita_il', '<=', $giorno)
            ->where(fn (Builder $q) => $q->whereNull('scade_il')->orWhereDate('scade_il', '>=', $giorno))
            ->get()->toBase();
    }

    /** Promemoria del giorno: alla persona e, in un solo messaggio, alla segreteria. */
    public function promemoria(): int
    {
        $inviati = 0;
        Associazione::query()->where('attiva', true)->each(function (Associazione $associazione) use (&$inviati): void {
            // Un errore in un'associazione non ferma le altre
            try {
                $inviati += $this->promemoriaDi($associazione);
            } catch (\Throwable $e) {
                report($e);
            }
        });

        return $inviati;
    }

    private function promemoriaDi(Associazione $associazione): int
    {
        $oggi = $this->oggi();
        $scadenti = Abilitazione::query()->where('abilitazioni.associazione_id', $associazione->id)
            ->daRinnovare()
            ->whereDate('scade_il', '>=', $oggi->toDateString())
            ->whereDate('scade_il', '<=', $oggi->addDays(max(self::PROMEMORIA))->toDateString())
            ->with(['tipo', 'socio', 'istruttore'])->orderBy('scade_il')->get();

        $righe = [];
        foreach ($scadenti as $abilitazione) {
            $giorni = (int) $oggi->diffInDays($abilitazione->scade_il->toDateString());
            $passo = min(array_filter(self::PROMEMORIA, fn (int $p) => $giorni <= $p));
            // Ogni passo parte una volta sola, anche con due giri insieme
            $preso = Abilitazione::query()->whereKey($abilitazione->id)
                ->where(fn (Builder $q) => $q->whereNull('promemoria')->orWhere('promemoria', '>', $passo))
                ->toBase()->update(['promemoria' => $passo]);
            if ($preso === 0) {
                continue;
            }
            $righe[] = [
                'persona' => (string) $abilitazione->persona()?->nome_completo,
                'tipo' => (string) $abilitazione->tipo?->nome,
                'scade' => $abilitazione->scade_il->format('d/m/Y'),
            ];
            // Un controllo riservato non si nomina in un'email alla persona
            if ($abilitazione->tipo?->riservata === false) {
                try {
                    $this->avvisa($abilitazione, $associazione);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }
        if ($righe !== []) {
            Notification::send(
                Utente::query()->where('associazione_id', $associazione->id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get(),
                new AbilitazioniInScadenzaNotification($associazione, $righe),
            );
        }

        return count($righe);
    }

    private function avvisa(Abilitazione $abilitazione, Associazione $associazione): void
    {
        $persona = $abilitazione->persona();
        if ($persona === null || blank($persona->email)) {
            return;
        }
        $notifica = new AbilitazioneInScadenzaNotification($associazione, $persona->nome, (string) $abilitazione->tipo?->nome, $abilitazione->scade_il->format('d/m/Y'), $persona instanceof Socio ? $persona : null);
        if ($persona instanceof Istruttore) {
            Notification::route('mail', $persona->email)->notify($notifica);
        } elseif ($persona->riceveEmail()) {
            $persona->notify($notifica);
        }
    }

    private function oggi(): CarbonImmutable
    {
        return CarbonImmutable::parse(now('Europe/Rome')->toDateString());
    }
}
