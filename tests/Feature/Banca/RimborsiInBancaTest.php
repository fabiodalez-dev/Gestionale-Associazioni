<?php

namespace Tests\Feature\Banca;

use App\Models\Movimento;
use App\Models\RigaBanca;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Economia\RimborsiVolontari;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Uscite dell'estratto conto abbinate ai rimborsi dei volontari (#290). */
class RimborsiInBancaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->socio = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Alfa']);
    }

    private function rimborso(float $totale = 24.5, string $stato = RimborsoSpese::STATO_APPROVATO): RimborsoSpese
    {
        return RimborsoSpese::create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'descrizione' => 'Turno in mensa', 'stato' => $stato, 'totale' => $totale,
            'voci' => [['data' => OraItaliana::giorno()->subDays(9)->toDateString(), 'descrizione' => 'Treno', 'importo' => $totale, 'autocertificata' => false]],
        ]);
    }

    private function riga(string $descrizione, float $importo = -24.5): RigaBanca
    {
        return RigaBanca::create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno()->subDays(2), 'importo' => $importo, 'descrizione' => $descrizione, 'impronta' => fake()->sha256()]);
    }

    /** @return list<array{valore: string, etichetta: string, sicura: bool}> */
    private function proposte(RigaBanca $riga): array
    {
        return app(AbbinamentoBanca::class)->proposte(collect([$riga]))[$riga->id];
    }

    public function test_con_il_nome_e_sicura_e_abbinandola_il_rimborso_e_pagato(): void
    {
        $rimborso = $this->rimborso();
        $riga = $this->riga('Bonifico a ALFA ADA rimborso');
        $this->assertSame([['rimborso:'.$rimborso->id, true]], array_map(fn (array $p) => [$p['valore'], $p['sicura']], $this->proposte($riga)));
        $this->get(route('banca.index'))->assertOk()->assertSee('Rimborso a Ada Alfa: Turno in mensa (sicura)');

        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $rimborso->refresh();
        $this->assertSame([RimborsoSpese::STATO_PAGATO, OraItaliana::giorno()->subDays(2)->toDateString()], [$rimborso->stato, $rimborso->pagato_il->toDateString()]);
        $movimento = Movimento::query()->sole();
        $this->assertSame([$movimento->id, 'bonifico', Movimento::TIPO_USCITA], [$riga->refresh()->movimento_id, $movimento->metodo, $movimento->tipo]);
        $this->assertCount(1, $rimborso->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA));

        // Un'altra riga non lo paga di nuovo
        $altra = $this->riga('Bonifico a ALFA ADA');
        $this->assertSame([], $this->proposte($altra));
        $this->post(route('banca.abbina', $altra), ['proposta' => 'rimborso:'.$rimborso->id])->assertSessionHasErrors();
        $this->assertSame([RigaBanca::STATO_NUOVA, 1], [$altra->refresh()->stato, Movimento::query()->count()]);
    }

    public function test_senza_il_nome_decide_una_persona(): void
    {
        $rimborso = $this->rimborso();
        $this->rimborso(stato: RimborsoSpese::STATO_RICHIESTO);
        $this->rimborso(30);
        foreach (['Bonifico in uscita', 'Bonifico a ALFA MARIO'] as $descrizione) {
            $this->assertSame([['rimborso:'.$rimborso->id, false]], array_map(fn (array $p) => [$p['valore'], $p['sicura']], $this->proposte($this->riga($descrizione))));
        }
        // Un'entrata non paga un rimborso
        $entrata = $this->riga('Da ALFA ADA', 24.5);
        $this->assertSame([], $this->proposte($entrata));
        $this->post(route('banca.abbina', $entrata), ['proposta' => 'rimborso:'.$rimborso->id])->assertSessionHasErrors('riga');
        $this->post(route('banca.abbina', $this->riga('Altro importo', -20)), ['proposta' => 'rimborso:'.$rimborso->id])->assertSessionHasErrors('riga');
        $this->assertSame(RimborsoSpese::STATO_APPROVATO, $rimborso->refresh()->stato);
    }

    public function test_una_riga_di_prima_della_spesa_non_e_sicura(): void
    {
        $rimborso = $this->rimborso();
        $riga = $this->riga('Bonifico a ALFA ADA');
        $riga->update(['data' => OraItaliana::giorno()->subDays(10)]);
        [$proposta] = $this->proposte($riga);
        $this->assertSame(['rimborso:'.$rimborso->id, false], [$proposta['valore'], $proposta['sicura']]);
        $this->assertStringContainsString('spesa del '.OraItaliana::giorno()->subDays(9)->format('d/m/Y').', dopo questa riga', $proposta['etichetta']);
        $this->post(route('banca.abbina-sicure'));
        $this->assertSame(RimborsoSpese::STATO_APPROVATO, $rimborso->refresh()->stato);
        // Il giorno stesso della spesa sì
        $riga->update(['data' => OraItaliana::giorno()->subDays(9)]);
        $this->assertTrue($this->proposte($riga)[0]['sicura']);
    }

    public function test_un_volontario_nel_cestino_si_riconosce(): void
    {
        $this->rimborso();
        $this->socio->delete();
        [$proposta] = $this->proposte($this->riga('Bonifico a ALFA ADA'));
        $this->assertSame(['Rimborso a Ada Alfa: Turno in mensa', true], [$proposta['etichetta'], $proposta['sicura']]);
    }

    public function test_se_e_gia_in_prima_nota_il_rimborso_non_e_sicuro(): void
    {
        $rimborso = $this->rimborso();
        Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_USCITA, 'importo' => 24.5, 'data' => OraItaliana::giorno()->subDays(2), 'descrizione' => 'Rimborso treno', 'metodo' => 'bonifico']);
        $proposte = collect($this->proposte($this->riga('Bonifico a ALFA ADA')));
        $this->assertCount(2, $proposte);
        $this->assertFalse($proposte->firstWhere('valore', 'rimborso:'.$rimborso->id)['sicura']);
    }

    public function test_un_rimborso_gia_pagato_si_abbina_al_suo_movimento(): void
    {
        $rimborso = $this->rimborso();
        app(RimborsiVolontari::class)->paga($rimborso, OraItaliana::giorno()->subDays(2)->toDateString(), 'bonifico', $this->admin->id);
        $movimento = Movimento::query()->sole();
        $sicura = fn (string $descrizione) => array_map(fn (array $p) => [$p['valore'], $p['sicura']], $this->proposte($this->riga($descrizione)));
        // Conta il nome del volontario, non la descrizione della richiesta
        $this->assertSame([['movimento:'.$movimento->id, true]], $sicura('Bonifico a ALFA ADA'));
        $this->assertSame([['movimento:'.$movimento->id, false]], $sicura('Bonifico a BETA UGO'));
    }

    public function test_senza_permesso_non_si_paga(): void
    {
        $rimborso = $this->rimborso();
        $riga = $this->riga('Bonifico a ALFA ADA');
        $this->actingAs($this->creaUtenteSenzaPermessi())->post(route('banca.abbina', $riga), ['proposta' => 'rimborso:'.$rimborso->id])->assertForbidden();
        $this->assertSame([], $this->proposte($riga));
        $this->assertSame(RimborsoSpese::STATO_APPROVATO, $rimborso->refresh()->stato);
    }
}
