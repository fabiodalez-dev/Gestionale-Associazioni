<?php

namespace App\Services\Email;

use App\Models\SmtpSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Legge nel DNS i record SPF, DKIM e DMARC del dominio del mittente. Dice solo
 * quello che il DNS permette di sapere: che un record c'è ed è scritto bene, non
 * che il server di posta sia autorizzato o firmi davvero.
 *
 * @phpstan-type Voce array{stato: string, testo: string, record?: string, frase?: string}
 * @phpstan-type Esito array{dominio: string, server: string, voci: array<string, Voce>, avvisi: list<array{stato: string, testo: string, frase?: string}>, cambiati: list<string>}
 */
class ControlloDominioPosta
{
    public const OK = 'ok';

    public const ATTENZIONE = 'attenzione';

    public const ERRORE = 'errore';

    public const IGNOTO = 'ignoto';

    /** @var array<string, array{0: string, 1: string}> etichetta e colore */
    public const STATI = [
        self::OK => ['Presente', 'text-bg-success'],
        self::ATTENZIONE => ['Da migliorare', 'text-bg-warning'],
        self::ERRORE => ['Da correggere', 'text-bg-danger'],
        self::IGNOTO => ['Non verificabile', 'text-bg-secondary'],
    ];

    /** Passato questo tempo non si fanno altre domande al DNS. */
    public const SECONDI = 8;

    /** Nomi più usati per la chiave DKIM: il DNS non ne dà l'elenco. */
    private const SELETTORI = ['default', 'google', 'selector1', 'selector2', 'k1', 'k2', 's1', 's2', 'mail', 'dkim'];

    /** @var array<string, list<string>> domini gratuiti => server da cui possono spedire */
    private const GRATUITI = [
        'gmail.com' => ['gmail.com', 'google.com'], 'googlemail.com' => ['gmail.com', 'google.com'],
        'libero.it' => ['libero.it'], 'iol.it' => ['libero.it'], 'inwind.it' => ['libero.it'], 'blu.it' => ['libero.it'],
        'virgilio.it' => ['virgilio.it'], 'tim.it' => ['tim.it', 'virgilio.it'], 'alice.it' => ['alice.it', 'tim.it', 'virgilio.it'], 'tin.it' => ['tin.it', 'tim.it', 'virgilio.it'],
        'tiscali.it' => ['tiscali.it'], 'fastwebnet.it' => ['fastwebnet.it'], 'email.it' => ['email.it'],
        'hotmail.com' => ['outlook.com', 'office365.com'], 'hotmail.it' => ['outlook.com', 'office365.com'], 'outlook.com' => ['outlook.com', 'office365.com'], 'outlook.it' => ['outlook.com', 'office365.com'], 'live.com' => ['outlook.com', 'office365.com'], 'live.it' => ['outlook.com', 'office365.com'],
        'yahoo.com' => ['yahoo.com'], 'yahoo.it' => ['yahoo.com'], 'icloud.com' => ['me.com', 'icloud.com'], 'me.com' => ['me.com', 'icloud.com'],
    ];

    private Carbon $finoA;

    public function __construct(private readonly LettoreDns $dns) {}

    public function disponibile(): bool
    {
        return $this->dns->disponibile();
    }

    /**
     * Controlla e salva l'esito. Nel controllo mensile annota che cosa è
     * cambiato dall'ultima volta; quando lo chiede una persona riparte da zero.
     */
    public function controlla(SmtpSetting $posta, bool $mensile = false): void
    {
        $prima = $this->esito($posta);
        // Senza un selettore scritto si ricerca la chiave trovata l'altra volta: se il DNS dice che non c'è più, è un cambiamento
        $trovata = $mensile && ($prima['voci']['dkim']['stato'] ?? null) === self::OK ? ($prima['voci']['dkim']['record'] ?? null) : null;
        $nuovo = $this->leggi($posta, $trovata);

        if ($mensile && $prima !== null) {
            foreach ($nuovo['voci'] as $nome => $voce) {
                $vecchia = $prima['voci'][$nome] ?? null;
                if ($vecchia === null) {
                    continue;
                }
                if ($voce['stato'] === self::IGNOTO) {
                    // Un DNS che non risponde non è un cambiamento
                    $nuovo['voci'][$nome] = $vecchia;
                } elseif ($vecchia['stato'] !== self::IGNOTO && [$vecchia['stato'], $vecchia['record'] ?? null] !== [$voce['stato'], $voce['record'] ?? null]) {
                    $nuovo['cambiati'][] = strtoupper($nome).': '.$voce['testo'];
                }
            }
            $nuovo['cambiati'] = array_values(array_unique([...$prima['cambiati'], ...$nuovo['cambiati']]));
        }

        // Fuori dai campi compilabili: il registro delle modifiche non serve a un controllo
        $posta->forceFill(['controllo_dominio' => $nuovo, 'controllo_dominio_il' => now()])->saveQuietly();
    }

