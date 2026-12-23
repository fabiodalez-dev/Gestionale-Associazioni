<?php

namespace App\Notifications\Moduli;

use App\Models\FirmaDocumento;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Copia del documento a chi ha firmato.
 */
class DocumentoFirmatoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public FirmaDocumento $firma) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $richiesta = $this->firma->richiesta;
        $messaggio = (new MailMessage)
            ->subject('Hai firmato: '.$richiesta?->titolo)
            ->greeting('Ciao '.$this->firma->socio?->nome.',')
            ->line('la firma è registrata il '.$this->firma->firmato_il?->timezone('Europe/Rome')->format('d/m/Y \\a\\l\\l\\e H:i').'. In allegato trovi il documento.');
        $pdf = $richiesta?->contenuto();
        if ($pdf !== null) {
            $messaggio->attachData($pdf, 'documento.pdf', ['mime' => 'application/pdf']);
        }

        return $this->firma->associazione === null ? $messaggio : TenantNotificationMailer::applica($messaggio, $this->firma->associazione);
    }
}
