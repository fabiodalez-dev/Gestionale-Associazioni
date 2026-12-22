<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Utente;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6 — impostazioni fiscali della modalità ASD/SSD: testi
 * vuoti o neutri di default, segnalati come da far verificare al
 * consulente; normalizzazione e salvataggio dalle configurazioni.
 */
class AsdFiscoSettingsTest extends TestCase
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

    private function come(?Utente $utente = null): static
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    public function test_default_vuoti_o_neutri(): void
    {
        $fisco = $this->associazione->asdFisco();

        $this->assertFalse($fisco->detrazione_attiva);
        $this->assertSame(AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO, $fisco->detrazione_testo);
        $this->assertSame(AsdFiscoSettings::ATTIVITA_PREDEFINITA, $fisco->detrazione_attivita);
        $this->assertSame([5, 18], [$fisco->detrazione_eta_min, $fisco->detrazione_eta_max]);
        $this->assertSame([Quota::CATEGORIA_CORSO, Quota::CATEGORIA_CARNET], $fisco->detrazione_categorie);
        $this->assertSame([], $fisco->detrazione_metodi_esclusi, 'Nessuna esclusione aggiuntiva di default');
        $this->assertSame("Documento non valido ai fini fiscali se non accompagnato dalle registrazioni contabili dell'associazione.", $fisco->ricevuta_piede);
        $this->assertFalse($fisco->iva_attiva);
        $this->assertSame(22.0, $fisco->aliquota_iva_default);
        $this->assertSame('', $fisco->nota_commerciale);
    }

    public function test_normalizzazione_e_isolamento_per_associazione(): void
    {
        $this->associazione->asdFisco()->aggiorna([
            'detrazione_eta_min' => 20,
            'detrazione_eta_max' => '8',
            'detrazione_categorie' => ['corso', 'inventata', 'centro_estivo'],
            'detrazione_metodi_esclusi' => ['bitcoin', 'carta'],
            'aliquota_iva_default' => '150',
            'detrazione_testo' => "  riga\r\naltra  ",
            'ricevuta_piede' => '',
        ]);
        $fisco = $this->associazione->fresh()->asdFisco();

        $this->assertSame([8, 20], [$fisco->detrazione_eta_min, $fisco->detrazione_eta_max]);
        $this->assertSame(['corso', 'centro_estivo'], $fisco->detrazione_categorie);
        $this->assertSame(['carta'], $fisco->detrazione_metodi_esclusi);
        $this->assertSame(22.0, $fisco->aliquota_iva_default);
        $this->assertSame("riga\naltra", $fisco->detrazione_testo);
        $this->assertSame('', $fisco->ricevuta_piede, 'Un piede salvato vuoto resta vuoto');

        $altra = Associazione::factory()->create();
        $this->assertSame(AsdFiscoSettings::PIEDE_PREDEFINITO, $altra->asdFisco()->ricevuta_piede);
        $this->assertSame([], $altra->asdFisco()->detrazione_metodi_esclusi);
    }

    /**
     * Le associazioni che avevano salvato il testo vuoto (prima non c'era un
     * testo proposto) ricevono quello proposto.
     */
    public function test_un_testo_gia_salvato_vuoto_diventa_quello_proposto(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_testo' => 'Provvisorio']);
        $aggiornate = DB::table('settings')
            ->where('associazione_id', $this->associazione->id)
            ->where('group', 'asd_fisco')
            ->whereIn('name', ['detrazione_testo', 'detrazione_attivita'])
            ->update(['payload' => json_encode('')]);
        $this->assertGreaterThanOrEqual(1, $aggiornate);

        $fisco = Associazione::query()->findOrFail($this->associazione->id)->asdFisco();
        $this->assertSame(AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO, $fisco->detrazione_testo);
        $this->assertSame(AsdFiscoSettings::ATTIVITA_PREDEFINITA, $fisco->detrazione_attivita);
    }

    public function test_la_sezione_avvisa_di_far_verificare_i_testi_al_consulente(): void
    {
        $this->associazione->forceFill(['partita_iva' => null])->save();
        $this->attivaAsd($this->associazione);

        $this->come()->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertSee('data-sezione="asd-fisco"', false)
            ->assertSee('Da far verificare al consulente.')
            ->assertSee('Testo proposto con i dati chiesti dal DM 28/03/2007')
            ->assertSee('{pagante}')
            ->assertSee('{attivita}')
            ->assertSee('{data_nascita}')
            ->assertSee("Serve la partita IVA nei dati dell'associazione.", false)
            ->assertSee('id="fisco_testo" name="detrazione_testo" rows="4" maxlength="2000">'.e(AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO).'</textarea>', false)
            ->assertSee('name="detrazione_attivita"', false);
    }

    public function test_salvataggio_dalle_configurazioni(): void
    {
        $this->associazione->forceFill(['partita_iva' => '01234567890'])->save();
        $this->attivaAsd($this->associazione);

        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_attiva' => '1',
            'detrazione_testo' => 'Testo {importo}',
            'detrazione_attivita' => ' Nuoto ',
            'detrazione_eta_min' => 6,
            'detrazione_eta_max' => 17,
            'detrazione_categorie' => ['centro_estivo'],
            'detrazione_metodi_esclusi' => ['contanti', 'altro'],
            'ricevuta_piede' => 'Piede scelto',
            'iva_attiva' => '1',
            'aliquota_iva_default' => '10',
            'nota_commerciale' => 'Nota commerciale',
        ])->assertSessionHasNoErrors()->assertRedirect(route('configurazioni.index', ['section' => 'asd']));

        $fisco = $this->associazione->fresh()->asdFisco();
        $this->assertTrue($fisco->detrazione_attiva);
        $this->assertSame('Testo {importo}', $fisco->detrazione_testo);
        $this->assertSame('Nuoto', $fisco->detrazione_attivita);
        $this->assertSame([6, 17], [$fisco->detrazione_eta_min, $fisco->detrazione_eta_max]);
        $this->assertSame(['centro_estivo'], $fisco->detrazione_categorie);
        $this->assertSame(['contanti', 'altro'], $fisco->detrazione_metodi_esclusi);
        $this->assertSame('Piede scelto', $fisco->ricevuta_piede);
        $this->assertTrue($fisco->iva_attiva);
        $this->assertSame(10.0, $fisco->aliquota_iva_default);
        $this->assertSame('Nota commerciale', $fisco->nota_commerciale);
        $this->assertTrue($this->associazione->fresh()->ivaApplicabile());
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->assertFalse($this->associazione->fresh()->ivaApplicabile(), 'IVA solo con la modalità attiva');
        $this->attivaAsd($this->associazione);

        // Caselle tutte deselezionate: elenchi vuoti, non i default
        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => 22,
        ])->assertSessionHasNoErrors();
        $fisco = $this->associazione->fresh()->asdFisco();
        $this->assertSame([], $fisco->detrazione_categorie);
        $this->assertSame([], $fisco->detrazione_metodi_esclusi);
        $this->assertFalse($fisco->detrazione_attiva);
        $this->assertSame('', $fisco->ricevuta_piede);
        $this->assertSame(AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO, $fisco->detrazione_testo, 'Testo vuoto: quello proposto');
        $this->assertSame(AsdFiscoSettings::ATTIVITA_PREDEFINITA, $fisco->detrazione_attivita);
    }

    public function test_validazione_e_autorizzazione(): void
    {
        $this->attivaAsd($this->associazione);
        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_attiva' => '1',
            'detrazione_testo' => str_repeat('x', 2001),
            'detrazione_attivita' => str_repeat('x', 151),
            'detrazione_eta_min' => 10,
            'detrazione_eta_max' => 5,
            'detrazione_categorie' => ['inventata'],
            'detrazione_metodi_esclusi' => ['bitcoin'],
            'aliquota_iva_default' => 0,
            'ricevuta_piede' => str_repeat('x', 2001),
        ])->assertSessionHasErrors([
            'detrazione_testo', 'detrazione_attivita', 'detrazione_eta_max', 'detrazione_categorie.0', 'detrazione_metodi_esclusi.0', 'aliquota_iva_default', 'ricevuta_piede',
        ]);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $this->come($operatore)->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => 22,
        ])->assertForbidden();
    }

    /**
     * Pullfrog su #84: le rotte del fisco e del prolungamento delle tessere
     * sono dietro il middleware 'asd', come le altre pagine della modalità.
     * Spenta: 404 e niente salvato; la sezione non mostra il form del fisco.
     */
    public function test_a_modalita_spenta_fisco_e_prolungamento_rispondono_404(): void
    {
        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_testo' => 'Non deve arrivare', 'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => 22,
        ])->assertNotFound();
        $this->assertSame(AsdFiscoSettings::TESTO_DETRAZIONE_PREDEFINITO, $this->associazione->fresh()->asdFisco()->detrazione_testo);

        $this->come()->post(route('configurazioni.asd.prolunga-tessere'))->assertNotFound();

        $this->come()->get(route('configurazioni.index', ['section' => 'asd']))
            ->assertOk()
            ->assertDontSee('data-sezione="asd-fisco"', false)
            ->assertDontSee(route('configurazioni.asd.fisco'), false);
    }
}
