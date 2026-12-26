<?php

namespace Tests\Feature\Plugin;

use App\Services\Plugin\CatalogoPlugin;
use App\Services\Plugin\PluginNonValido;
use App\Services\Plugin\StatoPlugin;
use Illuminate\Support\Facades\File;
use Tests\Concerns\PluginDiProva;
use Tests\TestCase;

/** Il file che dice quali plugin sono accesi, e l'elenco che ne esce (#206). */
class StatoPluginTest extends TestCase
{
    use PluginDiProva;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaPlugin();
    }

    public function test_si_accende_si_spegne_e_resta_il_motivo_solo_se_lo_ferma_il_gestionale(): void
    {
        $stato = app(StatoPlugin::class);
        $nome = $this->plugin();
        $this->assertSame([], $stato->accesi());
        $this->assertFileDoesNotExist(config('plugin.stato'));

        $this->acceso($nome);
        $this->assertSame([$nome => ['versione' => '1.0.0', 'gestionale' => '0.17.0']], $stato->accesi());

        $stato->spegni($nome, 'Classe mancante');
        $this->assertSame([], $stato->accesi());
        $this->assertSame('Classe mancante', $stato->motivo($nome));

        $this->acceso($nome);
        $this->assertNull($stato->motivo($nome));
        $stato->spegni($nome);
        $this->assertNull($stato->motivo($nome));
    }

    public function test_un_file_illeggibile_o_con_dati_strani_vale_come_tutti_spenti(): void
    {
        foreach (['{accesi', '[]', '{"accesi": "tutti"}', '{"accesi": {"../fuori": {"versione": "1.0.0", "gestionale": "0.17.0"}, "ok": {"versione": 1}}}'] as $contenuto) {
            File::put(config('plugin.stato'), $contenuto);
            $this->assertSame([], app(StatoPlugin::class)->accesi(), $contenuto);
        }
    }

    public function test_se_il_file_non_si_puo_scrivere_lo_dice(): void
    {
        $nome = $this->plugin();
        // Una cartella al posto del file: non si apre nemmeno da root
        File::ensureDirectoryExists(config('plugin.stato').'.lock');

        $this->expectException(PluginNonValido::class);
        $this->expectExceptionMessage('controlla i permessi');
        $this->acceso($nome);
    }

    public function test_se_si_apre_il_blocco_ma_il_file_non_si_sostituisce_lo_dice(): void
    {
        $nome = $this->plugin();
        // Il blocco c'è, il file di stato è una cartella: la sostituzione fallisce anche da root
        File::put(config('plugin.stato').'.lock', '');
        File::ensureDirectoryExists(config('plugin.stato'));

        $this->expectException(PluginNonValido::class);
        $this->expectExceptionMessage('controlla i permessi');
        $this->acceso($nome);
    }

    public function test_un_blocco_creato_da_un_altro_utente_non_impedisce_di_spegnere(): void
    {
        $nome = $this->acceso($this->plugin());
        chmod(config('plugin.stato').'.lock', 0444);

        app(StatoPlugin::class)->spegni($nome, 'Errore');

        $this->assertSame([], app(StatoPlugin::class)->accesi());
    }

    public function test_l_elenco_distingue_ogni_stato(): void
    {
        $stato = app(StatoPlugin::class);
        $spento = $this->plugin();
        $acceso = $this->acceso($this->plugin());
        $fermato = $this->plugin();
        $stato->spegni($fermato, 'Errore');
        $cambiato = $this->plugin();
        $stato->accendi($this->manifesto($cambiato), '0.16.0');
        $rotto = $this->plugin(['versione' => '?']);
        $sparito = $this->acceso($this->plugin());
        File::deleteDirectory($this->cartellaPlugin.'/plugins/'.$sparito);

        $elenco = app(CatalogoPlugin::class)->elenco();

        $this->assertEquals(
            [$spento => 'spento', $acceso => 'acceso', $fermato => 'fermato', $cambiato => 'da verificare', $rotto => 'non valido', $sparito => 'non valido'],
            array_column(array_map(fn (string $n, array $p): array => [$n, $p['stato']], array_keys($elenco), $elenco), 1, 0),
        );
        $this->assertSame('Errore', $elenco[$fermato]['motivo']);
        $this->assertStringContainsString('versione', (string) $elenco[$rotto]['motivo']);
    }
}
