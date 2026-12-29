<?php

namespace App\Notifications\Accounts;

use App\Models\Account;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Reset password per gli account del frontend pubblico (broker 'accounts').
 *
 * Link verso pubblico.password.reset del tenant; invio con l'SMTP del
 * tenant se configurato, altrimenti col mailer di default.
 */
class ResetPasswordAccount extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $token) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        /** @var Account $notifiable */
        $associazione = $notifiable->associazione;

        // Link costruito da APP_URL, mai dall'Host della richiesta (password reset poisoning)
        $url = rtrim((string) config('app.url'), '/').route('pubblico.password.reset', [
            'associazione' => $associazione?->slug,
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false);

        $scadenza = (int) config('auth.passwords.accounts.expire', 60);

        $message = (new MailMessage)
            ->subject(__('Reimposta la tua password — :associazione', ['associazione' => $associazione->nome ?? __('Eventi')]))
            ->greeting(__('Ciao :nome,', ['nome' => $notifiable->nome]))
            ->line(__('abbiamo ricevuto una richiesta di reimpostazione della password per il tuo account.'))
            ->action(__('Reimposta password'), $url)
            ->line(__('Il link è valido per :minuti minuti.', ['minuti' => $scadenza]))
            ->line(__('Se non hai richiesto tu la reimpostazione, ignora questa email: la tua password resterà invariata.'))
            ->salutation(__('A presto!'));

        return TenantNotificationMailer::applica($message, $associazione);
    }
}
