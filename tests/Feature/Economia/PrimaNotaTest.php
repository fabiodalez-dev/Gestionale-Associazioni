<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ContributoCinquePerMille;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\SpesaCinquePerMille;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Support\Media\CaricaAllegato;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * f.13 — Prima nota: CRUD, saldo progressivo, categorie seedate,
 * permessi e isolamento tenant.
 */
class PrimaNotaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
    }

    protected function categoriaEntrata(): CategoriaMovimento
    {
        return CategoriaMovimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    public function test_index_richiede_login(): void
    {
        $this->get(route('prima-nota.index'))->assertRedirect();
    }

    public function test_utente_senza_permessi_riceve_403(): void
    {
        $this->actingAs($this->creaUtenteSenzaPermessi())
            ->get(route('prima-nota.index'))
            ->assertForbidden();
    }

    public function test_al_primo_accesso_le_categorie_vengono_seedate_per_il_tenant(): void
    {
        $this->assertSame(0, CategoriaMovimento::allTenants()->count());

        $this->actingAs($this->admin)->get(route('prima-nota.index'))->assertOk();

        $this->assertSame(
            count(PrimaNotaService::CATEGORIE_DEFAULT),
            CategoriaMovimento::allTenants()->where('associazione_id', $this->associazione->id)->count()
        );

        // Secondo accesso: nessun duplicato
        $this->actingAs($this->admin)->get(route('prima-nota.index'))->assertOk();

        $this->assertSame(
            count(PrimaNotaService::CATEGORIE_DEFAULT),
            CategoriaMovimento::allTenants()->where('associazione_id', $this->associazione->id)->count()
        );
    }

    public function test_index_mostra_solo_i_movimenti_del_proprio_tenant(): void
    {
        Movimento::factory()->count(2)->create(['associazione_id' => $this->associazione->id]);

        $altra = Associazione::factory()->create();
        Movimento::factory()->create(['associazione_id' => $altra->id]);

        $response = $this->actingAs($this->admin)->get(route('prima-nota.index'));

        $response->assertOk();
        $response->assertViewHas('movimenti', fn ($movimenti) => $movimenti->total() === 2);
    }

    public function test_saldo_progressivo_calcolato_correttamente(): void
    {
        Movimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
            'importo' => 100,
            'data' => '2026-01-10',
        ]);
        Movimento::factory()->uscita()->create([
            'associazione_id' => $this->associazione->id,
            'importo' => 30,
            'data' => '2026-01-20',
        ]);

        $response = $this->actingAs($this->admin)->get(route('prima-nota.index'));

        $response->assertOk();
        $response->assertViewHas('saldoTotale', 70.0);

        $saldi = $response->viewData('saldi');
        $movimenti = $response->viewData('movimenti');

        // Ordinati per data desc: la riga più recente porta il saldo totale
        $this->assertEqualsWithDelta(70.0, $saldi[$movimenti[0]->id], 0.001);
        $this->assertEqualsWithDelta(100.0, $saldi[$movimenti[1]->id], 0.001);
    }

    public function test_store_crea_movimento_manuale_nel_tenant_corrente(): void
    {
        $categoria = $this->categoriaEntrata();

        $response = $this->actingAs($this->admin)->post(route('prima-nota.store'), [
            'tipo' => Movimento::TIPO_ENTRATA,
            'importo' => '50.00',
            'data' => '2026-06-01',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Contributo libero',
            'metodo' => 'contanti',
        ]);

        $response->assertRedirect(route('prima-nota.index'));

        $this->assertDatabaseHas('movimenti', [
            'associazione_id' => $this->associazione->id,
            'tipo' => Movimento::TIPO_ENTRATA,
            'descrizione' => 'Contributo libero',
            'registrato_da' => $this->admin->id,
        ]);
    }

    public function test_store_rifiuta_categoria_di_altro_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $categoriaAltrui = CategoriaMovimento::factory()->entrata()->create([
            'associazione_id' => $altra->id,
        ]);

        $response = $this->actingAs($this->admin)->post(route('prima-nota.store'), [
            'tipo' => Movimento::TIPO_ENTRATA,
            'importo' => '50.00',
            'data' => '2026-06-01',
            'categoria_id' => $categoriaAltrui->id,
        ]);

        $response->assertSessionHasErrors('categoria_id');
        $this->assertSame(0, Movimento::allTenants()->count());
    }

    public function test_store_rifiuta_categoria_di_tipo_incoerente(): void
    {
        $categoriaUscita = CategoriaMovimento::factory()->uscita()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $response = $this->actingAs($this->admin)->post(route('prima-nota.store'), [
            'tipo' => Movimento::TIPO_ENTRATA,
            'importo' => '50.00',
            'data' => '2026-06-01',
            'categoria_id' => $categoriaUscita->id,
        ]);

        $response->assertSessionHasErrors('categoria_id');
    }

    public function test_update_movimento_manuale(): void
    {
        $categoria = $this->categoriaEntrata();
        $movimento = Movimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
            'categoria_id' => $categoria->id,
        ]);

        $response = $this->actingAs($this->admin)->put(route('prima-nota.update', $movimento), [
            'tipo' => Movimento::TIPO_ENTRATA,
            'importo' => '99.50',
            'data' => '2026-06-02',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Aggiornato',
        ]);

        $response->assertRedirect(route('prima-nota.index'));

        $this->assertDatabaseHas('movimenti', [
            'id' => $movimento->id,
            'descrizione' => 'Aggiornato',
            'importo' => 99.50,
        ]);
    }

    public function test_movimento_automatico_non_modificabile_ne_eliminabile(): void
    {
        $categoria = $this->categoriaEntrata();
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['data_pagamento' => OraItaliana::oggi()->toDateString()]);

        $movimento = Movimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
            'categoria_id' => $categoria->id,
            'origine_type' => $quota->getMorphClass(),
            'origine_id' => $quota->id,
        ]);

        $this->actingAs($this->admin)->put(route('prima-nota.update', $movimento), [
            'tipo' => Movimento::TIPO_ENTRATA,
            'importo' => '1.00',
            'data' => '2026-06-02',
            'categoria_id' => $categoria->id,
        ])->assertRedirect(route('prima-nota.index'));

        $this->assertDatabaseHas('movimenti', ['id' => $movimento->id, 'importo' => $movimento->importo]);

        $this->actingAs($this->admin)->delete(route('prima-nota.destroy', $movimento))
            ->assertRedirect(route('prima-nota.index'));

        $this->assertDatabaseHas('movimenti', ['id' => $movimento->id]);
    }

    public function test_destroy_elimina_movimento_manuale(): void
    {
        $movimento = Movimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $this->actingAs($this->admin)->delete(route('prima-nota.destroy', $movimento))
            ->assertRedirect(route('prima-nota.index'));

        $this->assertDatabaseMissing('movimenti', ['id' => $movimento->id]);
    }

    public function test_movimento_di_altro_tenant_non_raggiungibile(): void
    {
        $altra = Associazione::factory()->create();
        $movimentoAltrui = Movimento::factory()->entrata()->create(['associazione_id' => $altra->id]);

        $this->actingAs($this->admin)
            ->delete(route('prima-nota.destroy', $movimentoAltrui->id))
            ->assertNotFound();

        $this->assertDatabaseHas('movimenti', ['id' => $movimentoAltrui->id]);
    }

    public function test_giustificativi_filtro_e_zip_dell_anno(): void
    {
        Storage::fake('media_private');
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $categoria = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita']);
        $dati = ['tipo' => 'uscita', 'importo' => 12.5, 'data' => '2026-03-05', 'categoria_id' => $categoria->id];
        $pdf = fn (string $nome) => UploadedFile::fake()->createWithContent($nome, "%PDF-1.4\n%{$nome}\n%%EOF");

        $this->post(route('prima-nota.store'), $dati + ['descrizione' => 'Male', 'file' => [UploadedFile::fake()->createWithContent('x.php', '<?php echo 1;')]])->assertSessionHasErrors('file.0');
        $this->assertSame(0, Movimento::query()->count());
        $this->get(route('prima-nota.giustificativi', ['anno' => 2026]))->assertRedirect(route('prima-nota.index'))->assertSessionHas('error');

        $this->post(route('prima-nota.store'), $dati + ['descrizione' => 'Carta e penne', 'file' => [$pdf('scontrino.pdf'), $pdf('retro.pdf')]])->assertSessionHasNoErrors();
        $movimento = Movimento::query()->firstOrFail();
        $this->assertCount(2, $movimento->getMedia('allegati'));
        $this->put(route('prima-nota.update', $movimento), ['data' => '2026-03-06', 'descrizione' => 'Carta e penne', 'file' => [$pdf('terzo.pdf')]] + $dati)->assertSessionHasNoErrors();
        $this->assertCount(3, $movimento->fresh()->getMedia('allegati'));
        $this->get(route('allegati.index', ['movimenti', $movimento]))->assertOk()->assertSee('scontrino.pdf')->assertSee('Carta e penne');

        // Il rimborso pagato porta i suoi giustificativi; l'uscita senza file resta nel filtro
        $rimborso = RimborsoSpese::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'descrizione' => 'Treno', 'voci' => [], 'totale' => 9, 'stato' => RimborsoSpese::STATO_PAGATO]);
        CaricaAllegato::su($rimborso, $pdf('biglietto.pdf'));
        $daRimborso = Movimento::create(['descrizione' => 'Rimborso treno', 'data' => '2026-04-01', 'origine_type' => $rimborso->getMorphClass(), 'origine_id' => $rimborso->id] + $dati);
        $senza = Movimento::create(['descrizione' => '=cmd()', 'data' => '2026-05-01'] + $dati);
        Movimento::create(['descrizione' => 'Anno prima', 'data' => '2025-05-01'] + $dati);
        $this->get(route('prima-nota.index', ['giustificativi' => 'senza', 'dal' => '2026-01-01']))->assertOk()
            ->assertViewHas('movimenti', fn ($m) => $m->pluck('id')->all() === [$senza->id]);
        $this->get(route('prima-nota.index'))->assertOk()->assertSee(route('allegati.index', ['rimborsi', $rimborso->id]), false);

        $file = $this->get(route('prima-nota.giustificativi', ['anno' => 2026]))->assertOk()->assertDownload('giustificativi-2026.zip')->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        $nomi = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $this->assertSame(['2026-03-06_0001-1_carta-e-penne.pdf', '2026-03-06_0001-2_carta-e-penne.pdf', '2026-03-06_0001-3_carta-e-penne.pdf', '2026-04-01_0002-1_rimborso-treno.pdf', 'elenco.csv'], $nomi);
        $this->assertStringContainsString('biglietto.pdf', (string) $zip->getFromName($nomi[3]));
        $elenco = (string) $zip->getFromName('elenco.csv');
        $this->assertStringContainsString("'=cmd()", $elenco);
        $this->assertStringNotContainsString('Anno prima', $elenco);
        $zip->close();

        // Un'eliminazione rifiutata non tocca i file
        $contributo = ContributoCinquePerMille::query()->create(['associazione_id' => $this->associazione->id, 'anno_finanziario' => 2024, 'importo' => 100, 'data_percezione' => '2026-01-10']);
        SpesaCinquePerMille::query()->create(['associazione_id' => $this->associazione->id, 'contributo_id' => $contributo->id, 'movimento_id' => $movimento->id, 'macrovoce' => 'acquisto', 'importo' => 5]);
        $this->delete(route('prima-nota.destroy', $movimento))->assertSessionHasErrors('movimento');
        $this->assertCount(3, $movimento->fresh()->getMedia('allegati'));
        Storage::disk('media_private')->assertExists($movimento->fresh()->getFirstMedia('allegati')->getPathRelativeToRoot());

        // Un'altra associazione non vede né scarica
        $altra = Associazione::factory()->create();
        $altroAdmin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $altroAdmin->assignRole('admin_associazione');
        $this->actingAs($altroAdmin)->withSession(['associazione_id' => $altra->id]);
        $this->get(route('allegati.index', ['movimenti', $movimento]))->assertNotFound();
        $this->get(route('prima-nota.giustificativi', ['anno' => 2026]))->assertRedirect(route('prima-nota.index'));
        $this->actingAs($this->creaUtenteSenzaPermessi())->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('prima-nota.giustificativi', ['anno' => 2026]))->assertForbidden();
    }
}
