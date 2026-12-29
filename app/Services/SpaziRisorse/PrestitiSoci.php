<?php

namespace App\Services\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\RichiestaPrestito;
use App\Models\Socio;
use App\Notifications\SpaziRisorse\RichiestaPrestitoNotification;
use App\Services\Calendario\CalendarioAperture;
use App\Settings\PrestitiSettings;
use App\Support\OraItaliana;
use App\Support\SocioInPagina;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/** Prestiti chiesti dai soci: catalogo, coda, approvazione, consegna e proroga. */
class PrestitiSoci
{
    public function __construct(private readonly CalendarioAperture $calendario) {}

    /**
     * Quello che i soci vedono: le categorie scelte, senza i beni fermi e i mezzi.
     *
     * @return Builder<Attrezzatura>
     */
    public function catalogo(Associazione $associazione): Builder
    {
        $impostazioni = $associazione->impostazioni(PrestitiSettings::class);

        return Attrezzatura::allTenants()->where('associazione_id', $associazione->id)
            ->whereIn('categoria', $impostazioni->attivi ? $impostazioni->categorie : [])
            ->whereNotIn('stato', Attrezzatura::STATI_FERMI)->where('mezzo', false);
    }

    /** Pezzi liberi davvero: né in prestito né tenuti da parte per chi deve ritirare. */
    public function liberi(Attrezzatura $bene): int
    {
        return max(0, $bene->quantitaDisponibile() - $this->richieste($bene)->where('stato', RichiestaPrestito::APPROVATA)->count());
    }

    public function inCoda(Attrezzatura $bene): int
    {
        return $this->richieste($bene)->where('stato', RichiestaPrestito::ATTESA)->count();
    }

    /** @throws ValidationException se non può chiederlo, con il motivo */
    public function chiedi(SocioInPagina $pagina, string $beneId, ?string $nota): RichiestaPrestito
    {
        $associazione = $pagina->associazione();
        $richiesta = DB::transaction(function () use ($pagina, $associazione, $beneId, $nota): RichiestaPrestito {
            // Il blocco sul socio mette in fila i doppi clic
            $socio = Socio::query()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($pagina->socio->id);
            $bene = $this->catalogo($associazione)->findOrFail($beneId);
            $this->pretendiCheSiPossa($socio, $bene, $associazione->impostazioni(PrestitiSettings::class));

            return RichiestaPrestito::create([
                'associazione_id' => $associazione->id,
                'attrezzatura_id' => $bene->id,
                'socio_id' => $socio->id,
                'account_id' => $pagina->account?->id,
                'da_tutore' => $pagina->tutela !== null,
                'nota' => $nota,
            ]);
        });
        Notification::send($richiesta->incaricabili('spazi.update'), new RichiestaPrestitoNotification($richiesta));

        return $richiesta;
    }

    /** Rinuncia del socio, prima di ritirare. */
    public function rinuncia(RichiestaPrestito $richiesta): void
    {
        $this->chiudi($richiesta, RichiestaPrestito::ANNULLATA);
    }

    /** Un pezzo viene tenuto da parte e chi l'ha chiesto riceve un'email. */
    public function approva(RichiestaPrestito $richiesta, ?string $risposta): bool
    {
        DB::transaction(function () use ($richiesta, $risposta): void {
            $bene = $this->blocca($richiesta->attrezzatura_id);
            $this->pretendi($richiesta->refresh()->stato === RichiestaPrestito::ATTESA, 'Questa richiesta è già stata gestita.');
            $this->pretendi($this->liberi($bene) > 0, 'Non c\'è un pezzo libero: aspetta che ne torni uno.');
            $richiesta->update(['stato' => RichiestaPrestito::APPROVATA, 'risposta' => $risposta]);
        });

        return $this->avvisa($richiesta);
    }

    public function rifiuta(RichiestaPrestito $richiesta, ?string $risposta): bool
    {
        $this->chiudi($richiesta, RichiestaPrestito::RIFIUTATA, $risposta);

        return $this->avvisa($richiesta);
    }

    /** Il socio ritira: nasce il prestito, con la restituzione in un giorno aperto. */
    public function consegna(RichiestaPrestito $richiesta): PrestitoAttrezzatura
    {
        return DB::transaction(function () use ($richiesta): PrestitoAttrezzatura {
            $bene = $this->blocca($richiesta->attrezzatura_id);
            $this->pretendi($richiesta->refresh()->stato === RichiestaPrestito::APPROVATA, 'Prima approva la richiesta.');
            $this->pretendi($bene->quantitaDisponibile() > 0, 'Non risultano pezzi in sede: registra prima la restituzione.');

            $oggi = OraItaliana::adesso()->startOfDay();
            $giorni = Associazione::query()->findOrFail($richiesta->associazione_id)->impostazioni(PrestitiSettings::class)->giorni;
            $prestito = PrestitoAttrezzatura::create([
                'associazione_id' => $richiesta->associazione_id,
                'attrezzatura_id' => $bene->id,
                'socio_id' => $richiesta->socio_id,
                'quantita' => 1,
                'dal' => $oggi->toDateString(),
                'restituzione_prevista' => $this->calendario->primoGiornoAperto($oggi->addDays($giorni), $bene->sedeId(), $richiesta->associazione_id)->toDateString(),
            ]);
            $richiesta->update(['stato' => RichiestaPrestito::CONSEGNATA, 'chiusa_il' => now(), 'prestito_id' => $prestito->id]);

            return $prestito;
        });
    }

