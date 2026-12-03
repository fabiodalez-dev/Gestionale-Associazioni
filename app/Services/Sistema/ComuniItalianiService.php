<?php

namespace App\Services\Sistema;

use Illuminate\Support\Str;

/**
 * Comuni italiani in vigore per compilare città, provincia e CAP degli
 * indirizzi (issue #60). Il dataset è locale (resources/data/comuni.json,
 * rigenerato da `php artisan app:comuni-aggiorna`): a runtime non ci sono
 * chiamate esterne.
 *
 * Formato di ogni voce: {"nome": "Agliè", "sigla": "TO",
 * "codice_catastale": "A074", "cap": ["10011"]}. Il file si carica una volta
 * per processo e gli indici per CAP, per nome normalizzato e per codice
 * catastale restano in memoria.
 */
class ComuniItalianiService
{
    /** @var list<array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>|null */
    private ?array $comuni = null;

    /** @var array<string, list<int>> chiave "c" + CAP: i CAP numerici diventerebbero chiavi intere */
    private array $perCap = [];

    /** @var array<string, list<int>> */
    private array $perNome = [];

    /** @var array<string, int> */
    private array $perCodice = [];

    public function __construct(private readonly ?string $percorso = null) {}

    public static function percorsoPredefinito(): string
    {
        return resource_path('data/comuni.json');
    }

    /**
     * Comuni con il CAP indicato. cap_unico è true se il comune ha solo quel
     * CAP (allora scegliere il comune compila anche il CAP).
     *
     * @return list<array{nome: string, sigla: ?string, cap_unico: bool}>
     */
    public function perCap(string $cap): array
    {
        $cap = trim($cap);

        if (! preg_match('/^\d{5}$/', $cap)) {
            return [];
        }

        $this->carica();

        return array_map(fn (int $i) => [
            'nome' => $this->comuni[$i]['nome'],
            'sigla' => $this->comuni[$i]['sigla'],
            'cap_unico' => count($this->comuni[$i]['cap']) === 1,
        ], $this->perCap['c'.$cap] ?? []);
    }

    /**
     * Comuni il cui nome normalizzato inizia con (o, in subordine, contiene)
     * il testo cercato; maiuscole, accenti e apostrofi non contano.
     *
     * @return list<array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}>
     */
    public function cerca(string $testo, int $limite = 15): array
    {
        $q = self::normalizza($testo);

        if (mb_strlen($q) < 2) {
            return [];
        }

        $this->carica();

        $esatti = [];
        $iniziano = [];
        $contengono = [];

        foreach ($this->perNome as $nome => $indici) {
            if ($nome === $q) {
                array_push($esatti, ...$indici);
            } elseif (str_starts_with($nome, $q)) {
                array_push($iniziano, ...$indici);
            } elseif (str_contains($nome, $q)) {
                array_push($contengono, ...$indici);
            }
        }

        $ordina = fn (array $indici) => collect($indici)
            ->sortBy(fn (int $i) => $this->comuni[$i]['nome'])
            ->values()
            ->all();

        $trovati = array_slice(array_merge($ordina($esatti), $ordina($iniziano), $ordina($contengono)), 0, $limite);

        return array_map(fn (int $i) => $this->comuni[$i], $trovati);
    }

    /**
     * Comune per codice catastale, per chi ha già il codice (per esempio dal
     * codice fiscale, issue #59).
     *
     * @api
     *
     * @return array{nome: string, sigla: ?string, codice_catastale: string, cap: list<string>}|null
     */
    public function perCodiceCatastale(?string $codice): ?array
    {
        $codice = strtoupper(trim((string) $codice));

        if ($codice === '') {
            return null;
        }

        $this->carica();

        return isset($this->perCodice[$codice]) ? $this->comuni[$this->perCodice[$codice]] : null;
    }

    /** Minuscole, senza accenti, apostrofi, trattini e spazi multipli. */
    public static function normalizza(string $nome): string
    {
        $nome = Str::lower(Str::ascii($nome));
        $nome = preg_replace('/[^a-z0-9]+/', ' ', $nome) ?? $nome;

        return trim($nome);
    }

    private function carica(): void
    {
        if ($this->comuni !== null) {
            return;
        }

        $percorso = $this->percorso ?? self::percorsoPredefinito();
        $dati = is_readable($percorso) ? json_decode((string) file_get_contents($percorso), true) : null;
        $this->comuni = [];

        foreach (is_array($dati) ? $dati : [] as $voce) {
            if (! is_array($voce) || ! is_string($voce['nome'] ?? null)) {
                continue;
            }

            $i = count($this->comuni);
            $comune = [
                'nome' => $voce['nome'],
                'sigla' => is_string($voce['sigla'] ?? null) && $voce['sigla'] !== '' ? $voce['sigla'] : null,
                'codice_catastale' => (string) ($voce['codice_catastale'] ?? ''),
                'cap' => array_values(array_filter((array) ($voce['cap'] ?? []), fn ($c) => is_string($c) && preg_match('/^\d{5}$/', $c))),
            ];
            $this->comuni[] = $comune;

            foreach ($comune['cap'] as $cap) {
                $this->perCap['c'.$cap][] = $i;
            }
            $this->perNome[self::normalizza($comune['nome'])][] = $i;
            if ($comune['codice_catastale'] !== '') {
                $this->perCodice[$comune['codice_catastale']] = $i;
            }
        }
    }
}
