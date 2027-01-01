<?php

namespace App\Notifications\Economia;

use App\Models\Donazione;
use App\Models\Ricevuta;
use App\Services\Email\TenantNotificationMailer;
use App\Services\Pagamenti\RicevutaService;
use App\Support\OraItaliana;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Ricevuta email della donazione online pagata (f.15 del piano
 * "Gestione 2"): inviata on-demand all'email del donatore con il
 * layout brandizzato del tenant (TenantNotificationMailer).
 */
class RicevutaDonazioneNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Donazione $donazione) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $associazione = $this->donazione->associazione;
        $nomeAssociazione = $associazione->nome ?? 'la nostra associazione';
        $importo = number_format((float) $this->donazione->importo, 2, ',', '.');
        $data = ($this->donazione->pagata_at ?? $this->donazione->created_at)?->format('d/m/Y') ?? OraItaliana::oggi()->format('d/m/Y');

        $ricevuta = Ricevuta::allTenants()->where('donazione_id', $this->donazione->id)->first();
        $pdf = $ricevuta === null ? null : $this->pdf($ricevuta);

        $message = (new MailMessage)
            ->subject("Grazie per la tua donazione a {$nomeAssociazione}")
            ->greeting('Ciao '.(filled($this->donazione->donatore_nome) ? $this->donazione->donatore_nome : '').',')
            ->line("grazie di cuore per la tua donazione di € {$importo} a favore di {$nomeAssociazione}.")
            ->line("Data: {$data}".(filled($this->donazione->transaction_id) ? " — Riferimento transazione: {$this->donazione->transaction_id}" : ''))
            ->line(match (true) {
                $pdf !== null => "In allegato trovi la ricevuta n. {$ricevuta->numero_completo}.",
                $this->donazione->transaction_id !== null => 'Questa email vale come ricevuta del pagamento effettuato online.',
                default => 'Questa email conferma che l\'abbiamo ricevuta.',
            })
            ->line('Il tuo sostegno ci aiuta a portare avanti le nostre attività.')
            ->salutation('Grazie ancora!');

        if ($pdf !== null) {
            $message->attachData($pdf, app(RicevutaService::class)->nomeFile($ricevuta), ['mime' => 'application/pdf']);
        }

        if ($this->donazione->ricorrenza_id !== null && $associazione !== null) {
            $message->action('Gestisci o ferma la donazione', URL::signedRoute('pubblico.dona.ricorrente', [
                'associazione' => $associazione->slug,
                'ricorrenza' => $this->donazione->ricorrenza_id,
            ]));
        }

        return TenantNotificationMailer::applica($message, $associazione);
    }

    /** Null se non si riesce a preparare: il ringraziamento parte lo stesso. */
    private function pdf(Ricevuta $ricevuta): ?string
    {
        try {
            return app(RicevutaService::class)->pdfContent($ricevuta);
        } catch (\Throwable $e) {
            Log::error('RicevutaDonazioneNotification: PDF non allegato', ['ricevuta_id' => $ricevuta->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
