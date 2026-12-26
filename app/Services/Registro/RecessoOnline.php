<?php

namespace App\Services\Registro;

use App\Models\Cessazione;
use App\Models\RichiestaRecesso;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Registro\RecessoNotification;
use App\Settings\RecessoSettings;
use App\Support\SocioInPagina;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Dimissioni online: richiesta, conferma, ritiro. Lo stato del socio non
 * cambia mai qui: la cessazione la registra la segreteria (CessazioneService).
 */
class RecessoOnline
{
    /** Si può chiedere adesso: funzione accesa e socio che la segreteria può far cessare. */
    public function disponibile(Socio $socio): bool
    {
        return $socio->partecipaAllaVitaSociale()
            && in_array($socio->stato, CessazioneService::STATI_AMMESSI, true)
            && $socio->associazione?->impostazioni(RecessoSettings::class)->attivo === true;
    }

    public function aperta(Socio $socio): ?RichiestaRecesso
    {
        return RichiestaRecesso::query()->withoutGlobalScopes()->aperte()->where('socio_id', $socio->id)->first();
    }

    /** La pagina serve anche a funzione spenta, se c'è una richiesta da ritirare. */
    public function visibile(Socio $socio): bool
    {
        return $this->disponibile($socio) || ($socio->partecipaAllaVitaSociale() && $this->aperta($socio) !== null);
    }

    /** Chi l'ha scritta, oppure chi può agire per il socio se l'autore non può più. */
    public function puoRitirare(SocioInPagina $pagina, RichiestaRecesso $richiesta): bool
    {
        return $pagina->scrittaDaMe($richiesta->account_id, $richiesta->da_tutore)
            || ($pagina->puoConfermare() && ! $richiesta->autoreValido());
    }

    /**
     * Con la password la richiesta parte subito; altrimenti aspetta il link.
     *
     * @return RichiestaRecesso|null null se ce n'è già una aperta
     */
    public function chiedi(SocioInPagina $pagina, ?string $motivo, bool $confermata): ?RichiestaRecesso
    {
        $richiesta = DB::transaction(function () use ($pagina, $motivo, $confermata): ?RichiestaRecesso {
            $this->blocca($pagina->socio->id);
            if ($this->aperta($pagina->socio) !== null) {
                return null;
            }
            // Una richiesta mai confermata dalla stessa persona è superata da questa
            RichiestaRecesso::query()->withoutGlobalScopes()->where('socio_id', $pagina->socio->id)->where('account_id', $pagina->account?->id)->whereNull('confermata_at')->delete();

            return RichiestaRecesso::create([
                'associazione_id' => $pagina->socio->associazione_id,
                'socio_id' => $pagina->socio->id,
                'account_id' => $pagina->account?->id,
                'da_tutore' => $pagina->tutela !== null,
                'richiedente' => mb_substr($pagina->nome(), 0, 200),
                'motivo' => $motivo,
                'confermata_at' => $confermata ? now() : null,
            ]);
        });
        if ($richiesta !== null) {
            $confermata ? $this->arrivata($richiesta) : $this->avvisa($richiesta, RecessoNotification::LINK);
        }

        return $richiesta;
    }

    /** Conferma dal link; false se nel frattempo non si può più. */
    public function conferma(RichiestaRecesso $richiesta): bool
    {
        $fatto = DB::transaction(function () use ($richiesta): bool {
            $socio = $this->blocca($richiesta->socio_id);
            $attuale = RichiestaRecesso::query()->withoutGlobalScopes()->find($richiesta->id);
            if ($attuale === null || $attuale->confermata_at !== null || ! $this->disponibile($socio) || ! $attuale->autoreValido() || $this->aperta($socio) !== null) {
                return false;
            }

            return $attuale->update(['confermata_at' => now()]);
        });
        if ($fatto) {
            $this->arrivata($richiesta->refresh());
        }

        return $fatto;
    }

    /** Ritiro da parte di chi ha chiesto o, con $utente, segnato dalla segreteria. */
    public function ritira(RichiestaRecesso $richiesta, ?Utente $utente = null): bool
    {
        $fatto = DB::transaction(function () use ($richiesta, $utente): bool {
            // Stesso blocco della registrazione: vince chi arriva prima
            $this->blocca($richiesta->socio_id);

            return RichiestaRecesso::query()->withoutGlobalScopes()->aperte()->find($richiesta->id)?->update(['ritirata_at' => now(), 'ritirata_da' => $utente?->id]) === true;
        });
        if ($fatto && $utente !== null) {
            $this->avvisa($richiesta, RecessoNotification::RITIRATA);
        }

        return $fatto;
    }

    /**
     * Chiude le richieste del socio dentro la transazione della cessazione.
     *
     * @return list<RichiestaRecesso>
     *
     * @throws CessazioneNonAmmessaException se la richiesta da cui si è partiti è stata ritirata
     */
    public function chiudi(Cessazione $cessazione, ?string $richiestaId): array
    {
        $this->blocca($cessazione->socio_id);
        $aperte = RichiestaRecesso::query()->withoutGlobalScopes()->aperte()->where('socio_id', $cessazione->socio_id)->get();
        if ($richiestaId !== null && ! $aperte->contains('id', $richiestaId)) {
            throw CessazioneNonAmmessaException::recessoRitirato();
        }

        return array_values($aperte->each(fn (RichiestaRecesso $r) => $r->update(['registrata_at' => now(), 'cessazione_id' => $cessazione->id]))->all());
    }

    public function avvisa(RichiestaRecesso $richiesta, string $passo): void
    {
        $indirizzo = $richiesta->indirizzo();
        if ($indirizzo !== null) {
            Notification::route('mail', $indirizzo)->notify(new RecessoNotification($richiesta, $passo));
        }
    }

    private function arrivata(RichiestaRecesso $richiesta): void
    {
        $this->avvisa($richiesta, RecessoNotification::RICEVUTA);
        Notification::send(
            Utente::query()->where('associazione_id', $richiesta->associazione_id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get(),
            new RecessoNotification($richiesta, RecessoNotification::RICEVUTA),
        );
    }

    /** Primo passo di ogni scrittura, anche della cessazione: chi arriva dopo aspetta. */
    public function blocca(string $socioId): Socio
    {
        return Socio::allTenants()->withoutGlobalScope('sede')->withTrashed()->lockForUpdate()->findOrFail($socioId);
    }
}
