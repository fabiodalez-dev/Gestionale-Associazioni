<?php

namespace Tests\Feature\Plugin;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** La cartella dei plugin viaggia vuota nel pacchetto e il web server non la serve (#206). */
class PluginNelPacchettoTest extends TestCase
{
    public function test_la_cartella_ha_lo_stesso_divieto_di_app(): void
    {
        $this->assertFileEquals(base_path('app/.htaccess'), base_path('plugins/.htaccess'));
    }

    public function test_nel_pacchetto_va_la_cartella_ma_non_i_plugin_ne_quali_sono_accesi(): void
    {
        $radice = sys_get_temp_dir().'/pacchetto_plugin_'.uniqid();
        foreach (['plugins/.htaccess', 'plugins/mio/plugin.json', 'plugins/mio/src/PluginProvider.php', 'storage/app/plugin.json', 'app/Services/Plugin/Manifesto.php'] as $file) {
            File::ensureDirectoryExists(dirname($radice.'/da/'.$file));
            File::put($radice.'/da/'.$file, 'x');
        }
        try {
            (new Process(['rsync', '-a', '--exclude-from='.base_path('bin/release-exclude.txt'), $radice.'/da/', $radice.'/a/']))->mustRun();

            $copiati = array_map(fn ($f): string => $f->getRelativePathname(), File::allFiles($radice.'/a', true));
            sort($copiati);
            $this->assertSame(['app/Services/Plugin/Manifesto.php', 'plugins/.htaccess'], $copiati);
        } finally {
            File::deleteDirectory($radice);
        }
    }
}
