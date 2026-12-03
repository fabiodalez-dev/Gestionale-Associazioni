<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\CategoriaSocio;
use App\Models\GruppoDinamico;
use App\Models\SavedFilter;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Settings\ModuliSettings;
use App\Support\RiferimentiOrfani;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #63: configurazioni che puntano a dati eliminati.
 */
class RiferimentiOrfaniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
    }

    private function rilevatore(): RiferimentiOrfani
    {
        return app(RiferimentiOrfani::class);
    }

    public function test_gruppo_eliminato_nel_preset_non_mostra_nessun_socio(): void
    {
        Socio::factory()->count(2)->create(['associazione_id' => $this->associazione->id]);
        $gruppo = GruppoDinamico::create(['associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Milanesi', 'filtri_json' => ['citta' => 'Milano']]);
        $preset = SavedFilter::create([
            'associazione_id' => $this->associazione->id,
            'user_id' => $this->admin->id,
            'scope' => 'soci',
            'name' => 'Solo milanesi',
            'params_json' => ['gruppo_id' => $gruppo->id],
        ]);
        $gruppo->delete();

        $this->assertSame(['gruppo_id' => [$gruppo->id]], $this->rilevatore()->perAssociazione($this->associazione->id)['preset_soci'][0]['campi']);

        $this->actingAs($this->admin)->get('/soci?ajax=1&gruppo_id='.$gruppo->id)
            ->assertOk()
            ->assertJsonPath('count', 0);

        $this->actingAs($this->admin)->get('/soci?preset_id='.$preset->id)
            ->assertOk()
            ->assertSee('data-riferimenti-orfani', false)
            ->assertSee('(eliminato)');
    }

    public function test_preset_con_sede_categoria_e_nucleo_eliminati(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $categoria = CategoriaSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Junior']);
        SavedFilter::create([
            'associazione_id' => $this->associazione->id,
            'scope' => 'soci',
            'name' => 'Junior di Padova',
            'params_json' => ['sede_id' => $sede->id, 'categoria_ids' => [$categoria->id], 'nucleo' => 'con'],
        ]);
        $this->assertSame([], $this->rilevatore()->perAssociazione($this->associazione->id)['preset_soci']);

        $sede->delete();
        $categoria->delete();

        $campi = $this->rilevatore()->perAssociazione($this->associazione->id)['preset_soci'][0]['campi'];
        $this->assertSame([$sede->id], $campi['sede_id']);
        $this->assertSame([$categoria->id], $campi['categoria_ids']);
        $this->assertArrayNotHasKey('nucleo', $campi);
    }

    public function test_gruppo_dinamico_con_tipo_socio_eliminato(): void
    {
        $tipo = TipoSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Ordinario']);
        GruppoDinamico::create(['associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Ordinari', 'filtri_json' => ['tipo_socio_id' => $tipo->id]]);
        $tipo->delete();

        $gruppi = $this->rilevatore()->perAssociazione($this->associazione->id)['gruppi_dinamici'];
        $this->assertSame('Ordinari', $gruppi[0]['nome']);
        $this->assertSame(['tipo_socio_id' => [$tipo->id]], $gruppi[0]['campi']);

        $this->actingAs($this->admin)->get(route('config-gruppi.index'))
            ->assertOk()
            ->assertSee('tipo socio eliminato');
    }

    public function test_operatore_con_sedi_eliminate_non_appare_come_tutte_le_sedi(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ugo']);
        $operatore->assignRole(Utente::RUOLO_OPERATORE);
        $operatore->assegnaSedi([$sede->id]);
        $this->assertTrue($operatore->fresh()->limitato_sedi);

        $sede->delete();

        $this->assertSame([['id' => $operatore->id, 'nome' => 'Ugo']], $this->rilevatore()->perAssociazione($this->associazione->id)['operatori_senza_sedi']);

        $this->actingAs($this->admin)->get('/ruoli')
            ->assertOk()
            ->assertSee('Sedi assegnate eliminate: nessun accesso');
    }

    public function test_campi_personalizzati_della_preiscrizione_eliminati(): void
    {
        $campo = CampoPersonalizzato::create(['associazione_id' => $this->associazione->id, 'nome_campo' => 'Taglia', 'tipo_campo' => 'text', 'ordine' => 0]);
        ModuliSettings::per($this->associazione)->aggiorna(['campi_personalizzati_preiscrizione' => [$campo->id]]);
        $this->assertSame([], $this->rilevatore()->campiPreiscrizione($this->associazione->id));

        $campo->delete();

        $this->assertSame([$campo->id], $this->rilevatore()->campiPreiscrizione($this->associazione->id));
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'moduli']))
            ->assertOk()
            ->assertSee('data-campi-eliminati', false);
    }

    public function test_conta_per_tipo_e_isolamento_tra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $tipo = TipoSocio::create(['associazione_id' => $altra->id, 'nome' => 'Ordinario']);
        // Il gruppo di questa associazione punta a un tipo socio di un'altra: è orfano qui
        GruppoDinamico::create(['associazione_id' => $this->associazione->id, 'nome_gruppo' => 'X', 'filtri_json' => ['tipo_socio_id' => $tipo->id]]);

        $conta = $this->rilevatore()->conta($this->associazione->id);
        $this->assertSame(1, $conta['gruppi_dinamici']);
        $this->assertSame(1, $conta['totale']);
        $this->assertSame(0, $this->rilevatore()->conta($altra->id)['totale']);
    }
}
