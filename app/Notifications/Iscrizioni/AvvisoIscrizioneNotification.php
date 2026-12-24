<?php

namespace App\Notifications\Iscrizioni;

use App\Models\RichiestaIscrizione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Avvisi sui termini di una domanda di iscrizione e sul ricorso contro il
 * rifiuto, alla segreteria o a chi ha fatto la domanda.
 */
class AvvisoIscrizioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $righe
     */
    public function __construct(
        public RichiestaIscrizione $richiesta,
        public string $tipo,
        public string $oggetto,
        public array $righe,
        public ?string $url = null,
        public string $pulsante = 'Apri',
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $messaggio = (new MailMessage)->subject($this->oggetto)->greeting('Ciao,');
        foreach ($this->righe as $riga) {
            $messaggio->line($riga);
        }
        if ($this->url !== null) {
            $messaggio->action($this->pulsante, $this->url);
        }

        return TenantNotificationMailer::applica($messaggio->salutation('A presto!'), $this->richiesta->associazione);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => $this->tipo, 'richiesta_id' => $this->richiesta->id, 'messaggio' => $this->oggetto];
    }
}
