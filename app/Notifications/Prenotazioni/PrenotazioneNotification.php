<?php

namespace App\Notifications\Prenotazioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Policies\PrenotazionePolicy;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Prenotazioni\DestinatarioPrenotazione;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Base delle notifiche del ciclo di vita di una prenotazione
 * (destinatario: l'Account che ha prenotato).
 *
 * Pattern PagamentoQuotaNotification: ShouldQueue, canali database + mail,
 * email instradata sull'SMTP del tenant quando configurato
 * (TenantNotificationMailer) con fallback al mailer di default.
 *
 * Le relazioni (evento, associazione) vengono lette senza global scope
 * tenant: la notifica può essere smaltita da un worker fuori dal contesto
 * del frontend pubblico. L'evento è letto anche se nel cestino: l'annullo
 * per evento eliminato viene smaltito dopo il soft delete.
 */
abstract class PrenotazioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Prenotazione $prenotazione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    public function shouldSend(object $notifiable): bool
    {
        if ($notifiable instanceof AnonymousNotifiable) {
            return DestinatarioPrenotazione::valeAncora($this->prenotazione, $notifiable);
        }
        if ($this->prenotazione->socio_tutelato_id === null) {
            return true;
        }

        return $notifiable instanceof Account
            && $notifiable->isAttivo()
            && $notifiable->hasVerifiedEmail()
            && app(PrenotazionePolicy::class)->view($notifiable, $this->prenotazione);
    }

    /**
     * Evento della prenotazione anche se eliminato o fuori dal tenant
     * corrente (le notifiche partono da code e scheduler).
     */
    protected function evento(): ?Evento
    {
        return $this->prenotazione->evento()
            ->withoutGlobalScope('associazione')
            ->withTrashed()
            ->first();
    }

    protected function associazione(): ?Associazione
    {
        return $this->prenotazione->associazione;
    }

    protected function titoloEvento(): string
    {
        return $this->evento()->titolo ?? __('Evento');
    }

    protected function dataEvento(): string
    {
        $data = $this->evento()?->data_evento;

        return $data !== null ? $data->format('d/m/Y H:i') : __('data da definire');
    }

    /**
     * MailMessage con subject/greeting comuni, già instradata sul mailer
     * del tenant (se configurato).
     */
    protected function baseMail(object $notifiable, string $subject): MailMessage
    {
        $nome = $notifiable->nome ?? DestinatarioPrenotazione::socio($this->prenotazione)->nome ?? '';

        $message = (new MailMessage)
            ->subject($subject)
            ->greeting(__('Ciao :nome,', ['nome' => $nome]));

        return TenantNotificationMailer::applica($message, $this->associazione());
    }

    /**
     * Il pulsante verso l'area riservata; niente se la prenotazione l'ha
     * fatta la segreteria per chi non ha un account con cui entrare.
     */
    protected function pulsante(MailMessage $messaggio, string $testo, string $url): MailMessage
    {
        return $this->prenotazione->account_id === null ? $messaggio : $messaggio->action($testo, $url);
    }

    /** Il pulsante per pagare o, senza account, a chi rivolgersi. */
    protected function perPagare(MailMessage $messaggio, string $testo): MailMessage
    {
        return $this->prenotazione->account_id === null
            ? $messaggio->line(__('Questa prenotazione l\'ha fatta per te l\'associazione: per pagare rivolgiti alla segreteria.'))
            : $messaggio->action($testo, $this->urlPagamento());
    }

    /**
     * Valori da mettere nelle frasi tradotte.
     *
     * @param  array<string, mixed>  $altri
     * @return array<string, mixed>
     */
    protected function dati(array $altri = []): array
    {
        return ['codice' => $this->prenotazione->codice, 'titolo' => $this->titoloEvento(), 'data' => $this->dataEvento(), 'posti' => $this->prenotazione->posti] + $altri;
    }

    /**
     * Payload comune del canale database (il tipo specifico lo aggiunge
     * la sottoclasse).
     *
     * @return array<string, mixed>
     */
    protected function datiBase(): array
    {
        return [
            'prenotazione_id' => $this->prenotazione->id,
            'codice' => $this->prenotazione->codice,
            'evento_id' => $this->prenotazione->evento_id,
            'evento_titolo' => $this->titoloEvento(),
            'stato' => $this->prenotazione->stato,
            'posti' => (int) $this->prenotazione->posti,
        ];
    }

    /**
     * URL del dettaglio prenotazione nell'area riservata del tenant.
     */
    protected function urlDettaglio(): string
    {
        return route('pubblico.account.prenotazioni.show', [
            'associazione' => $this->associazione()?->slug,
            'prenotazione' => $this->prenotazione->id,
        ]);
    }

    /**
     * URL della pagina di pagamento (scelta gateway, countdown).
     */
    protected function urlPagamento(): string
    {
        return route('pubblico.prenotazioni.paga', [
            'associazione' => $this->associazione()?->slug,
            'prenotazione' => $this->prenotazione->id,
        ]);
    }
}
