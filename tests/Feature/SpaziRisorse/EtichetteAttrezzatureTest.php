<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\RevisioneInventario;
use App\Models\Utente;
use App\Services\SpaziRisorse\CodiceAttrezzatura;
use App\Services\SpaziRisorse\EtichetteAttrezzatureService;
use App\Services\Stampa\FoglioEtichette;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Etichette delle attrezzature (issue #65): paginazione dei fogli, PDF,
 * permessi, isolamento tra associazioni, scheda aperta dal QR e
 * risoluzione delle letture da URL del QR o da codice nudo.
 */
class EtichetteAttrezzatureTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    public function test_25_attrezzature_in_3x8_occupano_due_fogli(): void
    {
        $attrezzature = Attrezzatura::factory()->count(25)->create(['associazione_id' => $this->associazione->id]);

        $pagine = app(EtichetteAttrezzatureService::class)->pagine($attrezzature, FoglioEtichette::formato('3x8'));

        $this->assertCount(2, $pagine);
        $this->assertCount(24, $pagine[0]);
        $this->assertCount(1, $pagine[1]);
        // Prima cella in alto a sinistra, seconda accanto, quarta a capo
        $this->assertSame(['x' => 0.0, 'y' => 0.5], ['x' => $pagine[0][0]['x'], 'y' => $pagine[0][0]['y']]);
        $this->assertSame(70.0, $pagine[0][1]['x']);
        $this->assertSame(37.5, $pagine[0][3]['y']);
        // Il secondo foglio riparte dall'angolo
        $this->assertSame(0.0, $pagine[1][0]['x']);
        $this->assertSame(0.5, $pagine[1][0]['y']);
        $this->assertSame($attrezzature[24]->id, $pagine[1][0]['attrezzatura']->id);
    }

    public function test_catalogo_dei_formati(): void
    {
        $this->assertSame(['3x8', '3x7', '2x7', '2x4'], FoglioEtichette::codici());
        $this->assertSame(21, FoglioEtichette::formato('3x7')->perFoglio());
        $this->assertSame(14, FoglioEtichette::formato('2x7')->perFoglio());

        $foglio = FoglioEtichette::formato('2x4');
        $this->assertSame(8, $foglio->perFoglio());
        $ultima = $foglio->posizione(7);
        // Le etichette stanno dentro il foglio A4
        $this->assertLessThanOrEqual(210.0, $ultima['x'] + $foglio->larghezza());
        $this->assertLessThanOrEqual(297.0, $ultima['y'] + $foglio->altezza());

        foreach (FoglioEtichette::codici() as $codice) {
            $f = FoglioEtichette::formato($codice);
            $p = $f->posizione($f->perFoglio() - 1);
            $this->assertLessThanOrEqual(210.0 + 0.01, $p['x'] + $f->larghezza(), $codice);
            $this->assertLessThanOrEqual(297.0 + 0.01, $p['y'] + $f->altezza(), $codice);
        }

        $this->expectException(InvalidArgumentException::class);
        FoglioEtichette::formato('9x9');
    }

    public function test_stampa_restituisce_un_pdf(): void
    {
        $attrezzature = Attrezzatura::factory()->count(3)->create(['associazione_id' => $this->associazione->id]);

        $response = $this->actingAs($this->admin)->post(route('attrezzature.etichette'), [
            'ids' => $attrezzature->pluck('id')->all(),
            'formato' => '2x7',
        ]);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function test_stampa_validata(): void
    {
        $a = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->post(route('attrezzature.etichette'), ['ids' => [$a->id], 'formato' => '9x9'])
            ->assertSessionHasErrors('formato');
        $this->actingAs($this->admin)->post(route('attrezzature.etichette'), ['formato' => '3x8'])
            ->assertSessionHasErrors('ids');
    }

    public function test_senza_spazi_view_403(): void
    {
        $this->seed(RolesSeeder::class);
        $senzaRuolo = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $a = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($senzaRuolo)->post(route('attrezzature.etichette'), ['ids' => [$a->id], 'formato' => '3x8'])
            ->assertForbidden();
        $this->actingAs($senzaRuolo)->get(route('attrezzature.show', $a))->assertForbidden();
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $altrui = Attrezzatura::factory()->create(['associazione_id' => $altra->id]);

        // Solo id di un'altra associazione: nessuna etichetta
        $this->actingAs($this->admin)->post(route('attrezzature.etichette'), ['ids' => [$altrui->id], 'formato' => '3x8'])
            ->assertRedirect(route('attrezzature.index'))
            ->assertSessionHas('error');

        $this->actingAs($this->admin)->get(route('attrezzature.show', $altrui))->assertNotFound();

        // Il servizio vede solo le attrezzature della propria associazione
        $this->actingAs($this->admin);
        $this->assertNull(app(CodiceAttrezzatura::class)->risolvi((string) $altrui->codice_inventario));
        $this->assertNull(app(CodiceAttrezzatura::class)->risolvi(route('attrezzature.show', $altrui)));
    }

    public function test_scheda_mostra_codice_barcode_e_qr(): void
    {
        $a = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Mixer audio']);

        $this->actingAs($this->admin)->get(route('attrezzature.show', $a))
            ->assertOk()
            ->assertViewIs('spazi-risorse.attrezzature.show')
            ->assertSee('Mixer audio')
            ->assertSee('ATT-000001')
            ->assertSee('<svg', false)
            ->assertSee('Stampa etichetta');

        $this->actingAs($this->admin)->get(route('attrezzature.index'))
            ->assertOk()
            ->assertSee('Stampa etichette')
            ->assertSee(route('attrezzature.show', $a), false);
    }

    public function test_risoluzione_da_url_del_qr_e_da_codice(): void
    {
        $a = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin);
        $codici = app(CodiceAttrezzatura::class);

        $url = $codici->urlQr($a);
        $this->assertSame(route('attrezzature.show', $a), $url);

        $this->assertSame($a->id, $codici->risolvi($url)?->id);
        $this->assertSame($a->id, $codici->risolvi(strtoupper($url))?->id);
        $this->assertSame($a->id, $codici->risolvi('ATT-000001')?->id);
        $this->assertSame($a->id, $codici->risolvi(' att-000001 ')?->id);
        $this->assertNull($codici->risolvi('https://example.org/altro'));
        $this->assertNull($codici->risolvi('ATT-999999'));
        $this->assertNull($codici->risolvi(''));
    }

    public function test_revisione_accetta_l_url_del_qr(): void
    {
        $a = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'quantita' => 1]);
        $this->actingAs($this->admin)->post(route('revisioni-inventario.store'), ['nome' => 'Conta']);
        $revisione = RevisioneInventario::query()->sole();

        $this->actingAs($this->admin)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => route('attrezzature.show', $a),
            'sorgente' => 'camera',
        ])->assertOk()->assertJsonPath('esito', 'trovata');
    }
}
