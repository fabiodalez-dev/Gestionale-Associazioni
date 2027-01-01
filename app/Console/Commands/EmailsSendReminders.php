<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Email\EmailLayout;
use App\Services\Email\EmailPlaceholders;
use App\Services\Email\EmailService;
use App\Services\Pagamenti\BonificoQuota;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;

/**
 * Unifica i cron legacy send_reminders.php + send_renewal_reminders.php (§11):
 * promemoria tessere in scadenza (con link rinnovo) e quote non pagate,
 * con finestra anti-duplicato unica e configurabile.
 *
 * Accoda soltanto: l'invio effettivo è demandato a emails:process-queue.
 */
class EmailsSendReminders extends Command
{
    use Localizable;

    protected $signature = 'emails:send-reminders
        {--window=30 : Finestra anti-duplicato in giorni (per socio e tipo promemoria)}';

    protected $description = 'Accoda i promemoria di scadenza tessere e quote per tutte le associazioni';

    public function handle(EmailService $emailService, EmailLayout $layout, CalendarioAperture $calendario): int
    {
        $window = max(1, (int) $this->option('window'));
        $totale = 0;

        $associazioni = Associazione::query()
            ->where('attiva', true)
            ->whereHas('smtpSetting')
            ->get();

        foreach ($associazioni as $associazione) {
            if (! $emailService->isConfigured($associazione)) {
                continue;
            }

            // Niente solleciti nei giorni in cui l'associazione è chiusa (#35):
            // le finestre di invio li recuperano al primo giorno aperto
            $motivo = $calendario->motivoChiusura(OraItaliana::giorno(), null, $associazione->id);
            if ($motivo !== null) {
                $this->line(sprintf('[%s] %s: chiuso oggi (%s), promemoria rimandati.', OraItaliana::adesso()->format('Y-m-d H:i:s'), $associazione->nome, $motivo));

                continue;
            }

            // Le tessere scadute mentre l'associazione era chiusa si recuperano oggi
            $recuperoDal = $calendario->inizioChiusuraPrecedente(OraItaliana::giorno(), null, $associazione->id);

            $accodate = $this->remindTessere($associazione, $emailService, $layout, $window, $recuperoDal)
                + $this->remindQuote($associazione, $emailService, $layout, $window);

            $totale += $accodate;
            $this->line(sprintf('[%s] %s: %d promemoria accodati.', OraItaliana::adesso()->format('Y-m-d H:i:s'), $associazione->nome, $accodate));
        }

        $this->info("Totale promemoria accodati: {$totale}.");

        return self::SUCCESS;
    }

    /**
     * Promemoria tessere in scadenza, con link rinnovo (token 30 giorni).
     * $recuperoDal è oggi, o il primo giorno della chiusura appena finita.
     */
    private function remindTessere(Associazione $associazione, EmailService $emailService, EmailLayout $layout, int $window, CarbonInterface $recuperoDal): int
    {
        $settings = $emailService->settings($associazione);

        if ($settings === null || ! $settings->auto_scadenza_tessera) {
            return 0;
        }

        $template = $emailService->getTemplate($associazione->id, 'scadenza_tessera');

        if ($template === null || ! $template->attivo) {
            return 0;
        }

        $giorni = $associazione->tesseramento()->giorni_notifica_scadenza;
        $deadline = OraItaliana::giorno()->addDays($giorni);

        $tessere = Tessera::forAssociazione($associazione->id)
            ->with('socio')
            ->where('stato', 'Attiva')
            ->whereBetween('data_scadenza', [$recuperoDal, $deadline])
            ->whereHas('socio', fn ($q) => $this->eligibleSocio($q))
            ->get();

        $batchId = (string) Str::uuid();
        $count = 0;
        $notified = [];

        foreach ($tessere as $tessera) {
            $socio = $tessera->socio;

            if (! $socio instanceof Socio || isset($notified[$socio->id]) || $this->alreadyReminded($associazione->id, $socio->id, 'scadenza_tessera', $window)) {
                continue;
            }

            // Token rinnovo (sovrascrive il precedente), validità 30 giorni
            $socio->forceFill([
                'rinnovo_token' => bin2hex(random_bytes(32)),
                'rinnovo_token_expires' => now()->addDays(30),
            ])->saveQuietly();

            // Pagina di rinnovo: /preiscrizione/{associazione}?token=… (il
            // vecchio formato legacy ?assoc=… non ha una rotta e dava 404)
            $linkRinnovo = route('preiscrizione.show', [
                'associazione' => $associazione->id,
                'token' => $socio->rinnovo_token,
            ]);

            $values = EmailPlaceholders::buildValues($associazione, $socio, [
                'NUMERO_TESSERA' => (string) $tessera->numero_tessera,
                'ANNO_VALIDITA' => $tessera->annoScritto(),
                'DATA_SCADENZA' => $tessera->data_scadenza->format('d/m/Y'),
                'LINK_RINNOVO' => $linkRinnovo,
                'LINK_PAGAMENTO' => '', // gestito dal modulo pagamenti quando disponibile
            ]);

            $rendered = $emailService->renderTemplate($associazione->id, 'scadenza_tessera', $values, $socio->preferredLocale());

            if ($rendered === null) {
                continue;
            }

            $emailService->queueEmail(
                $associazione->id,
                $socio->email,
                trim($socio->nome.' '.$socio->cognome),
                $rendered['subject'],
                $layout->wrap($rendered['body'], $associazione, $socio, $rendered['lingua']),
                $socio->id,
                $batchId,
                'scadenza_tessera'
            );

            $notified[$socio->id] = true;
            $count++;
        }

        return $count;
    }

