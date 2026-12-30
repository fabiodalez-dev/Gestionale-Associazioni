<?php

namespace App\Notifications\Moduli;

use App\Models\FirmaDocumento;
use App\Models\SchedaMinore;
use App\Models\VerbaleFirmatario;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Codice monouso per firmare.
 */
class CodiceFirmaNotification extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Il codice dura poco: o arriva subito o non serve più. */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 120];

    public function __construct(public FirmaDocumento|SchedaMinore|VerbaleFirmatario $firma, public string $codice) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $titolo = match (true) {
            $this->firma instanceof SchedaMinore => 'Scheda riservata del minore',
            $this->firma instanceof VerbaleFirmatario => $this->firma->verbale?->nomeCompleto(),
            default => $this->firma->richiesta?->titolo,
        };
        $messaggio = (new MailMessage)
            ->subject('Il codice per firmare')
            ->greeting('Ciao,')
            ->line('per firmare «'.$titolo.'» scrivi questo codice nella pagina di firma:')
            ->line('**'.$this->codice.'**')
            ->line('Vale 10 minuti. Se non stai firmando nulla, ignora questa email.');

        return $this->firma->associazione === null ? $messaggio : TenantNotificationMailer::applica($messaggio, $this->firma->associazione);
    }
}
