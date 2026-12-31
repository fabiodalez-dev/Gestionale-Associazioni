<?php

namespace Tests\Feature\Asd;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 (lacune della fase 3) — categoria delle quote
 * nell'elenco (badge e filtro), nei KPI dell'incassato, nell'export CSV e
 * nell'API v1. Con la modalità spenta l'elenco resta come prima.
 */
class QuoteCategoriaElencoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);

        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => null]);
        foreach ([
            ['Quota Associativa', Quota::CATEGORIA_ASSOCIATIVA, 30, '2026-10-01'],
            ['Corso di nuoto', Quota::CATEGORIA_CORSO, 120, '2026-10-02'],
            ['Carnet 10 ingressi', Quota::CATEGORIA_CARNET, 80, null],
        ] as [$tipo, $categoria, $importo, $pagata]) {
            Quota::factory()->create([
                'associazione_id' => $this->associazione->id,
                'socio_id' => $socio->id,
                'anno' => 2026,
                'tipo' => $tipo,
                'categoria' => $categoria,
                'importo' => $importo,
                'data_scadenza' => '2026-12-31',
                'data_pagamento' => $pagata,
                'metodo_pagamento' => $pagata !== null ? 'bonifico' : null,
            ]);
        }
    }

    private function come(): static
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_badge_filtro_e_kpi_per_categoria(): void
    {
        $html = $this->come()->get(route('quote.index'))->assertOk()
            ->assertSee('id="filterCategoria"', false)
            ->assertSee('data-categoria-quota="corso"', false)
            ->assertSee('data-categoria-quota="carnet"', false)
            ->assertDontSee('data-categoria-quota="associativa"', false)
            ->assertSee('data-incassato-categoria="associativa"', false)
            ->getContent();
        $this->assertMatchesRegularExpression('/data-incassato-categoria="associativa">Quota associativa € 30<\/span>\s*·\s*<span class="text-nowrap" data-incassato-categoria="corso">Corso € 120</u', $html);
        $this->assertStringNotContainsString('data-incassato-categoria="carnet"', $html, 'Solo le categorie con incassi');

        $this->come()->get(route('quote.index', ['categoria' => 'corso']))->assertOk()
            ->assertSee('Corso di nuoto')
            ->assertDontSee('Carnet 10 ingressi')
            ->assertDontSee('Quota Associativa 2026')
            // Le schede di stato mantengono il filtro e contano solo la categoria
            ->assertSee('categoria=corso', false)
            ->assertSeeInOrder(['Tutte', '<span class="badge-count">1</span>'], false);

        // Categoria sconosciuta: nessun filtro
        $this->come()->get(route('quote.index', ['categoria' => 'inventata']))->assertOk()->assertSee('Carnet 10 ingressi');
    }

    public function test_export_con_il_filtro_di_categoria(): void
    {
        $csv = $this->come()->get(route('quote.export', ['categoria' => 'carnet']))->assertOk()->streamedContent();

        $this->assertStringContainsString('Carnet 10 ingressi', $csv);
        $this->assertStringNotContainsString('Corso di nuoto', $csv);
        $this->assertStringNotContainsString('Quota Associativa', $csv);
    }

    public function test_api_categoria_nel_payload_e_nel_filtro(): void
    {
        $chiave = str_repeat('ab12', 16);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $chiave, 'nome' => 'Quote', 'permessi' => ['quote:read'], 'attiva' => true]);
        $auth = ['Authorization' => 'Bearer '.$chiave];

        $this->getJson('/api/v1/quote?filter[categoria]=corso', $auth)->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('quote.0.tipo', 'Corso di nuoto')
            ->assertJsonPath('quote.0.categoria', 'corso');

        $socioId = Quota::query()->withoutGlobalScopes()->value('socio_id');
        $categorie = collect($this->getJson('/api/v1/quote/'.$socioId, $auth)->assertOk()->json('quote'))->pluck('categoria')->sort()->values()->all();
        $this->assertSame(['associativa', 'carnet', 'corso'], $categorie);
    }

    public function test_con_la_modalita_spenta_restano_filtro_e_badge_delle_quote_che_ci_sono(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $this->come()->get(route('quote.index'))->assertOk()
            ->assertDontSee('data-incassato-categorie', false)
            // Filtro e badge restano: ci sono quote non associative create quando era attiva
            ->assertSee('id="filterCategoria"', false)
            ->assertSee('data-categoria-quota="corso"', false);
    }
}