    /**
     * Promemoria quote non pagate (incluse le scadute), finestra fissa 30 giorni.
     */
    private function remindQuote(Associazione $associazione, EmailService $emailService, EmailLayout $layout, int $window): int
    {
        $settings = $emailService->settings($associazione);

        if ($settings === null || ! $settings->auto_scadenza_quota) {
            return 0;
        }

        $template = $emailService->getTemplate($associazione->id, 'scadenza_quota');

        if ($template === null || ! $template->attivo) {
            return 0;
        }

        // Template "scadenza quota": solo la quota sociale (non corsi e carnet, modalità ASD)
        $quote = Quota::forAssociazione($associazione->id)
            ->associative()
            ->with('socio')
            ->whereNull('data_pagamento')
            ->where('data_scadenza', '<=', OraItaliana::giorno()->addDays(30))
            // Una quota appena creata con la scadenza vicina arriverebbe due volte: prima il benvenuto, il giorno dopo il promemoria (#286)
            ->where(fn ($q) => $q->where('created_at', '<', OraItaliana::mezzanotte()->subDays(6))->orWhere('data_scadenza', '<=', OraItaliana::giorno()->addDays(7)))
            ->whereHas('socio', fn ($q) => $this->eligibleSocio($q))
            ->get();

        $batchId = (string) Str::uuid();
        $count = 0;
        $notified = [];
        $bonifico = app(BonificoQuota::class);
        $predefinito = DefaultEmailTemplates::intatto($template);

        foreach ($quote as $quota) {
            $socio = $quota->socio;

            if (! $socio instanceof Socio || isset($notified[$socio->id]) || $this->alreadyReminded($associazione->id, $socio->id, 'scadenza_quota', $window)) {
                continue;
            }

            $lingua = $template->nella($socio->preferredLocale())['lingua'];
            $values = EmailPlaceholders::buildValues($associazione, $socio, [
                'IMPORTO' => number_format((float) $quota->importo, 2, ',', '.'),
                'ANNO' => $quota->annoScritto(),
                'DATA_SCADENZA' => $quota->data_scadenza->format('d/m/Y'),
                'BONIFICO' => $this->withLocale($lingua, fn (): string => $bonifico->testo($quota)),
                'LINK_PAGAMENTO' => '',
            ]);

            $rendered = $emailService->renderTemplate($associazione->id, 'scadenza_quota', $values, $lingua);

            if ($rendered === null) {
                continue;
            }

            // Il modello predefinito non può avere una riga che a volte resta vuota: si aggiunge qui
            if ($predefinito && ! isset($template->traduzioni[$lingua]) && $values['BONIFICO'] !== '') {
                $rendered['body'] .= '<p>'.$values['BONIFICO'].'</p>';
            }

            $emailService->queueEmail(
                $associazione->id,
                $socio->email,
                trim($socio->nome.' '.$socio->cognome),
                $rendered['subject'],
                $layout->wrap($rendered['body'], $associazione, $socio, $rendered['lingua']),
                $socio->id,
                $batchId,
                'scadenza_quota'
            );

            $notified[$socio->id] = true;
            $count++;
        }

        return $count;
    }

    /**
     * Filtro soci eleggibili: attivi, con email, non opt-out.
     */
    private function eligibleSocio($query): void
    {
        $query->where('stato', 'Attivo')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->emailFunzionante()
            ->where(function ($q) {
                $q->where('email_opt_out', false)->orWhereNull('email_opt_out');
            });
    }

    /**
     * Anti-duplicato: già notificato (email_log) o già in coda pending
     * (correzione edge case 8 del legacy: con SMTP rotto il cron riaccodava
     * duplicati ogni giorno perché il log restava vuoto).
     */
    private function alreadyReminded(string $associazioneId, string $socioId, string $templateCodice, int $window): bool
    {
        $logged = EmailLog::forAssociazione($associazioneId)
            ->where('socio_id', $socioId)
            ->where('template_codice', $templateCodice)
            ->where('sent_at', '>=', OraItaliana::mezzanotte()->subDays($window))
            ->exists();

        if ($logged) {
            return true;
        }

        return EmailQueue::forAssociazione($associazioneId)
            ->where('socio_id', $socioId)
            ->where('template_codice', $templateCodice)
            ->where('status', EmailQueue::STATUS_PENDING)
            ->exists();
    }
}
