<?php

namespace App\Services\VolontariTurni;

use App\Models\Associazione;
use App\Models\IscrizionePush;
use App\Models\ScambioTurno;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Notifications\VolontariTurni\ScambioTurnoNotification;
use App\Services\Comunicazione\NotifichePush;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Email\EmailService;
use App\Settings\VolontariatoSettings;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * «Cerco un sostituto» e scambi di turno. Ogni passaggio blocca prima i turni,
 * sempre nello stesso ordine, e ricontrolla tutto: se due accettano insieme
 * passa solo il primo. Fino al passaggio il turno resta di chi lo aveva.
 */
class SostituzioniTurno
{
    /** Ore prima di avvisare di nuovo i volontari per lo stesso turno. */
    private const ORE_TRA_AVVISI = 24;

    private const APERTI = [ScambioTurno::CERCA, ScambioTurno::PROPOSTO, ScambioTurno::DA_APPROVARE];

    public function __construct(
        private readonly PostiTurnoService $posti,
        private readonly CandidaturaService $candidature,
        private readonly Abilitazioni $abilitazioni,
        private readonly EmailService $email,
        private readonly NotifichePush $push,
        private readonly RegistroVolontari $registro,
    ) {}

    public function attive(string $associazioneId): bool
    {
        return $this->impostazioni($associazioneId)->sostituti;
    }

    /**
     * Volontari che possono fare il turno: attivi, con la mansione e le
     * abilitazioni richieste, della sede dell'evento e liberi a quell'ora.
     *
     * @param  list<string>  $tranne  assegnazioni che si liberano con lo stesso scambio
     * @return Collection<int, Socio>
     */
    private function adatti(Turno $turno, ?Socio $solo = null, array $tranne = []): Collection
    {
        $sede = $turno->evento()->withoutGlobalScopes()->value('sede_id');
        $soci = Socio::query()->withoutGlobalScope('sede')->where('associazione_id', $turno->associazione_id)
            ->where('volontario_attivo', true)->where('stato', Socio::STATO_ATTIVO)
            ->when($solo !== null, fn (Builder $q) => $q->whereKey($solo?->id))
            ->when($turno->mansione_id !== null, fn (Builder $q) => $q->whereHas('mansioni', fn (Builder $m) => $m->whereKey($turno->mansione_id)))
            ->when($sede !== null, fn (Builder $q) => $q->where(fn (Builder $s) => $s->where('sede_id', $sede)->orWhereNull('sede_id')))
            ->get();

        $occupati = TurnoAssegnazione::query()->withoutGlobalScope('sede')->where('associazione_id', $turno->associazione_id)
            ->whereIn('stato', [TurnoAssegnazione::STATO_PROPOSTO, TurnoAssegnazione::STATO_CONFERMATO])
            ->whereNotIn('id', $tranne)
            ->when($solo !== null, fn (Builder $q) => $q->where('socio_id', $solo?->id))
            ->whereHas('turno', fn (Builder $q) => $q->withoutGlobalScope('sede')->whereDate('data', $turno->data->toDateString()))
            ->with(['turno' => fn ($q) => $q->withoutGlobalScope('sede')])->get()
            ->filter(fn (TurnoAssegnazione $a): bool => $a->turno_id === $turno->id || $a->turno?->siSovrappone($turno) === true)
            ->pluck('socio_id')->all();
        $soci = $soci->whereNotIn('id', $occupati);

        return $soci->whereIn('id', $this->abilitazioni->idonei($turno, array_values($soci->modelKeys())))->values();
    }

    /**
     * Richieste degli altri che il socio può prendere, e quelle a cui ha già risposto.
     *
     * @return Collection<int, ScambioTurno>
     */
    public function perSocio(Socio $socio): Collection
    {
        $cedibili = $this->cedibili($socio);

        return $this->inCorso($socio->associazione_id)
            ->whereHas('assegnazione', fn (Builder $q) => $q->where('socio_id', '!=', $socio->id))->get()
            ->filter(fn (ScambioTurno $s): bool => $this->valido($s) && ($s->sostituto_id === $socio->id
                || ($s->stato !== ScambioTurno::DA_APPROVARE && $this->adatti($s->assegnazione->turno, $socio)->isNotEmpty())
                || $this->alloStessoOrario($s, $socio, $cedibili)->isNotEmpty()))
            ->sortBy(fn (ScambioTurno $s): string => $s->assegnazione->turno->inizio()->toDateTimeString())->values();
    }

