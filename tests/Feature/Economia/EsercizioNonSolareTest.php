<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\Relazioni\StatisticheAnnualiService;
use App\Settings\EnteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Esercizio che non coincide con l'anno solare: date, esercizio ponte,
 * rendiconto, preventivo, statistiche e chiusura.
 */
class EsercizioNonSolareTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private CategoriaMovimento $categoria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->categoria = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'nome' => 'Incassi', 'voce_rendiconto' => 'A.1']);
        foreach (['2025-08-31' => 1, '2025-09-01' => 2, '2025-12-31' => 4, '2026-01-01' => 8, '2026-08-31' => 16, '2026-09-01' => 32] as $data => $importo) {
            $this->movimento($data, $importo);
        }
    }

    private function movimento(string $data, float $importo): Movimento
    {
        return Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'categoria_id' => $this->categoria->id, 'tipo' => 'entrata', 'importo' => $importo, 'data' => $data]);
    }

    private function periodo(int $mese, int $anno = 0): void
    {
        $this->post(route('esercizi.periodo'), ['mese_inizio' => $mese, 'dal_esercizio' => $anno])->assertSessionHasNoErrors();
    }

    private function entrate(int $anno): float
    {
        return (new RendicontoPerCassa($anno))->entrate($anno);
    }

    public function test_date_etichette_ed_esercizio_ponte(): void
    {
        $solare = CalendarioEsercizi::delTenant();
        $this->assertTrue($solare->solare());
        $this->assertSame([['2026-01-01', '2026-12-31'], '2026', 2026], [$solare->giorni(2026), $solare->etichetta(2026), $solare->corrente()]);

        $settembre = $solare->conCambio(0, 9);
        $this->assertSame([['2026-09-01', '2027-08-31'], '2026/27', 2027], [$settembre->giorni(2027), $settembre->etichetta(2027), $settembre->corrente()]);

        // Da gennaio a settembre: otto mesi di ponte
        $ponte = $solare->conCambio(2026, 9);
        $this->assertSame([['2025-01-01', '2025-12-31'], ['2026-01-01', '2026-08-31'], ['2026-09-01', '2027-08-31']], array_map($ponte->giorni(...), [2025, 2026, 2027]));
        // E ritorno: nessun giorno perso o doppio
        $ritorno = $ponte->conCambio(2028, 1);
        $this->assertSame([['2027-09-01', '2028-12-31'], ['2029-01-01', '2029-12-31']], array_map($ritorno->giorni(...), [2028, 2029]));
        $this->assertTrue($ponte->conCambio(2026, 1)->solare());
        // Febbraio bisestile
        $this->assertSame(['2027-03-01', '2028-02-29'], $solare->conCambio(0, 3)->giorni(2028));
    }

    public function test_rendiconto_report_preventivo_e_statistiche_seguono_l_esercizio(): void
    {
        $this->assertSame([56.0, 7.0], [$this->entrate(2026), $this->entrate(2025)]);

        $this->periodo(9);
        $this->assertSame([32.0, 30.0], [$this->entrate(2027), $this->entrate(2026)]);
        $this->assertSame([30.0, 1.0], array_map(fn (int $a) => app(StatisticheAnnualiService::class)->metriche($a)['entrate'], [2026, 2025]));
        $this->assertSame(['2025/26', 30.0], [($b = app(BilancioSocialeService::class)->calcola($this->associazione->fresh(), 2026))['etichetta'], $b['economia']['entrate']]);

        $this->get(route('report-economico.index'))->assertOk()->assertViewHas('totaleEntrate', 32.0);
        $this->get(route('preventivo.index'))->assertOk()->assertSee('Preventivo 2026/27')->assertViewHas('consuntivo', fn ($c) => $c->sum() === 32.0);
        $this->get(route('statistiche-annuali.index'))->assertOk()->assertSee('2026/27 a confronto con 2025/26');
        $this->get(route('rendiconto-cassa.index'))->assertOk()->assertSee('dal 01/09/2025 al 31/08/2026')->assertSee('Cassa al 31/08/2026');
        foreach (['rendiconto-cassa.pdf', 'statistiche-annuali.pdf', 'soglie.index', 'prima-nota.index', 'dashboard'] as $rotta) {
            $this->get(route($rotta))->assertOk();
        }
    }

    public function test_la_pagina_ripropone_il_periodo_gia_scelto(): void
    {
        $this->periodo(9, 2026);
        $this->get(route('rendiconto-cassa.index'))->assertOk()->assertSee('<option value="2026" selected>2026</option>', false)->assertSee('<option value="9" selected>', false);
        $this->get(route('bilancio-sociale.index'))->assertOk()->assertSee('max="2027" value="2026"', false);
    }

    public function test_chiusura_dell_esercizio_a_cavallo_di_due_anni(): void
    {
        $this->periodo(9);
        $this->post(route('esercizi.chiudi'), ['anno' => 2027])->assertSessionHasErrors('anno');
        $this->post(route('esercizi.chiudi'), ['anno' => 2026])->assertSessionHasNoErrors();
        $chiuso = Esercizio::query()->sole();
        $this->assertSame(['2025/26', '2025-09-01', '2026-08-31'], [$chiuso->etichetta(), $chiuso->dal->toDateString(), $chiuso->al->toDateString()]);

        // Agosto dello stesso anno solare è chiuso, settembre no
        $dati = ['tipo' => 'entrata', 'importo' => '5', 'categoria_id' => $this->categoria->id, 'descrizione' => 'Prova'];
        $this->post(route('prima-nota.store'), ['data' => '2026-08-31'] + $dati)->assertSessionHasErrors('data');
        $this->post(route('prima-nota.store'), ['data' => '2026-09-01'] + $dati)->assertSessionHasNoErrors();
        $this->categoria->update(['voce_rendiconto' => 'A.2']);
        $this->assertSame(30.0, (new RendicontoPerCassa(2026))->sezioni()['A']['entrate']['voci'][1]['importi'][0]);

        // Il periodo cambia solo dopo l'esercizio chiuso
        $this->post(route('esercizi.periodo'), ['mese_inizio' => 1, 'dal_esercizio' => 2026])->assertSessionHasErrors('dal_esercizio');
        $this->periodo(1, 2027);
        $this->assertSame(['2026-09-01', '2027-12-31'], CalendarioEsercizi::delTenant()->giorni(2027));
    }

    public function test_saldi_gia_scritti_permessi_e_altra_associazione(): void
    {
        RendicontoCassa::query()->create(['associazione_id' => $this->associazione->id, 'anno' => 2025, 'saldo_cassa' => 10]);
        $this->post(route('esercizi.periodo'), ['mese_inizio' => 9, 'dal_esercizio' => 0])->assertSessionHasErrors('dal_esercizio');
        $this->periodo(9, 2026);
        foreach ([['mese_inizio' => 13, 'dal_esercizio' => 0], ['mese_inizio' => 9, 'dal_esercizio' => 12]] as $sbagliati) {
            $this->post(route('esercizi.periodo'), $sbagliati)->assertSessionHasErrors();
        }

        $altra = Associazione::factory()->create();
        $this->assertTrue(CalendarioEsercizi::per($altra)->solare());
        // Cambiare il tipo di ente non tocca il periodo
        $this->associazione->fresh()->impostazioni(EnteSettings::class)->aggiorna(['tipo' => 'aps']);
        $this->assertFalse(CalendarioEsercizi::delTenant()->solare());

        $tesoriere = $this->creaUtenteSenzaPermessi();
        $tesoriere->assignRole('tesoriere');
        $this->actingAs($tesoriere)->post(route('esercizi.periodo'), ['mese_inizio' => 1, 'dal_esercizio' => 0])->assertForbidden();
    }
}
