<?php

namespace Tests\Feature\Economia;

use App\Models\CompensoIstruttore;
use App\Models\Istruttore;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Asd\RiepilogoCompensi;
use App\Settings\AsdSettings;
use App\Settings\RimborsiSportiviSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Rimborsi forfettari dei volontari sportivi: delibera, 400 € al mese,
 * incompatibilità, elenco del trimestre e scadenza della comunicazione.
 */
class RimborsiSportiviTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Socio $volontaria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-04-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->impostazioni(AsdSettings::class)->aggiorna(['attiva' => true]);
        $this->volontaria = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi', 'codice_fiscale' => 'BNCLCU80A41H501X']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function registra(array $dati = []): TestResponse
    {
        return $this->post(route('rimborsi-sportivi.store'), $dati + ['socio_id' => $this->volontaria->id, 'manifestazione' => 'Torneo di primavera', 'data' => '2027-03-06', 'importo' => '250']);
    }

    private function delibera(): void
    {
        $this->put(route('rimborsi-sportivi.impostazione'), ['delibera' => 'Direttivo del 10/01/2027', 'attivita' => 'Tornei federali'])->assertSessionHasNoErrors();
    }

    public function test_serve_la_delibera_e_il_mese_si_ferma_a_400_euro(): void
    {
        $this->registra()->assertSessionHasErrors('delibera');
        $this->delibera();
        $this->registra(['importo' => '401'])->assertSessionHasErrors('importo');
        $this->registra()->assertSessionHasNoErrors();
        $this->registra(['importo' => '150.01', 'data' => '2027-03-31'])->assertSessionHasErrors('importo');
        $this->registra(['importo' => '150', 'data' => '2027-03-31'])->assertSessionHasNoErrors();
        // Un altro mese riparte da zero, un rifiuto libera l'importo
        $this->registra(['importo' => '400', 'data' => '2027-04-01'])->assertSessionHasNoErrors();
        $primo = RimborsoSpese::query()->where('totale', 250)->sole();
        $this->post(route('rimborsi.decidi', $primo), ['stato' => 'rifiutato', 'motivazione' => 'Doppio'])->assertSessionHasNoErrors();
        $this->registra()->assertSessionHasNoErrors();
    }

    public function test_chi_ha_un_rapporto_retribuito_e_escluso_anche_al_pagamento(): void
    {
        $this->delibera();
        $this->registra()->assertSessionHasNoErrors();
        $rimborso = RimborsoSpese::query()->sole();
        $this->post(route('rimborsi.decidi', $rimborso), ['stato' => 'approvato'])->assertSessionHasNoErrors();

        // Istruttrice inserita come esterna: la riconosce il codice fiscale
        $istruttrice = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Lucia', 'cognome' => 'Bianchi', 'codice_fiscale' => 'BNCLCU80A41H501X', 'tipo_rapporto' => 'collaborazione']);
        $this->registra(['data' => '2027-04-02'])->assertSessionHasErrors('socio_id');
        $paga = ['data' => '2027-04-09', 'metodo' => 'bonifico'];
        $this->post(route('rimborsi.paga', $rimborso), $paga)->assertSessionHasErrors('socio_id');
        $this->assertSame('approvato', $rimborso->fresh()->stato);

        $this->volontaria->delete();
        $this->post(route('rimborsi.paga', $rimborso), $paga)->assertSessionHasErrors('socio_id');
        $this->volontaria->restore();
        $istruttrice->update(['tipo_rapporto' => 'volontario']);
        $this->post(route('rimborsi.paga', $rimborso), $paga)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['origine_id' => $rimborso->id, 'tipo' => 'uscita', 'importo' => 250]);
    }

    public function test_elenco_del_trimestre_scadenza_e_comunicazione(): void
    {
        $this->delibera();
        $this->registra();
        $this->registra(['data' => '2027-04-02', 'importo' => '90', 'manifestazione' => 'Gara di aprile']);
        RimborsoSpese::query()->get()->each->update(['stato' => 'approvato']);

        // Senza periodo mostra il trimestre appena finito
        $this->get(route('rimborsi-sportivi.index'))->assertOk()->assertSee('Torneo di primavera')->assertDontSee('Gara di aprile')->assertSee('30/04/2027');
        $csv = $this->get(route('rimborsi-sportivi.export', ['anno' => 2027, 'trimestre' => 1]))->assertOk()->streamedContent();
        $this->assertStringContainsString('BNCLCU80A41H501X', $csv);
        $this->assertStringContainsString('250,00', $csv);
        $this->assertStringNotContainsString('90,00', $csv);

        $scadenze = fn () => array_column(RimborsoSpese::scadenze(OraItaliana::giorno(), OraItaliana::giorno()->addDays(120)), 'data');
        $this->assertSame(['2027-04-30', '2027-07-31'], array_map(fn ($d) => $d->format('Y-m-d'), $scadenze()));
        $this->get(route('scadenzario.index'))->assertOk()->assertSee('Comunicare al Registro i rimborsi');
        $this->post(route('rimborsi-sportivi.comunicato'), ['anno' => 2027, 'trimestre' => 1, 'fatto' => 1])->assertSessionHasNoErrors();
        $this->assertCount(1, $scadenze());
        $this->assertSame(['2027-1'], array_keys($this->associazione->fresh()->impostazioni(RimborsiSportiviSettings::class)->comunicati));
        // Un rimborso approvato dopo riapre il trimestre
        $this->registra(['data' => '2027-03-20', 'importo' => '30', 'manifestazione' => 'Gara tardiva']);
        RimborsoSpese::query()->where('totale', 30)->sole()->update(['stato' => 'approvato']);
        $this->assertCount(2, $scadenze());
        $this->get(route('rimborsi-sportivi.index', ['anno' => 2027, 'trimestre' => 1]))->assertSee('cambiato dopo la comunicazione');
        // Il nome resta nell'elenco anche con il socio nel cestino
        $this->volontaria->delete();
        $this->assertStringContainsString('BNCLCU80A41H501X', $this->get(route('rimborsi-sportivi.export', ['anno' => 2027, 'trimestre' => 1]))->streamedContent());
        $this->assertSame('Direttivo del 10/01/2027', $this->associazione->fresh()->impostazioni(RimborsiSportiviSettings::class)->delibera);
    }

    public function test_senza_modalita_sportiva_la_pagina_non_c_e(): void
    {
        $this->associazione->impostazioni(AsdSettings::class)->aggiorna(['attiva' => false]);
        $this->get(route('rimborsi-sportivi.index'))->assertNotFound();
        $this->assertSame([], RimborsoSpese::scadenze(OraItaliana::giorno(), OraItaliana::giorno()->addYear()));
    }

    public function test_i_rimborsi_contano_nelle_soglie_dei_compensi(): void
    {
        $this->delibera();
        $this->registra(['importo' => '400']);
        RimborsoSpese::query()->sole()->update(['stato' => 'pagato', 'pagato_il' => '2027-04-01']);
        $istruttrice = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Lucia', 'cognome' => 'Bianchi', 'codice_fiscale' => 'bnclcu80a41h501x', 'tipo_rapporto' => 'collaborazione']);
        CompensoIstruttore::query()->create(['importo_ore' => 4700, 'associazione_id' => $this->associazione->id, 'istruttore_id' => $istruttrice->id, 'importo_totale' => 4700, 'periodo_dal' => '2027-01-01', 'periodo_al' => '2027-01-31', 'data_pagamento' => '2027-02-05']);
        $riga = app(RiepilogoCompensi::class)->anno($this->associazione->id, 2027, $this->associazione->fresh()->asd())->sole();
        $this->assertSame([4700.0, 400.0, RiepilogoCompensi::STATO_SUPERATA], [$riga['pagato'], $riga['rimborsi'], $riga['soglie'][0]['stato']]);
        $this->get(route('compensi-istruttori.index', ['anno' => 2027]))->assertOk()->assertSee('più € 400,00 di rimborsi forfettari');
    }
}
