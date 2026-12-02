<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Associazione;
use App\Models\Evento;
use App\Services\Eventi\ImmagineSocialEvento;
use App\Services\Struttura\LogoAssociazione;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/**
 * Anteprima social degli eventi del mini-sito (#43): immagine Open Graph
 * 1200x630 generata con GD, cache su disco con chiave dei contenuti, meta
 * og:* / twitter:card nel layout pubblico.
 */
class ImmagineSocialEventoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Polisportiva Buon Vento',
            'descrizione_pubblica' => 'La polisportiva del quartiere dal 1980.',
            'frontend_pubblico_attivo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function urlImmagine(Evento $evento, ?Associazione $associazione = null): string
    {
        return '/a/'.($associazione ?? $this->associazione)->slug.'/eventi/'.$evento->id.'/immagine-social.png';
    }

    private function eventoPubblicato(array $attributi = []): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Torneo di burraco',
            'luogo' => 'Sala civica',
            'data_evento' => now()->addWeek(),
        ], $attributi));
    }

    public function test_png_1200x630_con_etag_e_cache(): void
    {
        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 300));
        $evento = $this->eventoPubblicato();

        $risposta = $this->get($this->urlImmagine($evento))->assertOk();

        $this->assertSame('image/png', $risposta->headers->get('Content-Type'));
        $this->assertStringContainsString('public', (string) $risposta->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=86400', (string) $risposta->headers->get('Cache-Control'));

        $chiave = app(ImmagineSocialEvento::class)->chiave($evento->fresh());
        $this->assertSame('"'.$chiave.'"', $risposta->headers->get('ETag'));

        $this->assertInstanceOf(BinaryFileResponse::class, $risposta->baseResponse);
        $file = $risposta->baseResponse->getFile()->getPathname();
        $info = getimagesize($file);
        $this->assertNotFalse($info);
        $this->assertSame([1200, 630], [$info[0], $info[1]]);
        $this->assertSame(IMAGETYPE_PNG, $info[2]);

        // Con If-None-Match uguale all'ETag: 304
        $this->get($this->urlImmagine($evento), ['If-None-Match' => '"'.$chiave.'"'])->assertStatus(304);
    }

    public function test_senza_logo_l_immagine_si_genera_lo_stesso(): void
    {
        $evento = $this->eventoPubblicato(['luogo' => null]);

        $this->get($this->urlImmagine($evento))->assertOk();

        $this->assertCount(1, Storage::disk('public')->files('og/eventi'));
    }

    public function test_modifica_del_titolo_rigenera_e_cancella_il_vecchio_file(): void
    {
        $evento = $this->eventoPubblicato();
        $servizio = app(ImmagineSocialEvento::class);

        $this->get($this->urlImmagine($evento))->assertOk();
        $vecchio = $servizio->percorsoRelativo($evento->fresh());
        Storage::disk('public')->assertExists($vecchio);

        $evento->update(['titolo' => 'Torneo di burraco — edizione di primavera']);

        $this->get($this->urlImmagine($evento))->assertOk();
        $nuovo = $servizio->percorsoRelativo($evento->fresh());

        $this->assertNotSame($vecchio, $nuovo);
        Storage::disk('public')->assertExists($nuovo);
        Storage::disk('public')->assertMissing($vecchio);
        $this->assertSame([$nuovo], Storage::disk('public')->files('og/eventi'));
    }

    public function test_altri_eventi_non_vengono_cancellati(): void
    {
        $primo = $this->eventoPubblicato();
        $secondo = $this->eventoPubblicato(['titolo' => 'Cena sociale']);

        $this->get($this->urlImmagine($primo))->assertOk();
        $this->get($this->urlImmagine($secondo))->assertOk();

        $this->assertCount(2, Storage::disk('public')->files('og/eventi'));
    }

    public function test_404_per_bozza_e_per_evento_di_altro_tenant(): void
    {
        $bozza = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeek(),
        ]);
        $this->get($this->urlImmagine($bozza))->assertNotFound();

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $estraneo = Evento::factory()->pubblicato()->create([
            'associazione_id' => $altra->id,
            'data_evento' => now()->addWeek(),
        ]);
        $this->get($this->urlImmagine($estraneo))->assertNotFound();

        $this->assertSame([], Storage::disk('public')->files('og/eventi'));
    }

    public function test_a_capo_di_un_titolo_lungo_accentato(): void
    {
        $servizio = app(ImmagineSocialEvento::class);
        $titolo = str_repeat('Festa dell\'unità è più bella perché c\'è caffè ', 8).'Precipitevolissimevolmenteeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

        $righe = $servizio->aCapo($titolo, 60, 1040, 3);

        $this->assertCount(3, $righe);
        $this->assertStringEndsWith('…', $righe[2]);
        foreach ($righe as $riga) {
            $this->assertTrue(mb_check_encoding($riga, 'UTF-8'));
            $box = imagettfbbox(60, 0, base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf'), $riga);
            $this->assertLessThanOrEqual(1040, abs($box[2] - $box[0]));
        }
        $this->assertStringContainsString('unità', $righe[0]);

        // Un titolo medio entra senza ellissi riducendo il corpo
        [$dimensione, $righeMedie] = $servizio->impaginaTitolo('Concerto d\'autunno: musiche di Verdi, Puccini e Mascagni eseguite dall\'orchestra giovanile della città');
        $this->assertLessThanOrEqual(3, count($righeMedie));
        $this->assertStringEndsNotWith('…', end($righeMedie));
        $this->assertLessThanOrEqual(48, $dimensione);

        // Una parola più larga della riga viene spezzata per caratteri
        $spezzata = $servizio->aCapo(str_repeat('è', 80), 48, 400, 50);
        $this->assertGreaterThan(1, count($spezzata));
        $this->assertSame(str_repeat('è', 80), implode('', $spezzata));
    }

    public function test_meta_open_graph_nel_dettaglio_evento(): void
    {
        $evento = $this->eventoPubblicato(['descrizione' => 'Una serata di carte e amicizia.']);

        $chiave = app(ImmagineSocialEvento::class)->chiave($evento->fresh());
        $immagine = route('pubblico.eventi.immagine-social', ['associazione' => $this->associazione->slug, 'evento' => $evento->id, 'v' => $chiave]);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)
            ->assertOk()
            ->assertSee('<meta property="og:type" content="event">', false)
            ->assertSee('<meta property="og:site_name" content="Polisportiva Buon Vento">', false)
            ->assertSee('<meta property="og:title" content="Torneo di burraco">', false)
            ->assertSee('<meta property="og:description" content="Una serata di carte e amicizia.">', false)
            ->assertSee('<meta property="og:image" content="'.e($immagine).'">', false)
            ->assertSee('<meta property="og:image:width" content="1200">', false)
            ->assertSee('<meta property="og:image:height" content="630">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertSee('property="og:url"', false);
    }

    public function test_immagine_dell_evento_ha_la_precedenza(): void
    {
        $evento = $this->eventoPubblicato(['immagine_url' => 'https://cdn.example.test/locandina.jpg']);

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)
            ->assertOk()
            ->assertSee('<meta property="og:image" content="https://cdn.example.test/locandina.jpg">', false)
            ->assertDontSee('immagine-social.png', false)
            ->assertDontSee('og:image:width', false);
    }

    public function test_meta_di_default_nelle_altre_pagine(): void
    {
        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 300));
        $logo = (string) $this->associazione->fresh()->logoUrl();

        $this->get('/a/'.$this->associazione->slug.'/eventi')
            ->assertOk()
            ->assertSee('<meta property="og:type" content="website">', false)
            ->assertSee('<meta property="og:site_name" content="Polisportiva Buon Vento">', false)
            ->assertSee('<meta property="og:description" content="La polisportiva del quartiere dal 1980.">', false)
            ->assertSee('<meta property="og:image" content="'.e($logo).'">', false)
            ->assertSee('<meta name="twitter:card" content="summary">', false);
    }

    /** Simula un server senza GD/FreeType: il generatore non è disponibile. */
    private function senzaGd(): void
    {
        $this->app->instance(ImmagineSocialEvento::class, new class(app(LogoAssociazione::class)) extends ImmagineSocialEvento
        {
            public function disponibile(): bool
            {
                return false;
            }

            public function genera(Evento $evento): string
            {
                throw new \RuntimeException('GD non deve essere usata se non disponibile.');
            }
        });
    }

    public function test_senza_gd_l_immagine_ripiega_sul_logo(): void
    {
        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 300));
        $logo = (string) $this->associazione->fresh()->logoUrl();
        $evento = $this->eventoPubblicato();
        $this->senzaGd();

        $this->get($this->urlImmagine($evento))->assertRedirect($logo);
        $this->assertSame([], Storage::disk('public')->files('og/eventi'));

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)
            ->assertOk()
            ->assertSee('<meta property="og:image" content="'.e(url($logo)).'">', false)
            ->assertDontSee('immagine-social.png', false)
            ->assertDontSee('og:image:width', false)
            ->assertSee('<meta name="twitter:card" content="summary">', false);
    }

    public function test_senza_gd_e_senza_logo_404_e_nessun_og_image(): void
    {
        $evento = $this->eventoPubblicato();
        $this->senzaGd();

        $this->get($this->urlImmagine($evento))->assertNotFound();

        $this->get('/a/'.$this->associazione->slug.'/eventi/'.$evento->id)
            ->assertOk()
            ->assertDontSee('og:image', false);
    }

    public function test_errore_di_gd_in_generazione_ripiega_senza_500(): void
    {
        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 300));
        $logo = (string) $this->associazione->fresh()->logoUrl();
        $evento = $this->eventoPubblicato();
        $this->app->instance(ImmagineSocialEvento::class, new class(app(LogoAssociazione::class)) extends ImmagineSocialEvento
        {
            public function genera(Evento $evento): string
            {
                throw new \RuntimeException('imagettftext fallita');
            }
        });

        $this->get($this->urlImmagine($evento))->assertRedirect($logo);
    }

    public function test_og_image_versionato_cambia_con_i_contenuti(): void
    {
        $evento = $this->eventoPubblicato();
        $servizio = app(ImmagineSocialEvento::class);
        $pagina = '/a/'.$this->associazione->slug.'/eventi/'.$evento->id;

        $prima = $servizio->chiave($evento->fresh());
        $this->get($pagina)->assertOk()->assertSee('immagine-social.png?v='.$prima, false);

        // URL con la versione attuale: cache immutabile
        $this->get($this->urlImmagine($evento).'?v='.$prima)
            ->assertOk()
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

        $evento->update(['titolo' => 'Torneo di burraco — finale']);
        $dopo = $servizio->chiave($evento->fresh());
        $this->assertNotSame($prima, $dopo);

        $this->get($pagina)->assertOk()
            ->assertSee('immagine-social.png?v='.$dopo, false)
            ->assertDontSee('?v='.$prima, false);

        // Versione vecchia: si serve l'immagine attuale, ma con la cache breve
        $vecchia = $this->get($this->urlImmagine($evento).'?v='.$prima)->assertOk();
        $this->assertStringContainsString('max-age=86400', (string) $vecchia->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('immutable', (string) $vecchia->headers->get('Cache-Control'));
    }
}