    /**
     * Turni del socio alla stessa ora di quello cercato: non può prenderlo e basta,
     * ma può scambiarlo con quello che lo tiene occupato.
     *
     * @param  Collection<int, TurnoAssegnazione>  $cedibili
     * @return Collection<int, TurnoAssegnazione>
     */
    public function alloStessoOrario(ScambioTurno $scambio, Socio $socio, Collection $cedibili): Collection
    {
        $turno = $scambio->assegnazione->turno;

        return $cedibili->filter(fn (TurnoAssegnazione $a): bool => $scambio->stato === ScambioTurno::CERCA && $a->turno_id !== $turno->id
            && $a->turno->siSovrappone($turno) && $this->adatti($turno, $socio, [$a->id])->isNotEmpty())->values();
    }

    /**
     * Richieste aperte dal socio, per assegnazione.
     *
     * @return Collection<string, ScambioTurno>
     */
    public function delSocio(Socio $socio): Collection
    {
        return $this->inCorso($socio->associazione_id)->whereHas('assegnazione', fn (Builder $q) => $q->where('socio_id', $socio->id))->get()->filter($this->valido(...))->keyBy('assegnazione_id');
    }

    /** @return Collection<int, ScambioTurno> */
    public function delTurno(Turno $turno): Collection
    {
        return $turno->iniziato() ? new Collection
            : $this->inCorso($turno->associazione_id)->whereHas('assegnazione', fn (Builder $q) => $q->where('turno_id', $turno->id))->get()->filter($this->valido(...))->values();
    }

    /**
     * Assegnazioni del socio che può ancora cedere o dare in cambio.
     *
     * @return Collection<int, TurnoAssegnazione>
     */
    public function cedibili(Socio $socio): Collection
    {
        $presi = $this->inCorso($socio->associazione_id)->get(['assegnazione_id', 'con_assegnazione_id']);

        return TurnoAssegnazione::query()->where('socio_id', $socio->id)->confermate()->whereNull('ore_effettive')
            ->whereNotIn('id', $presi->pluck('assegnazione_id')->merge($presi->pluck('con_assegnazione_id'))->filter()->all())
            ->with('turno')->get()->filter(fn (TurnoAssegnazione $a): bool => $this->daFare($a->turno))
            ->sortBy(fn (TurnoAssegnazione $a): string => $a->turno->inizio()->toDateTimeString())->values();
    }

    /**
     * Apre la richiesta e avvisa i volontari adatti e disponibili quel giorno.
     *
     * @return int volontari avvisati
     *
     * @throws ValidationException
     */
    public function cerca(TurnoAssegnazione $assegnazione, Socio $socio): int
    {
        [$scambio, $daAvvisare] = DB::transaction(function () use ($assegnazione, $socio): array {
            Turno::query()->whereKey($assegnazione->turno_id)->lockForUpdate()->first();
            if (! $this->cedibili($socio)->contains('id', $assegnazione->id)) {
                $this->errore('Per questo turno non puoi cercare un sostituto: è già iniziato, l\'evento è annullato, non è confermato o la richiesta c\'è già.');
            }
            $daPoco = ScambioTurno::query()->where('assegnazione_id', $assegnazione->id)->where('created_at', '>', now()->subHours(self::ORE_TRA_AVVISI))->exists();

            return [ScambioTurno::create(['associazione_id' => $assegnazione->associazione_id, 'assegnazione_id' => $assegnazione->id]), ! $daPoco];
        });

        return $daAvvisare ? $this->avvisaVolontari($scambio) : 0;
    }

    /** @throws ValidationException */
    public function annulla(ScambioTurno $scambio, Socio $socio): void
    {
        $altro = $this->conLucchetto($scambio, self::APERTI, function (ScambioTurno $s) use ($socio): ?Socio {
            $this->solo($s->assegnazione->socio_id === $socio->id);
            $altro = $s->sostituto;
            $s->chiudi(ScambioTurno::ANNULLATO);

            return $altro;
        });
        $this->avvisa($altro, $scambio, 'Il turno non si cede più', $socio->nome_completo.' tiene il suo turno: non serve più il tuo aiuto.');
    }

