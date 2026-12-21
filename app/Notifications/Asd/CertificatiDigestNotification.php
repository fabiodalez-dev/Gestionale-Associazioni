<?php

namespace App\Notifications\Asd;

use App\Models\Associazione;
use App\Services\Asd\CertificatiMedici;
use App\Services\Asd\CertificatoSocio;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Riepilogo per gli admin dei promemoria dei certificati medici partiti
 * oggi (modalità ASD/SSD, issue #83): canali database e mail, inviato da
 * PromemoriaCertificatiService solo nei giorni in cui è scattato almeno
 * uno step.
 */
class CertificatiDigestNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /** Righe mostrate nell'email; le altre si vedono nell'elenco dei certificati. */
    private const RIGHE_EMAIL = 30;

    /** @var list<array{socio_id: string, nome: string, numero_socio: string, data_scadenza: string|null, stato: string, senza_email: bool}> */
    public readonly array $righe;

    /**
     * @param  list<CertificatoSocio>  $inviati
     */
    public function __construct(
        public readonly Associazione $associazione,
        array $inviati,
    ) {
        $this->righe = array_map(fn (CertificatoSocio $r) => [
            'socio_id' => (string) $r->socio->id,
            'nome' => (string) $r->socio->nome_completo,
            'numero_socio' => (string) $r->socio->numero_socio,
            'data_scadenza' => $r->documento?->data_scadenza?->toDateString(),
            'stato' => $r->stato,
            'senza_email' => $r->senzaEmail,
        ], $inviati);
    }

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $totale = count($this->righe);
        $senzaEmail = count(array_filter($this->righe, fn (array $r) => $r['senza_email']));
        $inviati = $totale - $senzaEmail;

        // Solo gli invii partiti contano come promemoria: per gli altri
        // (opt-out, nessun indirizzo, invio fallito) la segreteria lo sa
        // dalla riga e può avvisare il socio in altro modo
        $mail = (new MailMessage)
            ->subject($inviati === $totale
                ? ($totale === 1
                    ? "Certificati medici: 1 promemoria inviato — {$this->associazione->nome}"
                    : "Certificati medici: {$totale} promemoria inviati — {$this->associazione->nome}")
                : ($totale === 1
                    ? "Certificati medici: 1 certificato in scadenza — {$this->associazione->nome}"
                    : "Certificati medici: {$totale} certificati in scadenza — {$this->associazione->nome}"))
            ->greeting('Ciao!')
            ->line(match (true) {
                $senzaEmail === 0 && $totale === 1 => 'Oggi è partito il promemoria per questo certificato medico:',
                $senzaEmail === 0 => "Oggi sono partiti i promemoria per questi {$totale} certificati medici:",
                $inviati === 0 => $totale === 1
                    ? 'Questo certificato medico è arrivato a uno dei promemoria, ma al socio non è partita nessuna email:'
                    : "Questi {$totale} certificati medici sono arrivati a uno dei promemoria, ma ai soci non è partita nessuna email:",
                default => "Questi {$totale} certificati medici sono arrivati a uno dei promemoria: ai soci segnati \"nessuna email\" il promemoria non è partito.",
            });

        foreach (array_slice($this->righe, 0, self::RIGHE_EMAIL) as $riga) {
            $data = $riga['data_scadenza'] !== null ? date('d/m/Y', (int) strtotime($riga['data_scadenza'])) : '—';
            $stato = $riga['stato'] === CertificatiMedici::STATO_SCADUTO ? 'scaduto il' : 'scade il';
            $numero = $riga['numero_socio'] !== '' ? " (n. {$riga['numero_socio']})" : '';
            $nota = $riga['senza_email'] ? ' — nessuna email' : '';
            $mail->line("- {$riga['nome']}{$numero}: {$stato} {$data}{$nota}");
        }

        if ($totale > self::RIGHE_EMAIL) {
            $mail->line('… e altri '.($totale - self::RIGHE_EMAIL).'.');
        }

        return $mail
            ->action('Apri i certificati medici', route('certificati-medici.index'))
            ->salutation('— '.config('app.name'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'tipo' => 'certificati_medici_promemoria',
            'associazione_id' => $this->associazione->id,
            'totale' => count($this->righe),
            'certificati' => $this->righe,
        ];
    }
}
