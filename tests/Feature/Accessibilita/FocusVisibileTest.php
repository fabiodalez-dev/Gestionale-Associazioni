<?php

namespace Tests\Feature\Accessibilita;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Chi usa la tastiera deve vedere dove si trova (#469): un contorno pieno,
 * non solo un alone chiaro. Il contrasto di --ds-accent-ink sugli sfondi,
 * anche con il colore dell'associazione, lo misura TestoGrandeTest.
 */
class FocusVisibileTest extends TestCase
{
    /** @return array<string, string> selettore => dichiarazioni, un selettore per voce */
    private function regole(string $css): array
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $trovate, PREG_SET_ORDER);
        $regole = [];
        foreach ($trovate as [, $selettori, $dichiarazioni]) {
            foreach (explode(',', $selettori) as $selettore) {
                $selettore = trim((string) preg_replace('/\s+/', ' ', $selettore));
                $regole[$selettore] = ($regole[$selettore] ?? '').';'.$dichiarazioni;
            }
        }

        return $regole;
    }

    public function test_nessuna_regola_toglie_il_contorno(): void
    {
        $fogli = array_map(File::get(...), [public_path('assets/css/design-system.css'), public_path('assets/css/style.css'), public_path('assets/css/aspetto.css'), resource_path('views/layouts/guest.blade.php')]);
        foreach ($fogli as $css) {
            foreach ($this->regole($css) as $selettore => $dichiarazioni) {
                // Il contenuto principale riceve il fuoco dal link «Salta al contenuto»: non è un comando
                if (str_contains($selettore, ':focus') && $selettore !== '#mainContent:focus') {
                    $this->assertDoesNotMatchRegularExpression('/outline:\s*(none|0)\b/', $dichiarazioni, $selettore);
                }
            }
        }
    }

    public function test_i_comandi_hanno_un_contorno_pieno(): void
    {
        $regole = $this->regole(File::get(public_path('assets/css/design-system.css'))) + $this->regole(File::get(resource_path('views/layouts/guest.blade.php')));
        foreach ([':focus-visible', '.btn:focus-visible', '.btn-login:focus-visible', '.btn-close:focus-visible', '.btn-check:focus-visible + .btn', '.nav-link:focus-visible', '.page-link:focus-visible',
            '.accordion-button:focus-visible', '.form-check-input:focus-visible', '.form-control:focus-visible', '.form-select:focus-visible', '.navbar-toggler:focus-visible', '.tenant-card:has(select:focus-visible)', '.tenant-switch .tenant-card:focus-visible', '.tenant-option:focus-visible'] as $selettore) {
            $this->assertStringContainsString('outline: 2px solid var(--ds-accent-ink)', $regole[$selettore] ?? '', $selettore);
        }
        // Le schede tagliano ciò che esce, e un tag non scelto è semitrasparente: il contorno si vede intero e pieno
        $this->assertStringContainsString('outline-offset: -2px', $regole['.nav-tabs .nav-link:focus-visible'] ?? '');
        $this->assertStringContainsString('opacity: 1', $regole['.tag-toggle input:focus-visible + .badge'] ?? '');
    }

    /** Il colore scelto dall'associazione può essere troppo chiaro: per il contorno vale quello corretto. */
    public function test_nessun_contorno_usa_il_colore_grezzo_dell_associazione(): void
    {
        foreach (['design-system.css', 'style.css', 'aspetto.css'] as $foglio) {
            foreach ($this->regole(File::get(public_path('assets/css/'.$foglio))) as $selettore => $dichiarazioni) {
                if (str_contains($selettore, ':focus')) {
                    $this->assertDoesNotMatchRegularExpression('/outline:[^;]*var\(--(primary|ds-accent)\)/', $dichiarazioni, $foglio.' '.$selettore);
                }
            }
        }
    }

    /** Con il contrasto elevato del sistema gli aloni spariscono: il contorno vale per tutto, campi compresi. */
    public function test_con_il_contrasto_elevato_del_sistema_resta_il_contorno(): void
    {
        $css = File::get(public_path('assets/css/design-system.css'));
        $this->assertMatchesRegularExpression('/@media \(forced-colors: active\) \{\s*:focus-visible,[^{]*\{ outline: 2px solid Highlight !important;/', $css);
    }
}
