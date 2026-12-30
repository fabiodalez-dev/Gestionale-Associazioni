<?php

namespace App\Services\Comunicazione;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Mansione;
use App\Models\RaccoltaFondi;
use App\Services\Eventi\ImmagineSocialEvento;
use App\Settings\TelegramSettings;
use App\Support\OraItaliana;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Messaggi sul canale Telegram dell'associazione (#288): solo comunicazioni,
 * eventi, raccolte fondi e posizioni di volontariato che chiunque può già
 * leggere. Testo semplice, con un'immagine se chi invia la sceglie (#385).
 */
class CanaleTelegram
{
    public const INCERTO = 'Telegram non ha confermato l\'invio. Guarda nel canale se il messaggio c\'è, prima di riprovare.';

    private const ESTRATTO = 700;

    /** Lunghezza massima di un messaggio e del testo sotto una foto. */
    private const MESSAGGIO = 4096;

    private const DIDASCALIA = 1024;

    /** Oltre, Telegram rifiuta la foto. */
    private const PESO_FOTO = 10 * 1024 * 1024;

    public function __construct(private readonly ImmagineSocialEvento $card) {}

    public static function pubblicabile(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): bool
    {
        if ($elemento instanceof RaccoltaFondi || $elemento instanceof Mansione) {
            // Senza la pagina sul sito il messaggio non porterebbe da nessuna parte
            return $elemento->pubblica && $elemento->associazione?->isVisibilePubblicamente() === true
                && ($elemento instanceof Mansione || $elemento->al->toDateString() >= OraItaliana::adesso()->toDateString());
        }
        if ($elemento->solo_soci) {
            return false;
        }

        return $elemento instanceof Annuncio
            ? $elemento->isPubblicato()
            : $elemento->stato_pubblicazione === Evento::STATO_PUBBLICATO && $elemento->corso_id === null;
    }

