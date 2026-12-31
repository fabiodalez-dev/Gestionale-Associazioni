<?php

namespace Tests\Feature\Accessibilita;

use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;
use Tests\TestCase;

/**
 * Chi usa un lettore di schermo deve sapere quale finestra si è aperta: ogni
 * modale porta il nome del suo titolo e ogni riquadro (iframe) ha un nome (#470).
 * Si guardano tutte le pagine, così vale anche per quelle che verranno.
 */
class FinestreConNomeTest extends TestCase
{
    /** Un tag intero, anche con «->» dentro un attributo. */
    private const RESTO = '(?:[^">]|"[^"]*")*>';

    /** @return array<string, string> percorso => sorgente */
    private function pagine(): array
    {
        return collect([resource_path('views'), base_path('plugins')])->flatMap(fn (string $c) => File::allFiles($c))
            ->filter(fn (SplFileInfo $f): bool => str_ends_with($f->getFilename(), '.blade.php'))
            ->mapWithKeys(fn (SplFileInfo $f): array => [$f->getPathname() => $f->getContents()])->all();
    }

    public function test_ogni_finestra_ha_il_nome_del_suo_titolo(): void
    {
        $senza = [];
        $quante = 0;
        foreach ($this->pagine() as $pagina => $html) {
            preg_match_all('/<div\b'.self::RESTO.'/', $html, $tag);
            foreach (preg_grep('/class="(?:[^"]*\s)?modal(?:\s[^"]*)?"/', $tag[0]) ?: [] as $finestra) {
                $quante++;
                if (preg_match('/aria-label="[^"]+"/', $finestra) === 1) {
                    continue;
                }
                // Il titolo indicato c'è, una volta sola
                if (preg_match('/aria-labelledby="([^"]+)"/', $finestra, $nome) !== 1 || substr_count($html, ' id="'.$nome[1].'"') !== 1) {
                    $senza[] = basename(dirname($pagina)).'/'.basename($pagina).': '.$finestra;
                }
            }
        }
        $this->assertGreaterThan(30, $quante);
        $this->assertSame([], $senza);
    }

    public function test_ogni_riquadro_ha_un_nome(): void
    {
        $senza = [];
        $quanti = 0;
        foreach ($this->pagine() as $pagina => $html) {
            preg_match_all('/<iframe\b'.self::RESTO.'/', $html, $tag);
            $quanti += count($tag[0]);
            foreach (preg_grep('/\stitle="[^"]+"/', $tag[0], PREG_GREP_INVERT) ?: [] as $riquadro) {
                $senza[] = basename($pagina).': '.$riquadro;
            }
        }
        $this->assertGreaterThan(2, $quanti);
        $this->assertSame([], $senza);
    }
}