    /** @return Esito|null l'ultimo esito, se vale ancora per il mittente e il server di oggi */
    public function esito(SmtpSetting $posta): ?array
    {
        /** @var Esito|null $esito */
        $esito = $posta->controllo_dominio;

        return $esito !== null && [$esito['dominio'], $esito['server']] === [self::dominio($posta), self::server($posta)] ? $esito : null;
    }

    /** @return Esito */
    private function leggi(SmtpSetting $posta, ?string $chiaveTrovata = null): array
    {
        $this->finoA = now()->addSeconds(self::SECONDI);
        $dominio = self::dominio($posta);
        $server = self::server($posta);
        $esito = ['dominio' => $dominio, 'server' => $server, 'voci' => [], 'avvisi' => [], 'cambiati' => []];

        if (isset(self::GRATUITI[$dominio])) {
            // I record di Gmail o Libero li gestisce il fornitore: controllarli non direbbe niente
            $esito['avvisi'][] = $this->sotto($server, self::GRATUITI[$dominio])
                ? ['stato' => self::OK, 'testo' => "L'indirizzo è di {$dominio} e la posta parte dai suoi server: i record li gestisce il fornitore. Per molti invii conviene un indirizzo con il dominio dell'associazione."]
                : ['stato' => self::ERRORE, 'testo' => "Il mittente è un indirizzo {$dominio}, ma la posta parte da {$server}. Solo i server di {$dominio} possono spedire a suo nome: molti messaggi finiranno nello spam o saranno rifiutati. Usa come mittente un indirizzo con il dominio dell'associazione, oppure il server di posta di {$dominio}."];

            return $esito;
        }

        $utente = Str::contains((string) $posta->smtp_user, '@') ? self::ascii(Str::afterLast((string) $posta->smtp_user, '@')) : $dominio;
        if (! $this->sotto($utente, [$dominio]) && ! $this->sotto($dominio, [$utente])) {
            $esito['avvisi'][] = [
                'stato' => self::ATTENZIONE,
                'testo' => "Il mittente è di {$dominio}, ma ti colleghi al server con un indirizzo di {$utente}. Il server potrebbe firmare i messaggi come {$utente}: in quel caso la firma non vale per {$dominio}.",
                'frase' => "Inviamo da {$server} con mittente @{$dominio}. Vi chiediamo di firmare i messaggi (DKIM) con il dominio {$dominio} e non con {$utente}.",
            ];
        }

        $esito['voci'] = ['spf' => $this->spf($dominio, $server), 'dkim' => $this->dkim($dominio, $server, $posta->dkim_selettore, $chiaveTrovata), 'dmarc' => $this->dmarc($dominio)];

        return $esito;
    }

