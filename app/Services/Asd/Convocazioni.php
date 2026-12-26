<?php

namespace App\Services\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\TesseramentoSportivo;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Asd\ConvocazioneNotification;
use App\Services\RegistroAttivita\Annota;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Tessere\AnnoSociale;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Squadre e convocazioni. Convoca la segreteria dal gestionale o lo staff
 * della squadra dall'area soci; risponde l'atleta, o il tutore se è minorenne.
 */
class Convocazioni
{
    /** I promemoria partono da questi giorni prima del termine per rispondere. */
    private const GIORNI_PROMEMORIA = 2;

    /** Per quanto lo staff vede dall'area soci le gare passate. */
    private const GIORNI_PASSATE = 90;

    public function __construct(private readonly CertificatiMedici $certificati) {}

    /** L'ora italiana, da confrontare con gli orari scritti senza fuso. */
    public function adesso(): CarbonImmutable
    {
        return OraItaliana::adesso();
    }

    /**
     * Squadre che il socio segue come staff.
     *
     * @return Collection<int, Squadra>
     */
    public function seguite(Socio $socio): Collection
    {
        if (! $socio->isAttivo() || ! ($socio->associazione?->asd()->attiva ?? false)) {
            return new Collection;
        }

        return Squadra::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('attiva', true)
            ->whereIn('id', SquadraMembro::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->whereIn('ruolo', SquadraMembro::STAFF)->select('squadra_id'))
            ->orderBy('nome')->get();
    }

    /**
     * Membri della squadra ancora soci, atleti e staff.
     *
     * @return Collection<int, SquadraMembro>
     */
    public function membri(Squadra $squadra): Collection
    {
        return $squadra->membri()->whereHas('socio', fn (Builder $q) => $q->whereNotIn('stato', Socio::STATI_FUORI))
            ->with('socio.associazione')->get()
            ->sortBy(fn (SquadraMembro $m) => [array_search($m->ruolo, array_keys(SquadraMembro::RUOLI), true), mb_strtolower($m->socio->cognome.' '.$m->socio->nome)])
            ->values();
    }

    /**
     * Gare della squadra per lo staff in area soci: le prossime e quelle recenti.
     *
     * @return Collection<int, Convocazione>
     */
    public function recenti(Squadra $squadra): Collection
    {
        return $squadra->convocazioni()->where('inizio', '>=', $this->adesso()->subDays(self::GIORNI_PASSATE))
            ->withCount($this->conteggi())->orderByDesc('inizio')->get();
    }

    public function visibileAlloStaff(Convocazione $convocazione): bool
    {
        return $convocazione->inizio->gte($this->adesso()->subDays(self::GIORNI_PASSATE));
    }

    /**
     * Atleti convocabili con i loro avvisi, al giorno della gara se c'è.
     *
     * @return array{atleti: Collection<int, SquadraMembro>, avvisi: array<string, list<string>>}
     */
    public function atleti(Squadra $squadra, ?Convocazione $gara = null): array
    {
        $atleti = $this->membri($squadra)->where('ruolo', SquadraMembro::ATLETA)->values();

        return ['atleti' => $atleti, 'avvisi' => $atleti->mapWithKeys(fn (SquadraMembro $m): array => [$m->socio_id => $this->avvisi($m->socio, $gara?->inizio->toImmutable())])->all()];
    }

    /**
     * Dati della pagina di una gara, uguali nel gestionale e in area soci.
     *
     * @return array<string, mixed>
     */
    public function pagina(Convocazione $convocazione): array
    {
        $squadra = $this->squadra($convocazione);
        $convocati = $convocazione->convocati()->conSocioPresente()->with('socio.associazione')->get()
            ->sortBy(fn (Convocato $c): string => mb_strtolower($c->socio->cognome.' '.$c->socio->nome))->values();
        $atleti = $this->atleti($squadra, $convocazione);
        // Chi non è più un atleta della squadra non finisce nella distinta
        foreach ($this->chiusa($convocazione) ? [] : $convocati->whereNotIn('socio_id', $atleti['atleti']->pluck('socio_id')) as $convocato) {
            $atleti['avvisi'][$convocato->socio_id] = [$convocato->socio->isFuori() ? 'Non è più socio' : 'Non è più tra gli atleti'];
        }

        return [
            'convocazione' => $convocazione,
            'squadra' => $squadra,
            'convocati' => $convocati,
            'chiusa' => $this->chiusa($convocazione),
            'iniziata' => $convocazione->inizio->lte($this->adesso()),
        ] + $atleti;
    }

