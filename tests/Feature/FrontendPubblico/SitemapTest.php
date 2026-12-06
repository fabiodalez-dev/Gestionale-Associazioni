<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Sitemap XML del mini-sito e robots.txt dinamico (issue #39).
 */
class SitemapTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Circolo Aperto',
            'slug' => 'circolo-aperto',
            'frontend_pubblico_attivo' => true,
            'iscrizioni_socio_aperte' => true,
        ]);
    }

    private function evento(array $attributi = [], ?Associazione $associazione = null): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'data_evento' => now()->addDays(10),
        ], $attributi));
    }

    /** @return list<string> */
    private function loc(TestResponse $response): array
    {
        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml);
        $xml->registerXPathNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        return array_map('strval', $xml->xpath('//s:loc') ?: []);
    }

    private function assertValidaXsd(TestResponse $response, string $xsd): void
    {
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML((string) $response->getContent()), 'XML non ben formato');

        $errori = libxml_use_internal_errors(true);
        $valida = $dom->schemaValidate(base_path('tests/fixtures/'.$xsd));
        $messaggi = array_map(fn ($e) => trim($e->message), libxml_get_errors());
        libxml_clear_errors();
        libxml_use_internal_errors($errori);

        $this->assertTrue($valida, 'XML non valido per '.$xsd.': '.implode('; ', $messaggi));
    }

    public function test_sitemap_dell_associazione_e_valida_e_contiene_le_pagine_e_gli_eventi(): void
    {
        $futuro = $this->evento();
        $recente = $this->evento(['data_evento' => now()->subDays(20)]);

        $response = $this->get('/a/circolo-aperto/sitemap.xml');

        $response->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertValidaXsd($response, 'sitemap.xsd');

        $loc = $this->loc($response);
        $this->assertContains(route('pubblico.home.show', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.eventi.index', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.calendario', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.novita', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.trasparenza', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.dona.show', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.iscriviti', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.eventi.show', ['circolo-aperto', $futuro->id]), $loc);
        $this->assertContains(route('pubblico.eventi.show', ['circolo-aperto', $recente->id]), $loc);

        // lastmod dall'updated_at, in formato W3C (Atom)
        $this->assertStringContainsString('<lastmod>'.$futuro->updated_at->toAtomString().'</lastmod>', (string) $response->getContent());
    }

    public function test_sitemap_esclude_bozze_archiviati_solo_soci_vecchi_e_altri_tenant(): void
    {
        $bozza = $this->evento(['stato_pubblicazione' => Evento::STATO_BOZZA]);
        $archiviato = $this->evento(['stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        $soloSoci = $this->evento(['solo_soci' => true]);
        $vecchio = $this->evento(['data_evento' => now()->subDays(200)]);

        $altra = Associazione::factory()->create(['slug' => 'altro-circolo', 'frontend_pubblico_attivo' => true]);
        $altrui = $this->evento([], $altra);

        $contenuto = (string) $this->get('/a/circolo-aperto/sitemap.xml')->assertOk()->getContent();

        foreach ([$bozza, $archiviato, $soloSoci, $vecchio, $altrui] as $escluso) {
            $this->assertStringNotContainsString($escluso->id, $contenuto);
        }
    }

    public function test_iscrizioni_chiuse_tolgono_la_pagina_iscriviti(): void
    {
        $this->associazione->update(['iscrizioni_socio_aperte' => false]);

        $loc = $this->loc($this->get('/a/circolo-aperto/sitemap.xml')->assertOk());

        $this->assertNotContains(route('pubblico.iscriviti', 'circolo-aperto'), $loc);
        $this->assertContains(route('pubblico.home.show', 'circolo-aperto'), $loc);
    }

    public function test_associazione_sospesa_o_con_frontend_spento_da_404(): void
    {
        $this->associazione->update(['attiva' => false]);
        $this->get('/a/circolo-aperto/sitemap.xml')->assertNotFound();
        // L'intero mini-sito di un'associazione sospesa non è più raggiungibile
        $this->get('/a/circolo-aperto')->assertNotFound();

        $this->associazione->update(['attiva' => true, 'frontend_pubblico_attivo' => false]);
        $this->get('/a/circolo-aperto/sitemap.xml')->assertNotFound();

        $this->get('/a/non-esiste/sitemap.xml')->assertNotFound();
    }

    public function test_indice_elenca_solo_le_associazioni_visibili_ed_e_valido(): void
    {
        Associazione::factory()->create(['slug' => 'sospesa', 'attiva' => false, 'frontend_pubblico_attivo' => true]);
        Associazione::factory()->create(['slug' => 'senza-sito', 'frontend_pubblico_attivo' => false]);

        $response = $this->get('/sitemap.xml');

        $response->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertValidaXsd($response, 'siteindex.xsd');
        $this->assertSame([route('pubblico.sitemap', 'circolo-aperto')], $this->loc($response));
    }

    public function test_lastmod_dell_indice_e_il_piu_recente_tra_associazione_eventi_e_annunci(): void
    {
        $this->associazione->forceFill(['updated_at' => now()->subDays(30)])->saveQuietly();

        $evento = $this->evento();
        $evento->forceFill(['updated_at' => now()->subDays(5)])->saveQuietly();

        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id]);
        $annuncio->forceFill(['updated_at' => now()->subDays(2)])->saveQuietly();

        // Una bozza modificata dopo non sposta il lastmod
        $bozza = $this->evento(['stato_pubblicazione' => Evento::STATO_BOZZA]);
        $bozza->forceFill(['updated_at' => now()->subDay()])->saveQuietly();

        $contenuto = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

        $this->assertStringContainsString('<lastmod>'.$annuncio->fresh()->updated_at->toAtomString().'</lastmod>', $contenuto);
    }

    public function test_indice_non_dipende_dal_tenant_dello_staff_loggato(): void
    {
        $altra = Associazione::factory()->create(['slug' => 'altro-circolo', 'frontend_pubblico_attivo' => true]);
        $staff = Utente::factory()->create(['associazione_id' => $altra->id]);

        $loc = $this->actingAs($staff)->get('/sitemap.xml')->assertOk();

        $this->assertEqualsCanonicalizing(
            [route('pubblico.sitemap', 'circolo-aperto'), route('pubblico.sitemap', 'altro-circolo')],
            $this->loc($loc)
        );
    }

    public function test_robots_txt_dinamico_con_la_riga_sitemap(): void
    {
        $response = $this->get('/robots.txt');

        $response->assertOk();
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('User-agent: *', (string) $response->getContent());
        $this->assertStringContainsString('Sitemap: '.url('/sitemap.xml'), (string) $response->getContent());
    }
}
