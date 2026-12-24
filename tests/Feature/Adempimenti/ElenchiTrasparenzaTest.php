<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ElencoTrasparenza;
use App\Models\Movimento;
use App\Models\Utente;
use App\Models\VoceTrasparenza;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Contributi pubblici e compensi in Trasparenza: soglia, proposte dalla prima
 * nota, pubblicazione solo su conferma, scadenza, isolamento.
 */
class ElenchiTrasparenzaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-04-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->forceFill(['frontend_pubblico_attivo' => true])->save();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function voce(array $dati = []): TestResponse
    {
        return $this->post(route('elenchi-trasparenza.voci.store'), $dati + ['tipo' => 'contributi', 'anno' => 2026, 'soggetto' => 'Comune di Prova', 'importo' => 6000, 'incassato_il' => '2026-05-10', 'causale' => 'Festa del paese']);
    }

    private function movimento(string $voce): Movimento
    {
        $categoria = CategoriaMovimento::query()->firstOrCreate(['associazione_id' => $this->associazione->id, 'nome' => "Entrate {$voce}", 'tipo' => 'entrata'], ['voce_rendiconto' => $voce]);

        return Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => 4000, 'data' => '2026-07-01', 'categoria_id' => $categoria->id, 'descrizione' => "Incasso {$voce}"]);
    }

    public function test_propone_solo_i_contributi_e_la_soglia_vale_sul_totale(): void
    {
        $contributo = $this->movimento('A.8');
        $this->movimento('A.5');
        $contratto = $this->movimento('A.9');
        $this->get(route('elenchi-trasparenza.index'))->assertOk()->assertSee('Incasso A.8')->assertDontSee('Incasso A.5')->assertDontSee('Incasso A.9');

        $this->voce()->assertSessionHasNoErrors();
        $elenco = ElencoTrasparenza::query()->sole();
        // 6.000 a mano e 4.000 ancora solo in prima nota: la scadenza c'è già
        $this->assertSame(6000.0, $elenco->totale());
        $this->assertSame('2027-06-30', ElencoTrasparenza::scadenze(now(), now()->addYear())[0]['data']->format('Y-m-d'));

        $da = fn (Movimento $m) => ['movimento_id' => $m->id, 'importo' => 4000, 'incassato_il' => '2026-07-01'];
        $this->voce($da($contratto))->assertSessionHasErrors('movimento_id');
        $this->voce($da($contributo))->assertSessionHasNoErrors();
        $this->voce($da($contributo))->assertSessionHasErrors('movimento_id');
        $this->assertCount(1, ElencoTrasparenza::scadenze(now(), now()->addYear()));
        $this->get(route('scadenzario.index', ['tipo' => 'trasparenza']))->assertOk()->assertSee('Pubblicare i contributi pubblici del 2026');

        // Conta l'anno di incasso
        $this->voce(['incassato_il' => '2027-01-02'])->assertSessionHasErrors('incassato_il');
    }

    public function test_sul_sito_solo_dopo_la_conferma_e_bloccato_finche_e_online(): void
    {
        $slug = $this->associazione->slug;
        $this->voce();
        $this->voce(['tipo' => 'compensi', 'soggetto' => 'Presidente', 'importo' => 1200, 'incassato_il' => null, 'causale' => 'Indennità'])->assertSessionHasNoErrors();
        $this->voce(['tipo' => 'compensi', 'codice_fiscale' => 'RSSMRA80A01H501U', 'incassato_il' => null])->assertSessionHasErrors('codice_fiscale');
        $contributi = ElencoTrasparenza::query()->where('tipo', 'contributi')->sole();
        $this->get(route('pubblico.trasparenza', $slug))->assertOk()->assertDontSee('Comune di Prova')->assertDontSee('Presidente');

        $this->post(route('elenchi-trasparenza.pubblica', $contributi))->assertSessionHasErrors('conferma');
        $this->post(route('elenchi-trasparenza.pubblica', $contributi), ['conferma' => '1'])->assertSessionHasNoErrors();
        $this->get(route('pubblico.trasparenza', $slug))->assertSee('Comune di Prova')->assertSee('6.000,00')->assertDontSee('Presidente');
        $this->get(route('pubblico.trasparenza.esporta', [$slug, 'json']))->assertJsonPath('elenchi.0.voci.0.soggetto', 'Comune di Prova')->assertJsonCount(1, 'elenchi');

        $this->voce(['soggetto' => 'Regione'])->assertSessionHasErrors('elenco');
        $this->delete(route('elenchi-trasparenza.voci.destroy', $contributi->voci()->first()))->assertSessionHasErrors('elenco');
        $this->assertSame(1, $contributi->voci()->count());

        $this->post(route('elenchi-trasparenza.ritira', $contributi))->assertSessionHasNoErrors();
        $this->get(route('pubblico.trasparenza', $slug))->assertDontSee('Comune di Prova');
        $this->delete(route('elenchi-trasparenza.voci.destroy', $contributi->voci()->first()))->assertSessionHasNoErrors();
        $this->post(route('elenchi-trasparenza.pubblica', $contributi), ['conferma' => '1'])->assertSessionHasErrors('conferma');
    }

    public function test_permessi_e_isolamento(): void
    {
        $this->voce();
        $elenco = ElencoTrasparenza::query()->sole();
        $voce = VoceTrasparenza::query()->sole();
        $elenco->update(['pubblicato_il' => now()]);

        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->get(route('pubblico.trasparenza', $altra->slug))->assertOk()->assertDontSee('Comune di Prova');

        $semplice = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($semplice)->get(route('elenchi-trasparenza.index'))->assertForbidden();
        $this->voce()->assertForbidden();

        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->post(route('elenchi-trasparenza.ritira', $elenco))->assertNotFound();
        $this->delete(route('elenchi-trasparenza.voci.destroy', $voce))->assertNotFound();
    }

    public function test_la_prima_nota_basta_per_la_scadenza_e_non_si_conta_due_volte(): void
    {
        $scadenze = fn () => ElencoTrasparenza::scadenze(now(), now()->addYear());
        $movimento = $this->movimento('A.8');
        $movimento->update(['importo' => 9999.99]);
        $this->assertSame([], $scadenze());

        // La stessa somma scritta a mano è la stessa entrata
        $this->voce(['importo' => 9999.99, 'incassato_il' => '2026-07-01'])->assertSessionHasNoErrors();
        $this->assertSame([], $scadenze());
        $this->get(route('elenchi-trasparenza.index'))->assertOk()->assertDontSee('Dalla prima nota');

        VoceTrasparenza::query()->delete();
        $movimento->update(['importo' => 10000]);
        $this->assertStringContainsString('10.000,00', $scadenze()[0]['dettaglio']);
        $this->get(route('elenchi-trasparenza.index'))->assertOk()->assertSee('va pubblicato entro il 30/06/2027');
    }

    public function test_dopo_la_pubblicazione_segnala_quello_che_cambia_in_prima_nota(): void
    {
        $movimento = $this->movimento('A.8');
        $this->voce(['movimento_id' => $movimento->id, 'importo' => 4000, 'incassato_il' => '2026-07-01'])->assertSessionHasNoErrors();
        $this->voce(['importo' => 7000]);
        $elenco = ElencoTrasparenza::query()->sole();
        $this->post(route('elenchi-trasparenza.pubblica', $elenco), ['conferma' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], ElencoTrasparenza::scadenze(now(), now()->addYear()));
        $this->get(route('elenchi-trasparenza.index'))->assertDontSee('data-da-aggiornare', false)->assertDontSee('data-voce-diversa', false);

        $movimento->update(['importo' => 4500]);
        $this->movimento('B.4');
        $this->get(route('elenchi-trasparenza.index'))->assertSee('data-da-aggiornare', false)->assertSee('data-voce-diversa', false)->assertSee('4.500,00');
        $this->assertStringContainsString('Aggiornare', ElencoTrasparenza::scadenze(now(), now()->addYear())[0]['titolo']);
    }

    public function test_un_movimento_corretto_o_eliminato_cambia_scadenza_e_avvisi(): void
    {
        $scadenze = fn () => ElencoTrasparenza::scadenze(now(), now()->addYear());
        $movimento = $this->movimento('A.8');
        $this->voce(['movimento_id' => $movimento->id, 'importo' => 4000, 'incassato_il' => '2026-07-01'])->assertSessionHasNoErrors();
        $this->assertSame([], $scadenze());

        // Conta la somma corretta in prima nota, non quella copiata nell'elenco
        $movimento->update(['importo' => 12000]);
        $this->assertStringContainsString('12.000,00', $scadenze()[0]['dettaglio']);

        $this->post(route('elenchi-trasparenza.pubblica', ElencoTrasparenza::query()->sole()), ['conferma' => '1'])->assertSessionHasNoErrors();
        $movimento->delete();
        $this->assertStringContainsString('Aggiornare', $scadenze()[0]['titolo']);
        $this->get(route('elenchi-trasparenza.index'))->assertOk()->assertSee('Eliminato dalla prima nota');
    }

    public function test_senza_sito_si_segna_dove_e_pubblicato(): void
    {
        $slug = $this->associazione->slug;
        $this->voce(['importo' => 12000, 'codice_fiscale' => ' 0012 3456 789 '])->assertSessionHasNoErrors();
        $this->assertSame('00123456789', VoceTrasparenza::query()->sole()->codice_fiscale);
        $elenco = ElencoTrasparenza::query()->sole();
        $this->associazione->forceFill(['frontend_pubblico_attivo' => false])->save();

        $pubblica = fn (array $dati = []) => $this->post(route('elenchi-trasparenza.pubblica', $elenco), $dati + ['conferma' => '1']);
        $pubblica()->assertSessionHasErrors('indirizzo_esterno');
        $pubblica(['indirizzo_esterno' => 'javascript:alert(1)'])->assertSessionHasErrors('indirizzo_esterno');
        $this->assertNull($elenco->fresh()->pubblicato_il);
        $pubblica(['indirizzo_esterno' => 'https://rete.example.test/trasparenza'])->assertSessionHasNoErrors();
        $this->assertSame([], ElencoTrasparenza::scadenze(now(), now()->addYear()));
        $this->get(route('elenchi-trasparenza.index'))->assertSee('Pubblicato altrove');

        // Pubblicato altrove non vuol dire pubblicato anche qui
        $this->associazione->forceFill(['frontend_pubblico_attivo' => true])->save();
        $this->get(route('pubblico.trasparenza', $slug))->assertOk()->assertDontSee('Comune di Prova');
        $this->post(route('elenchi-trasparenza.ritira', $elenco));
        $pubblica()->assertSessionHasNoErrors();
        $this->get(route('pubblico.trasparenza', $slug))->assertSee('Contributi e compensi (CSV)');
        $csv = $this->get(route('pubblico.trasparenza.esporta', [$slug, 'elenchi']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Comune di Prova', $csv);
        $this->assertStringContainsString('00123456789', $csv);
    }
}