    /**
     * Il socio prende il turno. Il primo che arriva passa, anche se c'è una proposta di scambio in sospeso.
     *
     * @return bool falso se manca l'ok dell'organizzazione
     *
     * @throws ValidationException
     */
    public function accetta(ScambioTurno $scambio, Socio $socio): bool
    {
        $proponeva = null;
        $scambio = $this->conLucchetto($scambio, [ScambioTurno::CERCA, ScambioTurno::PROPOSTO], function (ScambioTurno $s) use ($socio, &$proponeva): ScambioTurno {
            $this->solo($s->assegnazione->socio_id !== $socio->id);
            $proponeva = $s->sostituto_id === $socio->id ? null : $s->sostituto;
            $s->fill(['sostituto_id' => $socio->id, 'con_assegnazione_id' => null])->unsetRelations();

            return $this->passaOppureAspetta($s);
        });
        $this->avvisa($proponeva, $scambio, 'Lo scambio non serve più', 'Un altro volontario ha preso il turno. Tu tieni il tuo.');

        return $this->conferma($scambio);
    }

    /**
     * Il socio offre in cambio un suo turno: decide chi cerca il sostituto.
     *
     * @throws ValidationException
     */
    public function proponi(ScambioTurno $scambio, Socio $socio, string $assegnazioneId): void
    {
        $scambio = $this->conLucchetto($scambio, [ScambioTurno::CERCA], function (ScambioTurno $s) use ($socio, $assegnazioneId): ScambioTurno {
            $this->solo($s->assegnazione->socio_id !== $socio->id);
            if (! $this->cedibili($socio)->contains('id', $assegnazioneId)) {
                $this->errore('Scegli uno dei tuoi turni confermati e non ancora iniziati.');
            }
            $s->fill(['sostituto_id' => $socio->id, 'con_assegnazione_id' => $assegnazioneId])->unsetRelations();
            $this->controlla($s);
            $s->fill(['stato' => ScambioTurno::PROPOSTO])->save();

            return $s;
        }, $assegnazioneId);
        $this->avvisa($scambio->assegnazione->socio, $scambio, 'Proposta di scambio', $socio->nome_completo.' prende il tuo turno se tu fai '.$this->quando($scambio->inCambio->turno).'. Rispondi dalla tua area.');
    }

    /**
     * Chi cerca il sostituto risponde allo scambio proposto.
     *
     * @return bool falso se manca l'ok dell'organizzazione
     *
     * @throws ValidationException
     */
    public function accettaScambio(ScambioTurno $scambio, Socio $socio, string $inCambio): bool
    {
        return $this->conferma($this->conLucchetto($scambio, [ScambioTurno::PROPOSTO], function (ScambioTurno $s) use ($socio, $inCambio): ScambioTurno {
            $this->solo($s->assegnazione->socio_id === $socio->id);
            $this->invariato($s->con_assegnazione_id === $inCambio);

            return $this->passaOppureAspetta($s);
        }));
    }

    /**
     * No allo scambio, o il sostituto si tira indietro: la ricerca continua.
     *
     * @throws ValidationException
     */
    public function lascia(ScambioTurno $scambio, Socio $socio): void
    {
        $altro = $this->conLucchetto($scambio, [ScambioTurno::PROPOSTO, ScambioTurno::DA_APPROVARE], function (ScambioTurno $s) use ($socio): ?Socio {
            $chiede = $s->assegnazione->socio;
            $this->solo($s->sostituto_id === $socio->id || ($chiede->id === $socio->id && $s->stato === ScambioTurno::PROPOSTO));
            $altro = $s->sostituto_id === $socio->id ? $chiede : $s->sostituto;
            $s->riapri();

            return $altro;
        });
        $this->avvisa($altro, $scambio, 'Il passaggio del turno non si fa', $socio->nome_completo.' ha detto di no. I turni restano come prima.');
    }

    /**
     * L'organizzazione decide.
     *
     * @throws ValidationException
     */
    public function decidi(ScambioTurno $scambio, bool $approva, string $sostitutoId): void
    {
        $scambio = $this->conLucchetto($scambio, [ScambioTurno::DA_APPROVARE], function (ScambioTurno $s) use ($approva, $sostitutoId): ScambioTurno {
            $this->invariato($s->sostituto_id === $sostitutoId);
            if ($approva) {
                $this->passa($s);
            } else {
                $s->chiudi(ScambioTurno::RIFIUTATO);
            }

            return $s;
        });
        foreach ([$scambio->assegnazione->socio, $this->sostituto($scambio)] as $socio) {
            $this->avvisa($socio, $scambio, $approva ? 'Turno passato' : 'Il passaggio del turno non si fa', $approva ? $this->esito($scambio) : 'L\'organizzazione ha detto di no. I turni restano come prima.');
        }
    }