    /**
     * Conta tutti i convocati, anche fuori dal perimetro di sede di chi guarda.
     *
     * @return array<string, \Closure>
     */
    public function conteggi(): array
    {
        return [
            'convocati as convocati_count' => fn (Builder $q) => $this->diTutteLeSedi($q),
            'convocati as presenti_count' => fn (Builder $q) => $this->diTutteLeSedi($q)->where('stato', Convocato::PRESENTE),
            'convocati as in_attesa_count' => fn (Builder $q) => $this->diTutteLeSedi($q)->where('stato', Convocato::IN_ATTESA),
        ];
    }

    /**
     * Quello che chi convoca deve sapere, al giorno della gara. Del certificato
     * solo lo stato, e nel gestionale solo a chi vede i documenti dei soci.
     *
     * @return list<string>
     */
    public function avvisi(Socio $socio, ?CarbonImmutable $giorno = null): array
    {
        $giorno ??= $this->adesso();
        $asd = $socio->associazione?->asd();
        if ($asd === null) {
            return [];
        }
        $data = Carbon::instance($giorno);
        $avvisi = [! $this->vedeCertificati() ? null : match ($this->certificati->valuta($socio, $this->certificati->documentoCorrente($socio, $data), $asd, $data)) {
            CertificatiMedici::STATO_SCADUTO => 'Certificato scaduto',
            CertificatiMedici::STATO_MANCANTE => 'Certificato mancante',
            CertificatiMedici::STATO_DA_VERIFICARE => 'Certificato da verificare',
            default => null,
        }];
        if ($this->tesseramento($socio, $giorno) === null) {
            $avvisi[] = 'Senza tesseramento sportivo';
        }

        return array_values(array_filter($avvisi));
    }

    /** In area soci lo staff vede lo stato; nel gestionale segue il permesso dei documenti. */
    private function vedeCertificati(): bool
    {
        $utente = auth()->user();

        return ! $utente instanceof Utente || $utente->can('viewAny', DocumentoSocio::class);
    }

