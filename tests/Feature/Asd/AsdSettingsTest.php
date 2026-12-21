<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Settings\AsdSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Issue #83 — impostazioni della modalità ASD/SSD: default, isolamento tra
 * associazioni, normalizzazione dei valori.
 */
class AsdSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_modalita_spenta_e_valori_predefiniti(): void
    {
        $asd = Associazione::factory()->create()->asd();

        $this->assertFalse($asd->attiva);
        $this->assertSame(AsdSettings::TIPO_ASD, $asd->tipo_ente);
        $this->assertSame([30, 7], $asd->certificati_promemoria_prima);
        $this->assertSame([1], $asd->certificati_promemoria_dopo);
        $this->assertSame(AsdSettings::CHECKIN_NESSUNO, $asd->certificato_blocco_checkin);
        $this->assertSame(6, $asd->certificato_eta_esenzione);
        $this->assertSame(30, $asd->giorniInScadenza());
        $this->assertSame([], AsdSettings::colonne());
    }

    public function test_le_impostazioni_sono_per_associazione(): void
    {
        $prima = Associazione::factory()->create();
        $seconda = Associazione::factory()->create();

        $prima->asd()->aggiorna(['attiva' => true, 'tipo_ente' => 'ssd', 'certificato_blocco_checkin' => 'blocco']);

        $this->assertTrue(AsdSettings::per($prima->fresh())->attiva);
        $this->assertSame('ssd', AsdSettings::per($prima->fresh())->tipo_ente);
        $this->assertFalse(AsdSettings::per($seconda->fresh())->attiva);
        $this->assertSame('nessuno', AsdSettings::per($seconda->fresh())->certificato_blocco_checkin);
        // Nessuna colonna toccata su associazioni
        $this->assertDatabaseHas('settings', ['group' => 'asd', 'name' => 'attiva']);
    }

    public function test_normalizzazione_dei_valori(): void
    {
        $associazione = Associazione::factory()->create();

        $asd = $associazione->asd()->aggiorna([
            'tipo_ente' => 'spa',
            'certificati_promemoria_prima' => '7, 30; 30 0 999 abc',
            'certificati_promemoria_dopo' => [15, '1', 15],
            'certificato_blocco_checkin' => 'forse',
            'certificato_eta_esenzione' => 40,
        ]);

        $this->assertSame('asd', $asd->tipo_ente);
        // 0 = il giorno della scadenza, ammesso solo prima
        $this->assertSame([30, 7, 0], $asd->certificati_promemoria_prima);
        $this->assertSame([1, 15], $asd->certificati_promemoria_dopo);
        $this->assertSame('nessuno', $asd->certificato_blocco_checkin);
        $this->assertSame(AsdSettings::ETA_ESENZIONE_MASSIMA, $asd->certificato_eta_esenzione);

        // Un elenco vuoto salvato resta vuoto (nessun promemoria), non torna al default
        $asd = $associazione->asd()->aggiorna(['certificati_promemoria_prima' => '', 'certificati_promemoria_dopo' => []]);
        $this->assertSame([], AsdSettings::per($associazione->fresh())->certificati_promemoria_prima);
        $this->assertSame([], AsdSettings::per($associazione->fresh())->certificati_promemoria_dopo);
        $this->assertSame(30, $asd->giorniInScadenza());

        $this->assertSame(0, $associazione->asd()->aggiorna(['certificato_eta_esenzione' => -3])->certificato_eta_esenzione);
    }

    public function test_impostazioni_di_corsi_e_carnet(): void
    {
        $associazione = Associazione::factory()->create();
        $asd = $associazione->asd();

        // Default: il certificato si controlla ovunque, carnet esaurito con avviso, kiosk spento
        $this->assertSame(AsdSettings::AMBITO_OVUNQUE, $asd->certificato_blocco_ambito);
        $this->assertSame(AsdSettings::CARNET_AVVISO, $asd->carnet_senza_ingressi);
        $this->assertFalse($asd->carnet_scala_al_kiosk);
        $this->assertTrue($asd->certificatoPerCheckin(false));
        $this->assertTrue($asd->certificatoPerCheckin(true));

        $asd = $associazione->asd()->aggiorna(['certificato_blocco_ambito' => 'solo_lezioni', 'carnet_senza_ingressi' => 'blocco', 'carnet_scala_al_kiosk' => '1']);
        $this->assertFalse($asd->certificatoPerCheckin(false));
        $this->assertTrue($asd->certificatoPerCheckin(true));
        $this->assertSame('blocco', $asd->carnet_senza_ingressi);
        $this->assertTrue($asd->carnet_scala_al_kiosk);

        // Valori sconosciuti: tornano al default
        $asd = $associazione->asd()->aggiorna(['certificato_blocco_ambito' => 'mai', 'carnet_senza_ingressi' => 'forse']);
        $this->assertSame(AsdSettings::AMBITO_OVUNQUE, $asd->certificato_blocco_ambito);
        $this->assertSame(AsdSettings::CARNET_AVVISO, $asd->carnet_senza_ingressi);
    }
}
