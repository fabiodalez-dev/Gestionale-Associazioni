<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\ContributoCinquePerMille;
use App\Models\Movimento;
use App\Models\SpesaCinquePerMille;
use App\Models\Utente;
use App\Services\Economia\RendicontoCinquePerMille;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cinque per mille: imputazione delle uscite, periodo ammesso, accantonamento,
 * scadenze, prospetto, permessi e isolamento tra associazioni.
 */
class CinquePerMilleTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $attributi */
    private function contributo(array $attributi = []): ContributoCinquePerMille
    {
        return ContributoCinquePerMille::create($attributi + [
            'associazione_id' => $this->associazione->id, 'anno_finanziario' => 2025, 'importo' => 1000, 'data_percezione' => '2026-12-10',
        ]);
    }

    /** @param array<string, mixed> $attributi */
    private function uscita(float $importo, string $data = '2027-01-15', array $attributi = []): Movimento
    {
        return Movimento::factory()->uscita()->create($attributi + [
            'associazione_id' => $this->associazione->id, 'importo' => $importo, 'data' => $data, 'metodo' => 'bonifico',
        ]);
    }

    /** @param array<string, mixed> $dati */
    private function imputa(ContributoCinquePerMille $contributo, Movimento $movimento, array $dati = []): TestResponse
    {
        return $this->post(route('cinque-per-mille.spese.imputa', $contributo), $dati + ['movimento_id' => $movimento->id, 'macrovoce' => '2']);
    }

    public function test_si_registra_un_contributo_per_anno_finanziario(): void
    {
        $dati = ['anno_finanziario' => 2025, 'importo' => '1500.50', 'data_percezione' => '2026-12-10'];
        $this->post(route('cinque-per-mille.store'), $dati)->assertSessionHasNoErrors();
        $contributo = ContributoCinquePerMille::query()->sole();
        $this->assertSame($this->associazione->id, $contributo->associazione_id);

        $this->post(route('cinque-per-mille.store'), $dati)->assertSessionHasErrors('anno_finanziario');
        $this->put(route('cinque-per-mille.update', $contributo), $dati + ['accantonamento' => '1500.51'])->assertSessionHasErrors('accantonamento');
        $this->put(route('cinque-per-mille.update', $contributo), $dati + ['relazione' => 'Testo'])->assertSessionHasNoErrors();
        $this->assertSame('Testo', $contributo->fresh()->relazione);
        $this->get(route('cinque-per-mille.index'))->assertOk()->assertSee('entro il 10/12/2027');
    }

    public function test_una_spesa_si_divide_tra_contributi_ma_mai_oltre_il_suo_importo(): void
    {
        $contributo = $this->contributo();
        $altro = $this->contributo(['anno_finanziario' => 2024, 'data_percezione' => '2026-11-01']);
        $affitto = $this->uscita(700);

        $this->imputa($contributo, $affitto, ['importo_spesa' => '400.10'])->assertSessionHasNoErrors();
        $this->imputa($altro, $affitto, ['importo_spesa' => '300'])->assertSessionHasErrors('importo_spesa');
        // Senza importo si imputa il residuo
        $this->imputa($altro, $affitto)->assertSessionHasNoErrors();
        $this->assertSame('299.90', $altro->spese()->sole()->importo);
        $this->imputa($contributo, $affitto)->assertSessionHasErrors('importo_spesa');

        $rendiconto = new RendicontoCinquePerMille($contributo);
        $this->assertSame(400.10, $rendiconto->perMacrovoce()['2']);
        $this->assertSame(599.90, $rendiconto->daGiustificare());

        // Se il movimento viene ridotto dopo, la pagina lo segnala
        $affitto->update(['importo' => 500]);
        $this->get(route('cinque-per-mille.show', $contributo))->assertSee('imputata per più del suo importo');
    }

    public function test_rifiuta_le_spese_non_ammesse(): void
    {
        $contributo = $this->contributo();

        // Dal giorno dell'accredito a 12 mesi dopo, estremi compresi
        foreach (['2026-12-09' => false, '2026-12-10' => true, '2027-12-10' => true, '2027-12-11' => false] as $data => $ammessa) {
            $risposta = $this->imputa($contributo, $this->uscita(10, $data));
            $ammessa ? $risposta->assertSessionHasNoErrors() : $risposta->assertSessionHasErrors('movimento_id');
        }

        // Con la data dell'elenco definitivo contano anche le spese precedenti
        $contributo->update(['spese_dal' => '2026-10-01']);
        $this->imputa($contributo, $this->uscita(10, '2026-10-01'))->assertSessionHasNoErrors();

        $this->imputa($contributo, $this->uscita(10, attributi: ['metodo' => 'Contanti']), ['macrovoce' => '4.3'])->assertSessionHasErrors('movimento_id');
        $this->imputa($contributo, $this->uscita(10, attributi: ['metodo' => 'Contanti']), ['macrovoce' => '3'])->assertSessionHasNoErrors();
        $this->imputa($contributo, $this->uscita(10, attributi: ['tipo' => 'entrata']))->assertSessionHasErrors('movimento_id');
        $this->imputa($contributo, $this->uscita(10), ['macrovoce' => '5'])->assertSessionHasErrors('macrovoce');
        $this->imputa($contributo, $this->uscita(10), ['da_accantonamento' => '1'])->assertSessionHasErrors('movimento_id');

        $altrui = $this->uscita(10, attributi: ['associazione_id' => Associazione::factory()->create()->id]);
        $this->imputa($contributo, $altrui)->assertSessionHasErrors('movimento_id');
    }

    public function test_l_iva_detraibile_non_e_una_spesa(): void
    {
        $contributo = $this->contributo();
        $movimento = $this->uscita(122);
        $movimento->forceFill(['aliquota_iva' => 22, 'imponibile' => 100, 'imposta' => 22, 'imposta_detraibile' => 22])->saveQuietly();

        $this->imputa($contributo, $movimento, ['importo_spesa' => '100.01'])->assertSessionHasErrors('importo_spesa');
        $this->imputa($contributo, $movimento)->assertSessionHasNoErrors();
        $this->assertSame('100.00', $contributo->spese()->sole()->importo);
    }

    public function test_accantonamento_nei_modelli_a_e_b(): void
    {
        $contributo = $this->contributo(['accantonamento' => 600, 'relazione' => 'Relazione']);
        $this->get(route('cinque-per-mille.show', $contributo))->assertSee('delibera preventiva');
        $contributo->update(['delibera' => 'Direttivo del 5/11/2027', 'finalita_accantonamento' => 'Pulmino']);

        $this->imputa($contributo, $this->uscita(400))->assertSessionHasNoErrors();
        $acquisto = $this->uscita(650, '2029-06-01');
        $this->imputa($contributo, $acquisto, ['macrovoce' => '3'])->assertSessionHasErrors('movimento_id');
        $this->imputa($contributo, $acquisto, ['macrovoce' => '3', 'importo_spesa' => '600', 'da_accantonamento' => '1'])->assertSessionHasNoErrors();

        $rendiconto = new RendicontoCinquePerMille($contributo->fresh());
        $this->assertSame([400.0, 0.0], [$rendiconto->perMacrovoce()['2'], $rendiconto->perMacrovoce()['3']]);
        $this->assertSame(600.0, $rendiconto->perMacrovoce(true)['3']);
        $this->assertSame(1000.0, $rendiconto->totale());
        $this->assertSame([], $rendiconto->avvisi());
        $this->get(route('cinque-per-mille.show', $contributo))->assertSee('data-completo', false);
        $this->get(route('cinque-per-mille.pdf', $contributo))->assertOk()->assertDownload('cinque-per-mille-2025.pdf');
    }

    public function test_residuo_dell_accantonamento_e_movimenti_rendicontati(): void
    {
        $contributo = $this->contributo(['importo' => 21000, 'accantonamento' => 700, 'relazione' => 'R', 'delibera' => 'D', 'finalita_accantonamento' => 'F']);
        $affitto = $this->uscita(20300);
        $this->imputa($contributo, $affitto)->assertSessionHasNoErrors();
        $pagina = fn () => $this->get(route('cinque-per-mille.show', $contributo));
        $pagina()->assertSee('data-residuo-accantonamento', false)->assertSee('data-completo', false)->assertSee('piattaforma del Ministero');

        // Un errore sulla spesa non tocca l'importo del contributo nell'altro modulo
        $this->from(route('cinque-per-mille.show', $contributo))->followingRedirects()
            ->post(route('cinque-per-mille.spese.imputa', $contributo), ['movimento_id' => $affitto->id, 'macrovoce' => '2', 'importo_spesa' => '350'])
            ->assertSee('name="importo" value="21000.00"', false);

        // Il movimento rendicontato non si elimina finché non si toglie dal rendiconto
        $this->delete(route('prima-nota.destroy', $affitto))->assertSessionHasErrors('movimento');
        $this->assertModelExists($affitto);
        $this->delete(route('cinque-per-mille.spese.togli', [$contributo, $contributo->spese()->sole()]));
        $this->delete(route('prima-nota.destroy', $affitto))->assertSessionHasNoErrors();
        $this->assertModelMissing($affitto);

        $this->travelTo('2029-12-11 09:00:00');
        $pagina()->assertSee('non spesi, e il termine è passato il 10/12/2029');
    }

    public function test_da_ventimila_euro_si_trasmette_e_si_pubblica(): void
    {
        $scadenze = fn (float $importo) => array_map(
            fn (array $a) => $a['entro']->toDateString(),
            $this->contributo(['anno_finanziario' => (int) $importo % 100 + 2000, 'importo' => $importo])->adempimenti(),
        );
        $this->assertSame(['2027-12-10'], $scadenze(19999));
        $this->assertSame(['2027-12-10', '2028-01-09', '2028-02-08', '2028-02-15'], $scadenze(20000));

        $this->get(route('scadenzario.index', ['dal' => '2027-12-01', 'al' => '2028-01-31', 'tipo' => 'cinque-per-mille']))
            ->assertOk()->assertSee('Trasmettere al Ministero')->assertDontSee('Pubblicare sul sito');
    }

    public function test_togliere_una_spesa_o_il_contributo_non_tocca_la_prima_nota(): void
    {
        $contributo = $this->contributo();
        $altro = $this->contributo(['anno_finanziario' => 2024]);
        $this->imputa($contributo, $this->uscita(10));
        $this->imputa($contributo, $this->uscita(20));
        $spesa = $contributo->spese()->firstOrFail();

        $this->delete(route('cinque-per-mille.spese.togli', [$altro, $spesa]))->assertNotFound();
        $this->delete(route('cinque-per-mille.spese.togli', [$contributo, $spesa]))->assertRedirect();
        $this->assertSame(1, SpesaCinquePerMille::query()->count());

        $this->delete(route('cinque-per-mille.destroy', $contributo))->assertRedirect(route('cinque-per-mille.index'));
        $this->assertSame(0, SpesaCinquePerMille::query()->count());
        $this->assertSame(2, Movimento::query()->count());
    }

    public function test_permessi_e_isolamento(): void
    {
        $contributo = $this->contributo();
        $movimento = $this->uscita(10);
        $estraneo = $this->contributo(['associazione_id' => Associazione::factory()->create()->id]);
        $this->get(route('cinque-per-mille.show', $estraneo))->assertNotFound();
        $this->get(route('cinque-per-mille.pdf', $estraneo))->assertNotFound();

        $lettore = $this->creaUtenteSenzaPermessi();
        $this->actingAs($lettore)->get(route('cinque-per-mille.index'))->assertForbidden();
        $lettore->givePermissionTo('economia.view');
        $this->get(route('cinque-per-mille.show', $contributo))->assertOk()->assertDontSee('Aggiungi una spesa');
        $this->imputa($contributo, $movimento)->assertForbidden();
        $this->put(route('cinque-per-mille.update', $contributo), [])->assertForbidden();
        $this->delete(route('cinque-per-mille.destroy', $contributo))->assertForbidden();
        $this->post(route('cinque-per-mille.store'), [])->assertForbidden();

        $limitato = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $limitato->givePermissionTo('economia.view');
        $this->actingAs($limitato)->get(route('cinque-per-mille.index'))->assertForbidden();
    }
}
