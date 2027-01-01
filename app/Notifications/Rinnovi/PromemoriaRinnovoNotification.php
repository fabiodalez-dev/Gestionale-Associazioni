<?php

namespace App\Notifications\Rinnovi;

use App\Models\Socio;
use App\Models\Tessera;
use App\Support\OraItaliana;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Promemoria rinnovo tessera in scadenza (f.3 del piano Vita sociale):
 * notifica multi-step (-30/-15/-3 giorni configurabili per tenant),
 * canali database + mail con rispetto dell'opt-out email del socio.
 */
class PromemoriaRinnovoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Tessera $tessera,
        public int $step,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof Socio && filled($notifiable->email) && ! $notifiable->email_opt_out) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $scadenza = $this->tessera->data_scadenza->format('d/m/Y');
        $associazione = $this->tessera->associazione->nome ?? __('la tua associazione');
        $giorni = max(0, (int) OraItaliana::giorno()->diffInDays($this->tessera->data_scadenza->startOfDay(), false));
        $dati = ['numero' => $this->tessera->numero_tessera, 'associazione' => $associazione, 'scadenza' => $scadenza, 'giorni' => $giorni];

        return (new MailMessage)
            ->subject(__('La tua tessera scade il :scadenza — rinnova ora', $dati))
            ->greeting(__('Ciao :nome', ['nome' => $notifiable instanceof Socio ? $notifiable->nome : '']))
            ->line($giorni > 0
                ? __('La tua tessera n. :numero di :associazione scade il :scadenza (tra :giorni giorni).', $dati)
                : __('La tua tessera n. :numero di :associazione scade il :scadenza.', $dati))
            ->line(__('Per non perdere i vantaggi del tesseramento, rinnova la tua iscrizione: puoi farlo online dalla tua area soci oppure contattando la segreteria.'))
            ->line(__('Grazie da :associazione.', $dati))
            ->salutation(__('A presto!'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'promemoria_rinnovo',
            'tessera_id' => $this->tessera->id,
            'numero_tessera' => $this->tessera->numero_tessera,
            'anno_validita' => $this->tessera->anno_validita,
            'data_scadenza' => $this->tessera->data_scadenza->toDateString(),
            'step' => $this->step,
        ];
    }
}
