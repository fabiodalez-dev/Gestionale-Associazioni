<?php

namespace Tests\Feature\Comunicazione;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Socio;
use App\Services\Email\EmailHtmlSanitizer;
use App\Services\Esportazione\PulisciImportati;
use Illuminate\Support\Facades\Storage;

/**
 * f.7 — Bacheca annunci: CRUD admin (permessi email.*), sezione Novità
 * sulla home pubblica, pagina elenco /a/{slug}/novita, annunci solo_soci
 * nella bacheca dell'area riservata. Isolamento multi-tenant ovunque.
 */
class AnnunciTest extends ComunicazioneTestCase
{
    // ── CRUD admin ───────────────────────────────────────────────────

    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get(route('annunci.index'))->assertRedirect('/login');
    }

    public function test_admin_vede_la_lista_annunci_del_proprio_tenant(): void
    {
        Annuncio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Festa sociale di giugno',
        ]);

        $altra = Associazione::factory()->create();
        Annuncio::factory()->create([
            'associazione_id' => $altra->id,
            'titolo' => 'Annuncio Altrui Segreto',
        ]);

        $this->actingAs($this->admin)
            ->get(route('annunci.index'))
            ->assertOk()
            ->assertViewIs('comunicazione.annunci.index')
            ->assertSee('Festa sociale di giugno')
            ->assertDontSee('Annuncio Altrui Segreto');
    }

    public function test_admin_apre_le_pagine_di_creazione_e_modifica(): void
    {
        $this->actingAs($this->admin)
            ->get(route('annunci.create'))
            ->assertOk()
            ->assertViewIs('comunicazione.annunci.form')
            ->assertSee('Nuovo annuncio');

        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)
            ->get(route('annunci.edit', $annuncio))
            ->assertOk()
            ->assertSee('Modifica annuncio')
            ->assertSee($annuncio->titolo);
    }

    public function test_store_crea_annuncio_purificando_l_html(): void
    {
        $response = $this->actingAs($this->admin)->post(route('annunci.store'), [
            'titolo' => 'Nuovo annuncio',
            'corpo_html' => '<p>Testo <strong>ok</strong></p><script>alert("xss")</script>',
            'pubblicato_dal' => now()->subHour()->format('Y-m-d\TH:i'),
            'pubblicato_al' => '',
            'in_evidenza' => '1',
            'solo_soci' => '0',
        ]);

        $response->assertRedirect(route('annunci.index'));

        $annuncio = Annuncio::allTenants()->where('titolo', 'Nuovo annuncio')->firstOrFail();
        $this->assertSame($this->associazione->id, $annuncio->associazione_id);
        $this->assertSame($this->admin->id, $annuncio->creato_da);
        $this->assertTrue($annuncio->in_evidenza);
        $this->assertTrue($annuncio->isPubblicato());
        $this->assertStringContainsString('<strong>ok</strong>', $annuncio->corpo_html);
        $this->assertStringNotContainsString('<script', $annuncio->corpo_html);
    }

    public function test_store_ripulisce_il_css_dell_annuncio_mantenendo_il_layout(): void
    {
        $this->actingAs($this->admin)->post(route('annunci.store'), [
            'titolo' => 'Annuncio con stile',
            'corpo_html' => '<p class="evidenza">Festa sociale</p><style>.evidenza{color:#0d9488;font-weight:bold;padding:8px}'
                .'.evidenza{background-image:url(https://traccia.test/pixel.gif)}.navbar::after{content:"Sessione scaduta"}'
                .'@import "https://evil.test/x.css";</style>',
            'pubblicato_dal' => now()->subHour()->format('Y-m-d\TH:i'),
            'pubblicato_al' => '',
            'in_evidenza' => '0',
            'solo_soci' => '0',
        ])->assertRedirect(route('annunci.index'));

        $html = Annuncio::allTenants()->where('titolo', 'Annuncio con stile')->value('corpo_html');

        $this->assertStringContainsString('.evidenza{color:#0d9488;font-weight:bold;padding:8px}', $html);
        $this->assertStringNotContainsString('traccia.test', $html);
        $this->assertStringNotContainsString('url(', $html);
        $this->assertStringNotContainsString('@import', $html);
        $this->assertStringNotContainsString('Sessione scaduta', $html);
    }

    public function test_validazione_titolo_e_corpo_obbligatori(): void
    {
        $this->actingAs($this->admin)
            ->from(route('annunci.create'))
            ->post(route('annunci.store'), ['titolo' => '', 'corpo_html' => ''])
            ->assertRedirect(route('annunci.create'))
            ->assertSessionHasErrors(['titolo', 'corpo_html']);
    }

    public function test_update_e_destroy_annuncio(): void
    {
        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->put(route('annunci.update', $annuncio), [
            'titolo' => 'Titolo aggiornato',
            'corpo_html' => '<p>Aggiornato</p>',
            'pubblicato_dal' => '',
            'pubblicato_al' => '',
            'in_evidenza' => '0',
            'solo_soci' => '1',
        ])->assertRedirect(route('annunci.index'));

        $annuncio->refresh();
        $this->assertSame('Titolo aggiornato', $annuncio->titolo);
        $this->assertTrue($annuncio->solo_soci);
        $this->assertNull($annuncio->pubblicato_dal);

        $this->actingAs($this->admin)
            ->delete(route('annunci.destroy', $annuncio))
            ->assertRedirect(route('annunci.index'));

        $this->assertSame(0, Annuncio::allTenants()->whereKey($annuncio->id)->count());
    }

    public function test_admin_non_gestisce_annunci_di_altri_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Annuncio::factory()->create(['associazione_id' => $altra->id]);

        $this->actingAs($this->admin)
            ->get(route('annunci.edit', $estraneo))
            ->assertNotFound();

        $this->actingAs($this->admin)
            ->delete(route('annunci.destroy', $estraneo))
            ->assertNotFound();

        $this->assertSame(1, Annuncio::allTenants()->whereKey($estraneo->id)->count());
    }

    public function test_operatore_vede_ma_non_crea_annunci(): void
    {
        $operatore = $this->creaOperatore();

        $this->actingAs($operatore)->get(route('annunci.index'))->assertOk();

        $this->actingAs($operatore)->get(route('annunci.create'))->assertForbidden();

        $this->actingAs($operatore)->post(route('annunci.store'), [
            'titolo' => 'Non permesso',
            'corpo_html' => '<p>No</p>',
            'in_evidenza' => '0',
            'solo_soci' => '0',
        ])->assertForbidden();
    }

    // ── Home pubblica e pagina Novità ────────────────────────────────

    public function test_home_pubblica_mostra_le_novita_pubblicate(): void
    {
        Annuncio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Apertura nuova sede',
        ]);
        Annuncio::factory()->soloSoci()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Riservato Ai Soci Top Secret',
        ]);
        Annuncio::factory()->bozza()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Bozza Invisibile',
        ]);

        $this->get($this->urlTenant())
            ->assertOk()
            ->assertSee('Apertura nuova sede')
            ->assertDontSee('Riservato Ai Soci Top Secret')
            ->assertDontSee('Bozza Invisibile');
    }

    public function test_pagina_novita_elenca_solo_i_pubblicati_non_riservati(): void
    {
        Annuncio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Annuncio Visibile',
        ]);
        Annuncio::factory()->scaduto()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Annuncio Scaduto Invisibile',
        ]);
        Annuncio::factory()->soloSoci()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Riservato Ai Soci Top Secret',
        ]);

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        Annuncio::factory()->create([
            'associazione_id' => $altra->id,
            'titolo' => 'Annuncio Altrui Segreto',
        ]);

        $this->get($this->urlTenant('novita'))
            ->assertOk()
            ->assertViewIs('comunicazione.pubblico.novita')
            ->assertSee('Annuncio Visibile')
            ->assertDontSee('Annuncio Scaduto Invisibile')
            ->assertDontSee('Riservato Ai Soci Top Secret')
            ->assertDontSee('Annuncio Altrui Segreto');
    }

    // ── Bacheca area soci ────────────────────────────────────────────

    public function test_bacheca_area_soci_richiede_login_socio(): void
    {
        $this->get(route('area-soci.bacheca'))
            ->assertRedirect(route('area-soci.login'));
    }

    public function test_bacheca_area_soci_include_gli_annunci_solo_soci(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        Annuncio::factory()->soloSoci()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Assemblea riservata ai soci',
        ]);
        Annuncio::factory()->bozza()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Bozza Invisibile',
        ]);

        $altra = Associazione::factory()->create();
        Annuncio::factory()->create([
            'associazione_id' => $altra->id,
            'titolo' => 'Annuncio Altrui Segreto',
        ]);

        $this->actingAs($socio, 'socio')
            ->get(route('area-soci.bacheca'))
            ->assertOk()
            ->assertViewIs('comunicazione.area-soci.bacheca')
            ->assertSee('Assemblea riservata ai soci')
            ->assertDontSee('Bozza Invisibile')
            ->assertDontSee('Annuncio Altrui Segreto');
    }

    public function test_i_blocchi_style_dell_annuncio_non_arrivano_nella_pagina(): void
    {
        $annuncio = new Annuncio(['corpo_html' => '<style>.navbar{display:none}</style><p style="color:red">Ciao</p>']);

        $html = $annuncio->corpoHtmlPerPagina();
        $this->assertStringNotContainsString('<style', $html);
        $this->assertStringNotContainsString('.navbar', $html);
        $this->assertStringContainsString('<p style="color:red">Ciao</p>', $html);
    }

    public function test_le_immagini_di_altri_siti_non_restano_negli_annunci(): void
    {
        $locale = Storage::disk('public')->url('media/1/sala.png');
        $dati = [
            'titolo' => 'Con immagini',
            'corpo_html' => '<p>Testo</p><img src="https://spia.example/p.png" alt="a>b"><img src="//spia.example/storage/p.png"><img src="/logout">'
                .'<img src="/storage/../logout"><img src="'.$locale.'" alt="La sala"><img src="/assets/img/x.png" alt="Di casa">'
                .'<p style="background:url(https://spia.example/q.png);color:red">Sfondo</p>',
            'pubblicato_dal' => now()->subHour()->format('Y-m-d\TH:i'),
            'in_evidenza' => '0',
            'solo_soci' => '0',
        ];
        $risposta = $this->actingAs($this->admin)->post(route('annunci.store'), $dati)->assertSessionHasNoErrors();
        $this->assertStringContainsString('immagini di altri siti sono state tolte', $risposta->getSession()->get('success'));

        $annuncio = Annuncio::allTenants()->where('titolo', 'Con immagini')->sole();
        foreach (['spia.example', 'logout', 'url('] as $tolto) {
            $this->assertStringNotContainsString($tolto, $annuncio->corpo_html);
        }
        $this->assertSame(2, substr_count($annuncio->corpo_html, '<img'));
        $this->assertStringContainsString('alt="La sala"', $annuncio->corpo_html);
        $this->assertStringContainsString('Sfondo', $annuncio->corpo_html);

        // Anche modificandolo; senza niente da togliere non si avvisa
        $this->put(route('annunci.update', $annuncio), ['corpo_html' => '<p>Solo <a href="https://esempio.example" target="_blank">un link</a></p>'] + $dati)
            ->assertSessionHas('success', 'Annuncio aggiornato con successo.');
        $this->put(route('annunci.update', $annuncio), ['corpo_html' => '<img src="http://spia.example/a.png">Ciao'] + $dati)->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('spia.example', $annuncio->fresh()->corpo_html);
    }

    public function test_uno_sfondo_del_gestionale_resta_e_non_da_avvisi(): void
    {
        $pulisci = app(EmailHtmlSanitizer::class);
        $html = $pulisci->clean('<p style="background:url(/storage/media/1/a.png);color:red">x</p>');
        $this->assertStringContainsString('/storage/media/1/a.png', $html);
        $this->assertSame($html, EmailHtmlSanitizer::soloImmaginiLocali($html));

        // Un indirizzo di casa non ne copre un altro nella stessa parentesi
        foreach (['url(/storage/a.png , url(https://spia.example/b.png)', 'url(&quot;/storage/a.png&quot; url(https://spia.example/b.png)', 'url(/storage/../logout)'] as $sfondo) {
            $this->assertStringNotContainsString('url(', EmailHtmlSanitizer::soloImmaginiLocali('<p style="background:'.$sfondo.'">x</p>'), $sfondo);
        }
    }

    public function test_un_testo_che_imita_un_attributo_non_fa_passare_un_immagine(): void
    {
        $pulisci = app(EmailHtmlSanitizer::class);
        foreach ([
            '<p>Scrivi style="</p><p style="background:url(https://spia.example/a.png)">x</p>',
            '<img src="/storage/a.png" alt="style="><p style="background-image:url(https://spia.example/b.png)">x</p>',
            '<img alt=\'src="/storage/a.png"\' src="https://spia.example/c.png">',
            '<img src="/storage/a.png" alt=\'x" style="\' style="background:url(https://spia.example/d.png)">',
            '<table style="background:URL (https://spia.example/e.png)"><tr><td style="background:url( \'https://spia.example/f.png\' )">x</td></tr></table>',
        ] as $html) {
            $this->assertDoesNotMatchRegularExpression('#(src="|url\([^)]*)https?://spia#i', $pulisci->cleanAnnuncio($html), $html);
        }

        // Il testo resta com'è, anche se parla di codice
        $this->assertSame('<p>Scrivi style="color:red" e url(qui)</p>', $pulisci->cleanAnnuncio('<p>Scrivi style="color:red" e url(qui)</p>'));
    }

    public function test_un_annuncio_gia_scritto_non_mostra_piu_le_immagini_di_altri_siti(): void
    {
        $annuncio = new Annuncio(['corpo_html' => '<style>.a{color:red}</style><p>Prima</p><img src="https://spia.example/p.png" alt="" /><img src="/storage/media/1/a.png" alt="" />']);

        $this->assertSame('<p>Prima</p><img src="/storage/media/1/a.png" alt="" />', $annuncio->corpoHtmlPerPagina());
        $this->assertSame('<style>.a{color:red}</style><p>Prima</p><img src="/storage/media/1/a.png" alt="" />', $annuncio->corpoHtmlPerEmail());

        // Un archivio importato passa dallo stesso filtro; le email invece le tengono
        $html = '<p>Ciao</p><img src="https://spia.example/p.png" alt="x" />';
        $pulisci = app(PulisciImportati::class);
        $this->assertSame('<p>Ciao</p>', $pulisci->riga('annunci', ['corpo_html' => $html])['corpo_html']);
        $this->assertStringContainsString('spia.example', $pulisci->riga('email_templates', ['corpo_html' => $html])['corpo_html']);
    }
}
