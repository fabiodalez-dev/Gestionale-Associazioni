<?php

namespace App\Services\Email;

use App\Models\Socio;

/**
 * Riconosce gli errori che dipendono dall'indirizzo del destinatario e segna
 * il socio. Un errore permanente basta da solo; gli altri (casella piena,
 * server che non risponde) devono ripetersi in giorni diversi.
 *
 * Tutto il resto (antispam, credenziali, mittente rifiutato) non dice niente
 * sull'indirizzo e non conta.
 */
class MancatiRecapiti
{
    /** Dopo questi giorni senza altri errori il conteggio riparte. */
    private const DIMENTICA_DOPO_GIORNI = 90;

    /**
     * @return array{motivo: string, permanente: bool}|null
     */
    public function classifica(string $errore): ?array
    {
        // Codici estesi del destinatario (RFC 3463): 5.1.7 e 5.1.8 sono del mittente
        if (preg_match('/(?<![\d.])5\.(1\.(1|2|3|6|10)|2\.1|4\.4)(?!\.?\d)/', $errore) === 1) {
            return ['motivo' => 'Indirizzo inesistente o disattivato', 'permanente' => true];
        }
        // Microsoft usa altri codici per le caselle che non esistono: contano solo insieme al suo testo
        if (preg_match('/(?<![\d.])5\.(4\.1 .*recipient address rejected: access denied|5\.0 .*mailbox unavailable)/i', $errore) === 1) {
            return ['motivo' => 'Indirizzo inesistente o disattivato', 'permanente' => true];
        }
        // Limite di invio di chi spedisce, non della casella che riceve
        if (preg_match('/throttl|\bdaily\b|sending (quota|limit)|rate limit/i', $errore) === 1) {
            return null;
        }
        if (preg_match('/(?<![\d.])[45]\.2\.2(?!\.?\d)|over ?quota|quota exceeded|mailbox (is )?full/i', $errore) === 1) {
            return ['motivo' => 'Casella piena', 'permanente' => false];
        }
        if (preg_match('/(?<![\d.])[45]\.4\.[17](?!\.?\d)/', $errore) === 1) {
            return ['motivo' => 'Il server di posta non risponde', 'permanente' => false];
        }
        // Un altro codice esteso spiega già l'errore: il testo non serve
        if (preg_match('/(?<![\d.])[45]\.[1-7]\.[1-9]\d?(?!\.?\d)/', $errore) !== 1
            && preg_match('/user unknown|unknown user|no such user|(user|account|mailbox|recipient|address)( address)? (does not|doesn\'t) exist|(user|mailbox|recipient)( address)? not found|invalid recipient/i', $errore) === 1) {
            return ['motivo' => 'Indirizzo inesistente o disattivato', 'permanente' => true];
        }

        return null;
    }

    /** Errore dato subito dal server di posta durante un invio. True se è definitivo. */
    public function daInvio(Socio $socio, string $indirizzo, string $errore): bool
    {
        $esito = $this->classifica($errore);
        // L'errore può riguardare un altro destinatario in copia
        $altri = array_diff($this->indirizzi($errore), [mb_strtolower($indirizzo)]);
        if ($esito === null || mb_strtolower((string) $socio->email) !== mb_strtolower($indirizzo) || $altri !== []) {
            return false;
        }
        $this->segna($socio, $esito['motivo'], $esito['permanente']);

        return $esito['permanente'];
    }

    public function segna(Socio $socio, string $motivo, bool $permanente): void
    {
        $ultimo = $socio->email_errore_il;
        $errori = match (true) {
            $permanente => Socio::EMAIL_ERRORI_MASSIMI,
            $ultimo === null || $ultimo->lt(now()->subDays(self::DIMENTICA_DOPO_GIORNI)) => 1,
            // Più tentativi nello stesso giorno sono un errore solo
            $ultimo->isSameDay(now()) => $socio->email_errori,
            default => $socio->email_errori + 1,
        };
        $socio->forceFill([
            'email_errori' => min(Socio::EMAIL_ERRORI_MASSIMI, max(1, $errori)),
            'email_errore' => $motivo,
            'email_errore_il' => now(),
        ])->saveQuietly();
    }

    /**
     * Destinatari falliti di un messaggio di mancato recapito (RFC 3464).
     *
     * @return array<string, array{motivo: string, permanente: bool}|null> indirizzo => esito, null se non dipende dall'indirizzo
     */
    public function leggi(string $messaggio): array
    {
        $messaggio = str_replace(["\r\n", "\r"], "\n", $messaggio);
        $messaggio = (string) preg_replace('/^[ \t]+$/m', '', $messaggio);
        // Le righe lunghe continuano su quella dopo, con uno spazio davanti
        $messaggio = (string) preg_replace('/\n[ \t]+/', ' ', $messaggio);
        $esiti = [];
        foreach (preg_split('/\n\s*\n/', $messaggio) ?: [] as $blocco) {
            if (preg_match('/^Final-Recipient:/mi', $blocco) !== 1 || preg_match('/^Action:\s*failed/mi', $blocco) !== 1) {
                continue;
            }
            preg_match('/^Status:\s*([\d.]+)/mi', $blocco, $stato);
            preg_match('/^Diagnostic-Code:\s*(.+)$/mi', $blocco, $dettaglio);
            // Con un inoltro l'indirizzo scritto dal gestionale è quello originale
            preg_match_all('/^(?:Original|Final)-Recipient:\s*[\w-]+\s*;\s*<?([^\s<>;]+@[^\s<>;]+)>?/mi', $blocco, $destinatari);
            $daTesto = $this->classifica($dettaglio[1] ?? '');
            $esito = ($daTesto['permanente'] ?? false) ? $daTesto : ($this->classifica($stato[1] ?? '') ?? $daTesto);
            foreach ($destinatari[1] as $indirizzo) {
                $esiti[mb_strtolower($indirizzo)] = $esito;
            }
        }

        return $esiti;
    }

    /** @return list<string> */
    private function indirizzi(string $testo): array
    {
        preg_match_all('/[\w.+%\'-]+@[\w-]+(?:\.[\w-]+)+/', mb_strtolower($testo), $trovati);

        return array_values(array_unique($trovati[0]));
    }
}
