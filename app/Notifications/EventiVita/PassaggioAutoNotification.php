<?php

namespace App\Notifications\EventiVita;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Cambia qualcosa in un'auto: a chi guida o a chi ha il posto. Solo testo, senza
 * modelli: quando parte, il posto può non esserci più. I telefoni restano nella pagina.
 */
class PassaggioAutoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const PRESO = 'preso';

    public const LASCIATO = 'lasciato';

    public const TOLTO = 'tolto';

    public const RITIRATO = 'ritirato';

    public function __construct(
        public string $momento,
        public string $associazioneId,
        public string $titolo,
        public string $quando,
        public string $chi,
        public string $pagina,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = Associazione::query()->find($this->associazioneId);
        $per = '«'.$this->titolo.'», '.$this->quando;
        [$oggetto, $testo] = match ($this->momento) {
            self::PRESO => ['Un posto preso nella tua auto', $this->chi.' viene in auto con te: '.$per.'.'],
            self::LASCIATO => ['Un posto libero nella tua auto', $this->chi.' non viene più in auto con te: '.$per.'.'],
            self::TOLTO => ['Il tuo posto in auto non c\'è più', $this->chi.' non può più portarti: '.$per.'.'],
            default => ['Il passaggio in auto è annullato', $this->chi.' non offre più il passaggio: '.$per.'.'],
        };
        $messaggio = (new MailMessage)->subject($oggetto.' – '.$this->titolo)->greeting('Ciao')->line($testo)
            ->action(in_array($this->momento, [self::TOLTO, self::RITIRATO], true) ? 'Cerca un altro passaggio' : 'Vedi i passaggi', $this->pagina)
            ->salutation($associazione->nome ?? '');

        return TenantNotificationMailer::applica($messaggio, $associazione);
    }
}
