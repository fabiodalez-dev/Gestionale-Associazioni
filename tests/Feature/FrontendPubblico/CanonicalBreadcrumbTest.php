<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Mini-sito (#44): link canonical senza parametri di tracciamento e
 * breadcrumb con JSON-LD BreadcrumbList.
 */
class CanonicalBreadcrumbTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Polisportiva Buon Vento',
            'frontend_pubblico_attivo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function canonical(TestResponse $risposta): ?string
    {
        preg_match('~<link rel="canonical" href="([^"]*)">~', (string) $risposta->getContent(), $m);

        return isset($m[1]) ? html_entity_decode($m[1]) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonLd(TestResponse $risposta): array
    {
        preg_match_all('~<script type="application/ld\+json"[^>]*>(.*?)</script>~s', (string) $risposta->getContent(), $m);

        return array_map(fn (string $json) => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $m[1]);
    }

    /**
     * Tipi dei blocchi JSON-LD della pagina, in ordine alfabetico.
     *
     * @param  list<array<string, mixed>>  $blocchi
     * @return list<string>
     */
    private function tipi(array $blocchi): array
    {
        $tipi = array_map(fn (array $blocco) => (string) $blocco['@type'], $blocchi);
        sort($tipi);

        return $tipi;
    }

    /**
     * @param  list<array<string, mixed>>  $blocchi
     * @return array<string, mixed>
     */
    private function blocco(array $blocchi, string $tipo): array
    {
        $trovati = array_values(array_filter($blocchi, fn (array $blocco) => ($blocco['@type'] ?? null) === $tipo));
        $this->assertCount(1, $trovati, "Un solo blocco {$tipo}");

        return $trovati[0];
    }

    private function evento(array $attributi = []): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Torneo di burraco',
            'data_evento' => now()->addWeek(),
        ], $attributi));
    }

    public function test_canonical_ignora_i_parametri_di_tracciamento(): void
    {
        $evento = $this->evento();
        $atteso = route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $evento->id]);
        $base = '/a/'.$this->associazione->slug.'/eventi/'.$evento->id;

        foreach (['', '?utm_source=newsletter&utm_medium=email', '?fbclid=abc123', '?foo=bar'] as $query) {
            $this->assertSame($atteso, $this->canonical($this->get($base.$query)->assertOk()), 'Query: '.$query);
        }

        $elenco = route('pubblico.eventi.index', $this->associazione->slug);
        $this->assertSame($elenco, $this->canonical($this->get('/a/'.$this->associazione->slug.'/eventi?utm_campaign=x')->assertOk()));
        $this->assertSame(
            route('pubblico.home.show', $this->associazione->slug),
            $this->canonical($this->get('/a/'.$this->associazione->slug.'?fbclid=1')->assertOk()),
        );
    }

    public function test_og_url_coincide_con_il_canonical(): void
    {
        $evento = $this->evento();
        $atteso = route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $evento->id]);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id.'?utm_source=x')
            ->assertOk()
            ->assertSee('<meta property="og:url" content="'.e($atteso).'">', false);
    }

    public function test_json_ld_breadcrumb_del_dettaglio_evento(): void
    {
        $evento = $this->evento();

        $blocchi = $this->jsonLd($this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)->assertOk());

        // Accanto al blocco Event dei dati strutturati dell'evento
        $this->assertSame(['BreadcrumbList', 'Event'], $this->tipi($blocchi));
        $lista = $this->blocco($blocchi, 'BreadcrumbList');
        $this->assertSame('https://schema.org', $lista['@context']);
        $this->assertSame('BreadcrumbList', $lista['@type']);
        $this->assertCount(3, $lista['itemListElement']);

        $attesi = [
            ['Home', route('pubblico.home.show', $this->associazione->slug)],
            ['Eventi', route('pubblico.eventi.index', $this->associazione->slug)],
            ['Torneo di burraco', route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $evento->id])],
        ];
        foreach ($attesi as $i => [$nome, $url]) {
            $voce = $lista['itemListElement'][$i];
            $this->assertSame('ListItem', $voce['@type']);
            $this->assertSame($i + 1, $voce['position']);
            $this->assertSame($nome, $voce['name']);
            $this->assertSame($url, $voce['item']);
        }
    }

    public function test_titolo_con_script_non_rompe_il_markup(): void
    {
        $titolo = 'Serata </script><script>alert(1)</script> & "amici" è festa';
        $evento = $this->evento(['titolo' => $titolo]);

        $risposta = $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)->assertOk();
        $html = (string) $risposta->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $blocchi = $this->jsonLd($risposta);
        $this->assertSame(['BreadcrumbList', 'Event'], $this->tipi($blocchi));
        $this->assertSame($titolo, $this->blocco($blocchi, 'BreadcrumbList')['itemListElement'][2]['name']);
        $this->assertSame($titolo, $this->blocco($blocchi, 'Event')['name']);
        $this->assertStringContainsString('</script>', $html);
    }

    public function test_breadcrumb_nelle_altre_pagine(): void
    {
        $slug = $this->associazione->slug;
        $casi = [
            '/a/'.$slug.'/eventi' => ['Home', 'Eventi'],
            '/a/'.$slug.'/calendario' => ['Home', 'Eventi', 'Calendario'],
            '/a/'.$slug.'/novita' => ['Home', 'Novità'],
            '/a/'.$slug.'/trasparenza' => ['Home', 'Trasparenza'],
            '/a/'.$slug.'/dona' => ['Home', 'Sostienici'],
        ];

        foreach ($casi as $url => $nomi) {
            $risposta = $this->get($url)->assertOk();
            $risposta->assertSee('aria-label="breadcrumb"', false);
            $blocchi = $this->jsonLd($risposta);
            $this->assertCount(1, $blocchi, $url);
            $this->assertSame($nomi, array_column($blocchi[0]['itemListElement'], 'name'), $url);
            $this->assertSame(route('pubblico.home.show', $slug), $blocchi[0]['itemListElement'][0]['item'], $url);
        }

        $calendario = $this->jsonLd($this->get('/a/'.$slug.'/calendario')->assertOk())[0]['itemListElement'];
        $this->assertSame(route('pubblico.eventi.index', $slug), $calendario[1]['item']);
        $this->assertSame(route('pubblico.calendario', $slug), $calendario[2]['item']);
    }

    public function test_canonical_della_paginazione_novita(): void
    {
        Annuncio::factory()->count(12)->create(['associazione_id' => $this->associazione->id]);
        $slug = $this->associazione->slug;

        $this->assertSame(route('pubblico.novita', $slug), $this->canonical($this->get('/a/'.$slug.'/novita')->assertOk()));
        $this->assertSame(route('pubblico.novita', $slug), $this->canonical($this->get('/a/'.$slug.'/novita?page=1&utm_source=x')->assertOk()));
        $this->assertSame(
            route('pubblico.novita', ['associazione' => $slug, 'page' => 2]),
            $this->canonical($this->get('/a/'.$slug.'/novita?page=2&fbclid=abc')->assertOk()),
        );
    }

    public function test_canonical_del_calendario(): void
    {
        $slug = $this->associazione->slug;
        $corrente = now()->format('Y-m');
        $altro = now()->addMonths(2)->format('Y-m');

        $this->assertSame(route('pubblico.calendario', $slug), $this->canonical($this->get('/a/'.$slug.'/calendario')->assertOk()));
        $this->assertSame(route('pubblico.calendario', $slug), $this->canonical($this->get('/a/'.$slug.'/calendario?mese='.$corrente)->assertOk()));
        $this->assertSame(
            route('pubblico.calendario', ['associazione' => $slug, 'mese' => $altro]),
            $this->canonical($this->get('/a/'.$slug.'/calendario?mese='.$altro.'&utm_source=x')->assertOk()),
        );
    }
}
