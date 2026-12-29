<?php

namespace App\Notifications\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\RichiestaPrestito;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Allo staff quando un socio chiede un prestito; al socio quando può ritirarlo o quando la risposta è no. */
class RichiestaPrestitoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public RichiestaPrestito $richiesta) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Utente ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->richiesta;
        $associazione = Associazione::query()->find($r->associazione_id);
        $bene = (string) Attrezzatura::query()->withoutGlobalScopes()->whereKey($r->attrezzatura_id)->value('nome');
        $messaggio = (new MailMessage)->greeting('Ciao')->salutation($associazione->nome ?? '');

        if ($notifiable instanceof Utente) {
            $messaggio->subject('Prestito richiesto: '.$bene)->line($this->socio().' chiede in prestito «'.$bene.'».')->action('Apri le richieste', route('prestiti.richieste.index'));

            return TenantNotificationMailer::applica($messaggio, $associazione);
        }

        $pronto = $r->stato === RichiestaPrestito::APPROVATA;
        $messaggio->subject(($pronto ? 'Puoi ritirare: ' : 'Prestito non accolto: ').$bene)
            ->line($pronto ? '«'.$bene.'» è pronto: è tenuto da parte per te.' : 'La richiesta per «'.$bene.'» non è stata accolta.');
        foreach (preg_split('/\R+/u', trim((string) $r->risposta), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $riga) {
            $messaggio->line($riga);
        }

        return TenantNotificationMailer::applica($messaggio->action('I tuoi prestiti', $r->paginaDelSocio('prestiti')), $associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'richiesta_prestito', 'richiesta_id' => $this->richiesta->id, 'socio' => $this->socio()];
    }

    private function socio(): string
    {
        return Socio::query()->withoutGlobalScopes()->find($this->richiesta->socio_id)->nome_completo ?? 'Un socio';
    }
}
