<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Utente;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Issue #116 — per una SSD l'IVA sulle categorie commerciali e la nota per
 * la detrazione partono accese, finché le impostazioni fiscali non sono
 * mai state salvate. Una scelta già fatta non si tocca, e un'ASD non
 * cambia nulla.
 */
class SsdFiscoPredefinitoTest extends TestCase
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
    }

    /** @param array<string, mixed> $extra */
    private function salva(string $tipo, bool $attiva = true, array $extra = []): TestResponse
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('configurazioni.asd'), [
                'attiva' => $attiva ? '1' : '0',
                'tipo_ente' => $tipo,
                'certificato_blocco_checkin' => 'nessuno',
                'certificato_eta_esenzione' => 6,
            ] + $extra);
    }

    private function fisco(): AsdFiscoSettings
    {
        return Associazione::query()->findOrFail($this->associazione->id)->asdFisco();
    }

    public function test_una_ssd_parte_con_iva_e_detrazione_accese(): void
    {
        $this->assertFalse(AsdFiscoSettings::giaSalvate($this->associazione));

        $this->salva('ssd')->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Per una SSD sono attive'));

        $this->assertTrue($this->fisco()->iva_attiva);
        $this->assertTrue($this->fisco()->detrazione_attiva);
        $this->assertTrue(AsdFiscoSettings::giaSalvate($this->associazione));
    }

    public function test_una_scelta_fiscale_gia_salvata_non_si_tocca(): void
    {
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => false, 'detrazione_attiva' => false]);

        $this->salva('ssd')->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $m) => ! str_contains($m, 'Per una SSD'));

        $this->assertFalse($this->fisco()->iva_attiva);
        $this->assertFalse($this->fisco()->detrazione_attiva);
    }

    public function test_un_asd_o_la_modalita_spenta_non_accendono_nulla(): void
    {
        $this->salva('asd')->assertSessionHasNoErrors();
        $this->assertFalse($this->fisco()->iva_attiva);
        $this->assertFalse($this->fisco()->detrazione_attiva);
        $this->assertFalse(AsdFiscoSettings::giaSalvate($this->associazione));

        $this->salva('ssd', attiva: false)->assertSessionHasNoErrors();
        $this->assertFalse($this->fisco()->iva_attiva);
        $this->assertFalse(AsdFiscoSettings::giaSalvate($this->associazione));

        // Accesa poi come SSD: ora sì, perché il fisco non è mai stato salvato
        $this->salva('ssd')->assertSessionHasNoErrors();
        $this->assertTrue($this->fisco()->iva_attiva);
    }

    public function test_il_modulo_spiega_la_scelta_per_la_ssd(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('Per una SSD, al primo salvataggio con la modalità attiva');
    }
}
