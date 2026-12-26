<?php

namespace App\Notifications\SpaziRisorse;

use App\Models\Associazione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Agli amministratori: i controlli di mezzi e attrezzature da fare. */
class ControlliInScadenzaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Righe nell'email; le altre si vedono nello scadenzario. */
    private const RIGHE_EMAIL = 30;

    /**
     * @param  list<array{bene: string, tipo: string, data: string}>  $righe
     */
    public function __construct(public Associazione $associazione, public array $righe) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $totale = count($this->righe);
        $messaggio = (new MailMessage)
            ->subject($totale === 1 ? "Da fare: {$this->righe[0]['tipo']}, {$this->righe[0]['bene']}" : "{$totale} controlli di mezzi e attrezzature da fare")
            ->greeting('Ciao!')
            ->line($totale === 1 ? 'C\'è un controllo da fare:' : 'Ci sono controlli da fare:');
        foreach (array_slice($this->righe, 0, self::RIGHE_EMAIL) as $riga) {
            $messaggio->line("- {$riga['bene']}: {$riga['tipo']}, {$riga['data']}");
        }
        if ($totale > self::RIGHE_EMAIL) {
            $messaggio->line('… e altri '.($totale - self::RIGHE_EMAIL).'.');
        }
        $messaggio->action('Apri lo scadenzario', route('scadenzario.index', ['tipo' => 'attrezzatura']))->salutation('— '.config('app.name'));

        return TenantNotificationMailer::applica($messaggio, $this->associazione);
    }
}
