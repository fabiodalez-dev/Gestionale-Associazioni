<?php

namespace Tests\Feature\Foundation;

use App\Http\Middleware\RobotsNoIndex;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * #45: X-Robots-Tag noindex, nofollow su tutte le risposte web tranne le
 * pagine indicizzabili del mini-sito; meta robots nelle pagine HTML.
 */
class RobotsNoIndexTest extends TestCase
{
    use RefreshDatabase;

    /** Token nel formato delle rotte (64 esadecimali) ma inesistente: 404 dal controller, non dal router. */
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'slug' => 'robots-test',
            'frontend_pubblico_attivo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function assertNoIndex(TestResponse $risposta, string $url): void
    {
        $this->assertSame(RobotsNoIndex::VALORE, $risposta->headers->get('X-Robots-Tag'), 'X-Robots-Tag mancante su '.$url.' (HTTP '.$risposta->getStatusCode().')');
    }

    private function url(string $modello): string
    {
        return str_replace('{slug}', $this->associazione->slug, $modello);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteAdmin(): array
    {
        return [
            'dashboard' => ['/dashboard'],
            'elenco soci' => ['/soci'],
            'donazioni' => ['/donazioni'],
        ];
    }

    #[DataProvider('rotteAdmin')]
    public function test_admin_non_indicizzabile(string $url): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $risposta = $this->actingAs($admin)->get($url);

        $this->assertNoIndex($risposta, $url);
        if ($risposta->isOk()) {
            $risposta->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        }
    }

