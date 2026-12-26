<?php

namespace App\Notifications\Registro;

use App\Models\Quota;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Pagamenti\BonificoQuota;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Preavviso di decadenza per morosità, con il testo scritto dall'associazione. */
class PreavvisoDecadenzaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Quota $quota, public string $testo, public ?string $paymentUrl) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $messaggio = (new MailMessage)->subject('Quota '.$this->quota->annoScritto().' non pagata: preavviso di decadenza da socio');
        foreach (preg_split('/\R+/', trim($this->testo)) ?: [] as $riga) {
            $messaggio->line($riga);
        }
        $bonifico = app(BonificoQuota::class)->testo($this->quota);
        if ($bonifico !== '') {
            $messaggio->line($bonifico);
        }
        if ($this->paymentUrl !== null) {
            $messaggio->action('Paga la quota', $this->paymentUrl);
        }

        return TenantNotificationMailer::applica($messaggio, $this->quota->associazione, $notifiable instanceof Socio ? $notifiable : null);
    }
}
