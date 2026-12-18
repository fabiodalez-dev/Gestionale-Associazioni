<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Tessere\TesseraIssuer;
use App\Settings\TesseramentoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

/**
 * Scadenza delle tessere a stagione sportiva con mese di inizio
 * configurabile (issue #99, parte della #83).
 */
class StagioneSportivaTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create();
    }

    private function stagione(int $mese = 9): void
    {
        $this->associazione->tesseramento()->aggiorna([
            'tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE,
            'mese_inizio_stagione' => $mese,
        ]);
    }

    private function socio(): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
    }

    public function test_fine_stagione_e_l_ultimo_giorno_del_mese_prima_della_stagione_successiva(): void
    {
        $this->assertSame('2027-08-31', TesseramentoSettings::fineStagione(2026, 9)->toDateString());
        $this->assertSame('2027-05-31', TesseramentoSettings::fineStagione(2026, 6)->toDateString());
        $this->assertSame('2026-12-31', TesseramentoSettings::fineStagione(2026, 1)->toDateString());
        $this->assertSame('2028-02-29', TesseramentoSettings::fineStagione(2027, 3)->toDateString());
    }

    public function test_anno_di_tesseramento_e_quello_di_inizio_della_stagione_in_corso(): void
    {
        $this->stagione(9);
        $tesseramento = $this->associazione->tesseramento();

        $this->assertSame(2026, $tesseramento->annoTesseramento(Carbon::parse('2026-10-05')));
        $this->assertSame(2026, $tesseramento->annoTesseramento(Carbon::parse('2027-08-20')));
        $this->assertSame(2027, $tesseramento->annoTesseramento(Carbon::parse('2027-09-01')));
        $this->assertSame('2026/2027', $tesseramento->etichettaAnno(2026));

        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOLARE]);
        $this->assertSame(2027, $this->associazione->tesseramento()->annoTesseramento(Carbon::parse('2027-08-20')));
        $this->assertSame('2026', $this->associazione->tesseramento()->etichettaAnno(2026));
    }

    public function test_mese_di_inizio_predefinito_e_salvato_solo_nelle_impostazioni(): void
    {
        $this->assertSame(TesseramentoSettings::MESE_INIZIO_STAGIONE_DEFAULT, $this->associazione->tesseramento()->mese_inizio_stagione);
        $this->assertNotContains('mese_inizio_stagione', TesseramentoSettings::colonne());

        $this->stagione(6);

        $fresca = Associazione::query()->findOrFail($this->associazione->id);
        $this->assertSame(Tessera::TIPO_SCADENZA_STAGIONE, $fresca->tipo_scadenza_default);
        $this->assertSame(6, TesseramentoSettings::per($fresca)->mese_inizio_stagione);
        $this->assertTrue(TesseramentoSettings::per($fresca)->scadenzaStagione());

        // Valore fuori intervallo → default
        $this->associazione->tesseramento()->aggiorna(['mese_inizio_stagione' => 13]);
        $this->assertSame(9, TesseramentoSettings::per($fresca->fresh())->mese_inizio_stagione);
    }

    public function test_tessera_emessa_durante_la_stagione_scade_a_fine_stagione(): void
    {
        $this->stagione(9);
        $issuer = app(TesseraIssuer::class);

        $this->travelTo(Carbon::parse('2026-10-05 10:00'));
        $autunno = $issuer->emetti($this->socio());

        $this->travelTo(Carbon::parse('2027-08-20 10:00'));
        $estate = $issuer->emetti($this->socio());

        foreach ([$autunno, $estate] as $tessera) {
            $this->assertSame(Tessera::TIPO_SCADENZA_STAGIONE, $tessera->tipo_scadenza);
            $this->assertSame(2026, (int) $tessera->anno_validita);
            $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());
            $this->assertStringStartsWith('2026', $tessera->numero_tessera);
        }

        // Dal 1° settembre parte la stagione 2027/2028
        $this->travelTo(Carbon::parse('2027-09-01 10:00'));
        $nuova = $issuer->emetti($this->socio());
        $this->assertSame(2027, (int) $nuova->anno_validita);
        $this->assertSame('2028-08-31', $nuova->data_scadenza->toDateString());
    }

    public function test_generazione_massiva_usa_la_fine_stagione(): void
    {
        $this->stagione(6);
        $this->travelTo(Carbon::parse('2027-02-10 10:00'));
        $this->socio();

        $this->assertSame(1, app(TesseraIssuer::class)->generaMassivo($this->associazione, 2026));

        $tessera = Tessera::query()->where('associazione_id', $this->associazione->id)->firstOrFail();
        $this->assertSame('2027-05-31', $tessera->data_scadenza->toDateString());
    }

    public function test_configurazioni_salvano_tipo_stagione_e_mese_di_inizio(): void
    {
        $admin = $this->creaAdmin($this->associazione);

        $this->actingAs($admin)->get('/configurazioni?section=tesseramento')
            ->assertOk()
            ->assertSee('Stagione sportiva (mese di inizio a scelta)')
            ->assertSee('Inizio della stagione sportiva');

        $this->actingAs($admin)->post('/configurazioni/tesseramento', [
            'tipo_scadenza_default' => 'stagione',
            'mese_inizio_stagione' => 7,
            'giorni_notifica_scadenza' => 30,
        ])->assertSessionHasNoErrors();

        $tesseramento = TesseramentoSettings::per($this->associazione->fresh());
        $this->assertTrue($tesseramento->scadenzaStagione());
        $this->assertSame(7, $tesseramento->mese_inizio_stagione);

        $this->actingAs($admin)->post('/configurazioni/tesseramento', [
            'tipo_scadenza_default' => 'stagione',
            'mese_inizio_stagione' => 13,
            'giorni_notifica_scadenza' => 30,
        ])->assertSessionHasErrors('mese_inizio_stagione');
        $this->assertSame(7, TesseramentoSettings::per($this->associazione->fresh())->mese_inizio_stagione);
    }

    public function test_crea_tessera_senza_scadenza_e_index_propone_la_fine_stagione(): void
    {
        $this->stagione(9);
        $admin = $this->creaAdmin($this->associazione);
        $socio = $this->socio();
        $this->travelTo(Carbon::parse('2027-03-10 10:00'));

        $this->actingAs($admin)->get('/tessere')
            ->assertOk()
            ->assertViewHas('annoCorrente', 2026)
            ->assertViewHas('scadenzaSuggerita', '2027-08-31')
            ->assertSee('Genera Tessere 2026/2027');

        $this->actingAs($admin)->post('/tessere', [
            'socio_id' => $socio->id,
            'numero_tessera' => '20260001',
            'anno_validita' => 2026,
            'data_emissione' => '2027-03-10',
            'stato' => Tessera::STATO_ATTIVA,
        ])->assertSessionHasNoErrors();

        $tessera = Tessera::query()->where('socio_id', $socio->id)->firstOrFail();
        $this->assertSame('2027-08-31', $tessera->data_scadenza->toDateString());
        $this->assertSame(Tessera::TIPO_SCADENZA_STAGIONE, $tessera->tipo_scadenza);
    }

    public function test_rinnovo_segue_la_stagione_e_non_l_anno_solare(): void
    {
        $this->stagione(9);
        $socio = $this->socio();
        $rinnovi = app(RinnovoService::class);

        $this->travelTo(Carbon::parse('2026-10-05 10:00'));
        app(TesseraIssuer::class)->emetti($socio);

        // A gennaio la stagione 2026/2027 è ancora in corso: niente rinnovo
        $this->travelTo(Carbon::parse('2027-01-15 10:00'));
        $this->assertSame(2026, $rinnovi->annoCorrente($socio));
        $this->assertFalse($rinnovi->puoRinnovare($socio));

        // Nella nuova stagione il rinnovo è per il 2027, con quota a fine stagione
        $this->travelTo(Carbon::parse('2027-09-03 10:00'));
        $this->assertSame(2027, $rinnovi->annoRinnovo($socio));
        $this->assertTrue($rinnovi->puoRinnovare($socio));

        $quota = $rinnovi->quotaPerRinnovo($socio);
        $this->assertInstanceOf(Quota::class, $quota);
        $this->assertSame(2027, (int) $quota->anno);
        $this->assertSame('2028-08-31', Carbon::parse($quota->data_scadenza)->toDateString());
    }

    public function test_quota_e_apertura_anno_scadono_a_fine_stagione(): void
    {
        $this->stagione(9);
        $socio = $this->socio();
        $this->travelTo(Carbon::parse('2027-02-01 10:00'));

        $quota = PaymentService::createQuotaForSocio($socio, 50.0);
        $this->assertSame(2026, (int) $quota->anno);
        $this->assertSame('2027-08-31', Carbon::parse($quota->data_scadenza)->toDateString());

        $this->assertSame(1, app(AperturaAnnoService::class)->apri($this->associazione, 2027));
        $aperta = Quota::query()->where('socio_id', $socio->id)->where('anno', 2027)->firstOrFail();
        $this->assertSame('2028-08-31', Carbon::parse($aperta->data_scadenza)->toDateString());
    }

    public function test_tipo_sconosciuto_ricade_su_solare(): void
    {
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => 'mensile']);

        $this->assertSame(Tessera::TIPO_SCADENZA_SOLARE, app(TesseraIssuer::class)->tipoScadenza($this->associazione->fresh()));
        $this->assertSame('Stagione sportiva', Tessera::etichettaBreveTipoScadenza('stagione'));
        $this->assertSame('Solare', Tessera::etichettaBreveTipoScadenza('solare'));
    }
}
