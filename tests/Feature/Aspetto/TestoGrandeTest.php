<?php

namespace Tests\Feature\Aspetto;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Corso;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\AreaSociSettings;
use App\Settings\CorsiSettings;
use App\Settings\ModuliSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Misura del testo, contrasto alto, link sottolineati e vista semplice dell'area soci. */
class TestoGrandeTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true, 'telefono' => '0461 123456', 'email' => 'segreteria@example.com']);
    }

    private function socio(): Socio
    {
        return Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
    }

    private function vistaSemplice(bool $accesa): void
    {
        $this->associazione->impostazioni(AreaSociSettings::class)->aggiorna(['vista_semplice' => $accesa]);
    }

    public function test_il_comando_e_in_ogni_intestazione_e_parte_da_normale(): void
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = $this->socio();

        $pagine = [
            $this->get('/login'),
            $this->get(route('area-soci.login')),
            $this->get(route('pubblico.eventi.index', $this->associazione->slug)),
            $this->actingAs($utente, 'web')->get('/dashboard'),
            $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard')),
        ];
        foreach ($pagine as $pagina) {
            $html = (string) $pagina->assertOk()->assertSee('data-aspetto-scelte', false)->assertSee('Molto grande')->assertSee('Contrasto alto')->getContent();
            $this->assertStringContainsString('var profilo = null;', $html);
            $this->assertStringNotContainsString(' data-aspetto="', $html);

            // Prima del paint, con il nonce della CSP, e il comando risponde da un file
            $this->assertMatchesRegularExpression('/<script nonce="[^"]+">\s*\(function \(\) \{\s*var html/', $html);
            $this->assertLessThan(strpos($html, '<body'), strpos($html, "localStorage.getItem('aspetto')"));
            $this->assertStringContainsString('assets/js/aspetto.js', $html);
        }
    }

    public function test_la_scelta_resta_sul_profilo_di_chi_e_collegato(): void
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = $this->socio();
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $modificato = $socio->fresh()->updated_at;
        $this->travel(5)->minutes();

        $this->actingAs($utente, 'web')->putJson(route('profile.aspetto'), ['aspetto' => 'molto-grande contrasto link'])->assertNoContent();
        $this->actingAs($utente->fresh(), 'web')->get('/dashboard')->assertOk()->assertSee('var profilo = "molto-grande contrasto link";', false);
        $this->assertNull($socio->fresh()->aspetto);

        $this->actingAs($socio, 'socio')->putJson(route('area-soci.aspetto'), ['aspetto' => 'grande'])->assertNoContent();
        $this->assertSame('grande', $socio->fresh()->aspetto);
        $this->assertEquals($modificato, $socio->fresh()->updated_at);

        $this->actingAs($account, 'account')->putJson(route('pubblico.account.aspetto', $this->associazione->slug), ['aspetto' => 'contrasto'])->assertNoContent();
        $this->assertSame('contrasto', $account->fresh()->aspetto);
        $this->actingAs($account->fresh(), 'account')->get(route('pubblico.eventi.index', $this->associazione->slug))->assertSee('var profilo = "contrasto";', false);

        // Tornare al testo normale è una scelta, e vale anche sugli altri dispositivi
        $this->putJson(route('area-soci.aspetto'), ['aspetto' => ''])->assertNoContent();
        $this->assertSame('', $socio->fresh()->aspetto);
        $this->assertSame('molto-grande contrasto link', $utente->fresh()->aspetto);
    }

    public function test_rifiuta_valori_estranei_e_chi_non_e_collegato(): void
    {
        foreach ([route('profile.aspetto'), route('area-soci.aspetto'), route('pubblico.account.aspetto', $this->associazione->slug)] as $url) {
            $this->assertContains($this->putJson($url, ['aspetto' => 'grande'])->getStatusCode(), [302, 401]);
        }

        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        foreach (['enorme', 'grande molto-grande', '"><script>', ['grande'], 'link contrasto'] as $valore) {
            $this->actingAs($utente, 'web')->put(route('profile.aspetto'), ['aspetto' => $valore])->assertSessionHasErrors('aspetto');
        }
        $this->put(route('profile.aspetto'), [])->assertSessionHasErrors('aspetto');
        $this->assertNull($utente->fresh()->aspetto);
    }

    public function test_esportazione_e_anonimizzazione(): void
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = $this->socio();
        $utente->forceFill(['aspetto' => 'grande'])->save();
        $socio->forceFill(['aspetto' => 'molto-grande'])->save();

        $dati = app(DatiPersonali::class);
        $this->assertSame('grande', $dati->utente($utente->fresh())['profilo']['aspetto']);
        $this->assertSame('molto-grande', $dati->socio($socio->fresh())['anagrafica']['aspetto']);

        app(AnonimizzaSocio::class)->riduci($socio->fresh());
        $this->assertNull(Socio::query()->withoutGlobalScopes()->findOrFail($socio->id)->aspetto);
    }

    public function test_vista_semplice_spenta_in_partenza_e_accesa_dalle_configurazioni(): void
    {
        $socio = $this->socio();
        $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))->assertOk()->assertDontSee('class="semplice-', false);

        $admin = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole(Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web'));
        $this->actingAs($admin, 'web')->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('configurazioni.index', ['section' => 'accesso']))->assertOk()->assertSee('name="vista_semplice"', false);
        $this->post(route('configurazioni.accesso'), ['vista_semplice' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(AreaSociSettings::per($this->associazione)->vista_semplice);
        $this->assertFalse(AreaSociSettings::per(Associazione::factory()->create())->vista_semplice);
    }

    /** @return array<string, array{bool}> */
    public static function corsi(): array
    {
        return ['senza corsi' => [false], 'con i corsi' => [true]];
    }

    #[DataProvider('corsi')]
    public function test_vista_semplice_mostra_quattro_pulsanti_e_il_resto_sotto_altro(bool $conCorsi): void
    {
        $this->vistaSemplice(true);
        if ($conCorsi) {
            $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
            Corso::query()->create(['nome' => 'Inglese', 'associazione_id' => $this->associazione->id, 'stato' => Corso::STATO_ATTIVO, 'sul_sito' => true]);
        }
        $socio = $this->socio();
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'importo' => 35, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addMonth()->toDateString()]);

        $html = (string) $this->actingAs($socio, 'socio')->get(route('area-soci.dashboard'))->assertOk()
            ->assertSeeInOrder(['class="semplice-pulsante"', 'La mia tessera', 'Da pagare', '35,00', 'Eventi', 'Chiedi aiuto', 'id="aiuto"', 'tel:0461123456', '<summary>Altro</summary>', 'socio-hero'], false)
            ->getContent();
        $this->assertSame(4, substr_count($html, 'class="semplice-pulsante"'));
        $this->assertStringContainsString(route('pubblico.eventi.index', $this->associazione->slug), $html);

        // Il menu ha le stesse voci e tiene il resto sotto «Altro»
        $menu = substr($html, (int) strpos($html, '<nav class="sidebar"'), (int) strpos($html, '<header class="topbar"') - (int) strpos($html, '<nav class="sidebar"'));
        $altro = (int) strpos($menu, '<details class="semplice-altro" >');
        $this->assertGreaterThan(0, $altro);
        $this->assertLessThan($altro, strpos($menu, 'Chiedi aiuto'));
        $this->assertGreaterThan($altro, strpos($menu, route('area-soci.profilo')));
        $this->assertSame($conCorsi, str_contains(substr($menu, $altro), route('area-soci.corsi')));

        $this->assertSame(1, substr_count($menu, 'href="'.route('area-soci.quote').'"'));
        $this->assertMatchesRegularExpression('/<details class="semplice-altro"\s+open\s*>/', (string) $this->get(route('area-soci.profilo'))->assertOk()->getContent());

        // Senza sito pubblico gli eventi portano alle prenotazioni
        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        Auth::forgetGuards();
        $this->actingAs($socio->fresh(), 'socio')->get(route('area-soci.dashboard'))->assertOk()
            ->assertDontSee('/a/'.$this->associazione->slug.'/eventi', false)
            ->assertSee('class="semplice-pulsante" href="'.route('area-soci.prenotazioni.index').'"', false);
    }

    // ---- Fogli di stile ----

    /** @return array<string, string> token --ds-* di un blocco */
    private static function token(string $foglio, string $selettore): array
    {
        $css = File::get(public_path('assets/css/'.$foglio));
        $inizio = strpos($css, $selettore);
        self::assertNotFalse($inizio, $selettore);
        $blocco = substr($css, $inizio, (int) strpos($css, '}', $inizio) - $inizio);
        preg_match_all('/(--ds-[\w-]+):\s*([^;]+);/', $blocco, $trovati);

        return array_combine($trovati[1], $trovati[2]);
    }

    /** @return array<string, array<string, string>> i quattro aspetti, con l'ordine di precedenza dei fogli */
    private static function aspetti(): array
    {
        $chiaro = self::token('design-system.css', ":root,\n[data-bs-theme=\"light\"] {");
        $scuro = [...$chiaro, ...self::token('design-system.css', "\n[data-bs-theme=\"dark\"] {")];
        $alto = self::token('aspetto.css', "\n    html[data-aspetto~=\"contrasto\"] {");

        return [
            'chiaro' => $chiaro,
            'scuro' => $scuro,
            'chiaro, contrasto alto' => [...$chiaro, ...$alto],
            'scuro, contrasto alto' => [...$scuro, ...$alto, ...self::token('aspetto.css', 'html[data-bs-theme="dark"][data-aspetto~="contrasto"] {')],
        ];
    }

    /** @return array<string, array{string}> */
    public static function coloriAssociazione(): array
    {
        return ['di partenza' => ['#0D9488'], 'blu scuro' => ['#1E3A8A'], 'rosso' => ['#B91C1C'], 'giallo' => ['#FACC15'], 'nero' => ['#000000'], 'bianco' => ['#FFFFFF'],
            'arancione' => ['#FF7B11'], 'verde medio' => ['#10B981'], 'rosso medio' => ['#EF4444']];
    }

    #[DataProvider('coloriAssociazione')]
    public function test_con_il_colore_dell_associazione_i_link_si_leggono_nei_due_temi(string $colore): void
    {
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['colore_primario' => $colore]);
        $html = (string) $this->get(route('pubblico.eventi.index', $this->associazione->slug))->assertOk()->getContent();
        $suoi = function (string $selettore) use ($html): array {
            $blocco = Str::before(Str::after($html, $selettore), '}');
            preg_match_all('/(--ds-[\w-]+):\s*([^;]+);/', str_contains($html, $selettore) ? $blocco : '', $trovati);

            return array_combine($trovati[1], $trovati[2]);
        };

        $scarsi = [];
        $aspetti = self::aspetti();
        $chiari = $suoi("\n    :root {");
        foreach (['chiaro' => $chiari, 'scuro' => [...$chiari, ...$suoi("\n    [data-bs-theme=\"dark\"] {")]] as $tema => $altri) {
            $token = [...$aspetti[$tema], ...$altri];
            foreach (['bg', 'surface', 'surface-2', 'hover', 'accent-subtle'] as $sfondo) {
                $rapporto = self::contrasto(self::colore($token, '--ds-accent-ink'), self::colore($token, '--ds-'.$sfondo, self::colore($token, '--ds-surface')));
                if ($rapporto < 4.5) {
                    $scarsi[] = sprintf('%s: link su %s %.2f', $tema, $sfondo, $rapporto);
                }
            }
            // Il testo dei pulsanti si legge sempre, anche con il mouse sopra; il colore dell'associazione resta il suo
            $testo = self::colore($token, '--ds-accent-su');
            $fondo = self::colore($token, '--ds-accent-fondo');
            $this->assertGreaterThanOrEqual(4.5, self::contrasto($testo, $fondo), $tema);
            if ($colore !== ModuliSettings::COLORE_DEFAULT) {
                $this->assertSame($colore, $token['--ds-accent-fondo']);
                $this->assertSame('var(--brand-hover)', $token['--ds-accent-fondo-hover']);
                $this->assertSame(1, preg_match('/--brand-hover: color-mix\(in srgb, var\(--brand\) 85%, (#000|#fff)\);/', $html, $m));
                $sopra = array_map(fn (float $x): float => $x * 0.85 + ($m[1] === '#fff' ? 255 * 0.15 : 0), $fondo);
                $this->assertGreaterThanOrEqual(4.5, self::contrasto($testo, $sopra), $tema.', mouse sopra');
            }
        }
        $this->assertSame([], $scarsi);
    }

    public function test_il_testo_sul_colore_dell_associazione(): void
    {
        $attesi = ['#0D9488' => '#FFFFFF', '#1E3A8A' => '#FFFFFF', '#FACC15' => '#1F2937', '#FF7B11' => '#1F2937', '#10B981' => '#1F2937', '#EF4444' => '#000000'];
        foreach ($attesi as $colore => $testo) {
            $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['colore_primario' => $colore]);
            $this->assertSame($testo, ModuliSettings::per($this->associazione->fresh())->coloreTesto(), $colore);
        }
    }

    public function test_con_la_tastiera_si_salta_al_contenuto(): void
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $pagine = [
            $this->get(route('pubblico.eventi.index', $this->associazione->slug)),
            $this->actingAs($utente, 'web')->get('/dashboard'),
            $this->actingAs($this->socio(), 'socio')->get(route('area-soci.dashboard')),
        ];
        foreach ($pagine as $pagina) {
            $html = (string) $pagina->assertOk()->getContent();
            $corpo = Str::after(Str::after($html, '<body'), '>');
            // È il primo elemento, e porta a un punto solo che può ricevere il fuoco
            $this->assertMatchesRegularExpression('/^\s*(<!--.*?-->\s*)*<a class="visually-hidden-focusable salta-contenuto" href="#mainContent">Salta al contenuto principale<\/a>/s', $corpo);
            $this->assertSame(1, substr_count($html, 'id="mainContent"'));
            $this->assertMatchesRegularExpression('/<main[^>]*tabindex="-1"/', $html);
        }
        $css = File::get(public_path('assets/css/design-system.css'));
        $this->assertStringContainsString('html:has(.topbar) { scroll-padding-top: 5.5rem; }', $css);
        $this->assertStringContainsString('.form-check { min-height: 24px; }', $css);
    }

    public function test_una_variabile_della_pagina_non_toglie_lo_stile_al_pulsante(): void
    {
        $admin = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole(Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web'));

        $this->actingAs($admin, 'web')->get('/registro-modifiche')->assertOk()->assertSee('class="topbar-btn aspetto-btn"', false);
    }

    public function test_anche_le_pagine_aperte_da_un_link_seguono_la_scelta(): void
    {
        $this->get(route('verifica-documento.show'))->assertOk()->assertSee('assets/css/aspetto.css', false);
        foreach (['membri/cornice-link', 'firma', 'firma-verbale', 'tessere/verifica', 'pubblico/verifica-documento', 'pubblico/biglietti/verifica'] as $vista) {
            $this->assertStringContainsString("@include('partials.aspetto-testa', ['tema' => false])", File::get(resource_path("views/{$vista}.blade.php")), $vista);
        }
    }

    /**
     * @param  array<string, string>  $token
     * @param  list<float>  $sotto
     * @return list<float>
     */
    private static function colore(array $token, string $nome, array $sotto = [255.0, 255.0, 255.0]): array
    {
        $valore = $token[$nome];
        while (preg_match('/^var\((--ds-[\w-]+)\)$/', $valore, $m) === 1) {
            $valore = $token[$m[1]];
        }
        if (preg_match('/^#([0-9A-F]{2})([0-9A-F]{2})([0-9A-F]{2})$/i', $valore, $m) === 1) {
            return array_map(fn (string $x): float => (float) hexdec($x), array_slice($m, 1));
        }
        if (preg_match('/^color-mix\(in srgb, #([0-9A-F]{2})([0-9A-F]{2})([0-9A-F]{2}) (\d+)%, #fff\)$/i', $valore, $m) === 1) {
            return array_map(fn (int $i): float => hexdec($m[$i]) * (int) $m[4] / 100 + 255 * (1 - (int) $m[4] / 100), [1, 2, 3]);
        }
        self::assertSame(1, preg_match('/^rgba\((\d+), (\d+), (\d+), ([\d.]+)\)$/', $valore, $m), $nome.': '.$valore);

        return array_map(fn (int $i): float => (float) $m[$i + 1] * (float) $m[4] + $sotto[$i] * (1 - (float) $m[4]), [0, 1, 2]);
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function contrasto(array $a, array $b): float
    {
        $luminanza = function (array $c): float {
            [$r, $g, $b] = array_map(fn (float $x): float => $x / 255 <= 0.04045 ? $x / 255 / 12.92 : (($x / 255 + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
        };
        $valori = [$luminanza($a), $luminanza($b)];

        return (max($valori) + 0.05) / (min($valori) + 0.05);
    }

    public function test_i_colori_del_testo_rispettano_il_contrasto_nei_due_temi(): void
    {
        $scarsi = [];
        foreach (self::aspetti() as $aspetto => $token) {
            $alto = str_contains($aspetto, 'contrasto');
            $minimo = $alto ? 7.0 : 4.5;
            $superficie = self::colore($token, '--ds-surface');
            $coppie = [];
            foreach (['bg', 'surface', 'surface-2', 'hover'] as $sfondo) {
                foreach (['text', 'text-2', 'text-muted', 'text-subtle', 'accent-ink', 'success-ink', 'warning-ink', 'danger-ink', 'info-ink'] as $testo) {
                    $coppie[] = [$testo, $sfondo, $minimo];
                }
            }
            foreach (['accent', 'success', 'warning', 'danger', 'info', 'pink', 'violet'] as $tinta) {
                $coppie[] = [$tinta.'-ink', $tinta.'-subtle', $minimo];
            }
            // Pulsanti e badge pieni; il bianco sopra gli altri fondi è scritto nelle regole .btn-*
            $coppie[] = ['accent-su', 'accent-fondo', 4.5];
            $coppie[] = ['accent-su', 'accent-fondo-hover', 4.5];
            foreach (['success', 'warning', 'danger', 'info'] as $tinta) {
                $coppie[] = [null, $tinta.'-fondo', 4.5];
            }
            if ($alto) {
                $coppie[] = ['border', 'surface', 3.0];
                $coppie[] = ['line', 'surface', 3.0];
            }
            foreach ($coppie as [$testo, $sfondo, $soglia]) {
                $rapporto = self::contrasto($testo === null ? [255.0, 255.0, 255.0] : self::colore($token, '--ds-'.$testo), self::colore($token, '--ds-'.$sfondo, $superficie));
                if ($rapporto < $soglia) {
                    $scarsi[] = sprintf('%s: %s su %s %.2f', $aspetto, $testo ?? 'bianco', $sfondo, $rapporto);
                }
            }
        }
        $this->assertSame([], $scarsi);
    }

    public function test_la_scala_vale_solo_a_schermo(): void
    {
        $css = File::get(public_path('assets/css/aspetto.css'));
        $schermo = substr($css, (int) strpos($css, '@media screen {'), (int) strpos($css, "\n}\n") - (int) strpos($css, '@media screen {'));

        $this->assertSame(substr_count($css, 'html[data-aspetto'), substr_count($schermo, 'html[data-aspetto'));
        $this->assertStringContainsString('html[data-aspetto~="grande"] { font-size: 115%; }', $schermo);
        $this->assertStringContainsString('html[data-aspetto~="molto-grande"] { font-size: 130%; }', $schermo);

        // I PDF non caricano né il foglio né lo script
        foreach (File::allFiles(resource_path('views')) as $vista) {
            if (str_contains($vista->getFilename(), 'pdf')) {
                $this->assertStringNotContainsString('aspetto-testa', $vista->getContents(), $vista->getRelativePathname());
            }
        }
    }
}
