<?php

namespace App\Notifications\VolontariTurni;

use App\Models\Associazione;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Agli amministratori: le abilitazioni di cui oggi è partito il promemoria. */
class AbilitazioniInScadenzaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Righe nell'email; le altre si vedono nella tabella. */
    private const RIGHE_EMAIL = 30;

    /**
     * @param  list<array{persona: string, tipo: string, scade: string}>  $righe
     */
    public function __construct(public Associazione $associazione, public array $righe) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $totale = count($this->righe);
        $messaggio = (new MailMessage)
            ->subject(($totale === 1 ? '1 abilitazione in scadenza' : "{$totale} abilitazioni in scadenza")." — {$this->associazione->nome}")
            ->greeting('Ciao!')
            ->line($totale === 1 ? 'Sta per scadere:' : 'Stanno per scadere:');
        foreach (array_slice($this->righe, 0, self::RIGHE_EMAIL) as $riga) {
            $messaggio->line("- {$riga['persona']}: {$riga['tipo']}, {$riga['scade']}");
        }
        if ($totale > self::RIGHE_EMAIL) {
            $messaggio->line('… e altre '.($totale - self::RIGHE_EMAIL).'.');
        }

        return $messaggio->action('Apri le abilitazioni', route('abilitazioni.index'))->salutation('— '.config('app.name'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'abilitazioni_in_scadenza',
            'associazione_id' => $this->associazione->id,
            'totale' => count($this->righe),
        ];
    }
}
