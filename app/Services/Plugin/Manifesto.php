<?php

namespace App\Services\Plugin;

use App\Support\RuoliAssociazione;
use Illuminate\Support\Str;

/** Il file plugin.json di un plugin, controllato. */
final readonly class Manifesto
{
    public const FILE = 'plugin.json';

    private const NOME = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    /**
     * @param  array<string, array{titolo: string, ruoli: list<string>}>  $permessi  azione => etichetta e ruoli che la ricevono all'inizio
     */
    private function __construct(
        public string $nome,
        public string $cartella,
        public string $titolo,
        public string $descrizione,
        /** @api letto dalla pagina «Plugin», gestione-plugin/index.blade.php */
        public string $autore,
        public string $versione,
        public string $da,
        public string $fino,
        public array $permessi,
    ) {}

    public static function nomeValido(string $nome): bool
    {
        return strlen($nome) <= 40 && preg_match(self::NOME, $nome) === 1;
    }

    /** @throws PluginNonValido */
    public static function leggi(string $cartella): self
    {
        $nome = basename($cartella);
        if (! self::nomeValido($nome)) {
            throw new PluginNonValido('Il nome della cartella può avere solo lettere minuscole, numeri e trattini, fino a 40 caratteri.');
        }
        $dati = json_decode((string) @file_get_contents($cartella.'/'.self::FILE), true);
        if (! is_array($dati)) {
            throw new PluginNonValido('Il file '.self::FILE.' manca o non è un JSON valido.');
        }
        if (($dati['nome'] ?? null) !== $nome) {
            throw new PluginNonValido("In plugin.json il nome deve essere «{$nome}», come la cartella.");
        }

        return new self(
            nome: $nome,
            cartella: rtrim($cartella, '/'),
            titolo: self::testo($dati, 'titolo', 80),
            descrizione: self::testo($dati, 'descrizione', 500, false),
            autore: self::testo($dati, 'autore', 120, false),
            versione: self::versione($dati, 'versione'),
            da: self::versione($dati, 'gestionale_da'),
            fino: self::versione($dati, 'gestionale_fino'),
            permessi: self::permessi($dati['permessi'] ?? []),
        );
    }

    /**
     * Provato dalla versione «da» alla «fino» compresa: con «0.18» vanno bene
     * anche 0.18.1 e le successive correzioni.
     */
    public function compatibile(string $versione): bool
    {
        $serie = implode('.', array_slice(explode('.', $versione), 0, substr_count($this->fino, '.') + 1));

        return version_compare($versione, $this->da, '>=') && version_compare($serie, $this->fino, '<=');
    }

    /** Spazio dei nomi delle classi in src/: Plugin\RegistroVisite\ per «registro-visite». */
    public function spazio(): string
    {
        return 'Plugin\\'.Str::studly($this->nome).'\\';
    }

    public function permesso(string $azione): string
    {
        return PermessiPlugin::PREFISSO.$this->nome.'.'.$azione;
    }

    /** @param  array<mixed>  $dati */
    private static function testo(array $dati, string $campo, int $massimo, bool $serve = true): string
    {
        $valore = $dati[$campo] ?? '';
        if (! is_string($valore) || mb_strlen($valore) > $massimo || ($serve && trim($valore) === '')) {
            throw new PluginNonValido("In plugin.json «{$campo}» ".($serve ? 'serve e' : '')." può avere fino a {$massimo} caratteri.");
        }

        return trim($valore);
    }

    /** @param  array<mixed>  $dati */
    private static function versione(array $dati, string $campo): string
    {
        $valore = $dati[$campo] ?? null;
        if (! is_string($valore) || preg_match('/^\d+(\.\d+){1,2}$/', $valore) !== 1) {
            throw new PluginNonValido("In plugin.json «{$campo}» deve essere una versione, per esempio 1.0.0.");
        }

        return $valore;
    }

    /** @return array<string, array{titolo: string, ruoli: list<string>}> */
    private static function permessi(mixed $dati): array
    {
        if (! is_array($dati)) {
            throw new PluginNonValido('In plugin.json «permessi» deve essere un elenco di azioni.');
        }
        $permessi = [];
        foreach ($dati as $azione => $permesso) {
            if (! self::nomeValido((string) $azione) || ! is_array($permesso)) {
                throw new PluginNonValido("In plugin.json il permesso «{$azione}» non è valido: servono un nome con lettere minuscole, numeri e trattini, un titolo e i ruoli.");
            }
            $ruoli = $permesso['ruoli'] ?? [];
            if (! is_array($ruoli) || $ruoli !== array_filter($ruoli, is_string(...)) || array_diff($ruoli, array_keys(RuoliAssociazione::RUOLI_STAFF)) !== []) {
                throw new PluginNonValido("In plugin.json i ruoli del permesso «{$azione}» non esistono nel gestionale.");
            }
            $permessi[(string) $azione] = ['titolo' => self::testo($permesso, 'titolo', 120), 'ruoli' => array_values($ruoli)];
        }

        return $permessi;
    }
}