    /**
     * L'assegnazione non c'è più: la sua richiesta si chiude, chi la aspettava in
     * cambio torna a cercare. Chi contava sul passaggio viene avvisato.
     *
     * @return Socio|null chi era pronto a prendere il turno senza chiedere niente in cambio
     */
    public function ferma(TurnoAssegnazione $assegnazione, string $motivo): ?Socio
    {
        $pronto = null;
        $aperti = ScambioTurno::query()->withoutGlobalScopes()->where('associazione_id', $assegnazione->associazione_id)->where('aperto', true)
            ->where(fn (Builder $q) => $q->where('assegnazione_id', $assegnazione->id)->orWhere('con_assegnazione_id', $assegnazione->id))->get();
        foreach ($aperti as $scambio) {
            if ($scambio->assegnazione_id === $assegnazione->id) {
                $sostituto = $this->sostituto($scambio);
                // Chi ne dava uno in cambio non può per forza prendere questo e basta
                $pronto = $scambio->con_assegnazione_id === null ? $sostituto : null;
                $scambio->chiudi(ScambioTurno::ANNULLATO);
                $this->avvisa($sostituto, $scambio, 'Il passaggio del turno non si fa', $motivo.' Se avevi offerto un tuo turno in cambio, resta tuo.');
            } else {
                $scambio->riapri();
                $chiede = TurnoAssegnazione::query()->withoutGlobalScopes()->find($scambio->assegnazione_id)?->socio()->withoutGlobalScope('sede')->first();
                $this->avvisa($chiede, $scambio, 'Lo scambio non si fa', 'Il turno che ti avevano offerto in cambio non è più disponibile. Il tuo turno resta tuo e la ricerca di un sostituto continua.');
            }
        }

        return $pronto;
    }

    /** Anche se chi agisce segue un'altra sede: serve solo per avvisarlo. */
    private function sostituto(ScambioTurno $scambio): ?Socio
    {
        return Socio::query()->withoutGlobalScope('sede')->where('associazione_id', $scambio->associazione_id)->find($scambio->sostituto_id);
    }

    /**
     * Blocca i turni coinvolti e rilegge la richiesta: da qui in poi nessun altro la cambia.
     *
     * @template T
     *
     * @param  list<string>  $stati
     * @param  Closure(ScambioTurno): T  $azione
     * @return T
     *
     * @throws ValidationException
     */
    private function conLucchetto(ScambioTurno $scambio, array $stati, Closure $azione, ?string $altra = null): mixed
    {
        // Prima della transazione: lì dentro la prima lettura è il blocco, così le altre vedono i dati di adesso
        $turni = TurnoAssegnazione::query()->withoutGlobalScopes()->where('associazione_id', $scambio->associazione_id)
            ->whereIn('id', array_filter([$scambio->assegnazione_id, $scambio->con_assegnazione_id, $altra]))->pluck('turno_id');

        return DB::transaction(function () use ($scambio, $stati, $azione, $turni): mixed {
            Turno::query()->withoutGlobalScopes()->whereIn('id', $turni)->orderBy('id')->lockForUpdate()->get();
            $attuale = ScambioTurno::query()->lockForUpdate()->findOrFail($scambio->id);
            if (! in_array($attuale->stato, $stati, true)) {
                $this->errore('Troppo tardi: qualcuno ha già risposto o la richiesta è chiusa.');
            }
            if (! $this->valido($attuale)) {
                $this->errore('Il turno è già iniziato, non è più da coprire o riguarda un\'altra sede.');
            }

            return $azione($attuale);
        });
    }

    private function valido(ScambioTurno $scambio): bool
    {
        return $this->ancoraSuo($scambio->assegnazione);
    }

    /** Il turno è ancora di chi lo cede e deve ancora iniziare. */
    private function ancoraSuo(?TurnoAssegnazione $a): bool
    {
        return $a !== null && $a->isConfermata() && $a->ore_effettive === null && $a->socio !== null && $this->daFare($a->turno);
    }

    /** Deve ancora iniziare e il suo evento non è annullato. */
    private function daFare(?Turno $turno): bool
    {
        return $turno !== null && ! $turno->iniziato() && ! $turno->evento()->withoutGlobalScopes()->whereNotNull('annullato_at')->exists();
    }

