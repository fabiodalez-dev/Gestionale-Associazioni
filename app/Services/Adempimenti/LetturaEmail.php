<?php

namespace App\Services\Adempimenti;

use App\Models\RegistrazioneProtocollo;
use App\Support\OraItaliana;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Dati per il protocollo da un'email salvata in un file .eml (#320). Di una
 * PEC si legge daticert.xml, scritto dal gestore, perché nella busta il
 * mittente è il gestore stesso; altrimenti le intestazioni. Si guarda solo la
 * busta esterna, mai dentro il messaggio allegato, che può contenere un'altra
 * PEC inoltrata. La firma del gestore non si verifica: lo dice la pagina.
 */
class LetturaEmail
{
    /** Le parti stanno dentro altre parti; oltre, il file è costruito apposta. */
    private const PROFONDITA = 5;

    private const MASSIMO_DATICERT = 512 * 1024;

    /**
     * @return array{verso: string|null, mezzo: string, data: string|null, corrispondente: string|null, oggetto: string|null, identificativo_messaggio: string|null, ricevuta: bool}
     *
     * @throws InvalidArgumentException se il file non è un'email
     */
    public function leggi(string $contenuto): array
    {
        [$intestazioni, $corpo] = $this->separa($contenuto);
        if (array_intersect_key($intestazioni, ['from' => 1, 'subject' => 1, 'date' => 1, 'message-id' => 1]) === []) {
            throw new InvalidArgumentException('Il file non è un\'email salvata in formato .eml.');
        }
        $xml = $this->daticert($intestazioni, $corpo);

        return ($xml === null ? null : $this->pec($xml)) ?? $this->normale($intestazioni);
    }

    /** @return array{verso: string|null, mezzo: string, data: string|null, corrispondente: string|null, oggetto: string|null, identificativo_messaggio: string|null, ricevuta: bool}|null */
    private function pec(string $xml): ?array
    {
        // Un DOCTYPE aprirebbe la porta alle entità esterne: daticert.xml non ne ha bisogno
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            return null;
        }
        $precedente = libxml_use_internal_errors(true);
        $documento = new DOMDocument;
        $letto = $xml !== '' && $documento->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($precedente);
        if (! $letto || $documento->documentElement?->localName !== 'postacert') {
            return null;
        }

        $xpath = new DOMXPath($documento);
        $testo = fn (string $percorso): string => trim((string) $xpath->evaluate('string(/postacert/'.$percorso.')'));
        // Accettazione, consegna e le altre ricevute riguardano una PEC mandata da noi
        $ricevuta = $documento->documentElement->getAttribute('tipo') !== 'posta-certificata';
        $destinatari = [];
        foreach ($xpath->query('/postacert/intestazione/destinatari') ?: [] as $nodo) {
            $destinatari[] = trim((string) $nodo->textContent);
        }
        $giorno = Carbon::canBeCreatedFromFormat($testo('dati/data/giorno'), 'd/m/Y') ? Carbon::createFromFormat('!d/m/Y', $testo('dati/data/giorno')) : null;

