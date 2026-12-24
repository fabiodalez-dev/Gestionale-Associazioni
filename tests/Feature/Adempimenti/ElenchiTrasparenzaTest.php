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
        $this->assertFalse($elenco->obbligatorio());
        $this->assertSame([], ElencoTrasparenza::scadenze(now(), now()->addYear()));

        $da = fn (Movimento $m) => ['movimento_id' => $m->id, 'importo' => 4000, 'incassato_il' => '2026-07-01'];
        $this->voce($da($contratto))->assertSessionHasErrors('movimento_id');
        $this->voce($da($contributo))->assertSessionHasNoErrors();
        $this->voce($da($contributo))->assertSessionHasErrors('movimento_id');
        $this->assertTrue($elenco->fresh()->obbligatorio());
        $this->assertSame('2027-06-30', ElencoTrasparenza::scadenze(now(), now()->addYear())[0]['data']->format('Y-m-d'));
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
}
