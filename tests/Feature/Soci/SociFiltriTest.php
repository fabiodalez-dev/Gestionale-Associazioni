<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\GruppoDinamico;
use App\Models\SavedFilter;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Rinnovi\TessereInScadenza;
use App\Services\Soci\SociFilter;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SociFiltriTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    private function socio(array $attributes = []): Socio
    {
        return Socio::factory()->create(array_merge(['associazione_id' => $this->associazione->id], $attributes));
    }

    public function test_l_elenco_aperto_dal_menu_mostra_tutti_e_il_filtro_tessera_si_sceglie(): void
    {
        $conTessera = $this->socio(['cognome' => 'Contessera']);
        Tessera::factory()->create(['socio_id' => $conTessera->id]);

        $this->socio(['cognome' => 'Senzatessera']);

        $scaduto = $this->socio(['cognome' => 'Scadutone']);
        Tessera::factory()->scaduta()->create(['socio_id' => $scaduto->id]);

        $this->actingAs($this->admin)->get('/soci')
            ->assertOk()
            ->assertSee('Contessera')
            ->assertSee('Senzatessera')
            ->assertSee('Scadutone');

        $this->actingAs($this->admin)->get('/soci?tessera_stato=attive')
            ->assertOk()
            ->assertSee('Contessera')
            ->assertDontSee('Senzatessera')
            ->assertDontSee('Scadutone');
    }

    /** #372: il numero su ogni scheda è quello delle righe che si aprono. */
    public function test_il_numero_di_ogni_scheda_coincide_con_le_righe_da_qualsiasi_filtro_tessera(): void
    {
        foreach (range(1, 2) as $i) {
            Tessera::factory()->create([
                'socio_id' => $this->socio(['stato' => Socio::STATO_ATTIVO])->id, 'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString(),
            ]);
        }

        foreach ([Socio::STATO_IN_ATTESA => 3, Socio::STATO_IN_ATTESA_DI_PAGAMENTO => 2, Socio::STATO_SOSPESO => 3, Socio::STATO_NON_AMMESSO => 1] as $stato => $quanti) {
            foreach (range(1, $quanti) as $i) {
                $this->socio(['stato' => $stato]);
            }
        }

        $gruppo = GruppoDinamico::query()->create([
            'associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Sospesi',
            'filtri_json' => ['stato' => Socio::STATO_SOSPESO],
        ]);

        foreach (['/soci', TessereInScadenza::elenco(), '/soci?has_tessera=yes', '/soci?tessera_stato=scadute', '/soci?tessera_template=x', '/soci?gruppo_id='.$gruppo->id] as $partenza) {
            $schede = $this->schede((string) $this->actingAs($this->admin)->get($partenza)->assertOk()->getContent());

            $this->assertSame(['all' => 10, 'Attivo' => 2, 'pending' => 5, 'Sospeso' => 3], array_map(fn (array $s): int => $s[1], $schede), $partenza);

            foreach ($schede as $stato => [$indirizzo, $numero]) {
                $this->assertSame($numero, $this->get($indirizzo.'&ajax=1')->assertOk()->json('count'), "{$partenza} → {$stato}");
            }
        }
    }

    public function test_cambiando_scheda_restano_i_filtri_che_non_riguardano_la_tessera(): void
    {
        $filtro = new SociFilter(['search' => 'Rossi', 'sede_id' => 'abc', 'nucleo' => 'con', 'ordina' => '-nome', 'tessera_scadenza' => 'in_scadenza', 'has_tessera' => 'yes', 'status' => 'Attivo']);

        $scheda = $filtro->perScheda('pending');

        $this->assertSame(['Rossi', 'abc', 'con', '-nome', 'pending'], [$scheda['search'], $scheda['sede_id'], $scheda['nucleo'], $scheda['ordina'], $scheda['status']]);

        foreach (SociFilter::AZZERATI_DALLE_SCHEDE as $chiave) {
            $this->assertSame('all', $scheda[$chiave], $chiave);
        }

        // Chi ha scelto i filtri li ritrova: la scheda non li tocca
        $this->assertSame('in_scadenza', $filtro->params()['tessera_scadenza']);
    }

    /** Dopo un filtro applicato senza ricaricare, è lo script a riscrivere i link delle schede. */
    public function test_anche_lo_script_della_pagina_azzera_i_filtri_della_tessera(): void
    {
        $this->actingAs($this->admin)->get('/soci')->assertOk()
            ->assertSee(json_encode(SociFilter::AZZERATI_DALLE_SCHEDE).".forEach(k => indirizzo.set(k, 'all'))", false);
    }

    /** @return array<string, array{string, int}> stato => [indirizzo, numero] */
    private function schede(string $html): array
    {
        preg_match_all('~<a href="([^"]+)"\s+class="nav-link[^"]*" data-stato="([^"]+)">.*?badge-count">([\d.]+)<~s', $html, $trovate, PREG_SET_ORDER);

        return array_combine(array_column($trovate, 2), array_map(fn (array $t): array => [html_entity_decode($t[1]), (int) $t[3]], $trovate));
    }

    public function test_filtro_stato_pending_salta_il_filtro_tessera(): void
    {
        $this->socio(['cognome' => 'Pendolino', 'stato' => Socio::STATO_IN_ATTESA]);

        // Nessuna tessera, ma con status=In Attesa il filtro tessera viene saltato (spec §1.9)
        $this->actingAs($this->admin)->get('/soci?status=In Attesa')
            ->assertOk()
            ->assertSee('Pendolino');
    }

    public function test_ricerca_full_text_su_nome_email_e_numero_socio(): void
    {
        // Nomi fissati: con Faker it_IT un nome casuale può collidere con i
        // cognomi usati nelle assertDontSee (es. nome di battesimo "Neri")
        $target = $this->socio(['nome' => 'Carla', 'cognome' => 'Bianchessi', 'email' => 'unica@example.com', 'numero_socio' => '042']);
        Tessera::factory()->create(['socio_id' => $target->id]);

        // Anche email, CF e numero dell'altro socio sono fissi: valori casuali
        // potevano contenere "042" e far trovare due soci alla terza ricerca.
        $altro = $this->socio([
            'nome' => 'Ugo',
            'cognome' => 'Neri',
            'email' => 'ugo.neri@example.com',
            'codice_fiscale' => 'NREUGO80A01F205X',
            'numero_socio' => '777',
        ]);
        Tessera::factory()->create(['socio_id' => $altro->id]);

        foreach (['Bianchessi', 'unica@example.com', '042'] as $termine) {
            $response = $this->actingAs($this->admin)->get('/soci?ajax=1&search='.urlencode($termine));

            $response->assertOk();
            $this->assertSame(1, $response->json('count'), "Ricerca '{$termine}'");
            $this->assertStringContainsString('Bianchessi', $response->json('html'));
            $this->assertStringNotContainsString('Neri', $response->json('html'));
        }
    }

    public function test_gruppo_dinamico_esclusivo_applica_solo_i_filtri_del_gruppo(): void
    {
        $milanese = $this->socio(['cognome' => 'Milanesi', 'citta' => 'Milano']);
        $romano = $this->socio(['cognome' => 'Romanetti', 'citta' => 'Roma']);
        Tessera::factory()->create(['socio_id' => $milanese->id]);
        Tessera::factory()->create(['socio_id' => $romano->id]);

        $gruppo = GruppoDinamico::create([
            'associazione_id' => $this->associazione->id,
            'nome_gruppo' => 'Milanesi',
            'filtri_json' => ['citta' => 'Milano'],
        ]);

        // Il gruppo ignora gli altri filtri (search inclusa) — spec §1.9.
        // Si ispeziona solo l'HTML della lista (via ajax) perché la pagina
        // intera riecheggia il valore di search nel campo del form.
        $response = $this->actingAs($this->admin)
            ->get('/soci?ajax=1&gruppo_id='.$gruppo->id.'&search=Romanetti');

        $response->assertOk();
        $this->assertSame(1, $response->json('count'));
        $this->assertStringContainsString($milanese->id, $response->json('html'));
        // Non il cognome: il modulo dell'ordinamento ripete il testo cercato
        $this->assertStringNotContainsString($romano->id, $response->json('html'));
    }

    public function test_risposta_ajax_restituisce_count_e_html(): void
    {
        $socio = $this->socio(['cognome' => 'Ajaxone']);
        Tessera::factory()->create(['socio_id' => $socio->id]);

        // Lo script scrive qui il numero: senza, ogni filtro ricaricava la pagina
        $this->actingAs($this->admin)->get('/soci')->assertOk()->assertSee('id="sociCount"', false)->assertSee('<form id="filtersForm" data-ajax-filter', false);
        $response = $this->actingAs($this->admin)->get('/soci?ajax=1&tessera_stato=all&status=Attivo');

        // Con i filtri la pagina allinea le schede per stato e «Salva filtri»
        $response->assertOk()->assertJsonStructure(['count', 'html', 'filtri' => array_keys(SociFilter::DEFAULTS)])
            ->assertJsonPath('filtri.tessera_stato', 'all')->assertJsonPath('filtri.status', 'Attivo')
            // Nei link delle schede aprirebbe i dati grezzi al posto della pagina
            ->assertJsonMissingPath('filtri.ajax');
        $this->assertSame(1, $response->json('count'));
        $this->assertStringContainsString('Ajaxone', $response->json('html'));
    }

    public function test_preset_filtri_upsert_caricamento_ed_eliminazione(): void
    {
        // Salvataggio
        $this->actingAs($this->admin)->post('/soci/filtri', [
            'preset_name' => 'Sospesi',
            'status' => 'Sospeso',
            'tessera_stato' => 'all',
        ])->assertRedirect();

        $preset = SavedFilter::query()->where('name', 'Sospesi')->first();
        $this->assertNotNull($preset);
        $this->assertSame('Sospeso', $preset->params_json['status']);

        // Stesso nome = upsert (spec §11.2)
        $this->actingAs($this->admin)->post('/soci/filtri', [
            'preset_name' => 'Sospesi',
            'status' => 'Attivo',
            'tessera_stato' => 'all',
        ]);

        $this->assertSame(1, SavedFilter::query()->where('name', 'Sospesi')->count());
        $this->assertSame('Attivo', $preset->refresh()->params_json['status']);

        // Caricamento: applica i filtri del preset
        $sospeso = $this->socio(['cognome' => 'Sospesini', 'stato' => Socio::STATO_SOSPESO]);
        Tessera::factory()->create(['socio_id' => $sospeso->id]);
        $attivo = $this->socio(['cognome' => 'Attivetti']);
        Tessera::factory()->create(['socio_id' => $attivo->id]);

        $this->actingAs($this->admin)->get('/soci?preset_id='.$preset->id)
            ->assertOk()
            ->assertSee('Attivetti')
            ->assertDontSee('Sospesini');

        // Una scheda parte dai filtri del preset ma ne esce: altrimenti il preset coprirebbe lo stato scelto
        $pagina = $this->get('/soci?preset_id='.$preset->id.'&page=1')->assertOk()->getContent();
        preg_match('/<a href="([^"]+)"[^>]*data-stato="all"/', $pagina, $scheda);
        $indirizzo = html_entity_decode($scheda[1]);
        $this->assertStringNotContainsString('preset_id', $indirizzo);
        $this->assertStringNotContainsString('page=', $indirizzo);
        $this->get($indirizzo)->assertOk()->assertSee('Attivetti')->assertSee('Sospesini');

        // Eliminazione
        $this->actingAs($this->admin)
            ->delete('/soci/filtri/'.$preset->id)
            ->assertRedirect(route('soci.index'));

        $this->assertDatabaseMissing('saved_filters', ['id' => $preset->id]);
    }

    public function test_autocomplete_restituisce_solo_soci_attivi_del_tenant(): void
    {
        $this->socio(['nome' => 'Mario', 'cognome' => 'Rossini']);
        $this->socio(['nome' => 'Luigi', 'cognome' => 'Rossini', 'stato' => Socio::STATO_SOSPESO]);
        Socio::factory()->create(['nome' => 'Anna', 'cognome' => 'Rossini']); // altro tenant

        $response = $this->actingAs($this->admin)->getJson('/soci/search?q=Rossini');

        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertSame('Rossini Mario', $response->json('0.nome_completo'));

        // Funziona anche con "Nome Cognome" (spec §12)
        $this->actingAs($this->admin)->getJson('/soci/search?q=Mario Rossini')
            ->assertOk()
            ->assertJsonCount(1);

        // q vuota → array vuoto
        $this->actingAs($this->admin)->getJson('/soci/search?q=')
            ->assertOk()
            ->assertExactJson([]);
    }

    public function test_export_excel_e_csv(): void
    {
        $socio = $this->socio();
        Tessera::factory()->create(['socio_id' => $socio->id]);

        $this->actingAs($this->admin)->get('/soci/export?format=xlsx&tessera_stato=all')
            ->assertOk()
            ->assertHeader('content-disposition');

        $this->actingAs($this->admin)->get('/soci/export?format=csv&tessera_stato=all')
            ->assertOk()
            ->assertHeader('content-disposition');
    }
}
