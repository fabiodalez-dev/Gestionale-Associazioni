<?php

namespace Tests\Feature\Economia;

use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\RaccoltaFondi;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\VocePreventivo;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RaccolteRimborsiPreventivoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_raccolta_con_movimenti_pdf_e_scadenza(): void
    {
        $this->post(route('raccolte.store'), ['nome' => 'Cena', 'dal' => '2026-12-01', 'al' => '2026-11-01'])->assertSessionHasErrors('al');
        $this->post(route('raccolte.store'), ['nome' => 'Cena', 'dal' => '2026-12-01', 'al' => '2026-12-02'])->assertSessionHasNoErrors();
        $raccolta = RaccoltaFondi::query()->firstOrFail();
        $movimenti = collect([['entrata', 500], ['uscita', 120]])->map(fn (array $m) => Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => $m[0], 'importo' => $m[1], 'data' => '2026-12-01', 'descrizione' => 'Voce '.$m[0]]));
        $this->post(route('raccolte.collega', $raccolta), ['movimenti' => $movimenti->pluck('id')->all()])->assertSessionHasNoErrors();
        $this->get(route('raccolte.show', $raccolta))->assertOk()->assertSee('380,00')->assertSee('29/06/2027');
        $this->get(route('raccolte.index'))->assertOk()->assertSee('380,00');
        $this->get(route('raccolte.pdf', $raccolta))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('scadenzario.index', ['dal' => '2027-06-01', 'al' => '2027-07-31']))->assertOk()->assertSee('Deposito del rendiconto della raccolta fondi');
        $this->get(route('allegati.index', ['raccolte', $raccolta]))->assertOk();
        $this->delete(route('raccolte.scollega', [$raccolta, $movimenti[1]]))->assertSessionHasNoErrors();
        $this->delete(route('raccolte.destroy', $raccolta))->assertSessionHasNoErrors();
        $this->assertSame(2, Movimento::query()->count());
    }

    public function test_rimborso_dalla_richiesta_del_volontario_al_pagamento(): void
    {
        Storage::fake('media_private');
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $voce = fn (float $importo, bool $auto, string $data = '2026-12-10') => ['data' => $data, 'descrizione' => 'Autobus', 'importo' => $importo, 'autocertificata' => $auto ? 1 : 0];
        $chiedi = fn (array $voci, array $altro = []) => $this->actingAs($socio, 'socio')->post(route('area-soci.rimborsi.store'), $altro + ['descrizione' => 'Turno in mensa', 'voci' => $voci, 'dichiaro' => 1]);

        $this->travelTo('2026-12-22 10:00:00');
        $chiedi([$voce(20, false)])->assertSessionHasErrors('file');
        $chiedi([$voce(6, true), $voce(5, true)])->assertSessionHasErrors('voci');
        $chiedi([$voce(6, true), ['data' => '', 'descrizione' => '', 'importo' => '']])->assertSessionHasNoErrors();
        // Il limite del giorno conta anche la richiesta già fatta
        $chiedi([$voce(5, true)])->assertSessionHasErrors('voci');
        $chiedi([$voce(30, false)], ['file' => [UploadedFile::fake()->create('scontrino.pdf', 10, 'application/pdf')]])->assertSessionHasNoErrors();
        $this->get(route('area-soci.rimborsi'))->assertOk()->assertSee('In attesa');
        $this->assertCount(2, app(DatiPersonali::class)->socio($socio)['rimborsi_spese']);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $rimborso = RimborsoSpese::query()->where('totale', 30)->firstOrFail();
        $this->assertCount(1, $rimborso->getMedia('allegati'));
        $this->get(route('rimborsi.index'))->assertOk()->assertSee('Turno in mensa');
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee('scontrino.pdf');
        $paga = ['data' => '2026-12-22', 'metodo' => 'bonifico'];
        $this->post(route('rimborsi.paga', $rimborso), $paga)->assertSessionHasErrors('data');
        $this->post(route('rimborsi.decidi', $rimborso), ['stato' => 'rifiutato'])->assertSessionHasErrors('motivazione');
        $this->post(route('rimborsi.decidi', $rimborso), ['stato' => 'approvato'])->assertSessionHasNoErrors();
        $this->post(route('rimborsi.paga', $rimborso), $paga)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['tipo' => 'uscita', 'importo' => 30, 'origine_id' => $rimborso->id]);
        // Un rifiuto arrivato tardi non sovrascrive il pagamento
        $this->post(route('rimborsi.decidi', $rimborso), ['stato' => 'rifiutato', 'motivazione' => 'x'])->assertSessionHasErrors('stato');
        $this->post(route('rimborsi.annulla', $rimborso))->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('movimenti', ['origine_id' => $rimborso->id]);
        $this->assertSame('approvato', $rimborso->refresh()->stato);
    }

    public function test_preventivo_a_confronto_con_il_reale(): void
    {
        $this->get(route('preventivo.index', ['anno' => 2026]))->assertOk();
        $categoria = CategoriaMovimento::query()->where('nome', 'Donazioni')->firstOrFail();
        Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => 750, 'data' => '2026-05-01', 'categoria_id' => $categoria->id, 'descrizione' => 'X']);
        $this->put(route('preventivo.update'), ['anno' => 2026, 'importi' => [$categoria->id => '1000']])->assertSessionHasNoErrors();
        $this->get(route('preventivo.index', ['anno' => 2026]))->assertSee('750,00')->assertSee('-250,00');
        $this->post(route('preventivo.copia'), ['anno' => 2027])->assertSessionHasNoErrors();
        $this->assertEquals(1000, VocePreventivo::query()->where('anno', 2027)->value('importo'));
        $this->put(route('preventivo.update'), ['anno' => 2026, 'importi' => [$categoria->id => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, VocePreventivo::query()->where('anno', 2026)->count());
    }

    public function test_il_saldo_della_prima_nota_continua_nella_seconda_pagina(): void
    {
        foreach (range(1, 27) as $giorno) {
            Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_ENTRATA, 'importo' => 10, 'data' => sprintf('2026-01-%02d', $giorno)]);
        }
        $saldi = fn (int $pagina): array => array_map(fn (float $s): float => round($s, 2), array_values($this->get(route('prima-nota.index', ['page' => $pagina]))->assertOk()->viewData('saldi')));
        $prima = $saldi(1);
        $this->assertSame([25, 270.0, 30.0], [count($prima), $prima[0], $prima[24]]);
        $this->assertSame([20.0, 10.0], $saldi(2));
    }
}
