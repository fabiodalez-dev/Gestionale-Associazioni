<?php

namespace App\Services\Iscrizioni;

use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Iscrizioni\AvvisoIscrizioneNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Ricorso contro il rifiuto di una domanda di iscrizione: il richiedente lo
 * presenta dal link ricevuto via email, la segreteria lo porta in assemblea
 * e registra l'esito. Le notifiche partono dopo il commit, best-effort.
 */
class RicorsoIscrizioneService
{
    /** Testo nell'ordine del giorno: senza nome, i soci lo leggono nell'area riservata. */
    public const PUNTO_ODG = 'Ricorso contro il rifiuto di una domanda di iscrizione';

    /** @param  string|null  $ricevuto  giorno in cui la segreteria lo ha ricevuto a mano o per posta: conta quello, non quando lo scrive */
    public function chiedi(RichiestaIscrizione $richiesta, ?string $motivi, ?string $ricevuto = null): void
    {
        $aggiornata = $this->conBlocco($richiesta, function (RichiestaIscrizione $r) use ($motivi, $ricevuto): void {
            if (! $r->ricorsoAperto($ricevuto)) {
                throw ValidationException::withMessages(['motivi' => 'Il ricorso è già stato presentato o il termine è passato.']);
            }
            $r->forceFill(['ricorso_chiesto_il' => $ricevuto === null ? now() : Carbon::parse($ricevuto, 'Europe/Rome')->setTime(12, 0)->utc(), 'ricorso_motivi' => $motivi])->save();
        });
        if ($ricevuto !== null) {
            return;
        }

        $this->avvisa(fn () => Notification::send(
            Utente::query()->where('associazione_id', $aggiornata->associazione_id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get(),
            new AvvisoIscrizioneNotification($aggiornata, 'ricorso_iscrizione_ricevuto', 'Ricorso contro un rifiuto di iscrizione', [
                $aggiornata->nomeRichiedente().' chiede che sulla sua domanda di iscrizione decida l\'assemblea.',
                'Inserisci il ricorso nell\'ordine del giorno della prossima assemblea dalla pagina Richieste iscrizione.',
            ], route('richieste-iscrizione.index'), 'Vedi il ricorso'),
        ), $aggiornata);
    }

    public function inserisciInOdg(RichiestaIscrizione $richiesta, Riunione $riunione): void
    {
        if (! $riunione->isAssemblea() || $riunione->stato !== Riunione::STATO_PIANIFICATA) {
            throw ValidationException::withMessages(['riunione_id' => 'Scegli un\'assemblea non ancora svolta.']);
        }

        $this->conBlocco($richiesta, function (RichiestaIscrizione $r) use ($riunione): void {
            $this->richiediDaDecidere($r);
            if ($r->ricorso_riunione_id === $riunione->id) {
                return;
            }
            $riunione = Riunione::query()->lockForUpdate()->findOrFail($riunione->id);
            $odg = is_array($riunione->odg) ? $riunione->odg : [];
            $odg[] = ['punto' => self::PUNTO_ODG, 'descrizione' => 'Domanda ricevuta il '.$r->dataDomanda()?->format('d/m/Y').', rifiutata il '.$r->gestita_at?->timezone('Europe/Rome')->format('d/m/Y').'.'];
            $riunione->update(['odg' => $odg]);
            $r->forceFill(['ricorso_riunione_id' => $riunione->id])->save();
        });
    }

    public function decidi(RichiestaIscrizione $richiesta, string $esito, string $data): void
    {
        $aggiornata = $this->conBlocco($richiesta, function (RichiestaIscrizione $r) use ($esito, $data): void {
            $this->richiediDaDecidere($r);
            $r->forceFill(['ricorso_esito' => $esito, 'ricorso_deciso_il' => $data])->save();
            // La scheda conservata torna fra quelle da completare
            if ($esito === RichiestaIscrizione::RICORSO_ACCOLTO && $r->socio_id !== null) {
                Socio::allTenants()->whereKey($r->socio_id)->where('stato', Socio::STATO_NON_AMMESSO)->first()?->update(['stato' => Socio::STATO_IN_ATTESA]);
            }
        });

        $accolto = $esito === RichiestaIscrizione::RICORSO_ACCOLTO;
        $associazione = $aggiornata->associazione;
        $conScheda = $aggiornata->socio_id !== null;
        $moduloAperto = ! $conScheda && $associazione !== null && filled($associazione->slug) && $associazione->frontend_pubblico_attivo && $associazione->iscrizioni()->iscrizioni_socio_aperte;
        $avviso = new AvvisoIscrizioneNotification($aggiornata, 'ricorso_iscrizione_deciso', 'Esito del tuo ricorso — '.($associazione->nome ?? 'Associazione'), [
            'il '.$aggiornata->ricorso_deciso_il?->format('d/m/Y').' è stato '.($accolto ? 'accolto' : 'respinto').' il tuo ricorso sulla domanda di iscrizione a "'.($associazione->nome ?? 'Associazione').'".',
            $accolto
                ? ($conScheda ? 'La segreteria completa ora la tua iscrizione: se servono altri dati ti contatta.'
                    : 'La scheda creata con la prima domanda è stata eliminata al rifiuto: per completare l\'iscrizione '.($moduloAperto ? 'compila di nuovo il modulo.' : 'rispondi a questa email.'))
                : 'La domanda resta non approvata. Per chiarimenti rispondi a questa email.',
        ], $accolto && $moduloAperto ? route('pubblico.iscriviti', $associazione) : null, 'Compila il modulo');

        $this->avvisa(function () use ($aggiornata, $avviso): void {
            $account = $aggiornata->account()->withoutGlobalScope('associazione')->first();
            $email = $aggiornata->dati_form['email'] ?? null;
            if ($account !== null) {
                $account->notify($avviso);
            } elseif (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Notification::route('mail', $email)->notify($avviso);
            }
        }, $aggiornata);
    }

    /**
     * @param  callable(RichiestaIscrizione): void  $modifica
     */
    private function conBlocco(RichiestaIscrizione $richiesta, callable $modifica): RichiestaIscrizione
    {
        return DB::transaction(function () use ($richiesta, $modifica): RichiestaIscrizione {
            $bloccata = RichiestaIscrizione::query()->withoutGlobalScope('associazione')->lockForUpdate()->findOrFail($richiesta->id);
            $modifica($bloccata);

            return $bloccata;
        });
    }

    private function richiediDaDecidere(RichiestaIscrizione $richiesta): void
    {
        if (! $richiesta->ricorsoDaDecidere()) {
            throw ValidationException::withMessages(['ricorso' => 'Non c\'è un ricorso da decidere per questa domanda.']);
        }
    }

    private function avvisa(callable $invio, RichiestaIscrizione $richiesta): void
    {
        try {
            $invio();
        } catch (Throwable $e) {
            Log::error('Ricorso di iscrizione: notifica non inviata', ['richiesta_id' => $richiesta->id, 'error' => $e->getMessage()]);
        }
    }
}
