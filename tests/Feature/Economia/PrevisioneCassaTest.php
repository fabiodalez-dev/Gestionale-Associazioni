<?php

namespace Tests\Feature\Economia;

use App\Exports\Economia\PrevisioneCassaExport;
use App\Models\Associazione;
use App\Models\Bando;
use App\Models\CategoriaMovimento;
use App\Models\CompensoIstruttore;
use App\Models\Conto;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\Evento;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Giroconto;
use App\Models\Istruttore;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\Prenotazione;
use App\Models\Progetto;
use App\Models\PropostaMovimento;
use App\Models\Quota;
use App\Models\RimborsoSpese;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\Economia\MovimentiRicorrenti;
use App\Services\Economia\PrevisioneCassa;
use App\Settings\EnteSettings;
use App\Settings\PrevisioneCassaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/**
 * Previsione di cassa: dati con risultato noto, nessuna voce due volte,
 * scadute a parte, soglia, nomi riservati, permessi e isolamento.
 */
class PrevisioneCassaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Conto $banca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 09:00:00');
        $this->configuraTenant();
        $this->entra();
        $this->banca = $this->conto('Banca', 1000);
    }

    private function entra(?Utente $utente = null): void
    {
        $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        session(['associazione_id' => $this->associazione->id]);
    }

    private function conto(string $nome, float $saldo): Conto
    {
        return Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'tipo' => 'banca', 'saldo_iniziale' => $saldo, 'saldo_dal' => '2027-01-01']);
    }

    /** @param array<string, mixed> $dati */
    private function movimento(array $dati): Movimento
    {
        return Movimento::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'conto_id' => $this->banca->id, 'tipo' => 'entrata', 'categoria_id' => null]);
    }

    /** @param array<string, mixed> $dati */
    private function ricorrente(array $dati = []): MovimentoRicorrente
    {
        return MovimentoRicorrente::query()->create($dati + ['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'descrizione' => 'Affitto', 'importo' => 200, 'metodo' => 'bonifico', 'conto_id' => $this->banca->id, 'ogni_mesi' => 1, 'giorno' => 5, 'prossima' => '2027-04-05']);
    }

    /** @param list<string> $riservate */
    private function calcola(int $mesi = 3, array $riservate = []): array
    {
        return app(PrevisioneCassa::class)->calcola($mesi, $riservate);
    }

    /** @return list<array{int, int, int}> entrate, uscite e saldo di ogni mese */
    private function mesi(int $mesi = 3): array
    {
        return array_map(fn (array $m) => [$m['entrate'], $m['uscite'], $m['saldo']], $this->calcola($mesi)['mesi']);
    }

    public function test_dati_con_risultato_noto(): void
    {
        $socio = $this->creaSocio();
        $this->movimento(['importo' => 500, 'data' => '2027-03-10']);
        $this->movimento(['importo' => 50, 'data' => '2027-04-20', 'tipo' => 'uscita']);
        $this->creaQuota($socio, ['importo' => 30, 'data_scadenza' => '2027-04-30']);
        $this->creaQuota($socio, ['importo' => 40.10, 'data_scadenza' => '2027-05-31', 'categoria' => 'corso', 'tipo' => 'Yoga, rata 2']);
        $this->creaQuota($socio, ['importo' => 99, 'data_scadenza' => '2027-07-01']);
        FatturaRicevuta::query()->create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia', 'numero' => '12', 'data' => '2027-03-01', 'totale' => 122, 'ritenuta' => 20, 'scadenza' => '2027-03-31']);
        RimborsoSpese::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'descrizione' => 'Treno', 'voci' => [], 'totale' => 18, 'stato' => RimborsoSpese::STATO_APPROVATO]);
        $this->ricorrente();

        $esito = $this->calcola();
        $this->assertSame(150000, $esito['saldo']);
        $this->assertSame([
            [0, 12000, 138000],
            [3000, 25000, 116000],
            [4010, 20000, 100010],
            [0, 20000, 80010],
        ], $this->mesi());
        // Nel mese il saldo tocca un punto più basso di quello finale
        $this->assertSame(113000, $esito['mesi'][1]['minimo']);
        $this->assertCount(7, $this->mesi(6));

        $this->get(route('previsione-cassa.index', ['mesi' => 3]))->assertOk()
            ->assertSee('€ 1.500,00')->assertSee('€ 1.160,00')->assertSee('Quota 2027 di '.$socio->nome_completo)->assertSee('Fattura 12 di Tipografia');
        $this->get(route('previsione-cassa.export', ['mesi' => 3]))->assertOk()->assertDownload();
        $righe = (new PrevisioneCassaExport($esito))->array();
        $this->assertSame(800.10, end($righe)[7]);
    }

    public function test_niente_conta_due_volte(): void
    {
        $socio = $this->creaSocio();
        // Pagate: stanno nel saldo e basta
        $this->creaQuota($socio, ['importo' => 30, 'data_scadenza' => '2027-04-30', 'data_pagamento' => '2027-03-01', 'stato' => 'pagata']);
        FatturaRicevuta::query()->create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia', 'numero' => '1', 'data' => '2027-03-01', 'totale' => 100, 'scadenza' => '2027-04-30', 'pagata_il' => '2027-03-05']);
        // Il ricorrente già proposto e confermato è un movimento, le date dopo restano attese
        $affitto = $this->ricorrente(['prossima' => '2027-03-05']);
        app(MovimentiRicorrenti::class)->prepara();
        $proposta = PropostaMovimento::query()->sole();
        $this->assertSame(1, count($this->calcola()['scadute']));
        app(MovimentiRicorrenti::class)->registra($proposta, '2027-03-05', null, null);
        $this->assertSame([[0, 0, 80000], [0, 20000, 60000], [0, 20000, 40000], [0, 20000, 20000]], $this->mesi());
        $this->assertSame([], $this->calcola()['scadute']);
        $affitto->delete();

        // Bando con incassi parziali: resta la differenza, anche con un ricorrente sullo stesso progetto
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Quartiere', 'ente' => 'Comune', 'stato' => 'vinto', 'importo_assegnato' => 1000, 'progetto_id' => $progetto->id, 'rendiconto_entro' => '2027-05-15']);
        $this->movimento(['importo' => 400, 'data' => '2027-02-01', 'progetto_id' => $progetto->id]);
        $this->ricorrente(['tipo' => 'entrata', 'descrizione' => 'Rata del contributo', 'importo' => 100, 'progetto_id' => $progetto->id, 'fino_al' => '2027-05-31']);
        $this->assertSame([0, 10000, 50000, 0], array_column($this->mesi(), 0));
    }

    public function test_giroconti_ed_esercizi_della_quota_non_falsano_il_totale(): void
    {
        $cassa = $this->conto('Cassa', 0);
        Giroconto::query()->create(['associazione_id' => $this->associazione->id, 'da_conto_id' => $this->banca->id, 'a_conto_id' => $cassa->id, 'data' => '2027-03-01', 'importo' => 300]);
        $giro = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'voce_rendiconto' => 'NO', 'tipo' => 'uscita']);
        $this->ricorrente(['categoria_id' => $giro->id]);
        $this->movimento(['importo' => 70, 'data' => '2027-04-01', 'tipo' => 'uscita', 'categoria_id' => $giro->id]);

        $this->assertSame([[0, 0, 100000], [0, 0, 100000], [0, 0, 100000], [0, 0, 100000]], $this->mesi());
    }

    public function test_quote_pesate_con_l_esercizio_prima_anche_non_solare(): void
    {
        // Esercizio da settembre ad agosto: a marzo 2027 il precedente finisce il 31 agosto 2026
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['esercizio_cambi' => [['anno' => 2020, 'mese' => 9]]]);
        $socio = $this->creaSocio();
        $this->creaQuota($socio, ['anno' => 2025, 'importo' => 75, 'data_scadenza' => '2025-09-30', 'data_pagamento' => '2025-10-01', 'stato' => 'pagata']);
        $this->creaQuota($this->creaSocio(), ['anno' => 2026, 'importo' => 25, 'data_scadenza' => '2026-08-31']);
        // Dell'esercizio in corso: non entra nella percentuale
        $this->creaQuota($this->creaSocio(), ['anno' => 2026, 'importo' => 500, 'data_scadenza' => '2026-09-30', 'data_pagamento' => '2026-09-30', 'stato' => 'pagata']);
        $this->creaQuota($socio, ['anno' => 2027, 'importo' => 10.01, 'data_scadenza' => '2027-04-30']);
        $this->creaQuota($socio, ['anno' => 2027, 'importo' => 20, 'data_scadenza' => '2027-04-30', 'categoria' => 'corso', 'tipo' => 'Yoga']);

        $esito = $this->calcola();
        $this->assertSame(['associative' => 75, 'altre' => null], $esito['percentuali']);
        $this->assertSame(751 + 2000, $esito['mesi'][1]['entrate']);
        $this->get(route('previsione-cassa.index'))->assertOk()->assertSee('contano per il 75%', false);
    }

    public function test_chi_ha_pagato_in_anticipo_non_gonfia_le_quote_attese(): void
    {
        foreach ([75, 25] as $i => $importo) {
            $this->creaQuota($this->creaSocio(), ['anno' => 2026, 'importo' => $importo, 'data_scadenza' => '2026-04-30'] + ($i === 0 ? ['data_pagamento' => '2026-04-01', 'stato' => 'pagata'] : []));
        }
        $quote = array_map(fn (): Quota => $this->creaQuota($this->creaSocio(), ['importo' => 100, 'data_scadenza' => '2027-04-30']), range(1, 4));
        $aprile = fn (): int => $this->calcola()['mesi'][1]['entrate'];
        $this->assertSame(30000, $aprile());

        // Si aspettano 300 euro in tutto: ogni quota pagata prima ne toglie 100
        foreach ([20000, 10000, 0, 0] as $i => $attese) {
            $quote[$i]->update(['data_pagamento' => '2027-03-05', 'stato' => 'pagata']);
            $this->assertEqualsWithDelta($attese, $aprile(), 2);
        }
    }

    public function test_il_contributo_di_un_bando_non_cambia_con_il_periodo_e_lo_zero_si_legge(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Quartiere', 'ente' => 'Comune', 'stato' => 'vinto', 'importo_assegnato' => 1000, 'progetto_id' => $progetto->id, 'rendiconto_entro' => '2027-05-15']);
        $this->ricorrente(['tipo' => 'entrata', 'importo' => 100, 'progetto_id' => $progetto->id, 'fino_al' => '2027-12-31']);
        foreach (PrevisioneCassa::PERIODI as $mesi) {
            // Due rate entro il 15 maggio: ne restano 800, più quella di maggio
            $this->assertSame(90000, $this->calcola($mesi)['mesi'][2]['entrate'], (string) $mesi);
        }

        $foglio = Excel::raw(new PrevisioneCassaExport($this->calcola()), \Maatwebsite\Excel\Excel::CSV);
        $this->assertStringContainsString('"0","0"', $foglio);
    }

    public function test_scadute_e_senza_data_restano_fuori_dai_mesi(): void
    {
        $this->creaQuota($this->creaSocio(['cognome' => 'Ritardi']), ['importo' => 45, 'data_scadenza' => '2027-03-09']);
        // Chi non è più socio non si aspetta
        $this->creaQuota($this->creaSocio(['stato' => 'Radiato']), ['importo' => 60, 'data_scadenza' => '2027-04-30']);
        FatturaRicevuta::query()->create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Idraulico', 'numero' => '7', 'data' => '2027-03-01', 'totale' => 80]);
        Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Senza progetto', 'ente' => 'Regione', 'stato' => 'vinto', 'importo_assegnato' => 1000, 'rendiconto_entro' => '2027-05-15']);

        $esito = $this->calcola();
        $this->assertSame(array_fill(0, 4, [0, 0, 100000]), $this->mesi());
        $this->assertSame([4500], array_column($esito['scadute'], 'pieno'));
        $this->assertEqualsCanonicalizing([-8000, 100000], array_column($esito['senza_data'], 'pieno'));
        $this->get(route('previsione-cassa.index'))->assertOk()->assertSee('Scadute e non ancora saldate')->assertSee('Da incassare € 45,00')->assertSee('Senza una data');
    }

    public function test_eventi_fatture_emesse_donazioni_e_compensi(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        foreach ([Prenotazione::STATO_ACCONTO_PAGATO => 70, Prenotazione::STATO_ANNULLATA => 33] as $stato => $importo) {
            Prenotazione::factory()->create(['evento_id' => $evento->id, 'stato' => $stato, 'importo_totale' => 100])
                ->pagamenti()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'saldo', 'importo' => $importo, 'entro' => '2027-04-10']);
        }
        $fattura = FatturaEmessa::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2027-03-01', 'righe' => [], 'aliquota_iva' => 0, 'cliente' => ['nome' => 'Comune']]);
        $fattura->forceFill(['stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2027, 'numero' => 1, 'imponibile' => 250, 'imposta' => 0, 'totale' => 250, 'scadenza' => '2027-05-20'])->saveQuietly();
        $dona = DonazioneRicorrente::query()->create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ida', 'donatore_email' => 'ida@example.org', 'importo' => 10, 'stato' => DonazioneRicorrente::STATO_ATTIVA]);
        $dona->forceFill(['created_at' => '2027-01-12 10:00:00'])->saveQuietly();
        // L'addebito di marzo è arrivato un paio di giorni prima
        Donazione::factory()->create(['associazione_id' => $this->associazione->id, 'ricorrenza_id' => $dona->id, 'importo' => 10, 'pagata_at' => '2027-03-10 08:00:00']);
        $istruttore = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri']);
        CompensoIstruttore::query()->create(['associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttore->id, 'periodo_dal' => '2027-02-01', 'periodo_al' => '2027-02-28', 'ore_totali' => 1, 'importo_ore' => 120, 'importo_totale' => 120]);

        $saldo = $this->calcola()['saldo'];
        $this->assertSame([
            [0, 12000, $saldo - 12000],
            [8000, 0, $saldo - 4000],
            [26000, 0, $saldo + 22000],
            [1000, 0, $saldo + 23000],
        ], $this->mesi());
    }

    public function test_soglia_e_mese_segnalato(): void
    {
        $this->ricorrente(['importo' => 300]);
        $pagina = route('previsione-cassa.index', ['mesi' => 3]);
        $this->get($pagina)->assertOk()->assertDontSee('Il saldo previsto scende sotto');

        $this->put(route('previsione-cassa.soglia'), ['soglia' => '-1'])->assertSessionHasErrors('soglia');
        $this->put(route('previsione-cassa.soglia'), ['soglia' => '500', 'mesi' => 3])->assertRedirect($pagina);
        $this->assertSame(500.0, $this->associazione->fresh()->impostazioni(PrevisioneCassaSettings::class)->soglia);
        $this->get($pagina)->assertSee('Il saldo previsto scende sotto € 500,00 a maggio 2027 e giugno 2027.');
    }

    public function test_senza_conti_la_pagina_spiega_cosa_manca(): void
    {
        $this->banca->update(['attivo' => false]);
        $this->get(route('previsione-cassa.index'))->assertOk()->assertSee('serve almeno un conto attivo')->assertDontSee('Punto più basso');

        // Con un conto, i movimenti che non ne hanno uno si dichiarano
        $this->banca->update(['attivo' => true]);
        $this->movimento(['importo' => 5, 'data' => '2027-02-01', 'conto_id' => null]);
        $this->get(route('previsione-cassa.index'))->assertSee('Un movimento è senza conto');
    }

    public function test_nomi_solo_a_chi_vede_le_quote(): void
    {
        $this->creaQuota($this->creaSocio(['cognome' => 'Segretissimi']), ['importo' => 30, 'data_scadenza' => '2027-04-30']);
        $this->creaQuota($this->creaSocio(['cognome' => 'Riservati']), ['importo' => 20, 'data_scadenza' => '2027-04-30']);
        $cassiere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $cassiere->givePermissionTo('economia.view');
        $this->entra($cassiere);

        $this->get(route('previsione-cassa.index'))->assertOk()->assertSee('(2 voci)')->assertSee('€ 50,00')
            ->assertDontSee('Segretissimi')->assertDontSee('Riservati')->assertDontSee('name="soglia"', false);
        $this->assertStringNotContainsString('Riservati', json_encode($this->calcola(3, PrevisioneCassa::CON_NOMI), JSON_THROW_ON_ERROR));
        $this->put(route('previsione-cassa.soglia'), ['soglia' => '10'])->assertForbidden();
    }

    public function test_permessi_sede_e_isolamento(): void
    {
        $altra = Associazione::factory()->create();
        MovimentoRicorrente::query()->create(['associazione_id' => $altra->id, 'tipo' => 'uscita', 'descrizione' => 'Affitto altrui', 'importo' => 900, 'metodo' => 'bonifico', 'ogni_mesi' => 1, 'giorno' => 5, 'prossima' => '2027-04-05']);
        Conto::query()->create(['associazione_id' => $altra->id, 'nome' => 'Conto altrui', 'tipo' => 'banca', 'saldo_iniziale' => 9000, 'saldo_dal' => '2027-01-01']);
        $this->get(route('previsione-cassa.index'))->assertOk()->assertDontSee('altrui')->assertSee('€ 1.000,00');

        $this->entra($this->creaUtenteSenzaPermessi());
        $this->get(route('previsione-cassa.index'))->assertForbidden();
        $this->get(route('previsione-cassa.export'))->assertForbidden();

        // I conti sono di tutta l'associazione: chi è limitato a una sede non la vede
        $diSede = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $diSede->syncRoles(['responsabile_sede']);
        $diSede->assegnaSedi([Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id]);
        $this->entra($diSede);
        $this->get(route('previsione-cassa.index'))->assertForbidden();
    }
}
