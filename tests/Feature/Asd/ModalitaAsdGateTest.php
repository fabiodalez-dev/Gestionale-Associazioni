<?php

namespace Tests\Feature\Asd;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — la modalità ASD/SSD si accende dalla configurazione (solo chi
 * gestisce le impostazioni); spenta, le sue pagine rispondono 404 e il
 * gruppo "Sport" non compare nel menu.
 */
class ModalitaAsdGateTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    public function test_spenta_le_pagine_rispondono_404_e_il_menu_sport_non_compare(): void
    {
        $this->actingAs($this->admin)->get('/certificati-medici')->assertNotFound();
        $this->actingAs($this->admin)->get('/certificati-medici/export')->assertNotFound();

        $this->actingAs($this->admin)->get('/dashboard')
            ->assertOk()
            ->assertDontSee('data-gruppo="sport"', false)
            ->assertDontSee('data-widget="certificati-medici"', false);
    }

    public function test_attiva_le_pagine_rispondono_e_il_menu_sport_compare(): void
    {
        $this->attivaAsd($this->associazione);

        $this->actingAs($this->admin)->get('/certificati-medici')->assertOk()->assertSee('Certificati medici');
        $this->actingAs($this->admin)->get('/dashboard')
            ->assertOk()
            ->assertSee('data-gruppo="sport"', false)
            ->assertSee(route('certificati-medici.index'), false);
    }

    public function test_la_modalita_di_un_altra_associazione_non_apre_le_pagine(): void
    {
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);

        $this->actingAs($this->admin)->get('/certificati-medici')->assertNotFound();
    }

    public function test_l_admin_attiva_la_modalita_dalla_configurazione(): void
    {
        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertSee('Modalità ASD/SSD')
            ->assertSee('Attiva la modalità ASD/SSD');

        $this->actingAs($this->admin)->post(route('configurazioni.asd'), [
            'attiva' => '1',
            'tipo_ente' => 'ssd',
            'certificati_promemoria_prima' => '60, 15',
            'certificati_promemoria_dopo' => '',
            'certificato_blocco_checkin' => 'avviso',
            'certificato_eta_esenzione' => '0',
        ])->assertRedirect(route('configurazioni.index', ['section' => 'asd']))->assertSessionHas('success');

        $asd = $this->associazione->fresh()->asd();
        $this->assertTrue($asd->attiva);
        $this->assertSame('ssd', $asd->tipo_ente);
        $this->assertSame([60, 15], $asd->certificati_promemoria_prima);
        $this->assertSame([], $asd->certificati_promemoria_dopo);
        $this->assertSame('avviso', $asd->certificato_blocco_checkin);
        $this->assertSame(0, $asd->certificato_eta_esenzione);
    }

    public function test_configurazione_di_corsi_e_carnet(): void
    {
        $base = [
            'attiva' => '1',
            'tipo_ente' => 'asd',
            'certificati_promemoria_prima' => '30',
            'certificati_promemoria_dopo' => '1',
            'certificato_blocco_checkin' => 'blocco',
            'certificato_eta_esenzione' => '6',
        ];

        $this->actingAs($this->admin)->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()->assertSee('Il controllo vale')->assertSee('Lezione senza ingressi');

        $this->actingAs($this->admin)->post(route('configurazioni.asd'), $base + [
            'certificato_blocco_ambito' => 'solo_lezioni',
            'carnet_senza_ingressi' => 'blocco',
            'carnet_scala_al_kiosk' => '1',
        ])->assertSessionHasNoErrors();
        $asd = $this->associazione->fresh()->asd();
        $this->assertSame('solo_lezioni', $asd->certificato_blocco_ambito);
        $this->assertSame('blocco', $asd->carnet_senza_ingressi);
        $this->assertTrue($asd->carnet_scala_al_kiosk);

        // Form di una versione precedente, senza i nuovi campi: restano quelli salvati
        $this->actingAs($this->admin)->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $asd = $this->associazione->fresh()->asd();
        $this->assertSame('solo_lezioni', $asd->certificato_blocco_ambito);
        $this->assertTrue($asd->carnet_scala_al_kiosk);

        // Interruttore spento (il campo nascosto invia 0)
        $this->actingAs($this->admin)->post(route('configurazioni.asd'), $base + ['carnet_scala_al_kiosk' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($this->associazione->fresh()->asd()->carnet_scala_al_kiosk);

        $this->actingAs($this->admin)->post(route('configurazioni.asd'), $base + ['certificato_blocco_ambito' => 'mai', 'carnet_senza_ingressi' => 'forse'])
            ->assertSessionHasErrors(['certificato_blocco_ambito', 'carnet_senza_ingressi']);
    }

    public function test_valori_non_validi_rifiutati(): void
    {
        $this->actingAs($this->admin)->from(route('configurazioni.index', ['section' => 'asd']))->post(route('configurazioni.asd'), [
            'attiva' => '1',
            'tipo_ente' => 'spa',
            'certificati_promemoria_prima' => 'trenta',
            'certificato_blocco_checkin' => 'forse',
            'certificato_eta_esenzione' => '30',
        ])->assertSessionHasErrors(['tipo_ente', 'certificati_promemoria_prima', 'certificato_blocco_checkin', 'certificato_eta_esenzione']);

        $this->assertFalse($this->associazione->fresh()->asd()->attiva);
    }

    public function test_l_operatore_non_cambia_la_configurazione(): void
    {
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');

        $this->actingAs($operatore)->post(route('configurazioni.asd'), [
            'attiva' => '1',
            'tipo_ente' => 'asd',
            'certificato_blocco_checkin' => 'blocco',
            'certificato_eta_esenzione' => '6',
        ])->assertForbidden();

        $this->assertFalse($this->associazione->fresh()->asd()->attiva);
    }

    public function test_senza_permesso_sui_documenti_niente_elenco_ne_menu(): void
    {
        $this->attivaAsd($this->associazione);
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);

        $this->actingAs($volontario)->get('/certificati-medici')->assertForbidden();
        $this->actingAs($volontario)->get('/certificati-medici/export')->assertForbidden();
        $this->actingAs($volontario)->get('/dashboard')->assertOk()->assertDontSee('data-gruppo="sport"', false);
    }

    public function test_flag_nell_health_dell_api(): void
    {
        $this->attivaAsd($this->associazione);
        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => 'sk_test_asd_health_000000000000000000000000000000000001',
            'nome' => 'Chiave health',
            'permessi' => ['eventi:read'],
            'attiva' => true,
        ]);

        $this->getJson('/api/v1/health', ['X-API-Key' => 'sk_test_asd_health_000000000000000000000000000000000001'])
            ->assertOk()
            ->assertJsonPath('moduli.flag.asd', true);
    }
}
