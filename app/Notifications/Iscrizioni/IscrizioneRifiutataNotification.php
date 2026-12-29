<?php

namespace App\Notifications\Iscrizioni;

use App\Models\RichiestaIscrizione;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Richiesta di iscrizione socio rifiutata dall'admin (motivo obbligatorio,
 * riportato all'account). Il socio preiscritto è stato eliminato: l'account
 * può inviare una nuova richiesta dal form pubblico.
 *
 * Destinatario: l'Account del frontend pubblico. database + mail per tenant.
 */
class IscrizioneRifiutataNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public RichiestaIscrizione $richiesta) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * Email di esito negativo, indirizzata con il nome dell'account o, per
     * l'ospite, con quello del modulo.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->richiesta->associazione;

        // Account: nome dell'account; ospite (invio on-demand): nome dal modulo
        $nome = trim((string) ($notifiable->nome ?? $this->richiesta->dati_form['nome'] ?? ''));

        $nomeAssociazione = $associazione->nome ?? 'Associazione';

        $message = (new MailMessage)
            ->subject(__('Richiesta di iscrizione non approvata — :associazione', ['associazione' => $nomeAssociazione]))
            ->greeting($nome !== '' ? __('Ciao :nome,', ['nome' => $nome]) : __('Ciao,'))
            ->line(__('la tua richiesta di iscrizione a ":associazione" non è stata approvata.', ['associazione' => $nomeAssociazione]));

        if (filled($this->richiesta->motivo_rifiuto)) {
            $message->line(__('Motivo: :motivo.', ['motivo' => $this->richiesta->motivo_rifiuto]));
        }

        $ricorso = $this->richiesta->linkRicorso();
        if ($ricorso !== null) {
            $message->line(__('Entro il :data puoi chiedere che sulla tua domanda decida l\'assemblea dei soci.', ['data' => $this->richiesta->ricorso_entro?->format('d/m/Y')]))
                ->action(__('Chiedi il riesame'), $ricorso);
        }

        return TenantNotificationMailer::applica(
            $message
                ->line($this->richiesta->socio_id === null
                    ? __('Puoi inviare una nuova richiesta dal sito oppure contattare direttamente l\'associazione.')
                    : __('Per chiarimenti, o per presentare una nuova domanda, contatta l\'associazione.'))
                ->salutation(__('A presto!')),
            $associazione
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'iscrizione_rifiutata',
            'richiesta_id' => $this->richiesta->id,
            'motivo_rifiuto' => $this->richiesta->motivo_rifiuto,
        ];
    }
}
