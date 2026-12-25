<?php

namespace App\Notifications\Struttura;

use App\Http\Controllers\Membri\DocumentiSociController;
use App\Models\RichiestaConsultazione;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Richiesta di vedere un libro sociale: alla segreteria quando arriva, a chi l'ha fatta quando ha risposta. */
class ConsultazioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public RichiestaConsultazione $richiesta) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Utente ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->richiesta;
        $libro = RichiestaConsultazione::LIBRI[$r->libro] ?? $r->libro;
        $messaggio = (new MailMessage)->greeting('Ciao')->salutation($r->associazione->nome ?? '');

        if ($notifiable instanceof Utente) {
            $messaggio->subject('Richiesta di consultazione — '.$libro)
                ->line($r->richiedente.' chiede di consultare: '.$libro.'.')
                ->action('Rispondi', route('consultazioni.show', $r));
            if ($r->entro_il !== null) {
                $messaggio->line('Rispondi entro il '.$r->entro_il->format('d/m/Y').'.');
            }

            return TenantNotificationMailer::applica($messaggio, $r->associazione);
        }

        $messaggio->subject('Risposta alla tua richiesta di consultazione')
            ->line(match ($r->esito) {
                RichiestaConsultazione::ESITO_APPUNTAMENTO => $libro.': ti aspettiamo il '.$r->appuntamento_il?->format('d/m/Y').' alle '.$r->appuntamento_il?->format('H:i').'.',
                RichiestaConsultazione::ESITO_COPIA => $libro.': puoi aprire la copia fino al '.$r->copia_scade_il?->timezone('Europe/Rome')->format('d/m/Y H:i').'. Riporta il tuo nome ed è per uso personale.',
                default => $libro.': la richiesta non è stata accolta.',
            });
        if (filled($r->risposta)) {
            $messaggio->line($r->risposta);
        }
        if ($r->esito === RichiestaConsultazione::ESITO_COPIA) {
            $messaggio->action('Apri la copia', DocumentiSociController::linkCopia($r));
        }

        return TenantNotificationMailer::applica($messaggio, $r->associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'consultazione', 'richiesta_id' => $this->richiesta->id, 'richiedente' => $this->richiesta->richiedente];
    }
}
