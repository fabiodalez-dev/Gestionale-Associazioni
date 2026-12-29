<?php

namespace Tests\Feature\Rinnovi;

use App\Models\Quota;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Rinnovi\TessereInScadenza;
use App\Settings\TesseramentoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/**
 * Tessere in scadenza e campagna rinnovi (#336): il numero della campanella,
 * quello della dashboard e l'elenco che si apre devono coincidere, e a fine
 * anno la campagna deve poter passare all'anno dopo.
 */
class TessereInScadenzaTest extends RinnoviTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Carbon::setTestNow('2026-12-10 10:00:00');
        session(['associazione_id' => $this->associazione->id]);
    }

    private function tessera(Socio $socio, int $anno = 2026, string $scade = '2026-12-31', string $stato = Tessera::STATO_ATTIVA): Tessera
    {
        return Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => $anno, 'data_scadenza' => $scade, 'stato' => $stato, 'data_emissione' => $anno.'-01-10']);
    }

    private function conta(): int
    {
        return TessereInScadenza::soci($this->associazione->fresh());
    }

    public function test_conta_solo_le_tessere_attive_di_soci_attivi_non_ancora_rinnovate(): void
    {
        $this->tessera($this->creaSocio(['cognome' => 'Buono']));
        $this->tessera($this->creaSocio(['stato' => Socio::STATO_SOSPESO]));
        $cestinato = $this->creaSocio();
        $this->tessera($cestinato);
        $cestinato->delete();
        $this->tessera($this->creaSocio(), stato: Tessera::STATO_ANNULLATA);
        $rinnovato = $this->creaSocio();
        $this->tessera($rinnovato);
        $this->tessera($rinnovato, 2027, '2027-12-31');

        $this->assertSame(1, $this->conta());
    }

    public function test_una_tessera_successiva_annullata_non_vale_come_rinnovo(): void
    {
        $socio = $this->creaSocio();
        $this->tessera($socio);
        $this->tessera($socio, 2027, '2027-12-31', Tessera::STATO_ANNULLATA);

        $this->assertSame(1, $this->conta());
    }

    public function test_con_la_durata_di_365_giorni_conta_la_scadenza_e_non_l_anno(): void
    {
        $socio = $this->creaSocio();
        $this->tessera($socio, 2025, '2026-12-20');
        $this->assertSame(1, $this->conta());

        $this->tessera($socio, 2026, '2027-12-19');
        $this->assertSame(0, $this->conta());
    }

    public function test_due_tessere_dello_stesso_socio_che_scadono_insieme_contano_una_volta(): void
    {
        $socio = $this->creaSocio();
        $this->tessera($socio, 2025);
        $this->tessera($socio);

        $this->assertSame(1, $this->conta());
    }

    public function test_la_finestra_e_quella_scelta_dall_associazione_estremi_compresi(): void
    {
        $this->associazione->impostazioni(TesseramentoSettings::class)->aggiorna(['giorni_notifica_scadenza' => 10]);
        $this->tessera($this->creaSocio(), 2026, '2026-12-10');
        $this->tessera($this->creaSocio(), 2026, '2026-12-20');
        $this->tessera($this->creaSocio(), 2026, '2026-12-21');
        $this->tessera($this->creaSocio(), 2026, '2026-12-09');

        $this->assertSame(10, TessereInScadenza::giorni($this->associazione->fresh()));
        $this->assertSame(2, $this->conta());
        $this->assertSame(TesseramentoSettings::GIORNI_PREAVVISO_DEFAULT, TessereInScadenza::giorni(null));
    }

    public function test_dopo_mezzanotte_in_italia_e_gia_domani(): void
    {
        // In UTC è ancora il 10 dicembre
        Carbon::setTestNow('2026-12-10 23:30:00');
        $this->tessera($this->creaSocio(), 2026, '2026-12-10');

        $this->assertSame(0, $this->conta());
    }

    public function test_campanella_dashboard_ed_elenco_dicono_lo_stesso_numero(): void
    {
        $this->associazione->impostazioni(TesseramentoSettings::class)->aggiorna(['giorni_notifica_scadenza' => 25]);
        $this->tessera($this->creaSocio(['cognome' => 'Primoscade']));
        // L'ultima tessera è annullata: l'elenco deve trovarlo lo stesso
        $secondo = $this->creaSocio(['cognome' => 'Secondoscade']);
        $this->tessera($secondo);
        $this->tessera($secondo, 2027, '2027-12-31', Tessera::STATO_ANNULLATA);
        $rinnovato = $this->creaSocio(['cognome' => 'Rinnovatissimo']);
        $this->tessera($rinnovato);
        $this->tessera($rinnovato, 2027, '2027-12-31');

        $dashboard = $this->actingAs($this->admin)->get(route('dashboard'))->assertOk()
            ->assertSee('2 tessere in scadenza')->assertSee('nei prossimi 25 giorni')
            ->assertSee('tessere in scadenza entro 25 giorni')
            ->assertSee(e(TessereInScadenza::elenco()), false);
        $this->assertSame(2, $dashboard->viewData('stats')['scadenze_imminenti']);
        $this->assertEqualsCanonicalizing(['Primoscade', 'Secondoscade'], $dashboard->viewData('panoramica')['rinnovi']->pluck('socio.cognome')->all());

        $this->get(TessereInScadenza::elenco())->assertOk()
            ->assertSee('Primoscade')->assertSee('Secondoscade')->assertDontSee('Rinnovatissimo')
            ->assertSee('25 gg')->assertSee('Vedi chi sono');
    }

    public function test_la_campanella_di_chi_non_vede_i_soci_non_porta_all_elenco(): void
    {
        $this->tessera($this->creaSocio());
        $utente = $this->creaUtenteSenzaPermessi();
        $utente->givePermissionTo('tessere.view');

        $this->actingAs($utente)->get(route('dashboard'))->assertOk()
            ->assertSee('tessera in scadenza entro 30 giorni')
            ->assertDontSee(e(TessereInScadenza::elenco()), false);
    }

    public function test_a_fine_anno_la_campagna_propone_l_anno_dopo(): void
    {
        $this->tessera($this->creaSocio(['cognome' => 'Darinnovare']));

        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index'))->assertOk()
            ->assertSee('Campagna rinnovi 2027')->assertSee('Darinnovare')
            ->assertSee(route('campagna-rinnovi.index', ['anno' => 2026]), false)
            ->assertSee(e(route('lettere.index', ['rinnovi' => 1, 'anno' => 2027])), false);
    }

    public function test_finche_qualcuno_manca_per_l_anno_in_corso_si_parte_da_li(): void
    {
        $this->creaSocio(['cognome' => 'Maitesserato']);
        $servizio = app(CampagnaRinnoviService::class);

        $this->assertSame([2026, 2027], $servizio->anni($this->associazione));
        $this->assertSame(2026, $servizio->annoProposto($this->associazione));
        $this->assertSame(2027, $servizio->annoScelto($this->associazione, '2027'));
        $this->assertSame(2026, $servizio->annoScelto($this->associazione, '2031'));
        $this->assertSame(2026, $servizio->annoScelto($this->associazione, ['2027']));
    }

    public function test_lontano_dalla_fine_l_anno_dopo_si_propone_solo_con_le_quote_aperte(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');
        $socio = $this->creaSocio();
        $this->tessera($socio);
        $servizio = app(CampagnaRinnoviService::class);
        $this->assertSame([2026], $servizio->anni($this->associazione));
        $this->assertSame(2026, $servizio->annoProposto($this->associazione));

        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2027, 'data_pagamento' => null]);
        $this->assertSame(2027, $servizio->annoProposto($this->associazione));
    }

    public function test_dentro_i_tre_mesi_ma_prima_del_preavviso_resta_l_anno_in_corso(): void
    {
        Carbon::setTestNow('2026-10-20 10:00:00');
        $this->tessera($this->creaSocio());
        $servizio = app(CampagnaRinnoviService::class);

        $this->assertSame([2026, 2027], $servizio->anni($this->associazione));
        $this->assertSame(2026, $servizio->annoProposto($this->associazione));
    }

    public function test_dopo_un_cambio_di_inizio_anno_non_si_chiede_la_quota_in_anticipo_ma_si_spiega(): void
    {
        $this->associazione->impostazioni(TesseramentoSettings::class)->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
        // Emessa dopo l'inizio del suo anno: prima di quello sarebbe dell'anno precedente
        $this->tessera($this->creaSocio(['cognome' => 'Vecchiadata']))->update(['data_emissione' => '2026-11-02']);

        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index'))->assertOk()
            ->assertSee('Campagna rinnovi 2026/2027')
            ->assertSee('Un socio ha già questa tessera, ma scade entro 30 giorni')
            ->assertSee('Una tessera finisce prima')
            ->assertSee(e(TessereInScadenza::elenco()), false);
    }

    public function test_tessera_emessa_prima_del_nuovo_inizio_si_spiega_che_c_e_da_scegliere(): void
    {
        $this->tessera($this->creaSocio())->update(['data_emissione' => '2026-01-10']);
        // Finché l'anno è quello solare non c'è niente da spiegare
        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index', ['anno' => 2026]))->assertDontSee('è stata emessa prima');

        $this->associazione->impostazioni(TesseramentoSettings::class)->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
        $this->get(route('campagna-rinnovi.index'))->assertOk()
            ->assertSee("Una tessera è stata emessa prima dell'inizio dell'anno sociale 2026/2027", false)
            ->assertSee('si sceglie per che anno valgono')
            ->assertDontSee('Una tessera finisce prima');
    }

    public function test_con_la_tessera_dell_anno_dopo_annullata_l_avviso_non_dice_che_c_e_gia(): void
    {
        $socio = $this->creaSocio();
        $this->tessera($socio);
        $this->tessera($socio, 2027, '2027-12-31', Tessera::STATO_ANNULLATA);

        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index', ['anno' => 2027]))->assertOk()
            ->assertSee('Un socio ha una tessera che scade entro 30 giorni')
            ->assertDontSee('già questa tessera');
    }

    public function test_senza_tessere_in_scadenza_nessun_avviso_nella_campagna(): void
    {
        Carbon::setTestNow('2026-05-10 10:00:00');
        $this->tessera($this->creaSocio());

        $this->actingAs($this->admin)->get(route('campagna-rinnovi.index'))->assertOk()
            ->assertSee('Nessun rinnovo da sollecitare')->assertDontSee('data-testid="tessere-in-scadenza"', false);
    }

    public function test_l_invio_vale_per_l_anno_scelto_e_rifiuta_quelli_non_disponibili(): void
    {
        $socio = $this->creaSocio();
        $this->tessera($socio);
        $this->actingAs($this->admin);

        $this->post(route('campagna-rinnovi.invia'), ['socio_ids' => [$socio->id], 'anno' => 2027])
            ->assertRedirect(route('campagna-rinnovi.index', ['anno' => 2027]))->assertSessionHas('success');
        $this->assertDatabaseHas('quote', ['socio_id' => $socio->id, 'anno' => 2027]);
        $this->assertDatabaseHas('email_queue', ['socio_id' => $socio->id, 'template_codice' => 'campagna_rinnovi_2027']);

        $this->post(route('campagna-rinnovi.invia'), ['socio_ids' => [$socio->id], 'anno' => 2029])->assertSessionHasErrors('anno');
        $this->assertDatabaseMissing('quote', ['anno' => 2029]);
    }

    public function test_le_lettere_su_carta_seguono_l_anno_della_campagna(): void
    {
        $socio = $this->creaSocio(['email' => null]);
        $this->tessera($socio);
        $this->actingAs($this->admin);

        $this->get(route('lettere.index', ['rinnovi' => 1, 'anno' => 2027]))->assertOk()
            ->assertSee('Rinnovo tesseramento 2027')->assertSee('name="anno" value="2027"', false);
        $this->post(route('lettere.store'), ['oggetto' => 'Rinnovo', 'testo' => 'Quota {IMPORTO}', 'rinnovi' => 1, 'anno' => 2027])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('quote', ['socio_id' => $socio->id, 'anno' => 2027]);

        $this->post(route('lettere.store'), ['oggetto' => 'Rinnovo', 'testo' => 'Quota {IMPORTO}', 'rinnovi' => 1, 'anno' => 2030])->assertSessionHasErrors('chi');
    }

    public function test_chi_lavora_per_una_sede_conta_solo_i_suoi(): void
    {
        $sede = Sede::create(['nome' => 'Nord', 'associazione_id' => $this->associazione->id]);
        $this->tessera($this->creaSocio(['sede_id' => $sede->id]));
        $this->tessera($this->creaSocio());
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->givePermissionTo(['tessere.view', 'soci.view']);
        $utente->assegnaSedi([$sede->id]);

        $this->actingAs($utente->fresh())->get(route('dashboard'))->assertOk()->assertSee('tessera in scadenza entro 30 giorni');
    }
}
