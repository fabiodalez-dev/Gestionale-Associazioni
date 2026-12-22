<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\Economia\RendicontoPerCassa;
use App\Support\VociRendiconto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rendiconto per cassa degli ETS (Modelli D ed E): somme per voce, movimenti
 * da classificare, quadratura con cassa e banca, limiti, permessi e tenant.
 */
class RendicontoCassaTest extends TestCase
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

    private function movimento(string $tipo, ?string $voce, float $importo, string $data = '2026-06-15', ?Associazione $associazione = null): CategoriaMovimento
    {
        $associazione ??= $this->associazione;
        $categoria = CategoriaMovimento::factory()->create([
            'associazione_id' => $associazione->id, 'tipo' => $tipo, 'nome' => fake()->unique()->words(3, true), 'voce_rendiconto' => $voce,
        ]);
        Movimento::factory()->create([
            'associazione_id' => $associazione->id, 'categoria_id' => $categoria->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => $data,
        ]);

        return $categoria;
    }

    /** @param array<string, mixed> $parametri */
    private function rendiconto(array $parametri = []): RendicontoPerCassa
    {
        return $this->get(route('rendiconto-cassa.index', $parametri))->assertOk()->viewData('rendiconto');
    }

    public function test_somma_i_movimenti_per_voce_con_il_confronto_dell_anno_precedente(): void
    {
        $this->movimento('entrata', 'A.1', 1000.10);
        $this->movimento('entrata', 'A.1', 0.20, '2026-12-31');
        $this->movimento('entrata', 'A.1', 700, '2025-01-01');
        $this->movimento('entrata', 'C.2', 300);
        $this->movimento('uscita', 'A.1', 150);
        $this->movimento('uscita', 'E.5', 50);
        $this->movimento('uscita', 'IMP', 40);
        $this->movimento('uscita', 'INV.1', 500);
        $this->movimento('entrata', 'INV.4', 200);
        $this->movimento('uscita', 'IMP.INV', 10);
        // Giroconto: non è né entrata né uscita
        $this->movimento('entrata', 'NO', 80);
        $this->movimento('uscita', 'NO', 80);
        // Fuori dai due anni
        $this->movimento('entrata', 'A.1', 999, '2024-12-31');
        $this->movimento('entrata', 'A.1', 999, '2027-01-01');
        $this->movimento('entrata', 'A.1', 999, associazione: Associazione::factory()->create());

        // Di norma si rendiconta l'ultimo anno chiuso
        $rendiconto = $this->rendiconto();
        $this->assertSame(2026, $rendiconto->anno);

        $sezioni = $rendiconto->sezioni();
        $this->assertSame([1000.30, 700.0], $sezioni['A']['entrate']['voci'][1]['importi']);
        $this->assertSame([150.0, 0.0], $sezioni['A']['uscite']['voci'][1]['importi']);
        $this->assertSame([850.30, 700.0], $sezioni['A']['avanzo']);

        $totali = $rendiconto->totali();
        $this->assertSame([200.0, 0.0], $totali['uscite']);
        $this->assertSame([1300.30, 700.0], $totali['entrate']);
        $this->assertSame([1100.30, 700.0], $totali['prima_imposte']);
        $this->assertSame([1060.30, 700.0], $totali['gestione']);
        $this->assertSame([-310.0, 0.0], $totali['investimenti']);
        $this->assertSame([750.30, 700.0], $totali['complessivo']);
        $this->assertSame(0, $rendiconto->daClassificare()['numero']);
        // Per i limiti contano le entrate dell'anno prima, senza i finanziamenti ricevuti
        $this->assertSame(700.0, $rendiconto->entratePerLimiti());
        $this->assertSame(1300.30, (new RendicontoPerCassa(2027))->entratePerLimiti());
    }

    public function test_i_movimenti_senza_voce_restano_fuori_e_si_vedono(): void
    {
        $this->movimento('entrata', null, 120);
        // Voce delle sole entrate su un'uscita: come se mancasse
        $this->movimento('uscita', 'A.9', 30);
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'categoria_id' => null, 'tipo' => 'uscita', 'importo' => 5, 'data' => '2026-03-01']);

        $rendiconto = $this->rendiconto(['anno' => 2026]);
        $this->assertSame(['numero' => 3, 'entrate' => 120.0, 'uscite' => 35.0], $rendiconto->daClassificare());
        $this->assertSame([0.0, 0.0], $rendiconto->totali()['complessivo']);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertSee('data-da-classificare="2026"', false);
    }

    public function test_classifica_le_categorie_e_propone_solo_quelle_certe(): void
    {
        $this->get(route('rendiconto-cassa.index'))->assertOk()->assertSee('proposta, da salvare');
        $quote = CategoriaMovimento::query()->where('nome', 'Quote associative')->sole();
        $spese = CategoriaMovimento::query()->where('nome', 'Spese eventi')->sole();
        $this->assertNull($quote->voce_rendiconto, 'La proposta si salva solo su conferma');
        $altrui = CategoriaMovimento::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'tipo' => 'entrata']);

        $this->put(route('rendiconto-cassa.classifica'), ['anno' => 2026, 'modello' => 'E', 'voci' => [
            $quote->id => 'A.1', $spese->id => 'A.2', $altrui->id => 'A.4',
        ]])->assertRedirect(route('rendiconto-cassa.index', ['anno' => 2026, 'modello' => 'E']));

        $this->assertSame('A.1', $quote->fresh()->voce_rendiconto);
        $this->assertSame('A.2', $spese->fresh()->voce_rendiconto);
        $this->assertNull(CategoriaMovimento::allTenants()->findOrFail($altrui->id)->voce_rendiconto);

        // Le uscite hanno solo cinque voci nella sezione A
        $this->put(route('rendiconto-cassa.classifica'), ['voci' => [$spese->id => 'A.10']])->assertSessionHasErrors('voci.'.$spese->id);

        // Da entrata a uscita lo stesso codice sarebbe un'altra voce
        $quote->fresh()->update(['tipo' => 'uscita', 'nome' => 'Ex quote']);
        $this->assertNull($quote->fresh()->voce_rendiconto);
    }

    public function test_si_crea_una_categoria_anche_senza_modalita_asd(): void
    {
        $this->get(route('rendiconto-cassa.index'))->assertSee('Nuova categoria');
        $dati = ['nome' => 'Imposte', 'tipo' => 'uscita', 'anno' => 2026];
        $this->post(route('rendiconto-cassa.categorie'), $dati)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($this->associazione->id, CategoriaMovimento::query()->where('nome', 'Imposte')->sole()->associazione_id);

        $this->post(route('rendiconto-cassa.categorie'), $dati)->assertSessionHasErrors('nome');
        $this->post(route('rendiconto-cassa.categorie'), ['tipo' => 'entrata'] + $dati)->assertSessionHasNoErrors();
    }

    public function test_la_variazione_di_cassa_e_banca_deve_coincidere_con_l_avanzo(): void
    {
        $this->movimento('entrata', 'A.1', 500);
        $this->movimento('uscita', 'A.2', 120.50);
        $this->assertNull($this->rendiconto(['anno' => 2026])->differenza());

        $dati = [
            'anno' => 2026, 'saldo_cassa_precedente' => '100.00', 'saldo_banca_precedente' => '-20.00',
            'saldo_cassa' => '59.50', 'saldo_banca' => '400.00', 'annotazioni' => 'Attività diverse <secondarie>.',
        ];
        $this->put(route('rendiconto-cassa.dati'), $dati)->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(0.0, $this->rendiconto(['anno' => 2026])->differenza());
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertSee('data-quadra', false);

        $this->put(route('rendiconto-cassa.dati'), ['saldo_cassa' => '60.00'] + $dati)->assertSessionHasNoErrors();
        $this->assertSame(0.5, $this->rendiconto(['anno' => 2026])->differenza());
        $this->assertSame(2, RendicontoCassa::query()->count());

        // I saldi dell'anno prima si aggiornano senza toccarne le annotazioni
        $this->put(route('rendiconto-cassa.dati'), ['anno' => 2027, 'annotazioni' => 'Altro'] + $dati)->assertSessionHasNoErrors();
        $this->assertSame('Attività diverse <secondarie>.', RendicontoCassa::query()->where('anno', 2026)->sole()->annotazioni);

        $this->put(route('rendiconto-cassa.dati'), ['saldo_cassa' => '-1'] + $dati)->assertSessionHasErrors('saldo_cassa');
    }

    public function test_avvisa_oltre_i_limiti_dei_modelli(): void
    {
        // Contano le entrate dell'esercizio precedente, non quelle dell'anno
        $this->movimento('entrata', 'A.1', 350000);
        $this->movimento('entrata', 'A.1', 60000, '2025-06-15');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026, 'modello' => 'E']))->assertDontSee('data-limite', false);

        // Conta anche ciò che non è ancora classificato
        $this->movimento('entrata', null, 0.01, '2025-06-15');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026, 'modello' => 'E']))->assertSee('data-limite="E"', false);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertDontSee('data-limite', false);

        $this->movimento('entrata', 'A.8', 240000, '2025-06-15');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertSee('data-limite="D"', false);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2025, 'modello' => 'E']))->assertSee('data-modello-e-anno', false);
    }

    public function test_il_modello_e_mostra_solo_i_totali_di_sezione_e_il_pdf_si_scarica(): void
    {
        $this->movimento('entrata', 'A.4', 25);
        $vista = fn (string $modello) => view('economia.rendiconto._prospetto', [
            'rendiconto' => $this->rendiconto(['anno' => 2026]), 'modello' => $modello, 'classe' => 't',
        ])->render();
        $this->assertStringContainsString('4) Erogazioni liberali', $vista('D'));
        $this->assertStringNotContainsString('Erogazioni liberali', $vista('E'));
        $this->assertStringContainsString('25,00', $vista('E'));

        foreach (['D', 'E'] as $modello) {
            $this->get(route('rendiconto-cassa.pdf', ['anno' => 2026, 'modello' => $modello]))->assertOk()
                ->assertHeader('Content-Type', 'application/pdf')
                ->assertDownload("rendiconto-per-cassa-2026-modello-{$modello}.pdf");
        }
    }

    public function test_permessi_e_perimetro_delle_sedi(): void
    {
        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('rendiconto-cassa.index'))->assertForbidden();

        // Chi vede una sola sede non vede un rendiconto parziale
        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $limitato->givePermissionTo(['economia.view', 'economia.update']);
        $limitato->sedi()->attach(Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id);
        $this->actingAs($limitato)->get(route('rendiconto-cassa.index'))->assertForbidden();
        $this->get(route('prima-nota.index'))->assertOk()->assertDontSee(route('rendiconto-cassa.index'));

        $lettore = $this->creaUtenteSenzaPermessi();
        $lettore->givePermissionTo('economia.view');
        $this->actingAs($lettore)->get(route('rendiconto-cassa.index'))->assertOk()->assertDontSee('Salva le voci');
        $this->put(route('rendiconto-cassa.dati'), ['anno' => 2026])->assertForbidden();
        $this->put(route('rendiconto-cassa.classifica'), ['voci' => ['x' => null]])->assertForbidden();

        // Classificare non basta per creare una categoria
        $lettore->givePermissionTo('economia.update');
        $this->get(route('rendiconto-cassa.index'))->assertSee('Salva le voci')->assertDontSee('Nuova categoria');
        $this->post(route('rendiconto-cassa.categorie'), ['nome' => 'X', 'tipo' => 'uscita'])->assertForbidden();
        $lettore->givePermissionTo('economia.create');
        $this->post(route('rendiconto-cassa.categorie'), ['nome' => 'X', 'tipo' => 'uscita'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_le_voci_dei_modelli_sono_complete(): void
    {
        $numero = fn (string $tipo) => array_map(fn (string $s) => count(VociRendiconto::voci($s, $tipo)), array_keys(VociRendiconto::SEZIONI));
        $this->assertSame([5, 5, 3, 5, 5, 4], $numero('uscita'));
        $this->assertSame([10, 6, 3, 5, 2, 4], $numero('entrata'));
        $this->assertCount(27 + 3, array_unique(VociRendiconto::codici('uscita')));
        $this->assertCount(30 + 1, array_unique(VociRendiconto::codici('entrata')));
    }
}
