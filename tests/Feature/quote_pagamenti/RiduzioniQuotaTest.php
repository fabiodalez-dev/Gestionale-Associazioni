<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Nucleo;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\RiduzioneQuota;
use App\Models\Socio;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\RinnovoService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Riduzioni: una prova per regola, scelta della più conveniente, stesso
 * importo in tutti i percorsi, anteprima uguale al risultato, codici.
 */
class RiduzioniQuotaTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-02-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->update(['costo_tessera' => 40]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function regola(array $dati): RiduzioneQuota
    {
        return RiduzioneQuota::query()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Prova', 'parametri' => []]);
    }

    /** @param array<string, mixed> $dati */
    private function socio(array $dati = []): Socio
    {
        return $this->creaSocio($dati + ['stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2020-01-01', 'data_nascita' => '1980-05-05', 'tipo_socio_id' => null]);
    }

    private function importo(Socio $socio, int $anno = 2027): float
    {
        return app(CalcoloQuota::class)->attributi($socio, 40, $anno)['importo'];
    }

    public function test_le_regole_si_scrivono_dalla_pagina_e_quelle_incomplete_si_rifiutano(): void
    {
        $post = fn (array $dati) => $this->post(route('quote.riduzioni.store'), $dati + ['nome' => 'Famiglia', 'tipo' => 'nucleo', 'ambito' => 'associativa', 'dal_membro' => 2]);
        $post([])->assertSessionHasErrors('percentuale');
        $post(['percentuale' => 10, 'importo' => 5])->assertSessionHasErrors('importo');
        $post(['percentuale' => 100])->assertSessionHasErrors('percentuale');
        $post(['ambito' => 'corso', 'importo' => 5])->assertSessionHasErrors('percentuale');
        $post(['tipo' => 'eta', 'percentuale' => 10])->assertSessionHasErrors('eta_min');
        $post(['tipo' => 'codice', 'percentuale' => 10])->assertSessionHasErrors('codice');
        $post(['percentuale' => 25])->assertSessionHasNoErrors();
        $this->assertSame(['dal_membro' => 2], RiduzioneQuota::query()->sole()->parametri);
        $this->get(route('quote.riduzioni.index'))->assertOk()->assertSee('Dal 2° familiare')->assertSee('25%');
    }

    public function test_familiari_eta_e_ingresso_ad_anno_iniziato(): void
    {
        $nucleo = Nucleo::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rossi']);
        $madre = $this->socio(['nucleo_id' => $nucleo->id, 'data_iscrizione' => '2024-01-01']);
        $nucleo->update(['capofamiglia_id' => $madre->id]);
        $figlio = $this->socio(['nucleo_id' => $nucleo->id, 'data_iscrizione' => '2021-01-01']);
        $secondo = $this->socio(['nucleo_id' => $nucleo->id, 'data_iscrizione' => '2022-01-01']);
        $regola = $this->regola(['tipo' => 'nucleo', 'parametri' => ['dal_membro' => 3], 'percentuale' => 50]);
        $this->assertSame([40.0, 40.0, 20.0], [$this->importo($madre), $this->importo($figlio), $this->importo($secondo)]);
        // Un familiare cessato non conta più
        $figlio->update(['stato' => Socio::STATI_CESSATI[0]]);
        $this->assertSame(40.0, $this->importo($secondo));
        $regola->delete();

        // 65 anni compiuti il 2 gennaio: per la quota 2027 non ancora, per la 2028 sì
        $anziana = $this->socio(['data_nascita' => '1962-01-02']);
        $eta = $this->regola(['tipo' => 'eta', 'parametri' => ['eta_min' => 65], 'importo' => 10]);
        $this->assertSame([40.0, 30.0, 40.0], [$this->importo($anziana), $this->importo($anziana, 2028), $this->importo($this->socio(['data_nascita' => null]), 2028)]);
        $eta->delete();

        $this->regola(['tipo' => 'ingresso', 'parametri' => ['dal_mese' => 7], 'percentuale' => 50]);
        $this->assertSame(20.0, $this->importo($this->socio(['data_iscrizione' => '2027-07-01'])));
        $this->assertSame(40.0, $this->importo($this->socio(['data_iscrizione' => '2027-06-30'])));
        // L'anno dopo paga per intero
        $this->assertSame(40.0, $this->importo($this->socio(['data_iscrizione' => '2027-07-01']), 2028));
    }

    public function test_vale_la_piu_conveniente_e_le_cumulabili_si_sommano(): void
    {
        $socio = $this->socio();
        $eta = ['tipo' => 'eta', 'parametri' => ['eta_min' => 18]];
        $this->regola($eta + ['nome' => 'A', 'percentuale' => 10, 'cumulabile' => true]);
        $this->regola($eta + ['nome' => 'B', 'importo' => 6, 'cumulabile' => true]);
        $this->regola($eta + ['nome' => 'C', 'percentuale' => 20]);
        $this->regola($eta + ['nome' => 'Scaduta', 'percentuale' => 90, 'al' => '2027-02-09']);
        $esito = app(CalcoloQuota::class)->attributi($socio, 40, 2027);
        $this->assertSame([30.0, 40.0, 'A, B'], [$esito['importo'], $esito['importo_pieno'], $esito['riduzione_motivo']]);
        // Una riduzione che azzera la quota non si applica
        $this->regola($eta + ['nome' => 'Troppo', 'importo' => 40]);
        $this->assertSame(30.0, $this->importo($socio));
    }

    public function test_stesso_importo_in_ogni_percorso_e_anteprima_fedele(): void
    {
        $this->regola(['nome' => 'Over 40', 'tipo' => 'eta', 'parametri' => ['eta_min' => 40], 'percentuale' => 25]);
        $ridotto = $this->socio();
        $pieno = $this->socio(['data_nascita' => '2000-01-01']);
        $anteprima = app(AperturaAnnoService::class)->anteprima($this->associazione, 2028);
        $this->assertSame([2, 70.0, 1], [$anteprima['da_generare'], $anteprima['importo_totale'], $anteprima['per_tipo'][0]['ridotte']]);
        $this->get(route('apertura-anno.index', ['anno' => 2028]))->assertOk()->assertSee('Con riduzione');
        app(AperturaAnnoService::class)->apri($this->associazione, 2028);
        $this->assertEquals(70, Quota::query()->where('anno', 2028)->sum('importo'));

        $diretta = PaymentService::createQuotaForSocio($ridotto, 40, anno: 2029);
        $this->assertSame(['30.00', '40.00', 'Over 40'], [$diretta->importo, $diretta->importo_pieno, $diretta->riduzione_motivo]);
        $rinnovo = app(RinnovoService::class)->quotaPerRinnovo($this->socio());
        $this->assertSame('30.00', $rinnovo?->importo);
        // Incasso già avvenuto: si registra quanto è entrato
        $this->assertSame('40.00', PaymentService::createQuotaForSocio($ridotto, 40, '2027-02-01', anno: 2030)->importo);

        $this->get(route('quote.index', ['year' => 2028]))->assertOk()->assertSee('Over 40');
        // Importo cambiato a mano: il motivo non vale più
        $diretta->update(['importo' => 35]);
        $this->assertNull($diretta->fresh()->riduzione_motivo);
        $this->assertNull($pieno->quote()->first()?->riduzione_motivo);
    }

    public function test_codice_nella_pagina_di_pagamento(): void
    {
        $quota = fn (): Quota => $this->creaQuota($this->socio(), ['importo' => 40, 'payment_token' => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addDay()]);
        [$prima, $seconda, $terza] = [$quota(), $quota(), $quota()];
        $applica = fn (Quota $q, string $codice) => $this->from(route('pagamento.show', $q->payment_token))->post(route('pagamento.codice', $q->payment_token), ['codice' => $codice]);
        $this->get(route('pagamento.show', $prima->payment_token))->assertOk()->assertDontSee('Codice sconto');
        $codice = $this->regola(['nome' => 'Promo', 'tipo' => 'codice', 'codice' => 'ESTATE27', 'percentuale' => 25, 'usi_massimi' => 1]);

        $applica($prima, 'altro')->assertSessionHasErrors('codice');
        $applica($prima, ' estate 27 ')->assertSessionHasNoErrors();
        $this->assertSame(['30.00', '40.00', $codice->id], [$prima->fresh()->importo, $prima->fresh()->importo_pieno, $prima->fresh()->riduzione_id]);
        $this->get(route('pagamento.show', $prima->payment_token))->assertSee('Invece di EUR 40,00');
        // Due volte sulla stessa quota no, e gli usi sono finiti
        $applica($prima, 'ESTATE27')->assertSessionHasErrors('codice');
        $applica($seconda, 'ESTATE27')->assertSessionHasErrors('codice');

        // Pagamento online già aperto: l'importo non cambia più
        $codice->update(['usi_massimi' => null]);
        CalcoloQuota::checkoutAperto($terza);
        $applica($terza, 'ESTATE27')->assertSessionHasErrors('codice');
        $this->assertSame('40.00', $terza->fresh()->importo);
    }

    public function test_il_codice_non_porta_con_se_le_regole_automatiche(): void
    {
        $eta = ['tipo' => 'eta', 'parametri' => ['eta_min' => 18]];
        $this->regola($eta + ['nome' => 'Automatica', 'percentuale' => 50, 'cumulabile' => true]);
        $this->regola(['nome' => 'Promo', 'tipo' => 'codice', 'codice' => 'POCO', 'percentuale' => 10, 'cumulabile' => true]);
        $servizio = app(CalcoloQuota::class);
        // Importo deciso a mano: si toglie solo il 10%
        $aMano = $this->creaQuota($this->socio(), ['importo' => 40]);
        $servizio->applicaCodice($aMano, 'POCO');
        $this->assertSame(['36.00', 'Promo'], [$aMano->importo, $aMano->riduzione_motivo]);
        // Né lo stesso codice né un altro richiamano le regole
        $this->regola(['nome' => 'Migliore', 'tipo' => 'codice', 'codice' => 'TANTO', 'percentuale' => 20, 'cumulabile' => true]);
        foreach (['POCO' => '36.00', 'TANTO' => '32.00'] as $codice => $atteso) {
            try {
                $servizio->applicaCodice($aMano, $codice);
            } catch (ValidationException) {
            }
            $this->assertSame($atteso, $aMano->fresh()->importo);
        }
        // Già ridotta dalle regole: le cumulabili si sommano
        $automatica = PaymentService::createQuotaForSocio($this->socio(), 40);
        $servizio->applicaCodice($automatica, 'POCO');
        $this->assertSame('16.00', $automatica->importo);
        // Quota già pagata: nessun pagamento online da aprire
        $aMano->update(['data_pagamento' => OraItaliana::giorno()]);
        $this->assertNull(CalcoloQuota::checkoutAperto($aMano));
    }

    public function test_le_regole_di_un_altra_associazione_non_valgono(): void
    {
        $altra = Associazione::factory()->create();
        $regola = RiduzioneQuota::query()->withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'nome' => 'Altri', 'tipo' => 'codice', 'codice' => 'ALTRI', 'parametri' => [], 'percentuale' => 50]);
        RiduzioneQuota::query()->withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'nome' => 'Tutti', 'tipo' => 'eta', 'parametri' => ['eta_min' => 0], 'percentuale' => 50]);
        $quota = $this->creaQuota($this->socio(), ['importo' => 40, 'payment_token' => str_repeat('ab12', 16), 'payment_token_expires' => now()->addDay()]);
        $this->assertSame(40.0, $this->importo($this->socio()));
        $this->post(route('pagamento.codice', $quota->payment_token), ['codice' => 'ALTRI'])->assertSessionHasErrors('codice');
        $this->put(route('quote.riduzioni.update', $regola), ['attiva' => 0])->assertNotFound();
    }

    public function test_ammissione_allo_sportello_propone_e_registra_la_riduzione(): void
    {
        // Ha fatto domanda a gennaio ma entra oggi, ad anno iniziato
        $this->regola(['nome' => 'Anno iniziato', 'tipo' => 'ingresso', 'parametri' => ['dal_mese' => 2], 'percentuale' => 50]);
        $inAttesa = fn (): Socio => $this->socio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO, 'data_iscrizione' => '2027-01-05']);
        [$ridotto, $aMano, $online] = [$inAttesa(), $inAttesa(), $inAttesa()];
        $this->get(route('soci.index', ['status' => 'pending']))->assertOk()->assertSee('data-importo="20.00"', false)->assertSee('Anno iniziato, invece di 40,00 €');

        $this->post(route('soci.conferma-pagamento', $ridotto), ['importo' => '20.00', 'metodo' => 'contanti'])->assertSessionHasNoErrors();
        $quota = $ridotto->quote()->sole();
        $this->assertSame(['20.00', '40.00', 'Anno iniziato'], [$quota->importo, $quota->importo_pieno, $quota->riduzione_motivo]);
        $this->post(route('soci.conferma-pagamento', $aMano), ['importo' => '15', 'metodo' => 'contanti'])->assertSessionHasNoErrors();
        $this->assertSame(['15.00', null], [$aMano->quote()->sole()->importo, $aMano->quote()->sole()->riduzione_motivo]);
        PaymentGatewaySetting::query()->updateOrCreate(['associazione_id' => $this->associazione->id], ['stripe_enabled' => true]);
        $this->post(route('soci.conferma-pagamento', $online), ['importo' => '20', 'metodo' => 'stripe'])->assertSessionHasNoErrors();
        $this->assertSame('Anno iniziato', $online->quote()->sole()->riduzione_motivo);
    }

    public function test_il_posto_in_famiglia_non_cambia_con_l_ammissione(): void
    {
        $nucleo = Nucleo::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rossi']);
        $madre = $this->socio(['nucleo_id' => $nucleo->id]);
        $nucleo->update(['capofamiglia_id' => $madre->id]);
        [$primo, $secondo] = [$this->socio(['nucleo_id' => $nucleo->id, 'data_iscrizione' => '2027-02-08']), $this->socio(['nucleo_id' => $nucleo->id, 'data_iscrizione' => '2027-02-09'])];
        $this->regola(['tipo' => 'nucleo', 'parametri' => ['dal_membro' => 3], 'percentuale' => 50]);
        foreach ([$madre, $primo, $secondo] as $i => $socio) {
            $socio->forceFill(['created_at' => '2027-02-0'.($i + 7).' 10:00:00'])->save();
        }
        $this->assertSame([40.0, 20.0], [$this->importo($primo), $this->importo($secondo)]);
        // Chi ha fatto domanda per primo viene ammesso dopo: resta il secondo familiare
        $secondo->update(['data_iscrizione' => '2027-02-10']);
        $primo->update(['data_iscrizione' => '2027-02-12']);
        $this->assertSame([40.0, 20.0], [$this->importo($primo), $this->importo($secondo)]);
    }

    public function test_codice_con_regola_scaduta_addebito_in_banca_e_checkout_non_riuscito(): void
    {
        $regola = $this->regola(['nome' => 'Automatica', 'tipo' => 'eta', 'parametri' => ['eta_min' => 18], 'percentuale' => 50, 'cumulabile' => true]);
        $this->regola(['nome' => 'Promo', 'tipo' => 'codice', 'codice' => 'POCO', 'percentuale' => 10, 'cumulabile' => true]);
        $quota = PaymentService::createQuotaForSocio($this->socio(), 40);
        $regola->update(['al' => '2027-02-09']);
        app(CalcoloQuota::class)->applicaCodice($quota, 'POCO');
        $this->assertSame(['16.00', 'Automatica, Promo'], [$quota->importo, $quota->riduzione_motivo]);

        $seconda = PaymentService::createQuotaForSocio($this->socio(), 40);
        $seconda->update(['payment_token' => str_repeat('ab12', 16), 'payment_token_expires' => now()->addDay()]);
        // Gateway non configurato: la pagina di pagamento non si apre
        $this->post(route('pagamento.checkout', $seconda->payment_token), ['gateway' => 'stripe'])->assertSessionHas('checkout_error');
        $this->assertFalse(CalcoloQuota::checkoutInCorso($seconda));
        // Ma un pagamento aperto da un'altra finestra resta protetto
        $terza = PaymentService::createQuotaForSocio($this->socio(), 40);
        CalcoloQuota::checkoutAperto($terza);
        CalcoloQuota::checkoutFallito($terza, (string) CalcoloQuota::checkoutAperto($terza));
        $this->assertTrue(CalcoloQuota::checkoutInCorso($terza));

        $mandato = MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $seconda->socio_id, 'riferimento' => 'M1', 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Prova', 'firmato_il' => '2027-01-01']);
        $distinta = DistintaSepa::query()->create(['associazione_id' => $this->associazione->id, 'messaggio' => 'D1', 'addebito_il' => '2027-02-15', 'totale' => 40]);
        AddebitoSepa::query()->create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $seconda->id, 'importo' => 40, 'descrizione' => 'Quota', 'esito' => AddebitoSepa::ESITO_IN_CORSO]);
        $this->post(route('pagamento.codice', $seconda->payment_token), ['codice' => 'POCO'])->assertSessionHasErrors('codice');
        $this->assertSame('40.00', $seconda->fresh()->importo);
    }
}