    /** @return Voce */
    private function spf(string $dominio, string $server): array
    {
        $record = $this->txt($dominio, '/^v=spf1(\s|$)/i');
        $chiedi = "Per il dominio {$dominio} serve un solo record TXT SPF (v=spf1 …) che autorizzi il nostro server di posta, {$server}.";

        if ($record === null) {
            return $this->nonRisponde();
        }
        if ($record === []) {
            return ['stato' => self::ERRORE, 'testo' => 'Manca. Chi riceve non può sapere quali server spediscono per il tuo dominio.', 'frase' => $chiedi.' Oggi non c\'è.'];
        }
        $testo = implode("\n", $record);
        if (count($record) > 1) {
            return ['stato' => self::ERRORE, 'testo' => 'Ci sono '.count($record).' record SPF: ne è ammesso uno solo, e così non ne vale nessuno.', 'record' => $testo, 'frase' => $chiedi.' Oggi ce ne sono '.count($record).': vanno uniti in uno solo.'];
        }

        $regole = preg_split('/\s+/', strtolower(trim($record[0]))) ?: [];
        if (array_intersect($regole, ['all', '+all']) !== []) {
            return ['stato' => self::ERRORE, 'testo' => 'Il record autorizza chiunque a spedire per il tuo dominio (+all).', 'record' => $testo, 'frase' => $chiedi.' Oggi finisce con «+all», che autorizza chiunque: va cambiato in «~all».'];
        }
        if (count(preg_grep('/^[+?~-]?(include:|exists:|redirect=|(a|mx|ptr)([:\/]|$))/', $regole) ?: []) > 10) {
            return ['stato' => self::ERRORE, 'testo' => 'Il record rimanda a più di 10 altri domini: oltre questo limite non vale.', 'record' => $testo, 'frase' => $chiedi.' Oggi ha più di 10 rimandi: vanno tolti quelli che non servono.'];
        }

        // Con «all» un eventuale «redirect» non conta
        $rifiuta = array_intersect($regole, ['-all', '~all']) !== [];
        if ($rifiuta && preg_grep('/^\+?(include:|exists:|ip4:|ip6:|(a|mx|ptr)([:\/]|$))/', $regole) === []) {
            return ['stato' => self::ERRORE, 'testo' => 'Il record non autorizza nessun server: dice di rifiutare tutta la posta del tuo dominio.', 'record' => $testo, 'frase' => $chiedi.' Oggi non autorizza nessuno: va aggiunto il nostro server prima di «all».'];
        }

        // Il server può essere autorizzato da un rimando o da un indirizzo IP: da qui non si può dire né sì né no
        $rimandi = array_map(fn (string $r): string => (string) preg_replace('/^\+?(include:|redirect=)/', '', $r), array_values(preg_grep('/^\+?(include:|redirect=)/', $regole) ?: []));
        $verifica = " Da qui non si può sapere se autorizza {$server}: ".($rimandi === [] ? 'chiedilo a chi gestisce il dominio.' : 'rimanda a '.implode(', ', $rimandi).'. Controlla che ci sia il tuo fornitore di posta.');
        $frase = "Il record SPF di {$dominio} autorizza il nostro server di posta, {$server}? Se no, va aggiunto al record che c'è già, senza crearne un secondo.";
        $chiuso = $rifiuta || preg_grep('/^redirect=/', $regole) !== [];

        return $chiuso
            ? ['stato' => self::OK, 'testo' => 'C\'è un solo record ed è scritto bene.'.$verifica, 'record' => $testo, 'frase' => $frase]
            : ['stato' => self::ATTENZIONE, 'testo' => 'Il record c\'è, ma non dice di rifiutare i server non elencati (manca «~all» o «-all» in fondo).'.$verifica, 'record' => $testo, 'frase' => $frase.' In fondo serve «~all».'];
    }

    /** @return Voce */
    private function dkim(string $dominio, string $server, ?string $selettore, ?string $trovata): array
    {
        $chiedi = "Vi chiediamo di attivare la firma DKIM per {$dominio} sulla posta che parte da {$server}, di pubblicare la chiave nel DNS e di dirci il nome del selettore.";
        $sconosciuto = false;
        $revocata = null;

        foreach ($selettore !== null ? [$selettore] : array_unique(array_filter([$trovata, ...self::SELETTORI])) as $nome) {
            $chiavi = $this->txt("{$nome}._domainkey.{$dominio}", '/(^|;)\s*p\s*=/i');
            if ($chiavi === null) {
                $sconosciuto = true;
            } elseif (preg_grep('/(^|;)\s*p\s*=\s*[^\s;]/i', $chiavi) !== []) {
                return ['stato' => self::OK, 'testo' => "La chiave «{$nome}» è pubblicata. Da qui non si può sapere se il server firma davvero i messaggi: aprine uno arrivato a una casella Gmail e scegli «Mostra originale».", 'record' => $nome];
            } elseif ($chiavi !== []) {
                // Chi cambia chiave lascia spesso la vecchia vuota: un altro nome può averne una valida
                $revocata ??= $nome;
            }
        }

        return match (true) {
            $sconosciuto => $this->nonRisponde(),
            $revocata !== null => ['stato' => self::ERRORE, 'testo' => "La chiave «{$revocata}» è stata revocata: è vuota.".($selettore === null ? ' Con i nomi più comuni non ce n\'è una valida: se usi un altro nome scrivilo qui sotto.' : ''), 'record' => $revocata, 'frase' => $chiedi],
            $selettore !== null => ['stato' => self::ERRORE, 'testo' => "Con il selettore «{$selettore}» non c'è nessuna chiave.", 'frase' => $chiedi],
            $trovata !== null => ['stato' => self::ERRORE, 'testo' => "La chiave «{$trovata}» non c'è più, e con i nomi più comuni non ce n'è un'altra.", 'frase' => $chiedi],
            default => ['stato' => self::IGNOTO, 'testo' => 'Per trovare la chiave serve il nome del selettore, e con i più comuni non c\'è. Lo sa chi gestisce la posta; si legge anche in un messaggio ricevuto, alla voce «DKIM-Signature», dopo «s=». Scrivilo qui sotto e ripeti il controllo.', 'frase' => $chiedi],
        };
    }

