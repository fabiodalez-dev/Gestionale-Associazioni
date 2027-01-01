<?php

namespace App\Services\Email;

use App\Models\Associazione;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Support\OraItaliana;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * Instrada le MailMessage delle Notifiche sul mailer SMTP del tenant
 * quando configurato (host + from_email presenti), registrandolo a
 * runtime nella config dei mailer; altrimenti lascia il mailer di
 * default dell'applicazione (fallback).
 *
 * Dal piano Vita sociale (f.18) applica anche il layout email
 * brandizzato per tenant (vista condivisa emails.layout: logo, nome,
 * colore, footer con link di disiscrizione quando c'è un socio).
 * Fallback pulito: senza logo resta il solo nome; senza associazione
 * la notifica mantiene il rendering markdown di default di Laravel.
 *
 * Funziona anche con le notifiche in coda: la registrazione avviene
 * dentro toMail(), eseguito sul worker al momento dell'invio.
 */
class TenantNotificationMailer
{
    /** Colore brand di default quando il tenant non ne definisce uno. */
    public const COLORE_DEFAULT = '#0D9488';

    /**
     * Applica (se possibile) il layout brandizzato e il mailer SMTP
     * del tenant alla MailMessage.
     */
    public static function applica(MailMessage $message, ?Associazione $associazione, ?Socio $socio = null): MailMessage
    {
        if ($associazione === null) {
            return $message;
        }

        $message = static::brandizza($message, $associazione, $socio);
        $nome = static::mailer($associazione);

        return $nome === null ? $message : $message
            ->mailer($nome)
            ->from($associazione->smtpSetting->from_email, $associazione->smtpSetting->from_name !== '' ? $associazione->smtpSetting->from_name : null);
    }

    /**
     * Manda subito un avviso al socio, nella sua lingua e con l'SMTP dell'associazione
     * come le altre email che la riguardano. Chi non ha un'email non lo riceve.
     */
    public static function avvisa(Socio $socio, Mailable $mail): void
    {
        $associazione = $socio->associazione;
        if ($associazione === null || blank($socio->email)) {
            return;
        }
        $nome = static::mailer($associazione);
        if ($nome !== null) {
            $mail->from($associazione->smtpSetting->from_email, $associazione->smtpSetting->from_name ?: $associazione->nome);
        }
        // Il socio e non il suo indirizzo: è da lui che Laravel sa la lingua
        Mail::mailer($nome)->to($socio)->send($mail);
    }

    /**
     * Nome del mailer SMTP dell'associazione, registrato al momento; null se
     * non è configurato o non è utilizzabile e resta quello di default.
     */
    public static function mailer(Associazione $associazione): ?string
    {
        $settings = $associazione->smtpSetting;

        if (
            ! $settings instanceof SmtpSetting
            || blank($settings->smtp_host)
            || blank($settings->from_email)
        ) {
            // SMTP del tenant non configurato: mailer di default
            return null;
        }

        $nome = 'tenant-'.$associazione->id;

        try {
            $nuova = TenantMailer::mailerConfig($settings);

            // Il MailManager tiene in memoria il mailer già costruito per nome:
            // in un worker di coda che resta acceso, un SMTP cambiato (credenziali
            // ruotate, host nuovo o non più ammesso) verrebbe ignorato fino al
            // riavvio. Se la configurazione è cambiata si butta il mailer vecchio.
            if (config("mail.mailers.{$nome}") !== $nuova) {
                config(["mail.mailers.{$nome}" => $nuova]);
                Mail::purge($nome);
            }
        } catch (InvalidArgumentException $e) {
            // Host SMTP del tenant non ammesso (locale/privato non in allowlist,
            // non risolvibile): si ripiega sul mailer di default invece di far
            // fallire la notifica e il job in coda
            Log::warning('SMTP del tenant non utilizzabile, uso il mailer di default', [
                'associazione_id' => $associazione->id,
                'smtp_host' => $settings->smtp_host,
                'motivo' => $e->getMessage(),
            ]);

            return null;
        }

        return $nome;
    }

    /**
     * Applica il layout email brandizzato (f.18): vista condivisa
     * emails.layout (+ variante plain-text) con logo/nome/colore del
     * tenant. Fail-safe: non sovrascrive una vista già impostata e in
     * caso di errore lascia la MailMessage intatta (markdown default).
     */
    public static function brandizza(MailMessage $message, ?Associazione $associazione, ?Socio $socio = null): MailMessage
    {
        if ($associazione === null || ! empty($message->view)) {
            return $message;
        }

        try {
            // Link di disiscrizione solo per soci persistiti (il token
            // viene generato e salvato lazy da EmailPlaceholders)
            $unsubscribeUrl = $socio !== null && $socio->exists
                ? EmailPlaceholders::unsubscribeUrl($socio)
                : null;

            return $message->view(
                ['html' => 'emails.layout', 'text' => 'emails.layout-text'],
                [
                    'brandNome' => filled($associazione->nome) ? (string) $associazione->nome : (string) config('app.name'),
                    'brandLogo' => $associazione->logoUrl('email'),
                    'brandColore' => static::colore($associazione),
                    'unsubscribeUrl' => $unsubscribeUrl,
                    'annoCorrente' => OraItaliana::oggi()->format('Y'),
                ]
            );
        } catch (Throwable $e) {
            report($e);

            return $message;
        }
    }

    /**
     * Colore brand del tenant: usa un'eventuale colonna/attributo
     * colore_email dell'associazione, altrimenti il colore di default.
     */
    protected static function colore(Associazione $associazione): string
    {
        $colore = (string) ($associazione->getAttribute('colore_email') ?? '');

        return preg_match('/^#[0-9a-fA-F]{6}$/', $colore) === 1 ? $colore : self::COLORE_DEFAULT;
    }
}
