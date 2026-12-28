<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ContaCassa;
use App\Models\Conto;
use App\Models\Esercizio;
use App\Models\Giroconto;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Economia\SaldiConti;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Conti e casse: saldi, regola del metodo, giroconti fuori dai totali, conta
 * di cassa, assegnazione dei vecchi movimenti, sedi e isolamento.
 */
class ContiCasseTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function conto(string $nome, string $tipo, float $saldo = 0, array $dati = []): Conto
    {
        return Conto::query()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'tipo' => $tipo, 'saldo_iniziale' => $saldo, 'saldo_dal' => '2026-01-01']);
    }

    private function movimento(string $tipo, float $importo, ?string $metodo, string $data = '2026-06-15'): Movimento
    {
        $categoria = CategoriaMovimento::query()->firstOrCreate(['associazione_id' => $this->associazione->id, 'nome' => "Prova {$tipo}", 'tipo' => $tipo], ['voce_rendiconto' => $tipo === 'entrata' ? 'A.4' : 'A.2']);

        return Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => $data, 'categoria_id' => $categoria->id, 'descrizione' => 'Prova', 'metodo' => $metodo]);
    }

    public function test_il_metodo_sceglie_il_conto_e_il_saldo_torna(): void
    {
        $this->post(route('conti.store'), ['nome' => 'Cassa', 'tipo' => 'cassa', 'saldo_iniziale' => 100, 'saldo_dal' => '2026-01-01', 'metodi' => 'Contanti'])->assertSessionHasNoErrors();
        $cassa = Conto::query()->sole();
        $online = $this->conto('Stripe', 'online', 0, ['metodi' => 'stripe, paypal']);

        $this->movimento('entrata', 50.10, 'contanti');
        $this->movimento('uscita', 20, 'CONTANTI');
        $this->movimento('entrata', 9, 'contanti', '2025-12-31');
        $this->assertNull($this->movimento('entrata', 7, 'bonifico')->conto_id);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $this->associazione->id])->id, 'importo' => 25, 'data_pagamento' => '2026-03-01', 'metodo_pagamento' => null, 'gateway' => 'stripe']);
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);

        $saldi = app(SaldiConti::class);
        $this->assertSame(130.10, $saldi->al($cassa, '2026-12-31'));
        $this->assertSame(100.0, $saldi->al($cassa, '2026-01-01'));
        $this->assertNull($saldi->al($cassa, '2025-12-31'));
        $this->assertSame(25.0, $saldi->al($online, '2026-12-31'));
        $this->assertSame(['cassa' => 130.10, 'banca' => 25.0], $saldi->perRendiconto('2026-12-31'));
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('Dai conti: € 130,10');
        $this->get(route('conti.index'))->assertOk()->assertSee('130,10');

        // Scelta a mano, poi di nuovo secondo il metodo
        $dati = ['tipo' => 'entrata', 'importo' => 5, 'data' => '2027-02-01', 'categoria_id' => CategoriaMovimento::query()->where('nome', 'Prova entrata')->sole()->id, 'metodo' => 'contanti', 'descrizione' => 'Scelto'];
        $this->post(route('prima-nota.store'), $dati + ['conto_id' => $online->id])->assertSessionHasNoErrors();
        $scelto = Movimento::query()->where('descrizione', 'Scelto')->sole();
        $this->assertSame($online->id, $scelto->conto_id);
        $this->put(route('prima-nota.update', $scelto), $dati + ['conto_id' => ''])->assertSessionHasNoErrors();
        $this->assertSame($cassa->id, $scelto->fresh()->conto_id);
        $this->get(route('prima-nota.index', ['conto_id' => 'nessuno']))->assertOk()->assertDontSee('Scelto');
    }

    public function test_il_giroconto_sposta_il_denaro_senza_toccare_i_totali(): void
    {
        $cassa = $this->conto('Cassa', 'cassa', 500);
        $banca = $this->conto('Banca', 'banca', 1000);
        $this->movimento('entrata', 80, 'bonifico');
        $prima = (new RendicontoPerCassa(2026))->totali();

        $giro = fn (array $dati = []) => $this->post(route('conti.giroconti.store', $cassa), $dati + ['a_conto_id' => $banca->id, 'importo' => 300, 'data' => '2026-07-01', 'descrizione' => 'Versamento']);
        $giro()->assertSessionHasNoErrors();
        $giro(['a_conto_id' => $cassa->id])->assertSessionHasErrors('a_conto_id');
        $giro(['data' => '2025-07-01'])->assertSessionHasErrors('data');
        $giro(['data' => '01-07-2026'])->assertSessionHasErrors('data');

        $saldi = app(SaldiConti::class);
        $this->assertSame(200.0, $saldi->al($cassa, '2026-12-31'));
        $this->assertSame(1300.0, $saldi->al($banca, '2026-12-31'));
        $this->assertSame(500.0, $saldi->al($cassa, '2026-06-30'));
        $this->assertSame($prima, (new RendicontoPerCassa(2026))->totali());
        $this->assertSame(1, Movimento::query()->count());
        $estratto = $saldi->estratto($cassa, '2026-01-01', '2026-12-31');
        $this->assertSame([500.0, 200.0], [$estratto['iniziale'], $estratto['finale']]);
        $this->get(route('conti.show', [$cassa, 'anno' => 2026]))->assertOk()->assertSee('Giroconto verso Banca: Versamento');

        // Anno chiuso: né nuovi giroconti né eliminazioni
        Esercizio::query()->create(['associazione_id' => $this->associazione->id, 'dal' => '2026-01-01', 'al' => '2026-12-31', 'chiuso_il' => now(), 'chiuso_da' => $this->admin->id, 'rendiconto' => ['importi' => [], 'da_classificare' => ['numero' => 0, 'entrate' => 0, 'uscite' => 0]]]);
        $giro()->assertSessionHasErrors('data');
        $this->delete(route('conti.giroconti.destroy', Giroconto::query()->sole()))->assertSessionHasErrors('data');
        $this->assertSame(1, Giroconto::query()->count());
    }

    public function test_conta_di_cassa_e_assegnazione_dei_movimenti_gia_registrati(): void
    {
        $vecchio = $this->movimento('entrata', 40, 'contanti', '2025-05-01');
        $da = $this->movimento('entrata', 40, 'contanti');
        $bonifico = $this->movimento('entrata', 60, 'bonifico');
        $cassa = $this->conto('Cassa', 'cassa', 10);

        $this->get(route('conti.index'))->assertOk()->assertSee('Movimenti senza conto');
        $this->post(route('conti.assegna'), ['metodo' => 'contanti', 'conto_id' => $cassa->id])->assertSessionHasNoErrors();
        $this->assertSame([null, $cassa->id, null], [$vecchio->fresh()->conto_id, $da->fresh()->conto_id, $bonifico->fresh()->conto_id]);

        $this->post(route('conti.conte.store', $cassa), ['contato' => 50])->assertSessionHas('success');
        $this->post(route('conti.conte.store', $cassa), ['contato' => 45.5, 'nota' => 'Resto sbagliato'])->assertSessionHas('warning');
        $this->assertSame([0.0, -4.5], ContaCassa::query()->orderBy('contato', 'desc')->get()->map->differenza()->all());
        $this->delete(route('conti.destroy', $cassa))->assertSessionHas('error');
        $this->assertTrue($cassa->exists());
    }

    public function test_sedi_permessi_e_isolamento(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $generale = $this->conto('Banca', 'banca', 1000);
        $locale = $this->conto('Cassa sede', 'cassa', 50, ['sede_id' => $sede->id, 'metodi' => 'contanti']);
        $this->conto('Cassa centrale', 'cassa', 0, ['metodi' => 'contanti']);
        $this->assertSame($locale->id, Conto::perMetodo($this->associazione->id, 'contanti', $sede->id));
        $this->assertSame('Cassa centrale', Conto::query()->find(Conto::perMetodo($this->associazione->id, 'contanti', null))->nome);

        $tesoriere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $tesoriere->givePermissionTo(['economia.view', 'economia.create', 'economia.update']);
        $tesoriere->sedi()->attach($sede->id);
        $this->actingAs($tesoriere);
        $this->get(route('conti.index'))->assertOk()->assertSee('Cassa sede')->assertDontSee('Cassa centrale')->assertDontSee('Nuovo conto');
        $this->get(route('conti.show', $generale))->assertNotFound();
        // Il movimento di un'altra sede conta nel saldo, ma non si legge di che si tratta
        $altrove = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $this->movimento('uscita', 5, null)->forceFill(['sede_id' => $altrove->id, 'conto_id' => $locale->id, 'descrizione' => 'Riservato'])->save();
        $this->get(route('conti.show', [$locale, 'anno' => 2026]))->assertOk()->assertDontSee('Riservato')->assertSee('45,00')->assertSee('Movimento di un');
        // Senza economia.delete un giroconto non si elimina
        $altraCassa = $this->conto('Fondo', 'cassa', 0, ['sede_id' => $sede->id]);
        $this->post(route('conti.giroconti.store', $locale), ['a_conto_id' => $altraCassa->id, 'importo' => 10, 'data' => '2027-02-01'])->assertSessionHasNoErrors();
        $this->delete(route('conti.giroconti.destroy', Giroconto::query()->sole()))->assertForbidden();
        $this->post(route('conti.giroconti.store', $locale), ['a_conto_id' => $generale->id, 'importo' => 10, 'data' => '2027-02-01'])->assertNotFound();
        $this->post(route('conti.store'), ['nome' => 'X', 'tipo' => 'cassa', 'saldo_iniziale' => 0, 'saldo_dal' => '2026-01-01'])->assertForbidden();

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->get(route('conti.show', $generale))->assertNotFound();
        $this->post(route('conti.assegna'), ['metodo' => 'contanti', 'conto_id' => $generale->id])->assertNotFound();
        $this->assertNull(Conto::perMetodo($altra->id, 'contanti', null));
    }

    public function test_cambiare_metodo_cambia_conto_salvo_quello_scelto_a_mano(): void
    {
        $cassa = $this->conto('Cassa', 'cassa', 0, ['metodi' => 'contanti']);
        $banca = $this->conto('Banca', 'banca', 0, ['metodi' => 'bonifico']);
        $carta = $this->conto('Carta', 'carta');
        $movimento = $this->movimento('entrata', 5, 'contanti');
        $this->assertSame($cassa->id, $movimento->conto_id);
        $salva = fn (string $metodo, string $conto) => $this->put(route('prima-nota.update', $movimento), ['tipo' => 'entrata', 'importo' => 5, 'data' => '2026-06-15', 'categoria_id' => $movimento->categoria_id, 'metodo' => $metodo, 'conto_id' => $conto])->assertSessionHasNoErrors();

        // Il modulo rimanda il conto che aveva: vale quello del metodo nuovo
        $salva('bonifico', $cassa->id);
        $this->assertSame($banca->id, $movimento->fresh()->conto_id);
        $salva('contanti', $carta->id);
        $this->assertSame($carta->id, $movimento->fresh()->conto_id);
        $salva('bonifico', $carta->id);
        $this->assertSame($carta->id, $movimento->fresh()->conto_id);
    }

    public function test_un_movimento_automatico_cambia_solo_conto(): void
    {
        $online = $this->conto('Stripe', 'online', 0, ['metodi' => 'stripe']);
        $banca = $this->conto('Banca', 'banca');
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $this->associazione->id])->id, 'importo' => 25, 'data_pagamento' => '2026-03-01', 'metodo_pagamento' => null, 'gateway' => 'stripe']);
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
        $movimento = Movimento::query()->sole();
        $this->assertSame($online->id, $movimento->conto_id);

        $this->get(route('prima-nota.index'))->assertOk()->assertSee('data-cambia-conto', false);
        $this->put(route('prima-nota.conto', $movimento), ['conto_id' => $banca->id, 'importo' => 1])->assertSessionHas('success');
        $this->assertSame([$banca->id, '25.00'], [$movimento->fresh()->conto_id, $movimento->fresh()->importo]);
        $this->put(route('prima-nota.conto', $movimento), ['conto_id' => (string) Str::uuid()])->assertNotFound();
    }

    public function test_il_conto_generale_non_prende_i_movimenti_della_cassa_di_sede(): void
    {
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $senzaCassa = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rovigo']);
        $movimenti = [];
        foreach ([null, $sede->id, $senzaCassa->id] as $id) {
            $movimenti[] = $m = $this->movimento('entrata', 10, 'contanti');
            $m->update(['sede_id' => $id]);
        }
        $generale = $this->conto('Cassa', 'cassa');
        $diSede = $this->conto('Cassa Padova', 'cassa', 0, ['sede_id' => $sede->id]);

        $this->post(route('conti.assegna'), ['metodo' => 'contanti', 'conto_id' => $generale->id])->assertSessionHasNoErrors();
        $this->assertSame([$generale->id, null, $generale->id], array_map(fn (Movimento $m) => $m->fresh()->conto_id, $movimenti));
        $this->post(route('conti.assegna'), ['metodo' => 'contanti', 'conto_id' => $diSede->id])->assertSessionHasNoErrors();
        $this->assertSame($diSede->id, $movimenti[1]->fresh()->conto_id);
    }

    public function test_dice_quali_conti_mancano_dal_totale_del_rendiconto(): void
    {
        $this->conto('Banca', 'banca', 100);
        $this->conto('Banca nuova', 'banca', 50, ['saldo_dal' => '2027-01-15']);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('Dai conti: € 100,00 (senza Banca nuova');
    }

    public function test_dopo_un_errore_riapre_la_modifica_e_non_un_movimento_nuovo(): void
    {
        $movimento = $this->movimento('entrata', 5, 'contanti');
        $this->from(route('prima-nota.index'))->followingRedirects()
            ->put(route('prima-nota.update', $movimento), ['tipo' => 'entrata', 'importo' => '', 'data' => '2026-06-15', 'categoria_id' => $movimento->categoria_id, 'movimento' => $movimento->id])
            ->assertOk()->assertSee('modifica("', false)->assertSee('value="'.$movimento->id.'" id="movimentoId"', false);
    }

    public function test_un_conto_usato_non_si_elimina_qualunque_sia_il_motivo(): void
    {
        [$movimento, $conta, $da, $a, $vuoto] = array_map(fn (string $n): Conto => $this->conto($n, 'cassa', 100), ['Movimento', 'Conta', 'Da', 'A', 'Vuoto']);
        $this->movimento('entrata', 5, null)->forceFill(['conto_id' => $movimento->id])->save();
        $this->post(route('conti.conte.store', $conta), ['contato' => 100])->assertSessionHas('success');
        $this->post(route('conti.giroconti.store', $da), ['a_conto_id' => $a->id, 'importo' => 10, 'data' => '2026-06-15'])->assertSessionHasNoErrors();
        foreach ([$movimento, $conta, $da, $a] as $conto) {
            $this->delete(route('conti.destroy', $conto))->assertSessionHas('error', 'Il conto ha già dei movimenti: togli la spunta «Attivo» invece di eliminarlo.');
            $this->assertModelExists($conto);
        }
        session()->forget('error');
        $this->delete(route('conti.destroy', $vuoto))->assertRedirect(route('conti.index'))->assertSessionHas('success', 'Conto eliminato.');
        $this->assertModelMissing($vuoto);
    }
}
