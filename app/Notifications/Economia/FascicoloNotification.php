<?php

namespace App\Notifications\Economia;

use App\Models\Associazione;
use App\Models\Esportazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Fascicolo dell'esercizio pronto o non riuscito, a chi l'ha chiesto. */
class FascicoloNotification extends Notification
{
    /** @param  'pronta'|'errore'  $esito */
    public function __construct(public Associazione $associazione, public string $esito, public string $esercizio) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $pronto = $this->esito === 'pronta';
        $messaggio = (new MailMessage)
            ->greeting('Ciao!')
            ->subject($pronto ? 'Il fascicolo dell\'esercizio è pronto' : 'Fascicolo dell\'esercizio non riuscito')
            ->line($pronto
                ? 'Il fascicolo del '.$this->esercizio.' di '.$this->associazione->nome.' si può scaricare per '.Esportazione::ORE.' ore, poi si cancella da solo. Ti chiederemo di nuovo password e codice.'
                : 'La preparazione del fascicolo del '.$this->esercizio.' si è fermata. Riprova; se il problema resta, scrivi all\'amministratore.')
            ->action($pronto ? 'Vai al fascicolo' : 'Riprova', route('fascicolo.index'))
            ->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica($messaggio, $this->associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'fascicolo', 'associazione_id' => $this->associazione->id, 'esito' => $this->esito, 'esercizio' => $this->esercizio];
    }
}