    private function passaOppureAspetta(ScambioTurno $scambio): ScambioTurno
    {
        if ($this->serveOk($scambio)) {
            $this->controlla($scambio);
            $scambio->fill(['stato' => ScambioTurno::DA_APPROVARE])->save();
        } else {
            $this->passa($scambio);
        }

        return $scambio;
    }

    /** Uno dei due prenderebbe un turno che chiede l'iscrizione nel registro dei volontari, e non ce l'ha. */
    public function copertureDaVerificare(ScambioTurno $scambio): bool
    {
        return ($scambio->sostituto_id !== null && $this->registro->daVerificarePrima($scambio->assegnazione->turno, $scambio->sostituto_id))
            || ($scambio->inCambio !== null && $this->registro->daVerificarePrima($scambio->inCambio->turno, $scambio->assegnazione->socio_id));
    }

    /** Sempre per le mansioni che chiedono un'abilitazione e per chi non risulta coperto; per gli altri lo sceglie l'associazione. */
    private function serveOk(ScambioTurno $scambio): bool
    {
        return $this->impostazioni($scambio->associazione_id)->approva_sostituti
            || $this->copertureDaVerificare($scambio)
            || collect([$scambio->assegnazione, $scambio->inCambio])->contains(fn (?TurnoAssegnazione $a): bool => $a?->turno->mansione?->requisiti()->exists() === true);
    }

    /** Chi prende i turni deve poterli fare, adesso. */
    private function controlla(ScambioTurno $scambio): void
    {
        if ($scambio->sostituto === null) {
            $this->errore('Questo passaggio riguarda una persona che non vedi: decide chi vede tutte le sedi.');
        }
        if ($scambio->con_assegnazione_id !== null && ! $this->ancoraSuo($scambio->inCambio)) {
            $this->errore('Il turno offerto in cambio è già iniziato o non è più disponibile.');
        }
        if ($scambio->inCambio?->turno_id === $scambio->assegnazione->turno_id) {
            $this->errore('Siete già nello stesso turno: non c\'è nulla da scambiare.');
        }
        $tranne = array_values(array_filter([$scambio->assegnazione_id, $scambio->con_assegnazione_id]));
        if ($this->adatti($scambio->assegnazione->turno, $scambio->sostituto, $tranne)->isEmpty()
            || ($scambio->inCambio !== null && $this->adatti($scambio->inCambio->turno, $scambio->assegnazione->socio, $tranne)->isEmpty())) {
            $this->errore('Il passaggio non è possibile: serve un volontario attivo, con quello che chiede la mansione e libero a quell\'ora.');
        }
    }

    private function passa(ScambioTurno $scambio): void
    {
        $this->controlla($scambio);
        $coppie = [[$scambio->assegnazione, $scambio->sostituto], [$scambio->inCambio, $scambio->assegnazione->socio]];
        foreach ($coppie as [$assegnazione, $nuovo]) {
            if ($assegnazione !== null) {
                $assegnazione->update(['stato' => TurnoAssegnazione::STATO_RINUNCIATO, 'motivo_rinuncia' => 'Turno passato a un altro volontario']);
                // Il posto appena lasciato lo prende il sostituto, con lo stesso controllo dei posti di sempre
                $this->posti->occupa($assegnazione->turno, $nuovo->id, TurnoAssegnazione::STATO_CONFERMATO, richiediApertura: false);
            }
        }
        $scambio->chiudi(ScambioTurno::FATTO);
    }

    /** Avvisi dopo un sì: a chi lascia, a chi prende e all'organizzazione. */
    private function conferma(ScambioTurno $scambio): bool
    {
        $fatto = $scambio->stato === ScambioTurno::FATTO;
        $testo = $fatto ? $this->esito($scambio) : $scambio->sostituto->nome_completo.' è pronto a prendere '.$this->quando($scambio->assegnazione->turno)
            .'. Manca l\'ok dell\'organizzazione: fino ad allora il turno resta di '.$scambio->assegnazione->socio->nome_completo.'.';
        foreach ([$scambio->assegnazione->socio, $scambio->sostituto] as $socio) {
            $this->avvisa($socio, $scambio, $fatto ? 'Turno passato' : 'Sostituto trovato, manca l\'ok', $testo);
        }
        $this->candidature->avvisaAdmin($scambio->assegnazione, new ScambioTurnoNotification(
            $this->associazione($scambio->associazione_id), ($fatto ? 'Turno passato: ' : 'Sostituto da approvare: ').$scambio->assegnazione->turno->titolo, $testo, route('turni.show', $scambio->assegnazione->turno_id),
        ), $scambio);

        return $fatto;
    }

