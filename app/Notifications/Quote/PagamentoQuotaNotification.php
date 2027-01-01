<?php

namespace App\Notifications\Quote;

use App\Models\Quota;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use App\Support\OraItaliana;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Esito pagamento quota (miglioramento 25): notifica unificata
 * database + email, con rispetto dell'opt-out email del socio.
 */
class PagamentoQuotaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Quota $quota) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable instanceof Socio && filled($notifiable->email) && ! $notifiable->email_opt_out && $this->emailAttiva()) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    /**
     * Opzione "Conferma pagamento quota" in Email → Impostazioni: se l'associazione
     * l'ha spenta, niente email (resta la notifica nel database). Senza impostazioni
     * email salvate vale il comportamento predefinito: email inviata.
     */
    private function emailAttiva(): bool
    {
        $impostazioni = SmtpSetting::query()->withoutGlobalScopes()->where('associazione_id', $this->quota->associazione_id)->first();

        return $impostazioni === null || (bool) $impostazioni->auto_pagamento_quota;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $importo = number_format((float) $this->quota->importo, 2, ',', '.');
        $dataPagamento = $this->quota->data_pagamento?->format('d/m/Y') ?? OraItaliana::oggi()->format('d/m/Y');
        $associazione = $this->quota->associazione->nome ?? __('la tua associazione');

        $message = (new MailMessage)
            ->subject(__('Conferma pagamento quota :anno', ['anno' => $this->quota->annoScritto()]))
            ->greeting(__('Ciao :nome', ['nome' => $notifiable instanceof Socio ? $notifiable->nome : '']))
            ->line(__('Abbiamo registrato il pagamento della tua quota ":tipo" per l\'anno :anno.', ['tipo' => $this->quota->tipo, 'anno' => $this->quota->annoScritto()]))
            ->line(__('Importo: € :importo', ['importo' => $importo]))
            ->line(__('Data pagamento: :data', ['data' => $dataPagamento]))
            ->line(__('Grazie da :associazione.', ['associazione' => $associazione]))
            ->salutation(__('A presto!'));

        return TenantNotificationMailer::applica(
            $message,
            $this->quota->associazione,
            $notifiable instanceof Socio ? $notifiable : null
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'pagamento_quota',
            'quota_id' => $this->quota->id,
            'anno' => $this->quota->anno,
            'importo' => (string) $this->quota->importo,
            'metodo_pagamento' => $this->quota->metodo_pagamento,
            'gateway' => $this->quota->gateway,
            'data_pagamento' => $this->quota->data_pagamento?->toDateString(),
        ];
    }
}