    /** Il messaggio intero. Se non ci sta nel massimo si accorciano i testi, mai il link. */
    public static function testo(Annuncio|Evento|RaccoltaFondi|Mansione $elemento, Associazione $associazione, int $massimo = self::MESSAGGIO): string
    {
        [$titolo, $dettagli, $avviso, $corpo] = match (true) {
            $elemento instanceof Annuncio => [$elemento->titolo, $elemento->isConvocazione() ? self::quandoDove($elemento->data_assemblea, $elemento->luogo_assemblea) : [], null, self::daHtml($elemento->corpoHtmlPerPagina())],
            $elemento instanceof Evento => [($elemento->isAnnullato() ? 'Annullato: ' : '').$elemento->titolo, self::quandoDove($elemento->data_evento, $elemento->luogo), $elemento->avviso_cambio, $elemento->descrizione],
            $elemento instanceof RaccoltaFondi => [$elemento->nome, self::raccolta($elemento), null, $elemento->testo],
            default => ['Cerchiamo volontari: '.$elemento->nome, self::posizione($elemento), null, $elemento->descrizione],
        };

        $link = match (true) {
            ! $associazione->isVisibilePubblicamente() => null,
            $elemento instanceof Evento => route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $elemento->id]),
            $elemento instanceof RaccoltaFondi => route('pubblico.raccolte.show', ['associazione' => $associazione->slug, 'raccolta' => $elemento->id]),
            $elemento instanceof Mansione => route('pubblico.volontariato.show', ['associazione' => $associazione->slug, 'mansione' => $elemento->id]),
            // La pagina giusta si cerca all'apertura: con altre comunicazioni questa si sposta
            default => route('pubblico.novita', ['associazione' => $associazione->slug, 'annuncio' => $elemento->id]),
        };

        $unisci = fn (string $avviso, string $corpo): string => implode("\n\n", array_filter([(string) $titolo, implode("\n", $dettagli), $avviso, $corpo, $link], filled(...)));
        $avviso = self::accorcia((string) $avviso, self::ESTRATTO, $massimo - self::lunghezza($unisci('', '')) - 2);

        return $unisci($avviso, self::accorcia(self::pulito((string) $corpo), self::ESTRATTO, $massimo - self::lunghezza($unisci($avviso, '')) - 2));
    }

    /** Il testo sotto la foto, null se neanche accorciato ci sta. */
    public static function didascalia(Annuncio|Evento|RaccoltaFondi|Mansione $elemento, Associazione $associazione): ?string
    {
        $testo = self::testo($elemento, $associazione, self::DIDASCALIA);

        return self::lunghezza($testo) <= self::DIDASCALIA ? $testo : null;
    }

    /**
     * L'immagine che si può allegare: la card di un evento o la foto di una
     * raccolta. Niente per un evento annullato: la card non lo dice.
     *
     * @return array{contenuto: string, nome: string, tipo: string}|null
     */
    public function immagine(Annuncio|Evento|RaccoltaFondi|Mansione $elemento): ?array
    {
        try {
            if ($elemento instanceof Evento) {
                $percorso = ! $elemento->isAnnullato() && $this->card->disponibile() ? $this->card->percorso($elemento) : null;
                $tipo = 'image/png';
            } else {
                $foto = $elemento instanceof RaccoltaFondi ? $elemento->getFirstMedia(RaccoltaFondi::COLLEZIONE_FOTO) : null;
                $percorso = $foto?->getPath();
                $tipo = (string) $foto?->mime_type;
            }
            if ($percorso === null || ! is_file($percorso) || filesize($percorso) > self::PESO_FOTO) {
                return null;
            }

            return ['contenuto' => (string) file_get_contents($percorso), 'nome' => 'immagine.'.pathinfo($percorso, PATHINFO_EXTENSION), 'tipo' => $tipo];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @param  array{contenuto: string, nome: string, tipo: string}|null  $immagine
     * @return string|null il motivo per cui non è andata, null se Telegram ha confermato
     */
    public function invia(TelegramSettings $impostazioni, string $testo, ?array $immagine = null): ?string
    {
        $indirizzo = 'https://api.telegram.org/bot'.$impostazioni->token();
        $http = Http::withoutRedirecting()->connectTimeout(5)->acceptJson();
        try {
            $risposta = $immagine === null
                ? $http->timeout(10)->asJson()->post($indirizzo.'/sendMessage', ['chat_id' => $impostazioni->canale, 'text' => $testo])
                : $http->timeout(30)->attach('photo', $immagine['contenuto'], $immagine['nome'], ['Content-Type' => $immagine['tipo']])
                    ->post($indirizzo.'/sendPhoto', ['chat_id' => $impostazioni->canale, 'caption' => $testo]);
        } catch (ConnectionException) {
            // Il messaggio dell'eccezione contiene l'indirizzo, e quindi il token: non va da nessuna parte.
            // Con la foto non si ripiega sul solo testo: potrebbe essere già arrivata
            return self::INCERTO;
        }

        return match (true) {
            $risposta->successful() && $risposta->json('ok') === true => null,
            in_array($risposta->status(), [401, 404], true) => 'Il token del bot non è valido.',
            $risposta->status() === 400 && $immagine !== null => 'Telegram non accetta il messaggio: prova senza immagine, poi controlla il nome del canale e che il bot ne sia amministratore.',
            $risposta->status() === 400 => 'Telegram non accetta il messaggio: controlla il nome del canale e che il bot ne sia amministratore.',
            $risposta->status() === 403 => 'Il bot non può scrivere nel canale: aggiungilo tra gli amministratori.',
            $risposta->status() === 413 => 'L\'immagine è troppo pesante per Telegram: invia senza.',
            $risposta->status() === 429 => 'Troppi messaggi in poco tempo: riprova tra qualche minuto.',
            default => self::INCERTO,
        };
    }

    /** @return list<string> */
    private static function quandoDove(?\DateTimeInterface $quando, ?string $luogo): array
    {
        return array_values(array_filter([
            $quando === null ? '' : 'Quando: '.$quando->format('d/m/Y').' alle '.$quando->format('H:i'),
            filled($luogo) ? 'Dove: '.$luogo : '',
        ], filled(...)));
    }

    /** @return list<string> senza la cifra raccolta, che cambia a ogni donazione */
    private static function raccolta(RaccoltaFondi $raccolta): array
    {
        $fine = $raccolta->al->format('d/m/Y');

        return array_values(array_filter([
            $raccolta->aperta() ? 'Si può donare fino al '.$fine : 'Si può donare dal '.$raccolta->dal->format('d/m/Y').' al '.$fine,
            $raccolta->obiettivo !== null ? 'Obiettivo: '.number_format((float) $raccolta->obiettivo, 2, ',', '.').' €' : '',
        ], filled(...)));
    }

    /** @return list<string> */
    private static function posizione(Mansione $mansione): array
    {
        $sede = $mansione->sede()->withoutGlobalScopes()->value('nome');

        return array_values(array_filter([
            filled($sede) ? 'Dove: '.$sede : '',
            filled($mansione->impegno) ? 'Impegno: '.$mansione->impegno : '',
            filled($mansione->cosa_serve) ? 'Cosa serve: '.$mansione->cosa_serve : '',
        ], filled(...)));
    }

    private static function daHtml(?string $html): string
    {
        $testo = (string) preg_replace('#<br\s*/?>|</(p|h\d|li|tr|div)>#i', "\n", (string) $html);

        return html_entity_decode(strip_tags($testo), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function pulito(string $testo): string
    {
        return trim((string) preg_replace(['/[ \t\x{00A0}]+/u', '/ ?\R ?/u', '/\n{3,}/'], [' ', "\n", "\n\n"], $testo));
    }

    /** Al massimo $limite caratteri e, nella misura di Telegram, $spazio. */
    private static function accorcia(string $testo, int $limite, int $spazio): string
    {
        for ($limite = min($limite, max(0, $spazio)); $limite > 0; $limite -= 10) {
            $corto = Str::limit($testo, $limite, '…', preserveWords: true);
            if (self::lunghezza($corto) <= $spazio) {
                return $corto;
            }
        }

        return '';
    }

    /** Come conta Telegram: un'emoji vale due. */
    private static function lunghezza(string $testo): int
    {
        return intdiv(strlen(mb_convert_encoding($testo, 'UTF-16LE', 'UTF-8')), 2);
    }
}
