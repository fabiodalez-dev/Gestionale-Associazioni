<?php

namespace Tests\Feature\Progetti;

use App\Models\Associazione;
use App\Models\IndicatoreProgetto;
use App\Models\Progetto;
use App\Models\RilevazioneIndicatore;
use App\Services\Relazioni\BilancioSocialeService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Risultati misurabili dei progetti: scheda, PDF, bilancio sociale e Trasparenza (#423). */
class IndicatoriProgettoTest extends TestCase
{
    use ConfiguraTenantProgetti;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->associazione->update(['slug' => 'faro', 'frontend_pubblico_attivo' => true]);
    }

    /** @param array<string, mixed> $dati */
    private function progetto(array $dati = []): Progetto
    {
        return Progetto::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Fiume pulito', 'stato' => Progetto::STATO_ATTIVO]);
    }

    /**
     * @param  array<string, mixed>  $dati
     * @param  array<string, string>  $valori  quanto, per data
     */
    private function indicatore(Progetto $progetto, array $dati = [], array $valori = []): IndicatoreProgetto
    {
        $indicatore = IndicatoreProgetto::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $progetto->associazione_id, 'progetto_id' => $progetto->id, 'nome' => 'Rifiuti raccolti', 'unita' => 'kg', 'pubblico' => true,
        ]);
        foreach ($valori as $data => $valore) {
            RilevazioneIndicatore::query()->withoutGlobalScopes()->create([
                'associazione_id' => $progetto->associazione_id, 'indicatore_id' => $indicatore->id, 'data' => $data, 'valore' => $valore, 'nota' => 'pesati da Ada Neri',
            ]);
        }

        return $indicatore;
    }

    public function test_si_aggiunge_un_risultato_e_i_valori_si_sommano(): void
    {
        $progetto = $this->progetto();
        $this->actingAs($this->admin)->post(route('progetti.indicatori.store', $progetto), ['nome' => 'Sentieri puliti', 'unita' => 'km', 'valore_previsto' => '12,5'])
            ->assertSessionHasNoErrors()->assertRedirect(route('progetti.show', $progetto).'#risultati');
        $indicatore = IndicatoreProgetto::query()->withoutGlobalScopes()->sole();
        $this->assertSame('12.50', $indicatore->valore_previsto);
        $this->assertFalse($indicatore->pubblico);

        foreach (['2,5', '2.5'] as $valore) {
            $this->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['data' => OraItaliana::giorno()->subDay()->toDateString(), 'valore' => $valore, 'nota' => 'pesati da Ada Neri'])->assertSessionHasNoErrors();
        }
        $this->assertSame(5.0, $indicatore->fresh()->raggiunto());
        $this->assertSame(40, $indicatore->fresh()->percentuale());
        $this->get(route('progetti.show', $progetto))->assertOk()->assertSee('Sentieri puliti')->assertSee('5 di 12,5 km')->assertSee('(40%)');
        // La nota è testo libero: nel registro attività non entra
        $this->assertStringNotContainsString('pesati da', Activity::query()->get()->toJson());
        $this->get(route('registro-modifiche.index'))->assertOk()->assertSee('Valore di un risultato')->assertSee('Sentieri puliti');

        $this->put(route('progetti.indicatori.update', [$progetto, $indicatore]), ['nome' => 'Sentieri', 'unita' => 'km', 'valore_previsto' => '', 'pubblico' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($indicatore->fresh()->percentuale());
        $this->assertTrue($indicatore->fresh()->pubblico);

        $this->delete(route('progetti.rilevazioni.destroy', [$progetto, $indicatore, $indicatore->rilevazioni()->firstOrFail()]))->assertSessionHasNoErrors();
        $this->assertSame(2.5, $indicatore->fresh()->raggiunto());
        $this->delete(route('progetti.indicatori.destroy', [$progetto, $indicatore]))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('progetti_rilevazioni', 0);
    }

    public function test_valori_che_non_vanno_bene(): void
    {
        $progetto = $this->progetto();
        $indicatore = $this->indicatore($progetto);
        $this->actingAs($this->admin);
        $rotta = route('progetti.rilevazioni.store', [$progetto, $indicatore]);
        $oggi = now('Europe/Rome')->toDateString();
        foreach (['0', '-3', 'tanti', '1,234', ''] as $valore) {
            $this->post($rotta, ['data' => $oggi, 'valore' => $valore])->assertSessionHasErrors('valore');
        }
        $this->post($rotta, ['data' => now('Europe/Rome')->addDay()->toDateString(), 'valore' => '3'])->assertSessionHasErrors('data');
        $this->post(route('progetti.indicatori.store', $progetto), ['nome' => '', 'unita' => '', 'valore_previsto' => '0'])->assertSessionHasErrors(['nome', 'unita', 'valore_previsto']);
        $this->assertDatabaseCount('progetti_rilevazioni', 0);

        for ($i = 1; $i < IndicatoreProgetto::MASSIMO; $i++) {
            $this->indicatore($progetto, ['nome' => 'Voce '.$i]);
        }
        $this->post(route('progetti.indicatori.store', $progetto), ['nome' => 'Uno di troppo', 'unita' => 'kg'])->assertSessionHasErrors('nome');
    }

    public function test_la_percentuale_non_perde_un_punto(): void
    {
        $progetto = $this->progetto();
        foreach ([['57', 100, 57], ['29', 100, 29], ['58', 100, 58], ['0.29', 1, 29], ['99.99', 100, 99], ['1', 3, 33]] as [$valore, $previsto, $attesa]) {
            $this->assertSame($attesa, $this->indicatore($progetto, ['valore_previsto' => $previsto], ['2026-05-01' => $valore])->fresh()->percentuale(), $valore);
        }
    }

    public function test_si_scrivono_i_numeri_come_li_mostra_la_pagina(): void
    {
        $progetto = $this->progetto();
        $this->actingAs($this->admin);
        foreach (['1.250,5' => '1250.50', '1.000' => '1000.00', '12.345.678,25' => '12345678.25', '2.5' => '2.50', '1250,5' => '1250.50'] as $scritto => $atteso) {
            $indicatore = $this->indicatore($progetto);
            $this->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['data' => '2026-01-01', 'valore' => (string) $scritto])->assertSessionHasNoErrors();
            $this->assertSame($atteso, $indicatore->rilevazioni()->sole()->valore, (string) $scritto);
        }
        $this->put(route('progetti.indicatori.update', [$progetto, $indicatore]), ['nome' => 'X', 'unita' => 'kg', 'valore_previsto' => '1.000'])->assertSessionHasNoErrors();
        $this->assertSame('1000.00', $indicatore->fresh()->valore_previsto);
        $this->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['data' => '2026-01-01', 'valore' => '1.00,5'])->assertSessionHasErrors('valore');
        $this->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['data' => '2026-01-01', 'valore' => '0.500'])->assertSessionHasErrors('valore');
        $this->assertSame(1, $indicatore->rilevazioni()->count());
    }

    public function test_con_un_errore_si_riapre_il_modulo_giusto_con_quello_che_si_era_scritto(): void
    {
        $progetto = $this->progetto();
        $indicatore = $this->indicatore($progetto);
        $pagina = route('progetti.show', $progetto);
        $this->actingAs($this->admin)->from($pagina)->followingRedirects()
            ->put(route('progetti.indicatori.update', [$progetto, $indicatore]), ['_form' => 'risultato-'.$indicatore->id, 'nome' => 'Nome corretto', 'unita' => 'kg', 'valore_previsto' => '1,234', 'pubblico' => '0'])
            ->assertOk()->assertSee('value="Nome corretto"', false)->assertSee('value="1,234"', false)
            ->assertSee('open ><summary>Modifica</summary>', false)->assertDontSee('open ><summary>Nuovo risultato</summary>', false);
        $this->from($pagina)->followingRedirects()
            ->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['_form' => 'valore-'.$indicatore->id, 'data' => '2026-01-01', 'valore' => '0', 'nota' => 'Pesati due volte'])
            ->assertOk()->assertSee('open ><summary>Valori', false)->assertSee('value="Pesati due volte"', false)->assertSee('compare nel PDF del progetto');
        $this->from($pagina)->followingRedirects()
            ->post(route('progetti.indicatori.store', $progetto), ['_form' => 'risultato-nuovo', 'nome' => 'Alberi', 'unita' => ''])
            ->assertOk()->assertSee('open ><summary>Nuovo risultato</summary>', false)->assertSee('value="Alberi"', false);
    }

    public function test_solo_chi_modifica_il_progetto_e_solo_i_suoi_risultati(): void
    {
        $progetto = $this->progetto();
        $altro = $this->progetto(['nome' => 'Bosco']);
        $indicatore = $this->indicatore($progetto, [], ['2026-05-01' => '3']);
        $rilevazione = $indicatore->rilevazioni()->withoutGlobalScopes()->firstOrFail();
        $dati = ['nome' => 'X', 'unita' => 'kg'];

        $this->actingAs($this->admin);
        $this->put(route('progetti.indicatori.update', [$altro, $indicatore]), $dati)->assertNotFound();
        $this->delete(route('progetti.indicatori.destroy', [$altro, $indicatore]))->assertNotFound();
        $this->delete(route('progetti.rilevazioni.destroy', [$progetto, $this->indicatore($progetto), $rilevazione]))->assertNotFound();

        $estraneo = $this->indicatore(Progetto::factory()->create(['associazione_id' => Associazione::factory()->create()->id]));
        $this->put(route('progetti.indicatori.update', [$progetto, $estraneo]), $dati)->assertNotFound();

        $this->actingAs($this->creaOperatore());
        $this->post(route('progetti.indicatori.store', $progetto), $dati)->assertForbidden();
        $this->post(route('progetti.rilevazioni.store', [$progetto, $indicatore]), ['data' => '2026-05-01', 'valore' => '1'])->assertForbidden();
        $this->delete(route('progetti.indicatori.destroy', [$progetto, $indicatore]))->assertForbidden();
        $this->assertModelExists($rilevazione);
    }

    public function test_il_pdf_del_progetto_riporta_tutti_i_risultati(): void
    {
        $progetto = $this->progetto();
        $this->indicatore($progetto, ['pubblico' => false, 'valore_previsto' => 1000], ['2025-05-01' => '300', '2026-05-01' => '200.5']);
        $this->actingAs($this->admin)->get(route('progetti.report-pdf', $progetto))->assertOk()->assertHeader('content-type', 'application/pdf');

        $html = view('progetti.report-pdf', [
            'progetto' => $progetto->fresh()->load(['indicatori.rilevazioni', 'eventi', 'responsabile']), 'associazione' => $this->associazione, 'partecipantiPerEvento' => collect(),
            'rendiconto' => ['entrate' => 0, 'uscite' => 0, 'saldo' => 0, 'budget' => null, 'perCategoria' => collect()], 'oreVolontariato' => ['totale' => 0, 'perSocio' => collect()],
        ])->render();
        $this->assertStringContainsString('500,5 kg', $html);
        $this->assertStringContainsString('1.000 kg', $html);
        $this->assertStringContainsString('<td class="text-end">50</td>', $html);
    }

    public function test_il_bilancio_sociale_conta_solo_l_esercizio_e_solo_quello_che_e_pubblico(): void
    {
        // Senza data di inizio: conta quando si è misurato, non le date del progetto
        $progetto = $this->progetto(['dal' => null, 'al' => null]);
        $this->indicatore($progetto, [], ['2024-12-31' => '1', '2025-01-01' => '300', '2025-12-31' => '20', '2026-01-01' => '200']);
        $this->indicatore($progetto, ['nome' => 'Solo per noi', 'pubblico' => false], ['2025-03-01' => '5']);
        $this->indicatore($progetto, ['nome' => 'Mai misurato'], ['2026-03-01' => '5']);
        $this->indicatore($this->progetto(['nome' => 'Idea segreta', 'stato' => Progetto::STATO_BOZZA, 'dal' => '2025-01-01']), ['nome' => 'In bozza'], ['2025-03-01' => '5']);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $attivita = app(BilancioSocialeService::class)->calcola($this->associazione, 2025)['attivita'];
        $this->assertEquals([['progetto' => 'Fiume pulito', 'nome' => 'Rifiuti raccolti', 'unita' => 'kg', 'valore' => 320.0]], $attivita['indicatori']);
        // Il documento si pubblica: il progetto in bozza non compare nemmeno per nome
        $this->assertStringNotContainsString('Idea segreta', (string) json_encode($attivita));
    }

    public function test_la_trasparenza_mostra_i_risultati_pubblici_senza_note(): void
    {
        $progetto = $this->progetto();
        $this->indicatore($progetto, ['nome' => '=Rifiuti', 'valore_previsto' => 400], ['2025-05-01' => '300', '2026-05-01' => '20.5']);
        $this->indicatore($progetto, ['nome' => 'Solo per noi', 'pubblico' => false], ['2026-05-01' => '5']);
        $this->indicatore($this->progetto(['nome' => 'Idea segreta', 'stato' => Progetto::STATO_BOZZA]));
        $this->indicatore(Progetto::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Di altri', 'stato' => Progetto::STATO_ATTIVO]));

        $pagina = $this->get('/a/faro/trasparenza')->assertOk()->assertSee('Risultati dei progetti')->assertSee('320,5 kg')->assertSee('01/05/2026');
        $json = $this->get('/a/faro/trasparenza.json')->assertOk();
        $this->assertEquals([['progetto' => 'Fiume pulito', 'risultato' => '=Rifiuti', 'unita' => 'kg', 'raggiunto' => 320.5, 'previsto' => 400, 'aggiornato_al' => '2026-05-01']], $json->json('indicatori'));
        $csv = $this->get('/a/faro/trasparenza.indicatori')->assertOk()->assertDownload('risultati-progetti-faro.csv')->streamedContent();
        $this->assertStringContainsString('progetto;risultato;unita;raggiunto;previsto;aggiornato_al', $csv);
        $this->assertStringContainsString("'=Rifiuti", $csv);
        foreach ([(string) $pagina->getContent(), (string) $json->getContent(), $csv] as $testo) {
            foreach (['Neri', 'Solo per noi', 'Idea segreta', 'Di altri'] as $nascosto) {
                $this->assertStringNotContainsString($nascosto, $testo);
            }
        }
    }

    public function test_senza_risultati_pubblici_la_trasparenza_resta_com_era(): void
    {
        $this->indicatore($this->progetto(), ['pubblico' => false], ['2026-05-01' => '5']);
        $this->get('/a/faro/trasparenza')->assertOk()->assertDontSee('Risultati dei progetti')->assertSee('Nessun documento pubblicato al momento.');
        $this->assertSame([], $this->get('/a/faro/trasparenza.json')->json('indicatori'));
    }
}
