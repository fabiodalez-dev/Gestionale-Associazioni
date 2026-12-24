<?php

namespace App\Notifications\Struttura;

use App\Models\Associazione;
use App\Models\Esportazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Archivio completo: chiesto (agli altri amministratori), pronto o non riuscito (a chi l'ha chiesto). */
class EsportazioneNotification extends Notification
{
    /** @param  'chiesta'|'pronta'|'errore'  $esito */
    public function __construct(public Associazione $associazione, public string $esito, public string $chi = '') {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = route('esportazione.index');
        $messaggio = (new MailMessage)->greeting('Ciao!');
        $messaggio = match ($this->esito) {
            'chiesta' => $messaggio->subject('È stato chiesto l\'archivio completo dei dati')
                ->line($this->chi.' ha chiesto una copia di tutti i dati di '.$this->associazione->nome.'.')
                ->line('Se non te l\'aspettavi parlane subito con chi l\'ha chiesta.')
                ->action('Vedi le richieste', $url),
            'pronta' => $messaggio->subject('L\'archivio dei dati è pronto')
                ->line('Puoi scaricarlo per '.Esportazione::ORE.' ore, poi si cancella da solo. Ti chiederemo di nuovo password e codice.')
                ->action('Vai all\'archivio', $url),
            default => $messaggio->subject('Archivio dei dati non riuscito')
                ->line('La preparazione dell\'archivio si è fermata. Riprova; se il problema resta, controlla lo spazio su disco.')
                ->action('Riprova', $url),
        };

        return TenantNotificationMailer::applica($messaggio->salutation('— '.config('app.name')), $this->associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'esportazione', 'associazione_id' => $this->associazione->id, 'esito' => $this->esito, 'chi' => $this->chi];
    }
}
