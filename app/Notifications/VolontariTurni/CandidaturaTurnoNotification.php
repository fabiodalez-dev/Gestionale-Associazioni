<?php

namespace App\Notifications\VolontariTurni;

use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;

/**
 * Avvisa l'admin quando un socio si auto-candida a un turno (f.4 del piano
 * "Organizzazione 3"). Inviata solo quando la candidatura resta da
 * confermare (turno senza auto_conferma). Layout email brandizzato per
 * tenant + SMTP del tenant quando configurato.
 */
class CandidaturaTurnoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** @param  bool  $verificaCopertura  il turno chiede l'iscrizione nel registro dei volontari, e manca */
    public function __construct(public readonly TurnoAssegnazione $assegnazione, public readonly bool $verificaCopertura = false) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $turno = $this->assegnazione->turno;
        $socio = $this->assegnazione->socio;

        // Gli avvisi messi in coda prima della 0.23.0 non hanno questo dato
        $verifica = (bool) (get_object_vars($this)['verificaCopertura'] ?? false);

        $message = (new MailMessage)
            ->subject('Nuova candidatura volontario: '.$turno->titolo)
            ->greeting('Ciao,')
            ->line($socio->nome_completo
                .' si è candidato/a al turno "'.$turno->titolo.'" del '.$turno->data->format('d/m/Y').'.')
            ->line('La candidatura è in attesa di conferma.')
            // Che cosa manca lo dice il registro, a chi può aprirlo
            ->lineIf($verifica, 'Prima di confermare controlla la copertura assicurativa per il giorno del turno.')
            ->lineIf($verifica && $notifiable instanceof Utente && $notifiable->can('viewAny', VolontarioRegistro::class), 'Registro dei volontari: '.route('registro-volontari.index'));

        if (Route::has('turni.show')) {
            $message->action('Gestisci il turno', route('turni.show', $turno));
        }

        $message->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica(
            $message,
            $this->assegnazione->associazione()->withoutGlobalScopes()->first()
        );
    }
}
