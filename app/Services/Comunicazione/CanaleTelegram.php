<?php

namespace App\Services\Comunicazione;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Settings\TelegramSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Messaggi sul canale Telegram dell'associazione (#288): solo comunicazioni
 * ed eventi che chiunque può già leggere, in testo semplice.
 */
class CanaleTelegram
{
    public const INCERTO = 'Telegram non ha confermato l\'invio. Guarda nel canale se il messaggio c\'è, prima di riprovare.';

    private const ESTRATTO = 700;

    public static function pubblicabile(Annuncio|Evento $elemento): bool
    {
        if ($elemento->solo_soci) {
            return false;
        }

        return $elemento instanceof Annuncio
            ? $elemento->isPubblicato()
            : $elemento->stato_pubblicazione === Evento::STATO_PUBBLICATO && $elemento->corso_id === null;
    }

    public static function testo(Annuncio|Evento $elemento, Associazione $associazione): string
    {
        [$titolo, $quando, $luogo, $corpo] = $elemento instanceof Annuncio
            ? [$elemento->titolo, $elemento->isConvocazione() ? $elemento->data_assemblea : null, $elemento->isConvocazione() ? $elemento->luogo_assemblea : null, self::daHtml($elemento->corpoHtmlPerPagina())]
            : [($elemento->isAnnullato() ? 'Annullato: ' : '').$elemento->titolo, $elemento->data_evento, $elemento->luogo, (string) $elemento->descrizione];

        $link = match (true) {
            ! $associazione->isVisibilePubblicamente() => null,
            $elemento instanceof Evento => route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $elemento->id]),
            // La pagina giusta si cerca all'apertura: con altre comunicazioni questa si sposta
            default => route('pubblico.novita', ['associazione' => $associazione->slug, 'annuncio' => $elemento->id]),
        };

        return implode("\n\n", array_filter([
            (string) $titolo,
            implode("\n", array_filter([
                $quando === null ? null : 'Quando: '.$quando->format('d/m/Y').' alle '.$quando->format('H:i'),
                filled($luogo) ? 'Dove: '.$luogo : null,
            ])),
            $elemento instanceof Evento && filled($elemento->avviso_cambio) ? (string) $elemento->avviso_cambio : null,
            self::estratto($corpo),
            $link,
        ], filled(...)));
    }

    /** @return string|null il motivo per cui non è andata, null se Telegram ha confermato */
    public function invia(TelegramSettings $impostazioni, string $testo): ?string
    {
        try {
            $risposta = Http::withoutRedirecting()->connectTimeout(5)->timeout(10)->acceptJson()->asJson()
                ->post('https://api.telegram.org/bot'.$impostazioni->token().'/sendMessage', ['chat_id' => $impostazioni->canale, 'text' => $testo]);
        } catch (ConnectionException) {
            // Il messaggio dell'eccezione contiene l'indirizzo, e quindi il token: non va da nessuna parte
            return self::INCERTO;
        }

        return match (true) {
            $risposta->successful() && $risposta->json('ok') === true => null,
            in_array($risposta->status(), [401, 404], true) => 'Il token del bot non è valido.',
            $risposta->status() === 400 => 'Telegram non accetta il messaggio: controlla il nome del canale e che il bot ne sia amministratore.',
            $risposta->status() === 403 => 'Il bot non può scrivere nel canale: aggiungilo tra gli amministratori.',
            $risposta->status() === 429 => 'Troppi messaggi in poco tempo: riprova tra qualche minuto.',
            default => self::INCERTO,
        };
    }

    private static function daHtml(?string $html): string
    {
        $testo = (string) preg_replace('#<br\s*/?>|</(p|h\d|li|tr|div)>#i', "\n", (string) $html);

        return html_entity_decode(strip_tags($testo), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function estratto(string $testo): string
    {
        $testo = (string) preg_replace(['/[ \t\x{00A0}]+/u', '/ ?\R ?/u', '/\n{3,}/'], [' ', "\n", "\n\n"], $testo);

        return Str::limit(trim($testo), self::ESTRATTO, '…', preserveWords: true);
    }
}