    private function esito(ScambioTurno $scambio): string
    {
        return $scambio->sostituto->nome_completo.' fa '.$this->quando($scambio->assegnazione->turno).' al posto di '.$scambio->assegnazione->socio->nome_completo
            .($scambio->inCambio === null ? '.' : ', che fa '.$this->quando($scambio->inCambio->turno).'.');
    }

    private function quando(Turno $turno): string
    {
        return '«'.$turno->titolo.'» del '.$turno->inizio()->format('d/m/Y \a\l\l\e H:i');
    }

    /** Un messaggio a un solo volontario; se non riceve email, sul telefono. */
    private function avvisa(?Socio $socio, ScambioTurno $scambio, string $oggetto, string $testo): void
    {
        if ($socio === null) {
            return;
        }
        $notifica = new ScambioTurnoNotification($this->associazione($scambio->associazione_id), $oggetto, $testo, route('area-soci.volontariato'));
        $indirizzo = SollecitoQuoteService::indirizzo($socio);
        match (true) {
            $indirizzo === null => $this->push->accoda($socio, $oggetto),
            $indirizzo === $socio->email => $socio->notify($notifica),
            default => Notification::route('mail', $indirizzo)->notify($notifica),
        };
    }

    /** Email in coda ai volontari adatti e disponibili in quella fascia; con l'email parte anche l'avviso sul telefono. */
    private function avvisaVolontari(ScambioTurno $scambio): int
    {
        $turno = $scambio->assegnazione->turno;
        $associazione = $this->associazione($scambio->associazione_id);
        $conPosta = $this->email->isConfigured($associazione);
        [$giorno, $fascia] = [Disponibilita::giornoDaIso((int) $turno->data->isoWeekday()), Disponibilita::fasciaDaOra((string) $turno->ora_inizio)];
        $soci = $this->adatti($turno)->where('id', '!=', $scambio->assegnazione->socio_id)
            ->filter(fn (Socio $s): bool => Disponibilita::copre($s->disponibilita, $giorno, $fascia));
        $conTelefono = IscrizionePush::query()->whereIn('socio_id', $soci->modelKeys())->pluck('socio_id')->flip();
        $oggetto = 'Cercasi sostituto: '.$turno->titolo.', '.$turno->inizio()->format('d/m/Y H:i');
        $avvisati = 0;
        foreach ($soci as $socio) {
            $indirizzo = $conPosta ? SollecitoQuoteService::indirizzo($socio) : null;
            if ($indirizzo !== null) {
                $this->email->queueEmail(
                    $associazione->id, $indirizzo, $indirizzo === $socio->email ? $socio->nome_completo : (string) ($socio->tutore_nome ?: $indirizzo), $oggetto,
                    '<p>Ciao,</p><p>'.e($scambio->assegnazione->socio->nome_completo).' cerca chi prenda '.e($this->quando($turno)).'.</p>'
                        .'<p><a href="'.e(route('area-soci.volontariato')).'">Vedi se puoi farlo tu</a>. Il turno va al primo che accetta.</p><p>'.e($associazione->nome).'</p>',
                    $socio->id,
                );
            } elseif ($conTelefono->has($socio->id)) {
                $this->push->accoda($socio, $oggetto);
            } else {
                continue;
            }
            $avvisati++;
        }

        return $avvisati;
    }

    /** @return Builder<ScambioTurno> */
    private function inCorso(string $associazioneId): Builder
    {
        return ScambioTurno::query()->where('associazione_id', $associazioneId)->where('aperto', true)
            ->with(['assegnazione.turno.mansione', 'assegnazione.socio', 'inCambio.turno', 'inCambio.socio', 'sostituto']);
    }

    private function associazione(string $id): Associazione
    {
        return Associazione::query()->findOrFail($id);
    }

    private function impostazioni(string $associazioneId): VolontariatoSettings
    {
        return $this->associazione($associazioneId)->impostazioni(VolontariatoSettings::class);
    }

    private function solo(bool $suo): void
    {
        abort_unless($suo, 403);
    }

    /** Chi decide risponde alla proposta che ha letto, non a una arrivata dopo. */
    private function invariato(bool $uguale): void
    {
        if (! $uguale) {
            $this->errore('Nel frattempo la proposta è cambiata: rileggila e rispondi di nuovo.');
        }
    }

    private function errore(string $testo): never
    {
        throw ValidationException::withMessages(['scambio' => $testo]);
    }
}