        return [
            'verso' => $ricevuta ? 'uscita' : 'entrata',
            'mezzo' => 'pec',
            'data' => $this->giorno($giorno),
            'corrispondente' => $this->limita($ricevuta ? implode(', ', array_filter($destinatari)) : $testo('intestazione/mittente'), 200),
            'oggetto' => $this->limita($testo('intestazione/oggetto'), 255),
            'identificativo_messaggio' => RegistrazioneProtocollo::identificativo($testo('dati/identificativo')),
            'ricevuta' => $ricevuta,
        ];
    }

    /**
     * Senza daticert.xml non si sa se è arrivata o partita: il verso lo sceglie l'operatore.
     *
     * @param  array<string, string>  $intestazioni
     * @return array{verso: null, mezzo: string, data: string|null, corrispondente: string|null, oggetto: string|null, identificativo_messaggio: string|null, ricevuta: false}
     */
    private function normale(array $intestazioni): array
    {
        $data = null;
        try {
            // Tra parentesi c'è solo il nome del fuso
            $scritta = trim((string) preg_replace('/\([^)]*\)/', '', $intestazioni['date'] ?? ''));
            $data = $scritta === '' ? null : Carbon::parse($scritta)->setTimezone('Europe/Rome');
        } catch (\Throwable) {
        }

        return [
            'verso' => null,
            'mezzo' => 'email',
            'data' => $this->giorno($data),
            'corrispondente' => $this->limita(trim((string) preg_replace('/"([^"]*)"/', '$1', $this->testo($intestazioni['from'] ?? ''))), 200),
            'oggetto' => $this->limita($this->testo($intestazioni['subject'] ?? ''), 255),
            'identificativo_messaggio' => RegistrazioneProtocollo::identificativo($intestazioni['message-id'] ?? null),
            'ricevuta' => false,
        ];
    }

    /**
     * Il file daticert.xml della busta esterna.
     *
     * @param  array<string, string>  $intestazioni
     */
    private function daticert(array $intestazioni, string $corpo, int $livello = 0): ?string
    {
        $tipo = $intestazioni['content-type'] ?? '';
        if (stripos($tipo, 'multipart/') === 0) {
            $confine = $this->parametro($tipo, 'boundary');
            if ($confine === null || $livello >= self::PROFONDITA) {
                return null;
            }
            foreach (array_slice(explode("\n--".$confine, "\n".$corpo), 1) as $parte) {
                if (str_starts_with($parte, '--')) {
                    break;
                }
                // La prima riga è ciò che resta del separatore
                [$sue, $suo] = $this->separa(substr((string) strstr($parte, "\n"), 1));
                $trovato = $this->daticert($sue, $suo, $livello + 1);
                if ($trovato !== null) {
                    return $trovato;
                }
            }

            return null;
        }

        $nome = $this->parametro($intestazioni['content-disposition'] ?? '', 'filename') ?? $this->parametro($tipo, 'name');
        if (strtolower((string) $nome) !== 'daticert.xml' || strlen($corpo) > self::MASSIMO_DATICERT) {
            return null;
        }

        return match (strtolower(trim($intestazioni['content-transfer-encoding'] ?? ''))) {
            'base64' => (string) base64_decode($corpo),
            'quoted-printable' => quoted_printable_decode($corpo),
            default => $corpo,
        };
    }

    /**
     * Intestazioni in minuscolo, con le righe spezzate riunite, e corpo.
     *
     * @return array{array<string, string>, string}
     */
    private function separa(string $messaggio): array
    {
        $messaggio = str_starts_with($messaggio, "\xEF\xBB\xBF") ? substr($messaggio, 3) : $messaggio;
        // Un messaggio può cominciare dalla riga vuota: allora non ha intestazioni
        $fine = preg_match('/^\r?$/m', substr($messaggio, 0, 256 * 1024), $riga, PREG_OFFSET_CAPTURE) === 1 ? $riga[0][1] : strlen($messaggio);
        $testa = (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($messaggio, 0, $fine));
        $intestazioni = [];
        foreach (preg_split('/\r?\n/', $testa) ?: [] as $linea) {
            if (preg_match('/^([A-Za-z0-9-]+):\s*(.*)$/s', $linea, $m) === 1) {
                $intestazioni[strtolower($m[1])] ??= trim($m[2]);
            }
        }

        return [$intestazioni, ltrim(substr($messaggio, $fine), "\r\n")];
    }

    private function parametro(string $intestazione, string $nome): ?string
    {
        return preg_match('/;\s*'.$nome.'\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $intestazione, $m) === 1 ? (($m[2] ?? '') ?: $m[1]) : null;
    }

    /** Un'intestazione con le parole codificate (=?utf-8?…?=) in chiaro. */
    private function testo(string $valore): string
    {
        $chiaro = @iconv_mime_decode($valore, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        $chiaro = $chiaro === false || $chiaro === '' ? $valore : $chiaro;

        return mb_check_encoding($chiaro, 'UTF-8') ? $chiaro : mb_convert_encoding($chiaro, 'UTF-8', 'ISO-8859-1');
    }

    /** Il protocollo non accetta documenti di domani. */
    private function giorno(?Carbon $data): ?string
    {
        return $data === null || $data->toDateString() > OraItaliana::oggi()->toDateString() ? null : $data->toDateString();
    }

    private function limita(string $valore, int $massimo): ?string
    {
        $valore = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $valore));

        return $valore === '' ? null : mb_substr($valore, 0, $massimo);
    }
}