    /** Perché il socio non può prorogare da solo, null se può. */
    public function motivoSenzaProroga(PrestitoAttrezzatura $prestito, PrestitiSettings $impostazioni): ?string
    {
        return match (true) {
            ! $impostazioni->attivi, $prestito->proroghe_socio >= $impostazioni->proroghe => __('Per tenerlo ancora chiedi all\'associazione.'),
            $prestito->isInRitardo() => __('È in ritardo: riportalo o contatta l\'associazione.'),
            $prestito->attrezzatura === null || $this->inCoda($prestito->attrezzatura) > 0 => __('Un\'altra persona lo sta aspettando.'),
            default => null,
        };
    }

    public function prorogaDelSocio(PrestitoAttrezzatura $prestito, Associazione $associazione): PrestitoAttrezzatura
    {
        $impostazioni = $associazione->impostazioni(PrestitiSettings::class);

        return DB::transaction(function () use ($prestito, $impostazioni): PrestitoAttrezzatura {
            $this->blocca($prestito->attrezzatura_id);
            $prestito->refresh();
            $motivo = $prestito->isAttivo() ? $this->motivoSenzaProroga($prestito, $impostazioni) : __('Questo prestito è già chiuso.');
            $this->pretendi($motivo === null, (string) $motivo);
            $prestito->proroghe_socio++;
            $this->prolunga($prestito, $prestito->restituzione_prevista->copy()->addDays($impostazioni->giorni));

            return $prestito;
        });
    }

    /** Sposta la restituzione al primo giorno aperto da quella data, e lo scrive nel registro. */
    public function prolunga(PrestitoAttrezzatura $prestito, CarbonInterface $richiesta, ?Model $autore = null): CarbonInterface
    {
        $precedente = $prestito->restituzione_prevista->toDateString();
        $nuova = $this->calendario->primoGiornoAperto($richiesta, $prestito->sedeId(), $prestito->associazione_id);
        $prestito->update(['restituzione_prevista' => $nuova->toDateString()]);

        activity()->performedOn($prestito)->causedBy($autore)->event('proroga')
            ->withProperties(['da' => $precedente, 'a' => $nuova->toDateString(), 'richiesta' => $richiesta->toDateString()])
            ->log('Proroga del prestito');

        return $nuova;
    }

    /** Il primo della fila, da avvisare quando torna un pezzo. */
    public function prossimo(Attrezzatura $bene): ?RichiestaPrestito
    {
        return $this->richieste($bene)->where('stato', RichiestaPrestito::ATTESA)->orderBy('created_at')->orderBy('id')->first();
    }

    /** @return Builder<RichiestaPrestito> tutte, anche di soci di altre sedi: i pezzi sono gli stessi */
    private function richieste(Attrezzatura $bene): Builder
    {
        return RichiestaPrestito::allTenants()->withoutGlobalScope('sede')->where('attrezzatura_id', $bene->id);
    }

    private function pretendiCheSiPossa(Socio $socio, Attrezzatura $bene, PrestitiSettings $impostazioni): void
    {
        $prestiti = PrestitoAttrezzatura::allTenants()->withoutGlobalScope('sede')->attivi()->where('socio_id', $socio->id);
        $richieste = RichiestaPrestito::allTenants()->withoutGlobalScope('sede')->whereIn('stato', RichiestaPrestito::APERTE)->where('socio_id', $socio->id);

        $this->pretendi(! (clone $prestiti)->where('attrezzatura_id', $bene->id)->exists() && ! (clone $richieste)->where('attrezzatura_id', $bene->id)->exists(), __('Lo hai già in prestito o lo hai già chiesto.'));
        $this->pretendi(! $impostazioni->blocca_ritardo || ! (clone $prestiti)->inRitardo()->exists(), __('Hai un prestito in ritardo: riportalo prima di chiederne altri.'));
        $this->pretendi((clone $prestiti)->count() + (clone $richieste)->count() < $impostazioni->massimo, __('Puoi avere al massimo :numero fra prestiti e richieste.', ['numero' => $impostazioni->massimo]));
    }

    private function chiudi(RichiestaPrestito $richiesta, string $stato, ?string $risposta = null): void
    {
        DB::transaction(function () use ($richiesta, $stato, $risposta): void {
            $this->blocca($richiesta->attrezzatura_id);
            $this->pretendi(in_array($richiesta->refresh()->stato, RichiestaPrestito::APERTE, true), __('Questa richiesta è già stata gestita.'));
            $richiesta->update(['stato' => $stato, 'chiusa_il' => now()] + ($risposta === null ? [] : ['risposta' => $risposta]));
        });
    }

    /** @return bool falso se non c'è un indirizzo a cui scrivere */
    private function avvisa(RichiestaPrestito $richiesta): bool
    {
        $indirizzo = $richiesta->indirizzoRisposta();
        if ($indirizzo !== null) {
            Notification::route('mail', $indirizzo)->notify(new RichiestaPrestitoNotification($richiesta));
        }

        return $indirizzo !== null;
    }

    /** Il bene è il semaforo: due approvazioni insieme non danno lo stesso pezzo. */
    private function blocca(string $beneId): Attrezzatura
    {
        return Attrezzatura::allTenants()->lockForUpdate()->findOrFail($beneId);
    }

    private function pretendi(bool $vero, string $messaggio): void
    {
        if (! $vero) {
            throw ValidationException::withMessages(['prestito' => $messaggio]);
        }
    }
}
