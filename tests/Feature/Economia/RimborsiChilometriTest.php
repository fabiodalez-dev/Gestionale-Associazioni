<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Settings\RimborsiVolontariSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Rimborso dei chilometri ai volontari (#287). */
class RimborsiChilometriTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->travelTo('2026-12-22 10:00:00');
        $this->configuraTenant();
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function attiva(float $tariffa = 0.3567): void
    {
        $this->associazione->impostazioni(RimborsiVolontariSettings::class)->aggiorna(['delibera_km' => 'CD 10/01/2026 n. 2', 'tariffa_km' => $tariffa]);
    }

    private function scelte(): RimborsiVolontariSettings
    {
        return Associazione::query()->findOrFail($this->associazione->id)->impostazioni(RimborsiVolontariSettings::class);
    }

    /** @return array<string, mixed> */
    private function viaggio(float $km, bool $auto = false, array $altro = []): array
    {
        return $altro + ['data' => '2026-12-10', 'descrizione' => 'Sede - mensa, consegna pacchi', 'km' => $km, 'veicolo' => 'Fiat Panda', 'autocertificata' => $auto ? '1' : '0'];
    }

    /** @param  list<array<string, mixed>>  $viaggi */
    private function chiedi(array $viaggi, bool $file = true, array $altro = []): TestResponse
    {
        return $this->actingAs($this->socio, 'socio')->post(route('area-soci.rimborsi.store'), $altro + ['descrizione' => 'Consegne', 'viaggi' => $viaggi, 'dichiaro' => 1]
            + ($file ? ['file' => [UploadedFile::fake()->create('foglio.pdf', 10, 'application/pdf')]] : []));
    }

    public function test_delibera_e_tariffa_vanno_scritte_insieme(): void
    {
        $this->assertFalse($this->scelte()->chilometriAttivi());
        $salva = fn (mixed $delibera, mixed $tariffa) => $this->put(route('rimborsi.chilometri'), ['delibera_km' => $delibera, 'tariffa_km' => $tariffa]);
        $salva('CD 2', '')->assertSessionHasErrors('tariffa_km');
        $salva('', '0.35')->assertSessionHasErrors('delibera_km');
        $salva('CD 2', '2.5')->assertSessionHasErrors('tariffa_km');
        $salva('CD 2', '0.3567')->assertSessionHasNoErrors();
        $this->assertSame([true, 0.3567], [$this->scelte()->chilometriAttivi(), $this->scelte()->tariffa_km]);
        $this->get(route('rimborsi.index'))->assertOk()->assertSee('attivo, 0,3567 € al km');
        $salva('', '')->assertSessionHasNoErrors();
        $this->assertFalse($this->scelte()->chilometriAttivi());

        $this->actingAs($this->creaUtenteSenzaPermessi())->put(route('rimborsi.chilometri'), [])->assertForbidden();
    }

    public function test_spenti_non_si_possono_chiedere(): void
    {
        $this->chiedi([$this->viaggio(42)])->assertSessionHasErrors('viaggi');
        $this->get(route('area-soci.rimborsi'))->assertOk()->assertDontSee('con il proprio mezzo');
        $this->assertSame(0, RimborsoSpese::query()->count());
    }

    public function test_l_importo_lo_calcola_il_server_e_la_tariffa_resta_nella_riga(): void
    {
        $this->attiva();
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.rimborsi'))->assertOk()->assertSee('con il proprio mezzo');
        // Importo e tariffa mandati dal browser non contano
        $this->chiedi([$this->viaggio(42.5, false, ['importo' => 999, 'tariffa_km' => 2])], altro: ['voci' => [['data' => '2026-12-10', 'descrizione' => 'Casello', 'importo' => 3.2]]])->assertSessionHasNoErrors();
        $rimborso = RimborsoSpese::query()->sole();
        $this->assertSame('18.36', $rimborso->totale);
        $riga = $rimborso->voci[1];
        $this->assertEquals([15.16, 42.5, 0.3567, 'Fiat Panda', 'CD 10/01/2026 n. 2', false], [$riga['importo'], $riga['km'], $riga['tariffa_km'], $riga['veicolo'], $riga['delibera'], $riga['autocertificata']]);
        $this->assertSame('42,5 km × 0,3567 €/km, Fiat Panda', RimborsoSpese::conto($riga));
        $this->assertNull(RimborsoSpese::conto($rimborso->voci[0]));

        $this->attiva(0.5);
        $this->assertSame('18.36', $rimborso->fresh()->totale);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee('42,5 km × 0,3567 €/km, Fiat Panda');
        $this->get(route('rimborsi.distinta', $rimborso))->assertOk();
    }

    public function test_il_mezzo_centesimo_si_arrotonda_in_su(): void
    {
        foreach ([[25.5, 0.35, '8.93'], [122.0, 0.4125, '50.33'], [10.0, 0.35, '3.50']] as [$km, $tariffa, $atteso]) {
            $this->attiva($tariffa);
            $this->chiedi([$this->viaggio($km)])->assertSessionHasNoErrors();
            $this->assertSame($atteso, RimborsoSpese::query()->sole()->totale, "$km × $tariffa");
            RimborsoSpese::query()->delete();
        }
    }

    public function test_con_un_documento_non_consuma_i_limiti_senza_si(): void
    {
        $this->attiva(0.5);
        $this->chiedi([$this->viaggio(400)])->assertSessionHasNoErrors();
        $this->chiedi([$this->viaggio(10)], file: false)->assertSessionHasErrors('file');
        $this->chiedi([$this->viaggio(21, true)], file: false)->assertSessionHasErrors('voci');
        $this->chiedi([$this->viaggio(18, true)], file: false)->assertSessionHasNoErrors();
        // 9 euro già autocertificati in quel giorno
        $this->chiedi([], file: false, altro: ['voci' => [['data' => '2026-12-10', 'descrizione' => 'Bus', 'importo' => 2, 'autocertificata' => 1]]])->assertSessionHasErrors('voci');
    }

    public function test_righe_sbagliate(): void
    {
        $this->attiva(0.01);
        $this->chiedi([])->assertSessionHasErrors('voci');
        $this->chiedi([$this->viaggio(0)])->assertSessionHasErrors('viaggi.0.km');
        $this->chiedi([$this->viaggio(10, false, ['descrizione' => ''])])->assertSessionHasErrors('viaggi.0.descrizione');
        $this->chiedi([$this->viaggio(10, false, ['data' => '2026-12-23'])])->assertSessionHasErrors('viaggi.0.data');
        $this->chiedi([$this->viaggio(0.1)])->assertSessionHasErrors('voci');
        $this->assertSame(0, RimborsoSpese::query()->count());
    }

    public function test_anche_dalla_segreteria(): void
    {
        $this->attiva(0.5);
        $this->get(route('rimborsi.create'))->assertOk()->assertSee('con il proprio mezzo')->assertSee('autocertificata sul modulo firmato');
        $pdf = fn (string $nome) => UploadedFile::fake()->create($nome, 10, 'application/pdf');
        $this->post(route('rimborsi.store'), ['socio_id' => $this->socio->id, 'descrizione' => 'Consegne', 'viaggi' => [$this->viaggio(20)], 'modulo' => $pdf('modulo.pdf'), 'file' => [$pdf('foglio.pdf')]])->assertSessionHasNoErrors();
        $this->assertSame('10.00', RimborsoSpese::query()->sole()->totale);
    }

    public function test_tariffa_e_delibera_ai_limiti(): void
    {
        $salva = fn (mixed $delibera, mixed $tariffa) => $this->put(route('rimborsi.chilometri'), ['delibera_km' => $delibera, 'tariffa_km' => $tariffa]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $salva('CD 2', 0)->assertSessionHasErrors('tariffa_km');
        $salva('CD 2', '0.35671')->assertSessionHasErrors('tariffa_km');
        $salva(str_repeat('a', 201), 1)->assertSessionHasErrors('delibera_km');
        $salva(str_repeat('à', 200), RimborsiVolontariSettings::TARIFFA_MASSIMA)->assertSessionHasNoErrors()->assertSessionHas('success', 'Rimborsi a chilometri attivi.');
        $this->assertSame([str_repeat('à', 200), 2.0], [$this->scelte()->delibera_km, $this->scelte()->tariffa_km]);
        $salva('', '')->assertSessionHas('success', 'Rimborsi a chilometri spenti.');

        // Una sola delle due, scritta altrove, non basta
        foreach ([['  ', 0.5], ['CD 2', null], ['CD 2', 0], ['CD 2', 2.0001]] as [$delibera, $tariffa]) {
            $this->scelte()->aggiorna(['delibera_km' => $delibera, 'tariffa_km' => $tariffa]);
            $this->assertFalse($this->scelte()->chilometriAttivi(), json_encode([$delibera, $tariffa]));
        }
    }

    public function test_il_conto_si_legge_senza_zeri_di_troppo(): void
    {
        $this->assertSame('100 km × 1 €/km', RimborsoSpese::conto(['km' => 100, 'tariffa_km' => 1]));
        $this->assertSame('0,5 km × 0,3 €/km, Bici', RimborsoSpese::conto(['km' => 0.5, 'tariffa_km' => 0.3, 'veicolo' => 'Bici']));
        $this->assertSame('10 km × 0,4125 €/km', RimborsoSpese::conto(['km' => 10, 'tariffa_km' => 0.4125, 'veicolo' => '']));
        $this->assertNull(RimborsoSpese::conto(['km' => 10]));
    }
}