    /** @return Voce */
    private function dmarc(string $dominio): array
    {
        $record = [];
        // Un sottodominio senza record usa quello del dominio principale
        for ($nome = $dominio; $record === [] && str_contains($nome, '.'); $nome = Str::after($nome, '.')) {
            $record = $this->txt("_dmarc.{$nome}", '/^v\s*=\s*DMARC1\s*(;|$)/i');
        }
        $frase = "Per il dominio {$dominio} serve un solo record TXT in _dmarc.{$dominio}. Per cominciare basta «v=DMARC1; p=none».";

        if ($record === null) {
            return $this->nonRisponde();
        }
        if ($record === []) {
            return ['stato' => self::ATTENZIONE, 'testo' => 'Manca. Gmail lo chiede a chi manda più di 5.000 messaggi al giorno, ma aiuta anche chi ne manda pochi.', 'frase' => $frase];
        }
        $testo = implode("\n", $record);
        if (count($record) > 1) {
            return ['stato' => self::ERRORE, 'testo' => 'Ci sono più record DMARC: ne è ammesso uno solo, e così non ne vale nessuno.', 'record' => $testo, 'frase' => $frase.' Oggi ce n\'è più di uno.'];
        }
        if (preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $record[0], $regola) !== 1) {
            return ['stato' => self::ERRORE, 'testo' => 'Il record c\'è, ma manca la regola «p=»: così non vale.', 'record' => $testo, 'frase' => $frase];
        }

        return ['stato' => self::OK, 'record' => $testo, 'testo' => match (strtolower($regola[1])) {
            'none' => 'Il record c\'è. Con «p=none» chi riceve non blocca i messaggi falsi, ma per le regole di Gmail basta.',
            default => 'Il record c\'è e chiede di fermare i messaggi che non superano i controlli. Se SPF o DKIM non sono a posto, può fermare anche i tuoi.',
        }];
    }

    /** @return Voce */
    private function nonRisponde(): array
    {
        return ['stato' => self::IGNOTO, 'testo' => 'Il DNS non ha risposto in tempo. Riprova tra qualche minuto.'];
    }

    /** @return list<string>|null i record che corrispondono, in ordine stabile; null se non si sa */
    private function txt(string $nome, string $modello): ?array
    {
        $record = now()->lt($this->finoA) ? $this->dns->txt($nome) : null;
        if ($record === null) {
            return null;
        }
        $trovati = array_values(preg_grep($modello, array_map(fn (string $r): string => mb_scrub(trim($r)), $record)) ?: []);
        sort($trovati);

        return $trovati;
    }

    private static function dominio(SmtpSetting $posta): string
    {
        return self::ascii(Str::afterLast((string) $posta->from_email, '@'));
    }

    private static function server(SmtpSetting $posta): string
    {
        return strtolower(trim((string) $posta->smtp_host));
    }

    /** Nel DNS «città.it» si cerca come «xn--citt-3na.it». */
    private static function ascii(string $dominio): string
    {
        $dominio = mb_strtolower(trim($dominio, " \t."));

        return (function_exists('idn_to_ascii') ? idn_to_ascii($dominio) : false) ?: $dominio;
    }

    /** @param  list<string>  $domini */
    private function sotto(string $host, array $domini): bool
    {
        return collect($domini)->contains(fn (string $d): bool => $host === $d || str_ends_with($host, '.'.$d));
    }
}
