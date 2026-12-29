<?php

namespace App\Notifications\Segreteria;

use App\Models\Associazione;
use App\Models\RichiestaSegreteria;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Alla segreteria quando un socio scrive o quando una richiesta viene affidata
 * a qualcuno, senza il testo; a chi ha scritto quando arriva la risposta.
 */
class MessaggioSegreteriaNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public RichiestaSegreteria $richiesta, public string $risposta = '') {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof Utente ? ['database', 'mail'] : ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $r = $this->richiesta;
        $associazione = Associazione::query()->find($r->associazione_id);
        $messaggio = (new MailMessage)->greeting('Ciao')->salutation($associazione->nome ?? '');

        if ($notifiable instanceof Utente) {
            $messaggio->subject('Richiesta alla segreteria — '.$r->oggetto)
                ->line(($r->assegnata_a === $notifiable->id ? 'Una richiesta affidata a te: ' : 'C\'è un messaggio per la segreteria: ').$r->richiedente.', «'.$r->oggetto.'».')
                ->action('Apri la richiesta', route('segreteria.show', $r));

            return TenantNotificationMailer::applica($messaggio, $associazione);
        }

        $messaggio->subject('La segreteria ha risposto: '.$r->oggetto)->line('Risposta della segreteria:');
        foreach (preg_split('/\R+/u', trim($this->risposta)) ?: [] as $riga) {
            $messaggio->line($riga);
        }

        return TenantNotificationMailer::applica($messaggio->action('Apri e rispondi', $this->pagina($r, $associazione)), $associazione);
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return ['tipo' => 'segreteria', 'richiesta_id' => $this->richiesta->id, 'richiedente' => $this->richiesta->richiedente];
    }

    /** La stessa porta da cui è stata scritta. */
    private function pagina(RichiestaSegreteria $r, ?Associazione $associazione): string
    {
        $tutela = $r->da_tutore ? Tutela::allTenants()->where('account_id', $r->account_id)->where('socio_id', $r->socio_id)->whereNull('revocata_at')->latest('valida_dal')->first() : null;

        return match (true) {
            $tutela !== null => route('pubblico.account.tutele.segreteria', [$associazione?->slug, $tutela]),
            $r->account_id !== null && filled($associazione?->slug) => route('pubblico.account.segreteria', $associazione->slug),
            default => route('area-soci.segreteria'),
        };
    }
}
