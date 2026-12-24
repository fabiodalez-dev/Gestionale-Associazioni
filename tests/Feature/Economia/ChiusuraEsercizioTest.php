<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Donazione;
use App\Models\Esercizio;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Riunione;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RendicontoPerCassa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Esercizio chiuso: movimenti e saldi fermi, rendiconto approvato, incassi
 * tardivi alla data del giorno, riapertura con motivo.
 */
class ChiusuraEsercizioTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private CategoriaMovimento $categoria;

    private Movimento $movimento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->categoria = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'nome' => 'Incassi', 'voce_rendiconto' => 'A.1']);
        $this->movimento = $this->nuovo('2026-06-15');
    }

    private function nuovo(string $data): Movimento
    {
        return Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'categoria_id' => $this->categoria->id, 'tipo' => 'entrata', 'importo' => 100, 'data' => $data]);
    }

    private function chiudi(int $anno = 2026): Esercizio
    {
        $this->post(route('esercizi.chiudi'), ['anno' => $anno])->assertSessionHasNoErrors();

        return Esercizio::query()->latest('chiuso_il')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function dati(array $altro = []): array
    {
        return $altro + ['tipo' => 'entrata', 'importo' => '50', 'data' => '2026-12-31', 'categoria_id' => $this->categoria->id, 'descrizione' => 'Prova'];
    }

    public function test_un_esercizio_chiuso_non_accetta_scritture_da_nessun_percorso(): void
    {
        $aperto = $this->nuovo('2027-01-05');
        $this->chiudi();

        $this->post(route('prima-nota.store'), $this->dati())->assertSessionHasErrors('data');
        $this->put(route('prima-nota.update', $this->movimento), $this->dati(['data' => '2027-01-10']))->assertSessionHasErrors('data');
        $this->put(route('prima-nota.update', $aperto), $this->dati(['data' => '2026-01-01']))->assertSessionHasErrors('data');
        $this->delete(route('prima-nota.destroy', $this->movimento))->assertSessionHasErrors('data');
        $this->assertSame(2, Movimento::query()->count());
        $this->assertSame('2026-06-15', $this->movimento->fresh()->data->toDateString());

        $this->post(route('prima-nota.store'), $this->dati(['data' => '2027-01-01']))->assertSessionHasNoErrors();
        $this->delete(route('prima-nota.destroy', $aperto))->assertSessionHasNoErrors();
        $this->get(route('prima-nota.index'))->assertOk()->assertSee('Esercizio chiuso');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('Esercizio 2026: chiuso');
        $this->get(route('rendiconto-cassa.pdf', ['anno' => 2026]))->assertOk();
    }

    public function test_il_rendiconto_conserva_gli_importi_approvati_e_i_saldi(): void
    {
        RendicontoCassa::query()->create(['associazione_id' => $this->associazione->id, 'anno' => 2026, 'saldo_cassa' => 10, 'saldo_banca' => 90]);
        $this->chiudi();

        $this->categoria->update(['voce_rendiconto' => 'A.2']);
        $this->assertSame(100.0, (new RendicontoPerCassa(2026))->sezioni()['A']['entrate']['voci'][1]['importi'][0]);

        $dati = ['anno' => 2026, 'saldo_cassa' => '10', 'saldo_banca' => '90.00'];
        $this->put(route('rendiconto-cassa.dati'), ['saldo_banca' => '91'] + $dati)->assertSessionHasErrors('anno');
        $this->put(route('rendiconto-cassa.dati'), ['anno' => 2027, 'saldo_cassa_precedente' => '11', 'saldo_banca_precedente' => '90'])->assertSessionHasErrors('saldo_cassa_precedente');
        $this->assertSame('90.00', RendicontoCassa::query()->where('anno', 2026)->value('saldo_banca'));
    }

    public function test_un_incasso_tardivo_si_registra_oggi_con_la_data_vera_nella_descrizione(): void
    {
        $this->chiudi();
        $donazione = Donazione::factory()->create(['associazione_id' => $this->associazione->id, 'importo' => 30, 'stato' => Donazione::STATO_PAGATA, 'pagata_at' => '2026-12-31 20:00:00']);
        Movimento::query()->where('origine_id', $donazione->id)->get()->each->delete();

        $movimento = app(PrimaNotaService::class)->registraDonazioneBestEffort($donazione);

        $this->assertSame('2027-02-10', $movimento?->data->toDateString());
        $this->assertStringContainsString('pagamento del 31/12/2026', (string) $movimento->descrizione);
    }

    public function test_riapre_solo_il_presidente_con_un_motivo(): void
    {
        $esercizio = $this->chiudi();
        $this->post(route('esercizi.chiudi'), ['anno' => 2026])->assertSessionHasErrors('anno');
        $this->post(route('esercizi.chiudi'), ['anno' => 2027])->assertSessionHasErrors('anno');

        $riunione = fn (string $quando) => Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'organo' => array_key_first(Riunione::QUORUM_PREDEFINITI), 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => $quando]);
        $this->post(route('esercizi.chiudi'), ['anno' => 2025, 'riunione_id' => $riunione('2025-06-01 18:00')->id])->assertSessionHasErrors('riunione_id');
        $this->post(route('esercizi.chiudi'), ['anno' => 2024, 'riunione_id' => $riunione('2025-04-01 18:00')->id])->assertSessionHasNoErrors();

        $persona = function (string $ruolo): Utente {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $utente->assignRole($ruolo);

            return $utente;
        };
        $this->actingAs($persona('tesoriere'))->post(route('esercizi.riapri', $esercizio), ['motivo' => 'Manca una fattura'])->assertForbidden();
        $this->post(route('esercizi.chiudi'), ['anno' => 2025])->assertSessionHasNoErrors();
        $this->actingAs($persona('consigliere'))->post(route('esercizi.chiudi'), ['anno' => 2023])->assertForbidden();

        $this->actingAs($persona('presidente'))->post(route('esercizi.riapri', $esercizio), ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->post(route('esercizi.riapri', $esercizio), ['motivo' => 'Manca una fattura'])->assertSessionHasNoErrors();
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('Manca una fattura')->assertSee('Esercizio 2026: aperto');
        $this->assertDatabaseHas('activity_log', ['subject_id' => $esercizio->id, 'event' => 'updated']);
        $this->actingAs($this->admin)->delete(route('prima-nota.destroy', $this->movimento))->assertSessionHasNoErrors();
        $this->chiudi();
    }

    public function test_la_chiusura_vale_solo_per_la_propria_associazione(): void
    {
        $esercizio = $this->chiudi();
        $altra = Associazione::factory()->create();
        Movimento::factory()->create(['associazione_id' => $altra->id, 'categoria_id' => null, 'data' => '2026-03-01']);
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id])->post(route('esercizi.riapri', $esercizio), ['motivo' => 'Non dovrei'])->assertNotFound();
        $this->assertNull($esercizio->fresh()->riaperto_il);
    }

    public function test_anche_la_colonna_dell_anno_prima_resta_quella_approvata(): void
    {
        $prima = $this->nuovo('2025-03-01');
        RendicontoCassa::query()->create(['associazione_id' => $this->associazione->id, 'anno' => 2025, 'saldo_cassa' => 7, 'saldo_banca' => 3]);
        $this->chiudi();

        // Il 2025 è ancora aperto: cambia lui, non il confronto già approvato
        $prima->update(['importo' => 999]);
        $this->categoria->update(['voce_rendiconto' => 'A.2']);
        $this->put(route('rendiconto-cassa.dati'), ['anno' => 2025, 'saldo_cassa' => '70', 'saldo_banca' => '3'])->assertSessionHasNoErrors();

        $approvato = new RendicontoPerCassa(2026);
        $this->assertSame([100.0, 100.0], $approvato->sezioni()['A']['entrate']['voci'][1]['importi']);
        $this->assertSame([null, 7.0], $approvato->disponibilita()['cassa']);
        $this->assertSame(100.0, $approvato->entratePerLimiti());
        $this->assertSame(999.0, (new RendicontoPerCassa(2025))->totali()['entrate'][0]);
        $this->assertSame(70.0, (new RendicontoPerCassa(2025))->disponibilita()['cassa'][0]);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('questi dati restano quelli approvati');
    }

    public function test_i_giustificativi_di_un_esercizio_chiuso_non_si_eliminano(): void
    {
        Storage::fake(config('media-library.disk_name'));
        $carica = fn () => $this->post(route('allegati.store', ['movimenti', $this->movimento->id]), ['file' => UploadedFile::fake()->create('scontrino.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $carica();
        $this->chiudi();
        $carica();
        $file = $this->movimento->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI);
        $this->assertCount(2, $file);

        $this->delete(route('allegati.destroy', ['movimenti', $this->movimento->id, $file->first()->id]))->assertSessionHasErrors('data');
        $this->assertCount(2, $this->movimento->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
    }

    public function test_nemmeno_gli_allegati_della_fattura_di_un_movimento_chiuso_si_eliminano(): void
    {
        Storage::fake(config('media-library.disk_name'));
        $fattura = FatturaRicevuta::query()->create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia', 'numero' => '12', 'data' => '2026-06-10', 'totale' => 100, 'pagata_il' => '2026-06-15']);
        $this->movimento->origine()->associate($fattura)->save();
        $url = route('allegati.store', ['fatture-ricevute', $fattura->id]);
        $this->post($url, ['file' => UploadedFile::fake()->create('fattura.pdf', 10, 'application/pdf')])->assertSessionHasNoErrors();
        $this->chiudi();

        $file = $fattura->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI)->first();
        $this->delete(route('allegati.destroy', ['fatture-ricevute', $fattura->id, $file->id]))->assertSessionHasErrors('data');
        $this->assertCount(1, $fattura->fresh()->getMedia(Verbale::COLLEZIONE_ALLEGATI));
    }
}
