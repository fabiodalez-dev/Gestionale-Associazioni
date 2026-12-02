<?php

namespace App\Support\Sistema;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Sonda della riscrittura degli URL: l'app chiama sé stessa per capire se i
 * file .htaccess funzionano. Con la riscrittura rotta il sito risponde solo
 * su /public/index.php/... (o rimanda a URL con /public/), e i link generati
 * dall'app portano a errori 404 o 500.
 *
 * - GET {base}/up risponde 200 → ok (salvo un redirect di /login/ verso
 *   {base}/public/, il classico segno della riscrittura a metà);
 * - altrimenti, se GET {base}/public/index.php/up risponde 200 → rotta:
 *   l'app c'è ma gli URL puliti non arrivano al front controller. /robots.txt
 *   dice quale .htaccess non lavora (quello di radice o public/.htaccess);
 * - errori di rete, timeout, nessuna risposta utile → non verificabile,
 *   senza allarme (molti hosting non permettono al server di chiamarsi da sé).
 *
 * Una base che finisce con /public conta come ok: l'app è servita
 * direttamente dalla cartella public e la riscrittura di radice non serve.
 */
final class SondaRiscritture
{
    public const OK = 'ok';

    public const ROTTA = 'rotta';

    public const NON_VERIFICABILE = 'non_verificabile';

    /**
     * @return array{esito: 'ok'|'rotta'|'non_verificabile', messaggio: string, prove: list<array{url: string, stato: int|null, location: string|null}>}
     */
    public function verifica(string $base): array
    {
        $base = rtrim($base, '/');
        foreach (['/public/index.php', '/index.php'] as $suffisso) {
            if (str_ends_with($base, $suffisso)) {
                $base = substr($base, 0, -strlen($suffisso));
                break;
            }
        }

        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            return self::esito(self::NON_VERIFICABILE, 'Indirizzo del sito non valido: la riscrittura degli URL non si può verificare.', []);
        }

        if (str_ends_with(strtolower($base), '/public')) {
            return self::esito(self::OK, 'Il sito è servito dalla cartella public: la riscrittura di radice non serve.', []);
        }

        $prove = [];
        $up = $this->prova($base.'/up', $prove);

        if ($up?->status() === 200) {
            $login = $this->prova($base.'/login/', $prove);
            if ($login !== null && $login->redirect() && self::versoPublic((string) $login->header('Location'), $base)) {
                return self::esito(self::ROTTA, 'La riscrittura degli URL è a metà: gli indirizzi con la barra finale vengono rimandati a URL che contengono /public/. Ricarica public/.htaccess dal pacchetto di installazione (e il file .htaccess nella cartella principale dell\'app).', $prove);
            }

            return self::esito(self::OK, 'La riscrittura degli URL funziona.', $prove);
        }

        $diretto = $this->prova($base.'/public/index.php/up', $prove);
        if ($diretto?->status() === 200) {
            $robots = $this->prova($base.'/robots.txt', $prove);
            $quale = $robots?->status() === 200
                ? 'Il file .htaccess nella cartella principale funziona, public/.htaccess no: ricarica public/.htaccess dal pacchetto di installazione.'
                : 'Ricarica dal pacchetto di installazione il file .htaccess nella cartella principale dell\'app e public/.htaccess, e verifica che l\'hosting abbia mod_rewrite attivo.';

            return self::esito(self::ROTTA, 'La riscrittura degli URL non funziona: l\'app risponde solo su /public/index.php. '.$quale, $prove);
        }

        return self::esito(self::NON_VERIFICABILE, 'Il server non riesce a chiamare sé stesso: la riscrittura degli URL non si può verificare da qui.', $prove);
    }

    /**
     * Il redirect porta a {base}/public/…? Confronto con la base (assoluta o
     * solo percorso, per un Location relativo), non con la semplice
     * sottostringa: un'app installata in un percorso che contiene davvero
     * /public/ non è un allarme.
     */
    private static function versoPublic(string $location, string $base): bool
    {
        if ($location === '') {
            return false;
        }

        if (preg_match('#^https?://#i', $location)) {
            return str_starts_with(strtolower($location), strtolower($base).'/public/');
        }

        $percorso = rtrim((string) parse_url($base, PHP_URL_PATH), '/');

        return str_starts_with($location, $percorso.'/public/');
    }

    /**
     * @param  list<array{url: string, stato: int|null, location: string|null}>  $prove
     */
    private function prova(string $url, array &$prove): ?Response
    {
        try {
            $risposta = Http::timeout(3)->connectTimeout(3)->withoutRedirecting()->get($url);
            $prove[] = ['url' => $url, 'stato' => $risposta->status(), 'location' => $risposta->header('Location') ?: null];

            return $risposta;
        } catch (\Throwable) {
            // Connessione rifiutata, timeout, DNS: nessun allarme
            $prove[] = ['url' => $url, 'stato' => null, 'location' => null];

            return null;
        }
    }

    /**
     * @param  'ok'|'rotta'|'non_verificabile'  $esito
     * @param  list<array{url: string, stato: int|null, location: string|null}>  $prove
     * @return array{esito: 'ok'|'rotta'|'non_verificabile', messaggio: string, prove: list<array{url: string, stato: int|null, location: string|null}>}
     */
    private static function esito(string $esito, string $messaggio, array $prove): array
    {
        return compact('esito', 'messaggio', 'prove');
    }
}
