<?php

namespace Tests\Feature\Comunicazione;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SimpleXMLElement;
use Tests\TestCase;

/**
 * Feed RSS 2.0 del mini-sito pubblico (issue #41).
 */
class FeedRssTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Circolo Feed',
            'slug' => 'circolo-feed',
            'frontend_pubblico_attivo' => true,
            'descrizione_pubblica' => 'Il circolo del quartiere',
        ]);
    }

    private function evento(array $attributi = [], ?Associazione $associazione = null): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'data_evento' => now()->addDays(7),
        ], $attributi));
    }

    private function annuncio(array $attributi = [], ?Associazione $associazione = null): Annuncio
    {
        return Annuncio::factory()->create(array_merge([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
        ], $attributi));
    }

    private function feed(): SimpleXMLElement
    {
        $response = $this->get('/a/circolo-feed/feed.xml')->assertOk();

        $xml = simplexml_load_string((string) $response->getContent());
        $this->assertNotFalse($xml, 'XML non ben formato');

        return $xml;
    }

    public function test_feed_ben_formato_con_content_type_rss(): void
    {
        $evento = $this->evento(['titolo' => 'Cena sociale', 'luogo' => 'Sala Verdi']);
        $annuncio = $this->annuncio(['titolo' => 'Nuovi orari', 'pubblicato_dal' => now()->subDays(2)]);

        $response = $this->get('/a/circolo-feed/feed.xml');

        $response->assertOk();
        $this->assertSame('application/rss+xml; charset=UTF-8', $response->headers->get('Content-Type'));

        $xml = $this->feed();
        $this->assertSame('rss', $xml->getName());
        $this->assertSame('2.0', (string) $xml['version']);
        $this->assertSame('Circolo Feed', (string) $xml->channel->title);
        $this->assertSame(route('pubblico.home.show', 'circolo-feed'), (string) $xml->channel->link);
        $this->assertSame('Il circolo del quartiere', (string) $xml->channel->description);

        $titoli = [];
        foreach ($xml->channel->item as $item) {
            $titoli[(string) $item->title] = $item;
        }

        $this->assertArrayHasKey('Cena sociale', $titoli);
        $this->assertArrayHasKey('Nuovi orari', $titoli);

        $itemEvento = $titoli['Cena sociale'];
        $this->assertSame(route('pubblico.eventi.show', ['circolo-feed', $evento->id]), (string) $itemEvento->link);
        $this->assertSame('false', (string) $itemEvento->guid['isPermaLink']);
        $this->assertStringContainsString($evento->id, (string) $itemEvento->guid);
        $this->assertStringContainsString('Dove: Sala Verdi', (string) $itemEvento->description);
        $this->assertStringContainsString($evento->data_evento->format('d/m/Y'), (string) $itemEvento->description);

        $itemAnnuncio = $titoli['Nuovi orari'];
        $this->assertSame(route('pubblico.novita', 'circolo-feed').'#annuncio-'.$annuncio->id, (string) $itemAnnuncio->link);
    }

    public function test_pub_date_rileggibili_in_formato_rss(): void
    {
        $evento = $this->evento();
        $annuncio = $this->annuncio(['pubblicato_dal' => now()->subDays(3)->startOfMinute()]);

        $xml = $this->feed();

        foreach ($xml->channel->item as $item) {
            $data = DateTimeImmutable::createFromFormat(DATE_RSS, (string) $item->pubDate);
            $this->assertNotFalse($data, 'pubDate non in formato RFC 822: '.$item->pubDate);
        }

        $pubDate = [];
        foreach ($xml->channel->item as $item) {
            $pubDate[(string) $item->guid] = (string) $item->pubDate;
        }

        $this->assertSame($annuncio->pubblicatoDalConFuso()->toRssString(), $pubDate['annuncio-'.$annuncio->id]);
        $this->assertSame($evento->created_at->toRssString(), $pubDate['evento-'.$evento->id]);
    }

    public function test_esclude_contenuti_non_pubblici_passati_e_di_altri_tenant(): void
    {
        $this->evento(['titolo' => 'Evento visibile']);
        $this->evento(['titolo' => 'Evento in bozza', 'stato_pubblicazione' => Evento::STATO_BOZZA]);
        $this->evento(['titolo' => 'Evento archiviato', 'stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        $this->evento(['titolo' => 'Evento passato', 'data_evento' => now()->subDay()]);
        $this->evento(['titolo' => 'Evento solo soci', 'solo_soci' => true]);

        $this->annuncio(['titolo' => 'Annuncio visibile']);
        $this->annuncio(['titolo' => 'Annuncio solo soci', 'solo_soci' => true]);
        $this->annuncio(['titolo' => 'Annuncio non pubblicato', 'pubblicato_dal' => null]);
        $this->annuncio(['titolo' => 'Annuncio futuro', 'pubblicato_dal' => now()->addDay()]);
        $this->annuncio(['titolo' => 'Annuncio scaduto', 'pubblicato_dal' => now()->subDays(10), 'pubblicato_al' => now()->subDay()]);

        $altra = Associazione::factory()->create(['slug' => 'altro', 'frontend_pubblico_attivo' => true]);
        $this->evento(['titolo' => 'Evento altrui'], $altra);
        $this->annuncio(['titolo' => 'Annuncio altrui'], $altra);

        $titoli = [];
        foreach ($this->feed()->channel->item as $item) {
            $titoli[] = (string) $item->title;
        }

        $this->assertEqualsCanonicalizing(['Evento visibile', 'Annuncio visibile'], $titoli);
    }

    public function test_escape_di_caratteri_speciali(): void
    {
        $this->evento([
            'titolo' => 'Fish & chips <gratis> "per tutti"',
            'descrizione' => 'Prezzi < 5 & più',
        ]);
        $this->annuncio([
            'titolo' => 'Avviso & "importante"',
            'corpo_html' => '<p>Testo con <strong>grassetto</strong> &amp; link</p>',
        ]);

        $contenuto = (string) $this->get('/a/circolo-feed/feed.xml')->assertOk()->getContent();
        $this->assertStringContainsString('Fish &amp; chips &lt;gratis&gt;', $contenuto);

        $titoli = [];
        $descrizioni = [];
        foreach ($this->feed()->channel->item as $item) {
            $titoli[] = (string) $item->title;
            $descrizioni[] = (string) $item->description;
        }

        $this->assertContains('Fish & chips <gratis> "per tutti"', $titoli);
        $this->assertContains('Avviso & "importante"', $titoli);
        $this->assertContains('<p>Testo con <strong>grassetto</strong> &amp; link</p>', $descrizioni);
        $this->assertTrue(collect($descrizioni)->contains(fn ($d) => str_contains($d, 'Prezzi < 5 & più')));
    }

    public function test_le_immagini_di_altri_siti_non_vanno_nel_feed(): void
    {
        $this->annuncio(['titolo' => 'Con foto', 'pubblicato_dal' => now()->subDay(), 'corpo_html' => '<p>Testo</p><img src="https://spia.example/p.png" alt="" />']);

        $descrizione = (string) $this->feed()->channel->item[0]->description;
        $this->assertStringContainsString('<p>Testo</p>', $descrizione);
        $this->assertStringNotContainsString('spia.example', $descrizione);
    }

    public function test_limite_di_venti_eventi_e_venti_annunci(): void
    {
        for ($i = 1; $i <= 22; $i++) {
            $this->evento(['data_evento' => now()->addDays($i)]);
            $this->annuncio(['pubblicato_dal' => now()->subMinutes($i)]);
        }

        $this->assertCount(40, $this->feed()->channel->item);
    }

    public function test_il_link_di_ogni_annuncio_porta_alla_pagina_novita_che_lo_contiene(): void
    {
        // Uno in evidenza ma vecchio: nella pagina Novità sta in testa, nel feed in fondo
        $evidenza = $this->annuncio(['pubblicato_dal' => now()->subDays(30), 'in_evidenza' => true]);
        for ($i = 1; $i <= 15; $i++) {
            $this->annuncio(['pubblicato_dal' => now()->subMinutes($i), 'in_evidenza' => false]);
        }

        $link = [];
        foreach ($this->feed()->channel->item as $item) {
            $link[] = (string) $item->link;
        }
        $this->assertCount(16, $link);

        foreach ($link as $url) {
            [$pagina, $ancora] = explode('#', $url, 2);
            $this->get($pagina)->assertOk()->assertSee('id="'.$ancora.'"', false);
        }

        $this->assertContains(route('pubblico.novita', 'circolo-feed').'#annuncio-'.$evidenza->id, $link);
        $this->assertSame(6, collect($link)->filter(fn ($url) => str_contains($url, 'page=2'))->count());
    }

    public function test_404_per_slug_inesistente_frontend_spento_o_associazione_sospesa(): void
    {
        $this->get('/a/non-esiste/feed.xml')->assertNotFound();

        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->get('/a/circolo-feed/feed.xml')->assertNotFound();

        $this->associazione->update(['frontend_pubblico_attivo' => true, 'attiva' => false]);
        $this->get('/a/circolo-feed/feed.xml')->assertNotFound();
    }

    public function test_link_al_feed_nell_head_del_mini_sito(): void
    {
        $this->get('/a/circolo-feed')
            ->assertOk()
            ->assertSee('<link rel="alternate" type="application/rss+xml"', false)
            ->assertSee(route('pubblico.feed', 'circolo-feed'), false);
    }
}
