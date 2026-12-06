<?php

namespace App\Notifications\Struttura;

use App\Models\Candidatura;
use App\Models\Elezione;
use App\Models\Socio;
use App\Services\Email\TenantNotificationMailer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Ai soci con diritto di voto (issue #9): risultato dell'elezione dopo la
 * proclamazione, con gli eletti in ordine di classifica.
 */
class ElezioneRisultatoNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Elezione $elezione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->elezione->associazione;
        $nomeAssociazione = $associazione->nome ?? 'la tua associazione';
        $organo = $this->elezione->organoLabel();

        $eletti = Candidatura::query()
            ->withoutGlobalScopes()
            ->where('elezione_id', $this->elezione->id)
            ->where('eletta', true)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('posizione')
            ->get();

        $message = (new MailMessage)
            ->subject("Elezione {$organo}: risultato")
            ->greeting(trim('Ciao '.($notifiable->nome ?? '')))
            ->line("L'assemblea del {$this->elezione->riunione?->data_ora?->format('d/m/Y')} ha eletto {$organo} di {$nomeAssociazione}.");

        if ($eletti->isEmpty()) {
            $message->line('Nessun candidato ha ricevuto preferenze: non ci sono eletti.');
        } else {
            $message->line('Eletti:');

            foreach ($eletti as $candidatura) {
                $message->line("- {$candidatura->socio?->nome_completo}");
            }
        }

        $message
            ->line('Il dettaglio dello scrutinio è nel verbale dell\'assemblea.')
            ->action('Vai all\'area soci', route('area-soci.assemblee'))
            ->salutation("Grazie per aver partecipato, {$nomeAssociazione}");

        return TenantNotificationMailer::applica($message, $associazione, $notifiable instanceof Socio ? $notifiable : null);
    }
}
