<?php

namespace Tests\Feature\Plugin;

use App\Services\Plugin\PluginNonValido;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** plugin.json: che cosa si accetta e con quali versioni va d'accordo (#206). */
class ManifestoPluginTest extends TestCase
{
    use PluginDiProva;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
    }

    public function test_un_plugin_json_completo_si_legge(): void
    {
        $this->plugin(['titolo' => ' Registro visite ', 'autore' => 'Circolo', 'permessi' => ['apri' => ['titolo' => 'Vedere le visite', 'ruoli' => ['segretario']]]], nome: 'registro-visite');

        $plugin = $this->manifesto('registro-visite');

        $this->assertSame(['Registro visite', 'Circolo', '1.0.0', ''], [$plugin->titolo, $plugin->autore, $plugin->versione, $plugin->descrizione]);
        $this->assertSame('Plugin\\RegistroVisite\\', $plugin->spazio());
        $this->assertSame('plugin.registro-visite.apri', $plugin->permesso('apri'));
        $this->assertSame(['apri' => ['titolo' => 'Vedere le visite', 'ruoli' => ['segretario']]], $plugin->permessi);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function sbagliati(): array
    {
        return [
            'nome diverso dalla cartella' => [['nome' => 'altro'], 'come la cartella'],
            'senza titolo' => [['titolo' => ''], 'titolo'],
            'titolo troppo lungo' => [['titolo' => str_repeat('a', 81)], '80 caratteri'],
            'versione inventata' => [['versione' => 'ultima'], 'versione'],
            'senza limite superiore' => [['gestionale_fino' => null], 'gestionale_fino'],
            'limite con asterisco' => [['gestionale_fino' => '*'], 'gestionale_fino'],
            'permessi non elenco' => [['permessi' => 'tutti'], 'permessi'],
            'azione con un punto' => [['permessi' => ['soci.view' => ['titolo' => 'x']]], 'soci.view'],
            'permesso senza titolo' => [['permessi' => ['apri' => ['ruoli' => []]]], 'titolo'],
            'ruolo inesistente' => [['permessi' => ['apri' => ['titolo' => 'x', 'ruoli' => ['capo']]]], 'ruoli'],
            'ruoli annidati' => [['permessi' => ['apri' => ['titolo' => 'x', 'ruoli' => [['segretario']]]]], 'ruoli'],
            // Quel ruolo ha già tutto e non si assegna: nel file sarebbe una svista
            'ruolo super admin' => [['permessi' => ['apri' => ['titolo' => 'x', 'ruoli' => ['super_admin']]]], 'ruoli'],
        ];
    }

    /** @param  array<string, mixed>  $manifesto */
    #[DataProvider('sbagliati')]
    public function test_un_plugin_json_sbagliato_dice_che_cosa_non_va(array $manifesto, string $atteso): void
    {
        $nome = $this->plugin($manifesto);

        $this->expectException(PluginNonValido::class);
        $this->expectExceptionMessage($atteso);
        $this->manifesto($nome);
    }

    public function test_un_file_che_non_e_json_o_una_cartella_con_un_nome_strano_si_rifiutano(): void
    {
        $rotto = $this->plugin(file: ['plugin.json' => '{nome:']);
        foreach ([$rotto => 'JSON', $this->plugin(nome: 'Con Spazi') => 'cartella'] as $nome => $atteso) {
            try {
                $this->manifesto($nome);
                $this->fail("«{$nome}» doveva essere rifiutato.");
            } catch (PluginNonValido $e) {
                $this->assertStringContainsString($atteso, $e->getMessage());
            }
        }
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function versioni(): array
    {
        return [
            'la prima' => ['0.17.0', '0.18', '0.17.0', true],
            'troppo vecchia' => ['0.17.1', '0.18', '0.17.0', false],
            'correzione dell\'ultima serie' => ['0.17.0', '0.18', '0.18.9', true],
            'serie dopo' => ['0.17.0', '0.18', '0.19.0', false],
            'non è un confronto di testo' => ['0.9.0', '0.18', '0.10.0', true],
            'limite preciso' => ['0.17.0', '0.17.2', '0.17.3', false],
        ];
    }

    #[DataProvider('versioni')]
    public function test_la_compatibilita_guarda_le_due_versioni(string $da, string $fino, string $gestionale, bool $atteso): void
    {
        $nome = $this->plugin(['gestionale_da' => $da, 'gestionale_fino' => $fino]);

        $this->assertSame($atteso, $this->manifesto($nome)->compatibile($gestionale));
    }
}
