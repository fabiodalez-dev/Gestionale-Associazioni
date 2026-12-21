<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * #46: ricerca e filtri del catalogo eventi del mini-sito (testo, periodo,
 * prezzo, posti liberi), paginazione e risposta parziale per il JavaScript.
 */
class FiltriCatalogoEventiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        // Mercoledì: la settimana corrente finisce domenica 13, il mese il 30
        Carbon::setTestNow(Carbon::create(2027, 6, 9, 10, 0));

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Polisportiva Buon Vento',
            'frontend_pubblico_attivo' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function evento(string $titolo, array $attributi = []): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'titolo' => $titolo,
            'descrizione' => null,
            'luogo' => null,
            'prezzo' => 0,
            'capienza' => null,
            'data_evento' => now()->addDays(20),
        ], $attributi));
    }

    private function catalogo(array $query = [], array $header = []): TestResponse
    {
        $url = '/a/'.$this->associazione->slug.'/eventi'.($query !== [] ? '?'.http_build_query($query) : '');

        return $this->get($url, $header)->assertOk();
    }

    /**
     * @return list<string>
     */
    private function titoli(TestResponse $risposta): array
    {
        return $risposta->viewData('eventi')->getCollection()->pluck('titolo')->sort()->values()->all();
    }

    private function prenota(Evento $evento, int $posti, string $stato = Prenotazione::STATO_CONFERMATA): void
    {
        Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $evento->id,
            'posti' => $posti,
            'stato' => $stato,
        ]);
    }

    public function test_ricerca_per_testo_su_titolo_descrizione_e_luogo(): void
    {
        $this->evento('Torneo di burraco');
        $this->evento('Cena sociale', ['descrizione' => 'Menù a base di pesce e burraco dopocena']);
        $this->evento('Gita in montagna', ['luogo' => 'Rifugio Burraco']);
        $this->evento('Assemblea dei soci');

        $this->assertSame(['Cena sociale', 'Gita in montagna', 'Torneo di burraco'], $this->titoli($this->catalogo(['q' => 'burraco'])));

        // Più parole: tutte devono comparire, in qualunque ordine
        $this->assertSame(['Cena sociale'], $this->titoli($this->catalogo(['q' => 'pesce burraco'])));
    }

    public function test_i_caratteri_jolly_di_like_sono_letterali(): void
    {
        $this->evento('Sconto 50% per i soci');
        $this->evento('Sconto 500 euro');
        $this->evento('Corso_base di yoga');
        $this->evento('Corso avanzato');

        $this->assertSame(['Sconto 50% per i soci'], $this->titoli($this->catalogo(['q' => '50%'])));
        $this->assertSame(['Corso_base di yoga'], $this->titoli($this->catalogo(['q' => 'corso_'])));
        // "%" da solo trova solo i titoli che lo contengono davvero, non tutto
        $this->assertSame(['Sconto 50% per i soci'], $this->titoli($this->catalogo(['q' => '%'])));
        $this->assertSame([], $this->titoli($this->catalogo(['q' => '!'])));
    }

    public function test_periodo_settimana_mese_e_intervallo(): void
    {
        $this->evento('Questa settimana', ['data_evento' => Carbon::create(2027, 6, 12, 18)]);
        $this->evento('Questo mese', ['data_evento' => Carbon::create(2027, 6, 25, 18)]);
        $this->evento('Il mese prossimo', ['data_evento' => Carbon::create(2027, 7, 10, 18)]);
        $this->evento('Già passato', ['data_evento' => Carbon::create(2027, 6, 1, 18)]);

        $this->assertSame(['Questa settimana'], $this->titoli($this->catalogo(['periodo' => 'settimana'])));
        $this->assertSame(['Questa settimana', 'Questo mese'], $this->titoli($this->catalogo(['periodo' => 'mese'])));
        $this->assertSame(
            ['Il mese prossimo', 'Questo mese'],
            $this->titoli($this->catalogo(['periodo' => 'intervallo', 'dal' => '2027-06-20', 'al' => '2027-07-10'])),
        );

        // Il "dal" nel passato non riporta in elenco gli eventi già svolti
        $this->assertSame(
            ['Questa settimana', 'Questo mese'],
            $this->titoli($this->catalogo(['periodo' => 'intervallo', 'dal' => '2027-05-01', 'al' => '2027-06-30'])),
        );
    }

    public function test_prezzo_gratuiti_e_a_pagamento(): void
    {
        $this->evento('Gratis', ['prezzo' => 0]);
        $this->evento('Pagamento', ['prezzo' => 12.5]);
        $this->evento('Pochi centesimi', ['prezzo' => 0.01]);

        $this->assertSame(['Gratis'], $this->titoli($this->catalogo(['prezzo' => 'gratuiti'])));
        $this->assertSame(['Pagamento', 'Pochi centesimi'], $this->titoli($this->catalogo(['prezzo' => 'a_pagamento'])));
    }

    public function test_prezzo_coerente_con_is_a_pagamento(): void
    {
        $this->evento('Gratis', ['prezzo' => 0]);
        $this->evento('Pagamento', ['prezzo' => 12.5]);

        foreach (['gratuiti' => false, 'a_pagamento' => true] as $filtro => $aPagamento) {
            $risposta = $this->catalogo(['prezzo' => $filtro]);
            foreach ($risposta->viewData('eventi') as $evento) {
                $this->assertSame($aPagamento, $evento->isAPagamento(), $evento->titolo);
            }
        }
    }

    public function test_solo_con_posti_liberi_esclude_gli_esauriti_e_tiene_la_capienza_illimitata(): void
    {
        $esaurito = $this->evento('Esaurito', ['capienza' => 10]);
        $this->prenota($esaurito, 6);
        $this->prenota($esaurito, 4, Prenotazione::STATO_IN_ATTESA_PAGAMENTO);

        $quasiPieno = $this->evento('Quasi pieno', ['capienza' => 10]);
        $this->prenota($quasiPieno, 9);
        $this->prenota($quasiPieno, 5, Prenotazione::STATO_ANNULLATA);

        $this->evento('Illimitato', ['capienza' => null]);

        $this->assertSame(['Illimitato', 'Quasi pieno'], $this->titoli($this->catalogo(['disponibili' => '1'])));
        $this->assertSame(['Esaurito', 'Illimitato', 'Quasi pieno'], $this->titoli($this->catalogo()));
    }

    public function test_filtri_combinati(): void
    {
        $this->evento('Concerto gratuito', ['data_evento' => Carbon::create(2027, 6, 11, 21), 'prezzo' => 0]);
        $this->evento('Concerto a pagamento', ['data_evento' => Carbon::create(2027, 6, 11, 21), 'prezzo' => 15]);
        $this->evento('Concerto lontano', ['data_evento' => Carbon::create(2027, 8, 11, 21), 'prezzo' => 0]);
        $this->evento('Mostra gratuita', ['data_evento' => Carbon::create(2027, 6, 11, 21), 'prezzo' => 0]);

        $this->assertSame(
            ['Concerto gratuito'],
            $this->titoli($this->catalogo(['q' => 'concerto', 'periodo' => 'settimana', 'prezzo' => 'gratuiti', 'disponibili' => '1'])),
        );
    }

    public function test_parametri_non_validi_vengono_ignorati(): void
    {
        $this->evento('Primo');
        $this->evento('Secondo', ['prezzo' => 10]);

        $risposta = $this->catalogo([
            'periodo' => 'anno',
            'prezzo' => 'sconto',
            'disponibili' => 'forse',
            'dal' => 'ieri',
            'al' => '2027-99-99',
            'page' => 'abc',
            'q' => ['array'],
        ]);

        $this->assertSame(['Primo', 'Secondo'], $this->titoli($risposta));
        $this->assertFalse($risposta->viewData('filtriAttivi'));

        // Intervallo con date invertite: ignorato
        $this->assertSame(['Primo', 'Secondo'], $this->titoli($this->catalogo(['periodo' => 'intervallo', 'dal' => '2027-07-01', 'al' => '2027-06-01'])));
    }

    public function test_paginazione_a_12_con_i_filtri_nei_link(): void
    {
        for ($i = 1; $i <= 14; $i++) {
            $this->evento(sprintf('Torneo %02d', $i), ['data_evento' => now()->addDays($i)]);
        }

        $prima = $this->catalogo(['q' => 'torneo']);
        $this->assertCount(12, $prima->viewData('eventi'));
        $this->assertSame(14, $prima->viewData('eventi')->total());
        $prima->assertSee('q=torneo&amp;page=2', false);

        $seconda = $this->catalogo(['q' => 'torneo', 'page' => 2]);
        $this->assertSame(['Torneo 13', 'Torneo 14'], $this->titoli($seconda));
    }

    public function test_risposta_parziale_senza_layout_con_vary(): void
    {
        $this->evento('Torneo di burraco');

        $parziale = $this->catalogo(['q' => 'burraco'], ['X-Elenco-Eventi' => '1']);
        $parziale->assertViewIs('pubblico.eventi._elenco')
            ->assertSee('Torneo di burraco')
            ->assertDontSee('<html', false)
            ->assertDontSee('id="filtri-eventi"', false);
        $this->assertStringContainsString('X-Elenco-Eventi', (string) $parziale->headers->get('Vary'));

        $vuoto = $this->catalogo(['q' => 'nessuno'], ['X-Elenco-Eventi' => '1']);
        $vuoto->assertSee('Nessun evento corrisponde ai filtri scelti.')->assertSee('data-azzera-filtri', false);
    }

    public function test_pagina_intera_con_form_precompilato(): void
    {
        $this->evento('Torneo di burraco');

        $pagina = $this->catalogo(['q' => 'burraco', 'periodo' => 'mese', 'prezzo' => 'gratuiti', 'disponibili' => '1']);
        $pagina->assertViewIs('pubblico.eventi.index')
            ->assertSee('<html', false)
            ->assertSee('id="filtri-eventi"', false)
            ->assertSee('value="burraco"', false)
            ->assertSee('<option value="mese" selected>', false)
            ->assertSee('<option value="gratuiti" selected>', false)
            ->assertSee('name="disponibili" value="1" checked', false)
            ->assertSee('Filtra')
            ->assertSee('Azzera')
            ->assertSee('aria-live="polite"', false)
            ->assertSee('assets/js/catalogo-eventi.js', false)
            ->assertSee('Torneo di burraco');
        $this->assertStringContainsString('X-Elenco-Eventi', (string) $pagina->headers->get('Vary'));
    }

    public function test_isolamento_tra_tenant(): void
    {
        $this->evento('Torneo nostro');

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        Evento::factory()->pubblicato()->create([
            'associazione_id' => $altra->id,
            'titolo' => 'Torneo altrui',
            'data_evento' => now()->addDays(3),
        ]);

        $this->assertSame(['Torneo nostro'], $this->titoli($this->catalogo(['q' => 'torneo'])));
        $this->assertSame(['Torneo nostro'], $this->titoli($this->catalogo(['q' => 'torneo'], ['X-Elenco-Eventi' => '1'])));
    }

    public function test_posti_occupati_calcolati_senza_una_query_per_card(): void
    {
        for ($i = 1; $i <= 6; $i++) {
            $evento = $this->evento('Evento '.$i, ['capienza' => 20]);
            $this->prenota($evento, $i);
        }

        DB::enableQueryLog();
        $risposta = $this->catalogo();
        $query = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'prenotazioni'));
        DB::disableQueryLog();

        // Una sola query (la subquery withSum) tocca le prenotazioni
        $this->assertCount(1, $query);
        $risposta->assertSee('19 posti rimasti')->assertSee('14 posti rimasti');
    }
}