    /** Tesseramento valido quel giorno. Senza scadenza vale per la sua stagione. */
    public function tesseramento(Socio $socio, CarbonImmutable $giorno): ?TesseramentoSportivo
    {
        return TesseramentoSportivo::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)
            ->where(fn (Builder $q) => $q->whereNull('data_inizio')->orWhereDate('data_inizio', '<=', $giorno->toDateString()))
            ->where(fn (Builder $q) => $q->whereDate('data_scadenza', '>=', $giorno->toDateString())
                ->orWhere(fn (Builder $w) => $w->whereNull('data_scadenza')->where('stagione', AnnoSociale::delSocio($socio)->corrente($giorno))))
            ->orderByDesc('stagione')->first();
    }

    /** @throws ValidationException */
    public function convoca(Request $request, Squadra $squadra, string $chi): Convocazione
    {
        $dati = $this->valida($request);
        $atleti = $this->membri($squadra)->where('ruolo', SquadraMembro::ATLETA)->pluck('socio_id')->all();
        $scelti = $request->validate([
            'soci' => ['required', 'array', 'max:200'],
            'soci.*' => ['uuid', 'distinct', Rule::in($atleti)],
        ], ['soci.required' => 'Scegli almeno un atleta.'])['soci'];

        return DB::transaction(function () use ($squadra, $dati, $scelti, $chi): Convocazione {
            $convocazione = Convocazione::query()->create($dati + ['associazione_id' => $squadra->associazione_id, 'squadra_id' => $squadra->id, 'creata_da' => $chi]);
            Annota::invio($convocazione, 'Convocazione: '.$convocazione->titolo, $this->aggiungi($convocazione, $scelti));

            return $convocazione;
        });
    }

    /**
     * Cambia la gara e aggiunge convocati. Chi ha già risposto deve rispondere
     * di nuovo se cambiano giorno, ora o luogo.
     *
     * @throws ValidationException
     */
    public function aggiorna(Request $request, Convocazione $convocazione): void
    {
        $this->ancoraAperta($convocazione);
        $dati = $this->valida($request);
        $atleti = $this->membri($this->squadra($convocazione))->where('ruolo', SquadraMembro::ATLETA)->pluck('socio_id')->all();
        $scelti = $request->validate(['soci' => ['nullable', 'array', 'max:200'], 'soci.*' => ['uuid', 'distinct', Rule::in($atleti)]])['soci'] ?? [];

        DB::transaction(function () use ($convocazione, $dati, $scelti): void {
            $convocazione->fill($dati);
            $spostata = $convocazione->isDirty(['ritrovo', 'inizio', 'luogo']);
            $convocazione->save();
            $gia = $this->tutti($convocazione)->get();
            if ($spostata) {
                $this->tutti($convocazione)->update(['stato' => Convocato::IN_ATTESA, 'motivo' => null, 'risposto_da' => null, 'risposto_il' => null, 'promemoria_il' => null]);
                Annota::invio($convocazione, 'Convocazione cambiata: '.$convocazione->titolo, $gia->filter(fn (Convocato $c): bool => $this->avvisa($c, ConvocazioneNotification::CAMBIATA))->count());
            }
            Annota::invio($convocazione, 'Convocazione: '.$convocazione->titolo, $this->aggiungi($convocazione, array_values(array_diff($scelti, $gia->pluck('socio_id')->all()))));
        });
    }

    /** @throws ValidationException */
    public function annulla(Convocazione $convocazione): void
    {
        DB::transaction(function () use ($convocazione): void {
            $bloccata = Convocazione::query()->withoutGlobalScopes()->whereKey($convocazione->id)->lockForUpdate()->firstOrFail();
            $this->ancoraAperta($bloccata);
            $bloccata->update(['annullata' => true]);
            Annota::invio($bloccata, 'Convocazione annullata: '.$bloccata->titolo, $this->tutti($bloccata)->where('stato', '!=', Convocato::ASSENTE)->get()
                ->filter(fn (Convocato $c): bool => $this->avvisa($c, ConvocazioneNotification::ANNULLATA))->count());
        });
    }

    /** @throws ValidationException */
    public function risultato(Request $request, Convocazione $convocazione): void
    {
        $dati = $request->validate(['risultato' => ['nullable', 'string', 'max:150']]);
        if ($convocazione->annullata || $convocazione->inizio->gt($this->adesso())) {
            throw ValidationException::withMessages(['risultato' => 'Il risultato si scrive dopo l\'inizio della gara.']);
        }
        $convocazione->update($dati);
    }

    /** Il minorenne con un tutore attivo non risponde da solo. */
    public function puoRispondere(Socio $socio): bool
    {
        return ! $socio->isMinorenne() || ! Tutela::haTutoreAttivo((string) $socio->associazione_id, $socio->id);
    }

    /**
     * Risposta, che si può cambiare fino all'inizio.
     *
     * @throws ValidationException
     */
    public function rispondi(Request $request, Convocato $convocato, string $chi): void
    {
        $dati = $request->validate([
            'stato' => ['required', Rule::in([Convocato::PRESENTE, Convocato::ASSENTE])],
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($convocato, $dati, $chi): void {
            $gara = Convocazione::query()->withoutGlobalScopes()->whereKey($convocato->convocazione_id)->lockForUpdate()->firstOrFail();
            $this->ancoraAperta($gara);
            Convocato::query()->withoutGlobalScopes()->whereKey($convocato->id)->lockForUpdate()->firstOrFail()->update([
                'stato' => $dati['stato'],
                'motivo' => $dati['stato'] === Convocato::ASSENTE ? ($dati['motivo'] ?? null) : null,
                'risposto_da' => $chi,
                'risposto_il' => now(),
            ]);
        });
    }

    /**
     * Convocazioni da mostrare all'atleta: le prossime e quelle di due settimane fa.
     *
     * @return Collection<int, Convocato>
     */
    public function delSocio(Socio $socio): Collection
    {
        if (! ($socio->associazione?->asd()->attiva ?? false)) {
            return new Collection;
        }

        return Convocato::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)
            ->whereHas('convocazione', fn (Builder $q) => $q->withoutGlobalScopes()->where('inizio', '>=', $this->adesso()->subDays(14)))
            ->with(['convocazione' => fn ($q) => $q->withoutGlobalScopes(), 'convocazione.squadra' => fn ($q) => $q->withoutGlobalScopes()])
            ->get()->sortByDesc(fn (Convocato $c) => $c->convocazione->inizio)->values();
    }

    /**
     * Il socio è in una squadra o ha una convocazione da vedere.
     *
     * @api usato nel menu dell'area soci
     */
    public function riguarda(Socio $socio): bool
    {
        return ($socio->associazione?->asd()->attiva ?? false)
            && (SquadraMembro::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->exists() || $this->delSocio($socio)->isNotEmpty());
    }

    /** Chi esce dalla squadra esce anche dalle gare che devono ancora venire. */
    public function togli(SquadraMembro $membro): void
    {
        DB::transaction(function () use ($membro): void {
            Convocato::query()->withoutGlobalScopes()->where('socio_id', $membro->socio_id)
                ->whereIn('convocazione_id', Convocazione::query()->withoutGlobalScopes()->where('squadra_id', $membro->squadra_id)->where('inizio', '>', $this->adesso())->select('id'))
                ->delete();
            $membro->delete();
        });
    }

    /** Promemoria a chi non ha risposto, una volta al giorno fino al termine. */
    public function promemoria(): int
    {
        $oggi = $this->adesso()->startOfDay();
        $mandati = 0;
        Convocato::query()->withoutGlobalScopes()->where('stato', Convocato::IN_ATTESA)
            ->where(fn (Builder $q) => $q->whereNull('promemoria_il')->orWhereDate('promemoria_il', '<', $oggi->toDateString()))
            // Chi è stato convocato oggi ha appena ricevuto l'email
            ->where('created_at', '<', now()->subHours(12))
            ->whereHas('convocazione', fn (Builder $q) => $q->withoutGlobalScopes()->where('annullata', false)->where('inizio', '>', $this->adesso())
                ->whereDate('rispondi_entro', '>=', $oggi->toDateString())
                ->whereDate('rispondi_entro', '<=', $oggi->addDays(self::GIORNI_PROMEMORIA)->toDateString()))
            ->with('associazione')
            ->chunkById(200, function (Collection $convocati) use ($oggi, &$mandati): void {
                foreach ($convocati->filter(fn (Convocato $c): bool => $c->associazione?->asd()->attiva ?? false) as $convocato) {
                    try {
                        $convocato->update(['promemoria_il' => $oggi->toDateString()]);
                        $this->avvisa($convocato, ConvocazioneNotification::PROMEMORIA);
                        $mandati++;
                    } catch (\Throwable $e) {
                        // Uno non riuscito non ferma gli altri
                        report($e);
                    }
                }
            });

        return $mandati;
    }

    /** Distinta con chi ha risposto che ci sarà, più lo staff. Prima della gara vale la squadra di adesso. */
    public function distinta(Convocazione $convocazione): Response
    {
        $squadra = $this->squadra($convocazione);
        $associazione = Associazione::query()->findOrFail($convocazione->associazione_id);
        $presenti = $convocazione->convocati()->conSocioPresente()->where('stato', Convocato::PRESENTE)->with('socio.associazione')->get();
        if (PerimetroSedi::limitato() && $presenti->count() !== $this->tutti($convocazione)->conSocioPresente()->where('stato', Convocato::PRESENTE)->count()) {
            throw ValidationException::withMessages(['convocazione' => 'Nella squadra ci sono atleti di altre sedi: la distinta la stampa chi vede tutte le sedi.']);
        }
        $membri = $this->membri($squadra);
        if (! $this->chiusa($convocazione)) {
            $presenti = $presenti->whereIn('socio_id', $membri->where('ruolo', SquadraMembro::ATLETA)->pluck('socio_id'));
        }
        $maglie = $squadra->membri()->pluck('maglia', 'socio_id');
        $giorno = $convocazione->inizio->toImmutable();
        $riga = fn (Socio $s, ?string $ruolo = null): array => ['socio' => $s, 'maglia' => $maglie[$s->id] ?? null, 'ruolo' => $ruolo, 'tessera' => $this->tesseramento($s, $giorno)];

        $staff = $membri->whereIn('ruolo', SquadraMembro::STAFF)->whereNotIn('socio_id', $presenti->pluck('socio_id'));
        Annota::esportazione($convocazione, 'Distinta di gara', $presenti->count() + $staff->count());

        return Pdf::loadView('asd.squadre.pdf.distinta', [
            'convocazione' => $convocazione,
            'squadra' => $squadra,
            'associazione' => $associazione,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
            'atleti' => $presenti->toBase()->map(fn (Convocato $c): array => $riga($c->socio))
                ->sortBy(fn (array $r): array => [$r['maglia'] ?? 9999, mb_strtolower($r['socio']->cognome)])->values(),
            'staff' => $staff->toBase()
                ->map(fn (SquadraMembro $m): array => $riga($m->socio, SquadraMembro::RUOLI[$m->ruolo] ?? $m->ruolo)),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4', 'portrait')->download('distinta-'.$convocazione->inizio->format('Y-m-d').'.pdf');
    }

    public function chiusa(Convocazione $convocazione): bool
    {
        return $convocazione->annullata || $convocazione->inizio->lte($this->adesso());
    }

    /**
     * @param  Builder<Convocato>  $q
     * @return Builder<Convocato>
     */
    private function diTutteLeSedi(Builder $q): Builder
    {
        return $q->withoutGlobalScopes()->conSocioPresente();
    }

    /** @return Builder<Convocato> */
    private function tutti(Convocazione $convocazione): Builder
    {
        return Convocato::query()->withoutGlobalScopes()->where('convocazione_id', $convocazione->id);
    }

    private function squadra(Convocazione $convocazione): Squadra
    {
        return Squadra::query()->withoutGlobalScopes()->findOrFail($convocazione->squadra_id);
    }

    /**
     * @param  list<string>  $soci
     * @return int quanti sono stati avvisati
     */
    private function aggiungi(Convocazione $convocazione, array $soci): int
    {
        $avvisati = 0;
        foreach ($soci as $socio) {
            $avvisati += (int) $this->avvisa(Convocato::query()->create([
                'associazione_id' => $convocazione->associazione_id, 'convocazione_id' => $convocazione->id, 'socio_id' => $socio,
            ]), ConvocazioneNotification::NUOVA);
        }

        return $avvisati;
    }

    /** @throws ValidationException */
    private function ancoraAperta(Convocazione $convocazione): void
    {
        if ($this->chiusa($convocazione)) {
            throw ValidationException::withMessages(['convocazione' => $convocazione->annullata ? 'La convocazione è annullata.' : 'La gara è già iniziata.']);
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function valida(Request $request): array
    {
        $dati = $request->validate([
            'titolo' => ['required', 'string', 'max:150'],
            'luogo' => ['nullable', 'string', 'max:255'],
            'inizio' => ['required', 'date_format:Y-m-d\TH:i'],
            'ritrovo' => ['nullable', 'date_format:Y-m-d\TH:i', 'before_or_equal:inizio'],
            'rispondi_entro' => ['required', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], attributes: ['titolo' => 'gara', 'rispondi_entro' => 'termine per rispondere']);
        $inizio = CarbonImmutable::parse($dati['inizio']);
        if ($inizio->lte($this->adesso())) {
            throw ValidationException::withMessages(['inizio' => 'L\'inizio deve essere nel futuro.']);
        }
        if ($dati['rispondi_entro'] > $inizio->toDateString() || $dati['rispondi_entro'] < $this->adesso()->toDateString()) {
            throw ValidationException::withMessages(['rispondi_entro' => 'Il termine va da oggi al giorno della gara.']);
        }

        return $dati + ['luogo' => null, 'ritrovo' => null, 'note' => null];
    }

    /**
     * Scrive all'atleta e, se è minorenne, ai suoi tutori.
     *
     * @return bool se è partita almeno un'email
     */
    private function avvisa(Convocato $convocato, string $esito): bool
    {
        $socio = Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')->find($convocato->socio_id);
        $gara = Convocazione::query()->withoutGlobalScopes()->findOrFail($convocato->convocazione_id);
        if ($socio === null || $socio->isFuori()) {
            return false;
        }
        $nome = $this->squadra($gara)->nome;
        $risponde = $this->puoRispondere($socio);
        $tutori = $socio->isMinorenne() ? $this->tutori($socio) : [];
        $email = filled($socio->email) ? mb_strtolower($socio->email) : null;
        // Con la stessa casella per i due, se risponde il tutore basta la sua email, che ha il link
        if (! $risponde && in_array($email, array_map(mb_strtolower(...), array_keys($tutori)), true)) {
            $email = null;
        }
        if ($email !== null) {
            $socio->notify((new ConvocazioneNotification($socio, $gara, $nome, $esito, $risponde ? route('area-soci.squadre') : null))->afterCommit());
        }
        foreach ($tutori as $indirizzo => $link) {
            if (mb_strtolower($indirizzo) !== $email) {
                Notification::route('mail', $indirizzo)->notify((new ConvocazioneNotification($socio, $gara, $nome, $esito, $link, perTutore: true))->afterCommit());
            }
        }

        return $email !== null || $tutori !== [];
    }

    /**
     * Indirizzi dei tutori, con il link per rispondere se hanno un account.
     *
     * @return array<string, string|null>
     */
    private function tutori(Socio $socio): array
    {
        $associazione = $socio->associazione;
        $tutele = Tutela::query()->withoutGlobalScopes()->where('associazione_id', $socio->associazione_id)->where('socio_id', $socio->id)->whereNull('revocata_at')->get();
        $indirizzi = [];
        foreach (Account::query()->withoutGlobalScopes()->whereIn('id', $tutele->pluck('account_id'))->where('attivo', true)->whereNotNull('email_verified_at')->get() as $account) {
            $attiva = Tutela::attivePer($account)->where('socio_id', $socio->id)->first();
            if ($attiva !== null && $associazione !== null) {
                $indirizzi[$account->email] = route('pubblico.account.tutele.convocazioni', [$associazione->slug, $attiva]);
            }
        }

        return $indirizzi !== [] || blank($socio->tutore_email) ? $indirizzi : [$socio->tutore_email => null];
    }
}
