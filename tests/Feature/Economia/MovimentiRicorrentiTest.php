<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Conto;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\MovimentoRicorrente;
use App\Models\PropostaMovimento;
use App\Models\RigaBanca;
use App\Models\Sede;
use App\Models\Utente;
use App\Settings\AsdFiscoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Movimenti ricorrenti: calendario, recupero delle date, conferma, banca,
 * sedi, permessi e isolamento.
 */
class MovimentiRicorrentiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use ModalitaAsd;
    use RefreshDatabase;

    private CategoriaMovimento $affitti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 09:00:00');
        $this->configuraTenant();
        $this->affitti = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Affitti', 'tipo' => 'uscita']);
        $this->entra();
    }

    private function entra(?Utente $utente = null): void
    {
        $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function voce(array $dati = []): MovimentoRicorrente
    {
        return MovimentoRicorrente::query()->create($dati + ['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'descrizione' => 'Affitto sede', 'importo' => 500, 'categoria_id' => $this->affitti->id, 'metodo' => 'bonifico', 'ogni_mesi' => 1, 'giorno' => 31, 'prossima' => '2027-01-31']);
    }

    /** @param array<string, mixed> $dati */
    private function modulo(array $dati = []): array
    {
        return $dati + ['descrizione' => 'Affitto sede', 'importo' => '500', 'categoria_id' => $this->affitti->id, 'metodo' => 'bonifico', 'ogni_mesi' => 1, 'prossima' => '2027-01-31'];
    }

    /** Come il pianificatore: nessun utente e nessuna sessione. */
    private function comando(string $giorno): void
    {
        $this->travelTo($giorno.' 05:30:00');
        auth()->logout();
        session()->flush();
        $this->artisan('movimenti:ricorrenti')->assertSuccessful();
        $this->entra();
    }

    /** @return list<string> */
    private function date(): array
    {
        return PropostaMovimento::query()->orderBy('data')->get()->map(fn (PropostaMovimento $p) => $p->data->toDateString())->all();
    }

    public function test_il_31_si_adatta_ai_mesi_corti_e_torna_31(): void
    {
        $voce = $this->voce(['fino_al' => '2027-04-30']);
        $this->comando('2027-01-30');
        $this->assertSame([], $this->date());

        foreach (['2027-01-31', '2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30', '2027-05-31'] as $giorno) {
            $this->comando($giorno);
        }
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], $this->date());
        $this->assertTrue($voce->refresh()->finito());
        $this->assertSame(0, Movimento::query()->count());
        $this->get(route('movimenti-ricorrenti.index'))->assertOk()->assertSee('Finito')->assertSee('4 da registrare');
    }

    public function test_recupera_le_date_perse_ma_non_piu_di_un_anno(): void
    {
        $this->voce(['giorno' => 5, 'prossima' => '2027-02-05']);
        $this->comando('2027-04-20');
        $this->assertSame(['2027-02-05', '2027-03-05', '2027-04-05'], $this->date());

        $this->comando('2029-04-20');
        $this->assertCount(3 + 12, $this->date());
        $this->assertNotContains('2027-05-05', $this->date());
        $this->assertContains('2029-04-05', $this->date());
        $this->assertSame('2029-05-05', MovimentoRicorrente::query()->sole()->prossima->toDateString());
    }

    public function test_voci_sospese_e_associazioni_spente_non_preparano_niente(): void
    {
        $sospesa = $this->voce(['attivo' => false]);
        $spenta = Associazione::factory()->create(['attiva' => false]);
        $this->voce(['associazione_id' => $spenta->id, 'categoria_id' => null]);
        $this->comando('2027-03-15');
        $this->assertSame(0, PropostaMovimento::allTenants()->count());

        // Chi la riaccende riparte da oggi, con il giorno di prima
        $this->get(route('movimenti-ricorrenti.edit', $sospesa))->assertOk()->assertSee('value="2027-03-31"', false);
        $this->put(route('movimenti-ricorrenti.update', $sospesa), $this->modulo(['prossima' => '2027-03-31', 'attivo' => 1]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->date());
        $this->assertTrue($sospesa->refresh()->attivo);
    }

    public function test_il_modulo_ricorda_il_giorno_e_prepara_subito_la_data_di_oggi(): void
    {
        $this->post(route('movimenti-ricorrenti.store'), $this->modulo(['prossima' => '2026-11-10']))->assertSessionHasErrors('prossima');
        $this->post(route('movimenti-ricorrenti.store'), $this->modulo(['categoria_id' => CategoriaMovimento::factory()->create(['associazione_id' => Associazione::factory()->create()->id])->id]))->assertSessionHasErrors('categoria_id');
        $this->post(route('movimenti-ricorrenti.store'), $this->modulo(['prossima' => '2027-01-10', 'tipo' => 'entrata']))->assertSessionHasNoErrors();
        $voce = MovimentoRicorrente::query()->sole();
        $this->assertSame(['uscita', 10, '2027-02-10'], [$voce->tipo, $voce->giorno, $voce->prossima->toDateString()]);
        $this->assertSame(['2027-01-10'], $this->date());

        // Fermo al 28 febbraio, il 30 resta un 30 finché non si cambia la data
        $voce->update(['giorno' => 30, 'prossima' => '2027-02-28']);
        $salva = fn (array $dati) => $this->put(route('movimenti-ricorrenti.update', $voce), $this->modulo($dati + ['attivo' => 1]))->assertSessionHasNoErrors();
        $salva(['prossima' => '2027-02-28', 'importo' => 510]);
        $this->assertSame(30, $voce->refresh()->giorno);
        $salva(['prossima' => '2027-02-15', 'fine_mese' => 1]);
        $this->assertSame([31, '2027-02-28'], [$voce->refresh()->giorno, $voce->prossima->toDateString()]);
        $salva(['prossima' => '2027-02-28']);
        $this->assertSame(28, $voce->refresh()->giorno);
    }

    public function test_un_clic_registra_e_due_clic_non_doppiano(): void
    {
        $conto = Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Banca', 'tipo' => 'banca', 'metodi' => 'bonifico', 'saldo_iniziale' => 0, 'saldo_dal' => '2026-01-01']);
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->voce(['natura' => AsdFiscoSettings::NATURA_COMMERCIALE]);
        $this->comando('2027-01-31');
        $proposta = PropostaMovimento::query()->sole();
        $this->get(route('prima-nota.index'))->assertOk()->assertSee('Da registrare')->assertSee('Affitto sede');

        $registra = fn () => $this->post(route('prima-nota.proposte.registra', $proposta), ['data' => '2027-02-02', 'importo' => '512.30']);
        $this->post(route('prima-nota.proposte.registra', $proposta), ['data' => '2027-02-02', 'importo' => '0'])->assertSessionHasErrors('importo', null, 'proposta');
        $registra()->assertSessionHasNoErrors();
        $registra()->assertSessionHasErrors('proposta', null, 'proposta');
        $this->post(route('prima-nota.proposte.salta', $proposta))->assertSessionHasErrors('proposta', null, 'proposta');

        $movimento = Movimento::query()->sole();
        $this->assertSame(['512.30', '2027-02-02', $conto->id, $this->affitti->id, 'commerciale', $this->admin->id, null], [$movimento->importo, $movimento->data->toDateString(), $movimento->conto_id, $movimento->categoria_id, $movimento->natura, $movimento->registrato_da, $movimento->origine_id]);
        $this->get(route('prima-nota.index'))->assertDontSee('data-da-registrare', false);

        // Come uno scritto a mano: si elimina, e la data torna da registrare
        $this->delete(route('prima-nota.destroy', $movimento))->assertSessionHasNoErrors();
        $this->assertSame([PropostaMovimento::DA_REGISTRARE, null], [$proposta->refresh()->stato, $proposta->movimento_id]);
        $this->post(route('prima-nota.proposte.salta', $proposta))->assertSessionHasNoErrors();
        $this->comando('2027-01-31');
        $this->assertSame(PropostaMovimento::SALTATA, PropostaMovimento::query()->sole()->stato);
    }

    public function test_automatica_solo_se_scelta_e_mai_in_un_esercizio_chiuso(): void
    {
        $this->voce(['descrizione' => 'A mano']);
        $this->voce(['descrizione' => 'Da solo', 'automatico' => true, 'giorno' => 15, 'prossima' => '2026-12-15']);
        Esercizio::query()->create(['associazione_id' => $this->associazione->id, 'dal' => '2026-01-01', 'al' => '2026-12-31', 'chiuso_il' => now(), 'chiuso_da' => $this->admin->id, 'rendiconto' => ['importi' => [], 'da_classificare' => ['numero' => 0, 'entrate' => 0, 'uscite' => 0]]]);
        $this->comando('2027-01-31');
        $this->comando('2027-01-31');

        $this->assertSame(['Da solo'], Movimento::query()->pluck('descrizione')->all());
        $this->assertSame('2027-01-15', Movimento::query()->sole()->data->toDateString());
        $chiusa = PropostaMovimento::query()->whereDate('data', '2026-12-15')->sole();
        $this->assertSame(PropostaMovimento::DA_REGISTRARE, $chiusa->stato);
        $this->post(route('prima-nota.proposte.registra', $chiusa), ['data' => '2026-12-15', 'importo' => 500])->assertSessionHasErrors('data', null, 'proposta');
        $this->assertSame(PropostaMovimento::DA_REGISTRARE, $chiusa->refresh()->stato);
        $this->post(route('prima-nota.proposte.registra', $chiusa), ['data' => '2027-01-02', 'importo' => 500])->assertSessionHasNoErrors();
        $this->assertSame(2, Movimento::query()->count());
    }

    public function test_automatica_non_doppia_un_movimento_gia_scritto(): void
    {
        $voce = $this->voce(['automatico' => true]);
        // Il bonifico del 29 è già in prima nota, scritto a mano o dalla banca
        $scritto = Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 500, 'data' => '2027-01-29', 'categoria_id' => $this->affitti->id]);
        $this->comando('2027-01-31');
        $this->assertSame([$scritto->id], Movimento::query()->pluck('id')->all());
        $this->assertSame(PropostaMovimento::DA_REGISTRARE, PropostaMovimento::query()->sole()->stato);
        $this->get(route('prima-nota.index'))->assertOk()->assertSee('un movimento uguale del 29/01/2027');

        // Un altro importo non conta, e nemmeno la data di un'altra voce uguale
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 499, 'data' => '2027-02-27', 'categoria_id' => $this->affitti->id]);
        $this->voce(['automatico' => true, 'descrizione' => 'Affitto palestra', 'prossima' => '2027-02-28']);
        $this->comando('2027-02-28');
        $this->assertSame(2, PropostaMovimento::query()->whereDate('data', '2027-02-28')->where('stato', PropostaMovimento::REGISTRATA)->count());
        $this->assertSame('2027-03-31', $voce->refresh()->prossima->toDateString());
    }

    public function test_il_movimento_di_un_altra_sede_non_conta_e_non_si_mostra(): void
    {
        $sede = fn (string $nome): string => Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome])->id;
        $nord = $sede('Nord');
        $this->voce(['automatico' => true, 'sede_id' => $nord]);
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 500, 'data' => '2027-01-29', 'categoria_id' => $this->affitti->id, 'sede_id' => $sede('Sud')]);
        $this->comando('2027-01-31');
        $this->assertSame(PropostaMovimento::REGISTRATA, PropostaMovimento::query()->sole()->stato);

        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 500, 'data' => '2027-02-26', 'categoria_id' => $this->affitti->id, 'sede_id' => $nord]);
        $this->comando('2027-02-28');
        $this->assertSame(1, PropostaMovimento::query()->daRegistrare()->count());
    }

    public function test_una_voce_finita_si_corregge_e_un_contratto_si_chiude_prima(): void
    {
        $voce = $this->voce(['fino_al' => '2027-01-31']);
        $this->comando('2027-01-31');
        $this->travelTo('2027-06-10 09:00:00');
        $this->entra();
        $salva = fn (array $dati) => $this->put(route('movimenti-ricorrenti.update', $voce), $this->modulo($dati + ['attivo' => 1]));
        $salva(['prossima' => '2027-02-28', 'fino_al' => '2027-01-31', 'importo' => 520])->assertSessionHasNoErrors();
        $this->assertSame(['520.00', true], [$voce->refresh()->importo, $voce->finito()]);
        $this->assertCount(1, $this->date());

        // Riaperta con una data vecchia riempirebbe la prima nota
        $salva(['prossima' => '2027-02-28'])->assertSessionHasErrors('prossima');
        $salva(['prossima' => '2027-06-30', 'fino_al' => '2027-12-31'])->assertSessionHasNoErrors();
        $this->assertFalse($voce->refresh()->finito());
        $salva(['prossima' => '2027-06-30', 'fino_al' => '2027-06-15'])->assertSessionHasNoErrors();
        $this->comando('2027-07-31');
        $this->assertCount(1, $this->date());
        $this->post(route('movimenti-ricorrenti.store'), $this->modulo(['prossima' => '2027-08-31', 'fino_al' => '2027-08-01']))->assertSessionHasErrors('fino_al');
    }

    public function test_la_categoria_di_una_voce_non_si_elimina_e_non_cambia_tipo(): void
    {
        // La pagina delle categorie c'è solo nella modalità ASD
        $this->attivaAsd($this->associazione);
        $this->voce();
        $this->delete(route('categorie-movimento.destroy', $this->affitti))->assertSessionHas('error', 'La categoria è usata da un movimento ricorrente e non si può eliminare.');
        $this->put(route('categorie-movimento.update', $this->affitti), ['nome' => 'Affitti', 'tipo' => 'entrata', 'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE])->assertSessionHasErrors('tipo');
        $this->assertSame('uscita', $this->affitti->fresh()->tipo);
    }

    public function test_una_riga_di_banca_conferma_la_data(): void
    {
        $this->voce();
        $this->voce(['descrizione' => 'Bolletta luce', 'importo' => 80, 'metodo' => null]);
        $this->voce(['descrizione' => 'Rimborso cassa', 'importo' => 33, 'metodo' => 'contanti']);
        $this->comando('2027-01-31');
        $riga = fn (string $testo, float $importo) => RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => '2027-02-01', 'importo' => $importo, 'descrizione' => $testo, 'impronta' => hash('sha256', $testo)]);
        $affitto = $riga('BONIFICO AFFITTO SEDE GENNAIO', -500);
        $luce = $riga('Addebito bolletta luce', -91.40);
        $riga('Prelievo', -33);
        $entrata = $riga('Affitto sede restituito', 500);

        $this->get(route('banca.index'))->assertOk()->assertSee('Da registrare: Affitto sede')->assertSee('Da registrare: Bolletta luce')->assertDontSee('Rimborso cassa');
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $movimento = Movimento::query()->sole();
        $this->assertSame([$movimento->id, '2027-02-01', 'bonifico'], [$affitto->refresh()->movimento_id, $movimento->data->toDateString(), $movimento->metodo]);

        $proposte = PropostaMovimento::query()->with('ricorrente')->get()->keyBy('ricorrente.descrizione');
        $this->post(route('banca.abbina', $entrata), ['proposta' => 'ricorrente:'.$proposte['Bolletta luce']->id])->assertSessionHasErrors('riga');
        $this->post(route('banca.abbina', $luce), ['proposta' => 'ricorrente:'.$proposte['Bolletta luce']->id])->assertSessionHasNoErrors();
        $this->assertSame(['91.40', 'bonifico'], [Movimento::query()->where('descrizione', 'Bolletta luce')->sole()->importo, Movimento::query()->where('descrizione', 'Bolletta luce')->sole()->metodo]);
        // Già registrata a mano: la riga resta libera
        $this->post(route('banca.abbina', $entrata), ['proposta' => 'ricorrente:'.$proposte['Affitto sede']->id])->assertSessionHasErrors('riga');
        $this->assertSame(RigaBanca::STATO_NUOVA, $entrata->refresh()->stato);
        $this->assertSame(2, Movimento::query()->count());
    }

    public function test_scadenzario_con_date_aperte_e_future(): void
    {
        $this->voce(['giorno' => 5, 'prossima' => '2027-01-05']);
        $this->comando('2027-01-10');
        $this->get(route('scadenzario.index', ['dal' => '2027-01-01', 'al' => '2027-03-31', 'tipo' => 'ricorrente']))->assertOk()
            ->assertSeeInOrder(['Da registrare: Affitto sede', '05/02/2027', '05/03/2027'])->assertDontSee('05/04/2027');
    }

    public function test_permessi_sedi_e_isolamento(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $generale = $this->voce(['descrizione' => 'Affitto generale']);
        $locale = $this->voce(['descrizione' => 'Affitto Padova', 'sede_id' => $sede->id]);
        $altra = Associazione::factory()->create();
        $estranea = $this->voce(['associazione_id' => $altra->id, 'descrizione' => 'Affitto altrui', 'categoria_id' => null]);
        $this->voce(['descrizione' => 'Affitto Verona', 'sede_id' => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Verona'])->id]);
        $this->comando('2027-01-31');
        $proposta = fn (MovimentoRicorrente $v) => PropostaMovimento::allTenants()->withoutGlobalScopes()->where('ricorrente_id', $v->id)->sole();
        $dati = ['data' => '2027-01-31', 'importo' => 500];

        $this->get(route('prima-nota.index'))->assertDontSee('Affitto altrui');
        $this->post(route('prima-nota.proposte.registra', $proposta($estranea)), $dati)->assertNotFound();
        $this->get(route('movimenti-ricorrenti.edit', $estranea))->assertNotFound();

        // Responsabile di sede: registra le date della sua, non cambia l'elenco
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->sedi()->sync([$sede->id]);
        $this->entra($responsabile);
        $this->get(route('prima-nota.index'))->assertOk()->assertSee('Affitto Padova')->assertSee('Affitto generale')->assertDontSee('Affitto Verona');
        $this->post(route('prima-nota.proposte.registra', $proposta($generale)), $dati)->assertForbidden();
        $this->post(route('prima-nota.proposte.registra', $proposta($locale)), $dati)->assertSessionHasNoErrors();
        $this->assertSame($sede->id, Movimento::query()->sole()->sede_id);
        $this->post(route('movimenti-ricorrenti.store'), $this->modulo(['sede_id' => $sede->id]))->assertForbidden();
        $this->delete(route('movimenti-ricorrenti.destroy', $locale))->assertForbidden();

        // Chi modifica ma non elimina può sospendere la voce
        $vice = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $vice->syncRoles(['vicepresidente']);
        $this->entra($vice);
        $this->get(route('movimenti-ricorrenti.index'))->assertOk()->assertSee('Modifica Affitto generale')->assertDontSee('Elimina Affitto generale');
        $this->delete(route('movimenti-ricorrenti.destroy', $generale))->assertForbidden();
        $this->put(route('movimenti-ricorrenti.update', $generale), $this->modulo(['prossima' => '2027-02-28']))->assertSessionHasNoErrors();
        $this->assertFalse($generale->refresh()->attivo);
        $this->entra();
        $this->get(route('movimenti-ricorrenti.index'))->assertSee('Elimina Affitto sede');
        $this->delete(route('movimenti-ricorrenti.destroy', $generale))->assertSessionHasNoErrors();
        $this->assertModelMissing($generale);
        $generale = $this->voce(['descrizione' => 'Affitto generale']);
        $this->comando('2027-01-31');

        $consigliere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $consigliere->syncRoles(['consigliere']);
        $this->entra($consigliere);
        $this->get(route('movimenti-ricorrenti.index'))->assertOk()->assertDontSee('Nuovo movimento ricorrente');
        $this->post(route('prima-nota.proposte.salta', $proposta($generale)))->assertForbidden();
        $this->entra($this->creaUtenteSenzaPermessi());
        $this->get(route('movimenti-ricorrenti.index'))->assertForbidden();
    }
}
