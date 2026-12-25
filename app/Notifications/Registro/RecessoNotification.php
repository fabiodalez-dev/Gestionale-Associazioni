<?php

namespace App\Notifications\Registro;

use App\Models\RichiestaRecesso;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/** Dimissioni online: alla segreteria quando arrivano, a chi le ha chieste a ogni passo. */
class RecessoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const LINK = 'link';

    public const RICEVUTA = 'ricevuta';

    public const RITIRATA = 'ritirata';

    public const REGISTRATA = 'registrata';

    /** Minuti di validità del link di conferma. */
    private const MINUTI = 60;

    public function __construct(public RichiestaRecesso $richiesta, public string $passo) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Utente ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->richiesta;
        $nome = $r->socio()->withoutGlobalScopes()->first()->nome_completo ?? '';
        $messaggio = (new MailMessage)->greeting('Ciao')->salutation($r->associazione->nome ?? '');

        if ($notifiable instanceof Utente) {
            return TenantNotificationMailer::applica($messaggio->subject('Dimissioni online — '.$nome)
                ->line($r->richiedente.' chiede di lasciare l\'associazione.')
                ->line('Lo stato del socio non è cambiato: cambia quando registri la cessazione.')
                ->action('Apri le cessazioni', route('cessazioni.index')), $r->associazione);
        }

        match ($this->passo) {
            self::LINK => $messaggio->subject('Conferma la richiesta di lasciare l\'associazione')
                ->line('Abbiamo ricevuto la richiesta di dimissioni per '.$nome.'. Per inviarla alla segreteria aprila e confermala entro un\'ora.')
                ->action('Conferma la richiesta', URL::temporarySignedRoute('recesso.link', now()->addMinutes(self::MINUTI), ['richiesta' => $r->id]))
                ->line('Se non l\'hai chiesto tu, ignora questa email: non succede niente.'),
            self::RICEVUTA => $messaggio->subject('Richiesta di dimissioni ricevuta')
                ->line('La richiesta di dimissioni per '.$nome.' è arrivata alla segreteria.')
                ->line('Puoi ritirarla dalla stessa pagina finché la segreteria non registra l\'uscita. Se non l\'hai chiesto tu, avvisa subito la segreteria.'),
            self::RITIRATA => $messaggio->subject('Richiesta di dimissioni chiusa')
                ->line('La segreteria ha segnato come ritirata la richiesta di dimissioni per '.$nome.': non è cambiato niente. Se non è quello che volevi, scrivi alla segreteria.'),
            default => $messaggio->subject('Dimissioni registrate')
                ->line('Le dimissioni di '.$nome.' sono state registrate con effetto dal '.$r->cessazione()->withoutGlobalScopes()->first()?->data->format('d/m/Y').'.'),
        };

        return TenantNotificationMailer::applica($messaggio, $r->associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'recesso', 'richiesta_id' => $this->richiesta->id, 'richiedente' => $this->richiesta->richiedente];
    }
}
