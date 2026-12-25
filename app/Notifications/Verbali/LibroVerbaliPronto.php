<?php

namespace App\Notifications\Verbali;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Pdf\PdfABlocchi;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Libro dei verbali pronto da scaricare; con $url null, non riuscito.
 */
class LibroVerbaliPronto extends Notification
{
    public function __construct(public ?string $url) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $messaggio = (new MailMessage)->greeting('Ciao,');
        $this->url === null
            ? $messaggio->subject('Libro dei verbali non riuscito')
                ->line('Il libro dei verbali che hai chiesto non è andato a buon fine. Riprova dalla pagina dei verbali.')
            : $messaggio->subject('Il libro dei verbali è pronto')
                ->line('Il libro dei verbali che hai chiesto è pronto.')
                ->action('Scarica il PDF', $this->url)
                ->line('Il link vale '.PdfABlocchi::ORE_CONSERVAZIONE_TMP.' ore e richiede di essere entrati nel gestionale con il tuo utente.');

        return TenantNotificationMailer::applica($messaggio->salutation('Il gestionale'), Associazione::query()->find($notifiable->associazione_id ?? null));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'libro_verbali', 'url' => $this->url, 'riuscita' => $this->url !== null];
    }
}
