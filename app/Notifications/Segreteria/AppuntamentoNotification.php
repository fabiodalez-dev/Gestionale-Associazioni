<?php

namespace App\Notifications\Segreteria;

use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use App\Services\EventiVita\IcsService;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Settings\AppuntamentiSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Appuntamento preso, disdetto o domani: allo staff e al socio, che lo riceve anche come file per il calendario. */
class AppuntamentoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public const PRESO = 'preso';

    public const DISDETTO = 'disdetto';

    public const PROMEMORIA = 'promemoria';

    public function __construct(public Appuntamento $appuntamento, public string $momento) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Utente ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $a = $this->appuntamento;
        $associazione = Associazione::query()->findOrFail($a->associazione_id);
        $messaggio = (new MailMessage)->greeting('Ciao')->salutation($associazione->nome);
        if ($notifiable instanceof Utente) {
            $preso = $this->momento === self::PRESO;
            // Il motivo può essere delicato: si legge solo nel gestionale
            $messaggio->subject(($preso ? 'Appuntamento: ' : 'Appuntamento disdetto: ').$a->quando())
                ->line($this->socio().($preso ? ' viene ' : ' non viene più ').$a->quando().'.')
                ->action('Apri gli appuntamenti', route('appuntamenti.index'));

            return TenantNotificationMailer::applica($messaggio, $associazione);
        }

        $servizio = app(AppuntamentiSegreteria::class);
        $messaggio->subject(match ($this->momento) {
            self::DISDETTO => 'Appuntamento annullato: ',
            self::PROMEMORIA => 'Domani hai un appuntamento: ',
            default => 'Appuntamento confermato: ',
        }.$a->quando());
        $messaggio->line($this->momento === self::DISDETTO ? 'La segreteria ha dovuto annullare l\'appuntamento di '.$a->quando().'.' : 'La segreteria ti aspetta '.$a->quando().'.');
        if ($a->da_tutore) {
            $messaggio->line('L\'appuntamento è per '.$this->socio().'.');
        }
        $luogo = $servizio->luogo($a);
        $testo = $this->momento === self::DISDETTO ? $a->messaggio : $associazione->impostazioni(AppuntamentiSettings::class)->istruzioni;
        foreach (array_filter([$this->momento === self::DISDETTO ? null : $luogo, ...(preg_split('/\R+/u', trim((string) $testo)) ?: [])]) as $riga) {
            $messaggio->line($riga);
        }
        $messaggio->action($this->momento === self::DISDETTO ? 'Scegli un altro orario' : 'Vedi o disdici', $a->paginaDelSocio('appuntamenti'));
        if ($this->momento !== self::PROMEMORIA) {
            $messaggio->attachData(app(IcsService::class)->vcalendar([$servizio->voce($a, $associazione)]), 'appuntamento.ics', ['mime' => 'text/calendar']);
        }

        return TenantNotificationMailer::applica($messaggio, $associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'appuntamento_'.$this->momento, 'appuntamento_id' => $this->appuntamento->id, 'socio' => $this->socio(), 'quando' => $this->appuntamento->quando()];
    }

    private function socio(): string
    {
        return Socio::query()->withoutGlobalScopes()->find($this->appuntamento->socio_id)->nome_completo ?? 'Un socio';
    }
}
