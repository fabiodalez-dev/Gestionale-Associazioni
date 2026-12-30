<?php

namespace App\Services\EventiVita;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\PassaggioAuto;
use App\Models\PostoAuto;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Tutela;
use App\Notifications\EventiVita\PassaggioAutoNotification;
use App\Settings\VitaSocialeSettings;
use App\Support\OraItaliana;
use App\Support\SocioInPagina;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Passaggi in auto fra chi va allo stesso evento o alla stessa gara. Vale solo
 * per chi risulta iscritto: chi si ritira non offre e non prende più posti.
 */
class PassaggiAuto
{
    /** I passaggi, con i telefoni, si cancellano da soli dopo questi giorni. */
    public const GIORNI_DOPO = 7;

    public static function attivi(?Associazione $associazione): bool
    {
        return $associazione?->impostazioni(VitaSocialeSettings::class)->passaggi ?? false;
    }

    /**
     * Eventi e gare ancora da fare a cui il socio va, dal più vicino.
     *
     * @return Collection<int, Evento|Convocazione>
     */
    public function delSocio(Socio $socio): Collection
    {
        $id = $socio->associazione_id;
        $eventi = EventoPartecipante::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $id)->where('socio_id', $socio->id)
            ->where('stato_partecipazione', '!=', EventoPartecipante::STATO_NON_PARTECIPA)->toBase()->pluck('evento_id')
            ->merge(Prenotazione::query()->withoutGlobalScopes()->delSocio($socio)->attive()->toBase()->pluck('evento_id'));
        $gare = Convocato::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $id)->where('socio_id', $socio->id)
            ->where('stato', '!=', Convocato::ASSENTE)->toBase()->pluck('convocazione_id');

        return $this->prossimi($socio->associazione, $eventi, $gare);
    }

    /**
     * Eventi e gare ancora da fare, fra questi.
     *
     * @param  Collection<int, mixed>  $eventi
     * @param  Collection<int, mixed>  $gare
     * @return Collection<int, Evento|Convocazione>
     */
    private function prossimi(?Associazione $associazione, Collection $eventi, Collection $gare): Collection
    {
        if ($associazione === null) {
            return new Collection;
        }
        $adesso = OraItaliana::adesso()->toDateTimeString();
        $eventi = Evento::allTenants()->withoutGlobalScope('sede')->where('associazione_id', $associazione->id)->whereKey($eventi->unique()->values()->all())
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)->nonAnnullati()->where('data_evento', '>', $adesso)->get();
        $gare = $associazione->asd()->attiva
            ? Convocazione::allTenants()->where('associazione_id', $associazione->id)->whereKey($gare->unique()->values()->all())->where('annullata', false)->where('inizio', '>', $adesso)->get()
            : [];

        return collect([...$eventi, ...$gare])->sortBy(fn (Evento|Convocazione $v): string => self::quando($v)->toDateTimeString())->values();
    }

    /**
     * Eventi e gare ancora da fare in cui qualcuno offre un passaggio.
     *
     * @return Collection<int, Evento|Convocazione>
     */
    public function conPassaggi(Associazione $associazione): Collection
    {
        $passaggi = PassaggioAuto::allTenants()->where('associazione_id', $associazione->id)->toBase()->get(['evento_id', 'convocazione_id']);

        return $this->prossimi($associazione, $passaggi->pluck('evento_id')->filter(), $passaggi->pluck('convocazione_id')->filter());
    }

    public static function quando(Evento|Convocazione $voce): CarbonInterface
    {
        return $voce instanceof Evento ? $voce->data_evento : ($voce->ritrovo ?? $voce->inizio);
    }

    /** «evento:id» o «gara:id», per i moduli. */
    public static function codice(Evento|Convocazione $voce): string
    {
        return ($voce instanceof Evento ? 'evento:' : 'gara:').$voce->id;
    }

    /**
     * Chi va, come id dei soci: segnati dallo staff, prenotati o convocati.
     *
     * @return Collection<int, string>
     */
    public function iscritti(Evento|Convocazione $voce): Collection
    {
        if ($voce instanceof Convocazione) {
            return Convocato::allTenants()->withoutGlobalScope('sede')->where('convocazione_id', $voce->id)->where('stato', '!=', Convocato::ASSENTE)->toBase()->pluck('socio_id')->unique()->values();
        }
        $prenotati = Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $voce->id)->attive()->get(['id', 'account_id', 'socio_tutelato_id']);

        return EventoPartecipante::allTenants()->withoutGlobalScope('sede')->where('evento_id', $voce->id)->where('stato_partecipazione', '!=', EventoPartecipante::STATO_NON_PARTECIPA)->toBase()->pluck('socio_id')
            ->merge($prenotati->pluck('socio_tutelato_id'))
            ->merge(Account::query()->withoutGlobalScope('associazione')->whereIn('id', $prenotati->whereNull('socio_tutelato_id')->pluck('account_id'))->pluck('socio_id'))
            ->filter()->unique()->values();
    }

    /**
     * I passaggi per un evento o una gara, con chi guida e chi sale.
     *
     * @return Collection<int, PassaggioAuto>
     */
    public function per(Evento|Convocazione $voce): Collection
    {
        return $this->query($voce)->with([
            'socio' => fn ($q) => $q->withoutGlobalScopes(), 'account' => fn ($q) => $q->withoutGlobalScopes(),
            'occupati' => fn ($q) => $q->withoutGlobalScopes()->orderBy('created_at'), 'occupati.socio' => fn ($q) => $q->withoutGlobalScopes(),
        ])->orderBy('created_at')->orderBy('id')->get()->toBase();
    }

    /**
     * Quest'auto parte ancora? Chi guida è iscritto e, se è un genitore, ha ancora la tutela.
     *
     * @param  Collection<int, string>  $iscritti
     */
    public function va(PassaggioAuto $passaggio, Collection $iscritti): bool
    {
        return $iscritti->contains($passaggio->socio_id) && ! $this->tutelaFinita($passaggio);
    }

    /**
     * Chi va e non ha ancora un'auto.
     *
     * @return Collection<int, string>
     */
    public function aPiedi(Evento|Convocazione $voce): Collection
    {
        $auto = $this->equipaggi($voce)->where('parte', true);

        return $this->iscritti($voce)->diff($auto->map(fn (array $a) => $a['passaggio']->socio_id))->diff($auto->flatMap(fn (array $a) => $a['aBordo']->pluck('socio_id')))->values();
    }

    /**
     * Le auto con chi ci sale davvero. Se chi guida si è ritirato l'auto non
     * parte e chi ci aveva un posto è a piedi (#382).
     *
     * @return Collection<int, array{passaggio: PassaggioAuto, parte: bool, aBordo: Collection<int, PostoAuto>}>
     */
    public function equipaggi(Evento|Convocazione $voce): Collection
    {
        $iscritti = $this->iscritti($voce);

        return $this->per($voce)->map(fn (PassaggioAuto $p): array => [
            'passaggio' => $p, 'parte' => $this->va($p, $iscritti),
            'aBordo' => $p->occupati->toBase()->filter(fn (PostoAuto $o): bool => $iscritti->contains($o->socio_id) && ! $this->tutelaFinita($o))->values(),
        ]);
    }

    /**
     * @param  array{posti: int, partenza: string, nota?: string|null, telefono: string}  $dati
     *
     * @throws ValidationException se offre già o viaggia già con altri
     */
    public function offri(SocioInPagina $pagina, string $codice, array $dati): PassaggioAuto
    {
        $voce = $this->voce($pagina, $codice);

        return DB::transaction(function () use ($pagina, $voce, $dati): PassaggioAuto {
            $this->blocca($pagina);
            $this->pretendiSenzaAuto($pagina, $voce);

            return PassaggioAuto::create($dati + $this->autore($pagina) + [$voce instanceof Evento ? 'evento_id' : 'convocazione_id' => $voce->id]);
        });
    }

    /** @throws ValidationException se l'auto è piena, è la sua o viaggia già con altri */
    public function sali(SocioInPagina $pagina, PassaggioAuto $passaggio, string $telefono): PostoAuto
    {
        $voce = $this->voce($pagina, $this->codiceDi($passaggio));
        $posto = DB::transaction(function () use ($pagina, $passaggio, $voce, $telefono): PostoAuto {
            // Il socio e l'auto si bloccano prima di ogni altra lettura: chi vuole l'ultimo posto conta quelli presi davvero
            $this->blocca($pagina);
            $auto = PassaggioAuto::allTenants()->lockForUpdate()->find($passaggio->id);
            $this->pretendiSenzaAuto($pagina, $voce);
            $presi = PostoAuto::allTenants()->where('passaggio_id', $passaggio->id)->count();
            if ($auto === null || $presi >= $auto->posti || ! $this->va($auto, $this->iscritti($voce))) {
                throw ValidationException::withMessages(['passaggio' => __('In quest\'auto non c\'è più posto.')]);
            }

            return PostoAuto::create(['passaggio_id' => $auto->id, 'telefono' => $telefono] + $this->autore($pagina));
        });
        $this->avvisa($passaggio, PassaggioAutoNotification::PRESO, $voce, $pagina->socio->nome_completo);

        return $posto;
    }

    /** Chi guida toglie l'auto: chi aveva un posto riceve un'email. */
    public function ritira(PassaggioAuto $passaggio): void
    {
        $voce = $this->voceDi($passaggio);
        $guida = $passaggio->guida();
        $posti = $passaggio->occupati()->withoutGlobalScopes()->get();
        $passaggio->delete();
        $posti->each(fn (PostoAuto $p) => $this->avvisa($p, PassaggioAutoNotification::RITIRATO, $voce, $guida));
    }

    /** Un posto si libera: lo lascia chi viaggia o lo toglie chi guida, e l'altra persona riceve un'email. */
    public function libera(PostoAuto $posto, bool $daChiGuida): void
    {
        $passaggio = PassaggioAuto::allTenants()->findOrFail($posto->passaggio_id);
        $voce = $this->voceDi($passaggio);
        $nome = $posto->socio()->withoutGlobalScopes()->first()->nome_completo ?? '';
        $posto->delete();
        $daChiGuida
            ? $this->avvisa($posto, PassaggioAutoNotification::TOLTO, $voce, $passaggio->guida())
            : $this->avvisa($passaggio, PassaggioAutoNotification::LASCIATO, $voce, $nome);
    }

    /**
     * Cancella i passaggi degli eventi e delle gare finiti da una settimana e
     * restituisce quanti. Toglie anche quelli di chi non ha più la tutela, avvisando l'altra persona.
     */
    public function pulisci(): int
    {
        PassaggioAuto::allTenants()->where('da_tutore', true)->get()->filter($this->tutelaFinita(...))->each($this->ritira(...));
        PostoAuto::allTenants()->where('da_tutore', true)->get()->filter($this->tutelaFinita(...))->each(fn (PostoAuto $p) => $this->libera($p, false));
        $limite = OraItaliana::adesso()->subDays(self::GIORNI_DOPO)->toDateTimeString();
        $vecchi = PassaggioAuto::allTenants()
            ->where(fn (Builder $q) => $q->whereIn('evento_id', Evento::query()->withoutGlobalScopes()->whereRaw('COALESCE(data_fine, data_evento) < ?', [$limite])->select('id'))
                ->orWhereIn('convocazione_id', Convocazione::query()->withoutGlobalScopes()->where('inizio', '<', $limite)->select('id')));

        return $vecchi->get()->each(fn (PassaggioAuto $p) => $p->delete())->count();
    }

    /** L'evento o la gara a cui va chi sta guardando, altrimenti 404. */
    private function voce(SocioInPagina $pagina, string $codice): Evento|Convocazione
    {
        return $this->delSocio($pagina->socio)->first(fn (Evento|Convocazione $v): bool => self::codice($v) === $codice) ?? abort(404);
    }

    private function codiceDi(PassaggioAuto $passaggio): string
    {
        return $passaggio->evento_id !== null ? 'evento:'.$passaggio->evento_id : 'gara:'.$passaggio->convocazione_id;
    }

    private function voceDi(PassaggioAuto $passaggio): Evento|Convocazione|null
    {
        return $passaggio->evento_id !== null
            ? Evento::query()->withoutGlobalScopes()->find($passaggio->evento_id)
            : Convocazione::query()->withoutGlobalScopes()->find($passaggio->convocazione_id);
    }

    /** @return Builder<PassaggioAuto> */
    private function query(Evento|Convocazione $voce): Builder
    {
        return PassaggioAuto::allTenants()->where('associazione_id', $voce->associazione_id)->where($voce instanceof Evento ? 'evento_id' : 'convocazione_id', $voce->id);
    }

    /** Mette in fila i doppi clic. */
    private function blocca(SocioInPagina $pagina): void
    {
        Socio::query()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($pagina->socio->id);
    }

    private function tutelaFinita(PassaggioAuto|PostoAuto $riga): bool
    {
        return $riga->da_tutore && ! Tutela::valePer($riga->associazione_id, $riga->account_id, $riga->socio_id);
    }

    private function pretendiSenzaAuto(SocioInPagina $pagina, Evento|Convocazione $voce): void
    {
        $passaggi = $this->query($voce)->get(['id', 'socio_id']);
        if ($passaggi->contains('socio_id', $pagina->socio->id) || PostoAuto::allTenants()->whereIn('passaggio_id', $passaggi->modelKeys())->where('socio_id', $pagina->socio->id)->exists()) {
            throw ValidationException::withMessages(['passaggio' => __('Hai già un\'auto per questo appuntamento.')]);
        }
    }

    /** @return array{associazione_id: string, socio_id: string, account_id: string|null, da_tutore: bool} */
    private function autore(SocioInPagina $pagina): array
    {
        return ['associazione_id' => $pagina->socio->associazione_id, 'socio_id' => $pagina->socio->id, 'account_id' => $pagina->account?->id, 'da_tutore' => $pagina->tutela !== null];
    }

    /** Scrive a chi ha offerto l'auto o preso il posto ($a, che può essere appena stato cancellato). */
    private function avvisa(PassaggioAuto|PostoAuto $a, string $momento, Evento|Convocazione|null $voce, string $chi): void
    {
        $email = $a->indirizzoRisposta();
        if ($email !== null && $voce !== null) {
            Notification::route('mail', $email)->notify(new PassaggioAutoNotification($momento, $a->associazione_id, $voce->titolo, self::quando($voce)->locale('it')->isoFormat('dddd D MMMM'), $chi, $a->paginaDelSocio('passaggi')));
        }
    }
}
