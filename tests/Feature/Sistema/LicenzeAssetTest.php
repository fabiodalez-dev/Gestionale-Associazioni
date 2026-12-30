<?php

namespace Tests\Feature\Sistema;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** #416 — librerie e font distribuiti con il gestionale portano la loro licenza. */
class LicenzeAssetTest extends TestCase
{
    public function test_ogni_libreria_ha_la_sua_licenza(): void
    {
        $cartelle = File::directories(public_path('assets/vendor'));
        $this->assertNotEmpty($cartelle);
        foreach ($cartelle as $cartella) {
            $licenze = File::glob($cartella.'/LICENSE*');
            $this->assertNotEmpty($licenze, basename($cartella));
            foreach ($licenze as $licenza) {
                $this->assertMatchesRegularExpression('/copyright/i', File::get($licenza), $licenza);
            }
        }
    }

    /** I file compilati contengono altre librerie, con autori loro. */
    public function test_le_librerie_dentro_i_file_compilati_sono_citate(): void
    {
        foreach ([
            'bootstrap' => ['Popper' => 'Federico Zivolo'],
            'grapesjs' => ['CodeMirror' => 'Marijn Haverbeke', 'Backbone.js' => 'Jeremy Ashkenas', 'juice' => 'Automattic', 'cheerio' => 'The Cheerio contributors'],
            'html5-qrcode' => ['ZXing' => 'Apache License'],
        ] as $cartella => $librerie) {
            $testo = File::get(public_path("assets/vendor/{$cartella}/LICENSE-librerie-incluse"));
            foreach ($librerie as $libreria => $autore) {
                $this->assertStringContainsString($libreria, $testo);
                $this->assertStringContainsString($autore, $testo);
            }
        }
    }

    public function test_ogni_font_ha_la_sua_licenza_e_nei_fogli_di_stile_non_ne_manca_nessuno(): void
    {
        $file = array_map('basename', File::glob(public_path('assets/fonts/*.woff2')));
        foreach ($file as $font) {
            $famiglia = (string) preg_replace('/Variable.*$/', '', $font);
            $licenza = public_path("assets/fonts/OFL-{$famiglia}.txt");
            $this->assertFileExists($licenza);
            $this->assertStringContainsString('SIL OPEN FONT LICENSE', File::get($licenza));
        }

        $usati = [];
        foreach (File::glob(public_path('assets/css/*.css')) as $foglio) {
            preg_match_all('#\.\./fonts/([\w-]+\.woff2)#', File::get($foglio), $trovati);
            $usati = [...$usati, ...$trovati[1]];
        }
        // Né font che mancano, né font che nessuno usa
        $this->assertEqualsCanonicalizing($file, array_values(array_unique($usati)));
    }
}
