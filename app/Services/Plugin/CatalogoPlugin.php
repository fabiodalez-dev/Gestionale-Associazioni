<?php

namespace App\Services\Plugin;

/** I plugin presenti nella cartella, accesi o no. */
class CatalogoPlugin
{
    public function __construct(private readonly StatoPlugin $stato) {}

    public function versioneGestionale(): string
    {
        return (string) config('update.version');
    }

    /** @throws PluginNonValido */
    public function trova(string $nome): Manifesto
    {
        $cartella = config('plugin.percorso').'/'.$nome;
        if (! Manifesto::nomeValido($nome) || ! is_dir($cartella)) {
            throw new PluginNonValido("Nella cartella dei plugin non c'è «{$nome}».");
        }

        return Manifesto::leggi($cartella);
    }

    /**
     * Anche quelli con un plugin.json sbagliato, con il motivo, e quelli
     * accesi la cui cartella è sparita.
     *
     * @return array<string, array{manifesto: ?Manifesto, stato: 'acceso'|'spento'|'fermato'|'da verificare'|'non valido', acceso: bool, motivo: ?string}>
     */
    public function elenco(): array
    {
        $accesi = $this->stato->accesi();
        $cartelle = array_map(basename(...), glob(config('plugin.percorso').'/*', GLOB_ONLYDIR) ?: []);
        $elenco = [];
        foreach (array_unique([...$cartelle, ...array_keys($accesi)]) as $nome) {
            $nome = (string) $nome;
            try {
                $plugin = $this->trova($nome);
            } catch (PluginNonValido $e) {
                $elenco[$nome] = ['manifesto' => null, 'stato' => 'non valido', 'acceso' => isset($accesi[$nome]), 'motivo' => $e->getMessage()];

                continue;
            }
            $motivo = $this->stato->motivo($nome);
            $elenco[$nome] = ['manifesto' => $plugin, 'acceso' => isset($accesi[$nome]), 'motivo' => $motivo, 'stato' => match (true) {
                ! isset($accesi[$nome]) => $motivo === null ? 'spento' : 'fermato',
                $accesi[$nome] === ['versione' => $plugin->versione, 'gestionale' => $this->versioneGestionale()] => 'acceso',
                default => 'da verificare',
            }];
        }
        ksort($elenco);

        return $elenco;
    }
}
