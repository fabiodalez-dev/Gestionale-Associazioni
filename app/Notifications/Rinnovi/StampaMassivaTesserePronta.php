<?php

namespace App\Notifications\Rinnovi;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Pdf\PdfABlocchi;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Fine della stampa massiva tessere in coda (#58), a chi l'ha chiesta:
 * link firmato allo ZIP dei PDF oppure, con $url null, avviso che la
 * stampa non è riuscita.
 */
class StampaMassivaTesserePronta extends Notification
{
    public function __construct(
        public string $lotto,
        public ?string $url,
        public int $tessere,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = Associazione::query()->find($notifiable->associazione_id ?? null);

        $message = $this->url === null
            ? (new MailMessage)
                ->subject('Stampa massiva delle tessere non riuscita')
                ->greeting('Ciao,')
                ->line('La stampa delle tessere messa in coda non è andata a buon fine. Riprova dalla lista delle tessere; se il problema resta, restringi i filtri e stampa in più volte.')
            : (new MailMessage)
                ->subject('Le tessere da stampare sono pronte')
                ->greeting('Ciao,')
                ->line("La stampa di {$this->tessere} tessere è pronta: è uno ZIP con più PDF, da stampare in ordine.")
                ->action('Scarica lo ZIP', $this->url)
                ->line('Il link vale '.PdfABlocchi::ORE_CONSERVAZIONE_TMP.' ore e richiede di essere entrati nel gestionale con il tuo utente.');

        return TenantNotificationMailer::applica($message->salutation('Il gestionale'), $associazione);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'stampa_massiva_tessere',
            'lotto' => $this->lotto,
            'url' => $this->url,
            'tessere' => $this->tessere,
            'riuscita' => $this->url !== null,
        ];
    }
}
