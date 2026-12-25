<?php

namespace App\Notifications\Quote;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Riepilogo di un pagamento unico, a chi lo ha fatto. Le ricevute arrivano quota per quota. */
class RiepilogoPagamentoUnicoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public PagamentoCumulativo $pagamento) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ($notifiable instanceof Socio && filled($notifiable->email) && ! $notifiable->email_opt_out)
            || ($notifiable instanceof Account && filled($notifiable->email)) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $euro = fn (string $importo): string => '€ '.number_format((float) $importo, 2, ',', '.');
        $associazione = Associazione::query()->find($this->pagamento->associazione_id);
        $righe = $this->pagamento->righe()->withoutGlobalScopes()->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])->get();

        $messaggio = (new MailMessage)
            ->subject('Riepilogo del pagamento unico '.$this->pagamento->codice)
            ->greeting('Ciao '.($notifiable instanceof Socio || $notifiable instanceof Account ? $notifiable->nome : '').',')
            ->line('abbiamo ricevuto il tuo pagamento di '.$euro($this->pagamento->importo).'. Comprende:');
        foreach ($righe as $riga) {
            $messaggio->line('• '.$riga->descrizione.($riga->socio !== null ? ' di '.$riga->socio->nome_completo : '').': '.$euro($riga->importo)
                .($riga->esito === PagamentoCumulativoRiga::DA_VERIFICARE ? ' (da verificare)' : ''));
        }
        if ($righe->contains('esito', PagamentoCumulativoRiga::DA_VERIFICARE)) {
            $messaggio->line('Le voci «da verificare» riguardano quote già pagate o cambiate nel frattempo: quella parte è registrata e l\'associazione ti contatterà.');
        }

        return TenantNotificationMailer::applica($messaggio->salutation('Grazie!'), $associazione, $notifiable instanceof Socio ? $notifiable : null);
    }
}