    public function test_redirect_al_login_dell_admin_non_indicizzabile(): void
    {
        $this->assertNoIndex($this->get('/dashboard')->assertRedirect(), '/dashboard');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteFortify(): array
    {
        return [
            'login' => ['/login'],
            'password dimenticata' => ['/forgot-password'],
            'reset password' => ['/reset-password/token-finto?email=a%40example.com'],
        ];
    }

    #[DataProvider('rotteFortify')]
    public function test_login_e_reset_non_indicizzabili(string $url): void
    {
        $risposta = $this->get($url)->assertOk();

        $this->assertNoIndex($risposta, $url);
        $risposta->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteAreaSoci(): array
    {
        return [
            'login area soci' => ['/area-soci/login'],
            'dashboard area soci' => ['/area-soci'],
            'quote area soci' => ['/area-soci/quote'],
        ];
    }

    #[DataProvider('rotteAreaSoci')]
    public function test_area_soci_non_indicizzabile(string $url): void
    {
        $this->assertNoIndex($this->get($url), $url);
    }

    public function test_login_area_soci_ha_il_meta_robots(): void
    {
        $this->get('/area-soci/login')->assertOk()
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteAccountMiniSito(): array
    {
        return [
            'login' => ['/a/{slug}/login'],
            'registrazione' => ['/a/{slug}/registrati'],
            'password dimenticata' => ['/a/{slug}/password/reset'],
            'area riservata' => ['/a/{slug}/account'],
            'iscrizione' => ['/a/{slug}/iscriviti'],
            'donazioni' => ['/a/{slug}/dona'],
        ];
    }

    #[DataProvider('rotteAccountMiniSito')]
    public function test_account_del_mini_sito_non_indicizzabile(string $modello): void
    {
        $url = $this->url($modello);
        $risposta = $this->get($url);

        $this->assertNoIndex($risposta, $url);
        if ($risposta->isOk()) {
            $risposta->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteNonHtml(): array
    {
        return [
            'feed ics del calendario' => ['/a/{slug}/calendario.ics'],
            'ricevuta quota area soci' => ['/area-soci/quote/00000000-0000-0000-0000-000000000000/ricevuta'],
            'pdf tessera area soci' => ['/area-soci/tessere/00000000-0000-0000-0000-000000000000/pdf'],
        ];
    }

    #[DataProvider('rotteNonHtml')]
    public function test_risposte_non_html_non_indicizzabili(string $modello): void
    {
        $url = $this->url($modello);

        $this->assertNoIndex($this->get($url), $url);
    }

    public function test_ics_dell_evento_non_indicizzabile(): void
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeek(),
        ]);

        $risposta = $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id.'/evento.ics')->assertOk();

        $this->assertStringContainsString('text/calendar', (string) $risposta->headers->get('Content-Type'));
        $this->assertNoIndex($risposta, 'evento.ics');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function linkFirmati(): array
    {
        return [
            'archivio dati personali' => ['area-soci.dati-personali.scarica'],
            'opt-out email' => ['area-soci.optout'],
            'set password area soci' => ['area-soci.set-password'],
        ];
    }

    #[DataProvider('linkFirmati')]
    public function test_link_temporanei_e_firmati_non_indicizzabili(string $rotta): void
    {
        $parametri = match ($rotta) {
            'area-soci.dati-personali.scarica' => ['file' => 'archivio-inesistente.zip'],
            default => ['token' => self::TOKEN],
        };

        $url = URL::temporarySignedRoute($rotta, now()->addHour(), $parametri);

        $this->assertNoIndex($this->get($url), $url);
    }

    public function test_link_firmato_scaduto_non_indicizzabile(): void
    {
        $url = URL::temporarySignedRoute('area-soci.dati-personali.scarica', now()->subMinute(), ['file' => 'x.zip']);

        $this->assertNoIndex($this->get($url), $url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function verifiche(): array
    {
        return [
            'verifica tessera' => ['/verifica-tessera'],
            'verifica tessera con codice' => ['/verifica-tessera/codice-inesistente'],
            'verifica tessera json' => ['/api/verifica-tessera/codice-inesistente'],
            'verifica biglietto' => ['/verifica-biglietto/'.self::TOKEN],
        ];
    }

    #[DataProvider('verifiche')]
    public function test_verifiche_tessere_e_biglietti_non_indicizzabili(string $url): void
    {
        $this->assertNoIndex($this->get($url), $url);
    }

    public function test_pagina_di_verifica_tessera_ha_il_meta_robots(): void
    {
        $risposta = $this->get('/verifica-tessera');

        if ($risposta->isOk()) {
            $risposta->assertSee('<meta name="robots" content="noindex, nofollow">', false);
        }
        $this->assertNoIndex($risposta, '/verifica-tessera');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function pagamenti(): array
    {
        return [
            'pagina di pagamento' => ['/pagamento/'.self::TOKEN],
            'ricevuta del pagamento' => ['/pagamento/'.self::TOKEN.'/ricevuta'],
            'esito donazione' => ['/a/{slug}/dona/00000000-0000-0000-0000-000000000000/esito'],
        ];
    }

    #[DataProvider('pagamenti')]
    public function test_pagamenti_e_ricevute_non_indicizzabili(string $modello): void
    {
        $url = $this->url($modello);

        $this->assertNoIndex($this->get($url), $url);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function rotteIndicizzabili(): array
    {
        return [
            'home' => ['/a/{slug}'],
            'eventi' => ['/a/{slug}/eventi'],
            'novità' => ['/a/{slug}/novita'],
            'calendario' => ['/a/{slug}/calendario'],
            'trasparenza' => ['/a/{slug}/trasparenza'],
        ];
    }

    #[DataProvider('rotteIndicizzabili')]
    public function test_pagine_pubbliche_indicizzabili(string $modello): void
    {
        $url = $this->url($modello);

        $this->get($url)
            ->assertOk()
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);
    }

    public function test_dettaglio_evento_immagine_social_e_privacy_indicizzabili(): void
    {
        Storage::fake('public');
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeek(),
        ]);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)
            ->assertOk()
            ->assertHeaderMissing('X-Robots-Tag')
            ->assertDontSee('name="robots"', false);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id.'/immagine-social.png')
            ->assertOk()
            ->assertHeaderMissing('X-Robots-Tag');

        $privacy = $this->get('/privacy-policy/'.$this->associazione->id);
        $privacy->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_un_evento_in_bozza_resta_404_senza_noindex(): void
    {
        // Il 404 di una rotta indicizzabile non riceve l'header: per i motori basta lo status
        $bozza = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeek(),
        ]);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$bozza->id)
            ->assertNotFound()
            ->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_404_del_binding_non_indicizzabile_ma_url_senza_rotta_senza_header(): void
    {
        // 404 del binding su una rotta del gruppo web: il middleware gira, header presente
        $this->get('/a/'.$this->associazione->slug.'/eventi/999999/evento.ics')
            ->assertNotFound()
            ->assertHeader('X-Robots-Tag', RobotsNoIndex::VALORE);

        // URL che non corrisponde a nessuna rotta: 404 del router, fuori dal gruppo web
        $this->get('/percorso-che-non-esiste-'.str_repeat('x', 8))
            ->assertNotFound()
            ->assertHeaderMissing('X-Robots-Tag');
    }
}
