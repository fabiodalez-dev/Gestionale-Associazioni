<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Iscrizioni\AnnoProssimo;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Rinnovi\RinnovoService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Ammissioni di fine anno con quota e tessera per l'anno successivo (#286). */
class AnnoProssimoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('media_private');
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-11-20 10:00:00');
        $this->associazione = Associazione::factory()->create(['costo_tessera' => 40]);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->syncRoles(['admin_associazione']);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function socio(string $stato, string $iscritto, string $cognome = 'Alfa', ?int $ammessoPer = null): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => $cognome, 'stato' => $stato, 'data_iscrizione' => $iscritto, 'ammesso_per_anno' => $ammessoPer]);
    }

    private function domanda(string $cognome = 'Alfa'): RichiestaIscrizione
    {
        return RichiestaIscrizione::factory()->conSocio($this->socio(Socio::STATO_IN_ATTESA, '2026-11-01', $cognome))->create(['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => 'Ada', 'cognome' => $cognome], 'created_at' => '2026-11-01 10:00:00']);
    }

    /** @param  array<string, mixed>  $dati */
    private function approva(RichiestaIscrizione $domanda, array $dati = []): TestResponse
    {
        return $this->post(route('richieste-iscrizione.approva', $domanda), $dati + ['genera_tessera' => '1', 'genera_quota' => '1', 'delibera_numero' => '7', 'delibera_data' => '2026-11-18']);
    }

    private function quota(Socio $socio, int $anno): Quota
    {
        return Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => $anno, 'data_pagamento' => null]);
    }

    /** @return list<int> */
    private function anni(Socio $socio): array
    {
        return Quota::query()->where('socio_id', $socio->id)->orderBy('anno')->pluck('anno')->all();
    }

    public function test_quando_si_puo_scegliere(): void
    {
        $this->assertSame(2027, AnnoProssimo::sceglibile($this->associazione));
        $this->travelTo('2026-10-01 10:00:00');
        $this->assertSame(2027, AnnoProssimo::sceglibile($this->associazione));
        $this->travelTo('2026-09-30 10:00:00');
        $this->assertNull(AnnoProssimo::sceglibile($this->associazione));
        // Le quote dell'anno dopo di un'altra associazione non contano, le sue sì
        Quota::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'anno' => 2027]);
        $this->assertNull(AnnoProssimo::sceglibile($this->associazione));
        $this->quota($this->socio(Socio::STATO_ATTIVO, '2020-01-01'), 2027);
        $this->assertSame(2027, AnnoProssimo::sceglibile($this->associazione));

        $this->travelTo('2026-11-20 10:00:00');
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_ANNUALE]);
        $this->assertNull(AnnoProssimo::sceglibile($this->associazione));
        $this->assertNull(AnnoProssimo::sceglibile(null));
    }

    public function test_approvazione_singola_per_l_anno_dopo(): void
    {
        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('Quota e tessera direttamente per l&#039;anno 2027', false);
        $domanda = $this->domanda();
        $this->approva($domanda, ['anno_tesseramento' => 2028])->assertSessionHasErrors(['anno_tesseramento' => 'Scegli fra l\'anno in corso e il prossimo.']);
        $this->approva($domanda, ['anno_tesseramento' => 2027])->assertSessionHasNoErrors()->assertSessionHas('success');

        $socio = $domanda->fresh()->socio;
        $quota = Quota::query()->where('socio_id', $socio->id)->sole();
        $tessera = Tessera::query()->where('socio_id', $socio->id)->sole();
        $this->assertSame([2027, '2027-12-31', 2027, '2027-12-31'], [$quota->anno, $quota->data_scadenza->toDateString(), $tessera->anno_validita, $tessera->data_scadenza->toDateString()]);
        $this->assertSame(['2026-11-18', 2027], [$socio->data_iscrizione->toDateString(), $socio->ammesso_per_anno]);

        // Senza la spunta vale l'anno in corso
        $this->approva($altra = $this->domanda('Beta'))->assertSessionHasNoErrors();
        $this->assertSame([2026], $this->anni($altra->fresh()->socio));
        $this->assertNull($altra->fresh()->socio->ammesso_per_anno);
        // Senza quota né tessera la scelta non vale: resta da rinnovare per quest'anno
        $this->approva($terza = $this->domanda('Gamma'), ['genera_tessera' => '0', 'genera_quota' => '0', 'anno_tesseramento' => 2027])->assertSessionHasNoErrors();
        $this->assertNull($terza->fresh()->socio->ammesso_per_anno);
    }

    public function test_seduta_per_l_anno_dopo(): void
    {
        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Riunione::STATO_SVOLTA, 'data_ora' => '2026-11-18 21:00:00', 'odg' => [['punto' => 'Varie']]]);
        $domanda = $this->domanda();
        $this->post(route('richieste-iscrizione.seduta'), ['riunione_id' => $riunione->id, 'richieste' => [$domanda->id]]);
        $this->get(route('riunioni.ammissioni', $riunione))->assertOk()->assertSee('data-anno-prossimo="2027"', false);
        $this->post(route('riunioni.ammissioni.delibera', $riunione), ['delibera_numero' => '7', 'delibera_data' => '2026-11-18', 'favorevoli' => 5, 'contrari' => 0, 'astenuti' => 0, 'genera_tessera' => '0', 'genera_quota' => '1', 'anno_tesseramento' => 2027,
            'candidati' => [CandidatoSeduta::query()->sole()->id => ['esito' => 'ammesso']]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([2027], $this->anni($domanda->fresh()->socio));
        $this->assertSame(2027, $domanda->fresh()->socio->ammesso_per_anno);
        $this->get(route('riunioni.ammissioni', $riunione))->assertOk()->assertSee('Quota per l&#039;anno 2027', false);
    }

    public function test_con_una_delibera_dell_anno_finito_il_prossimo_non_si_sceglie(): void
    {
        $domanda = $this->domanda();
        $this->approva($domanda, ['delibera_data' => '2025-12-20', 'anno_tesseramento' => 2027, 'quota_scadenza' => '2026-12-20'])->assertSessionHasErrors('anno_tesseramento');
        $this->travelTo('2026-05-10 10:00:00');
        $this->approva($domanda, ['delibera_data' => '2026-05-02', 'anno_tesseramento' => 2027])->assertSessionHasErrors('anno_tesseramento');
        $this->assertSame(0, Quota::query()->count());
    }

    public function test_chi_e_entrato_per_l_anno_dopo_non_si_rinnova_per_quello_in_corso(): void
    {
        $nuovo = $this->socio(Socio::STATO_ATTIVO, '2026-11-18', 'Nuovo', 2027);
        $quotaNuovo = $this->quota($nuovo, 2027);
        // Socio da anni che ha già la quota del 2027: quella del 2026 gli manca davvero
        $vecchio = $this->socio(Socio::STATO_ATTIVO, '2019-03-01', 'Vecchio');
        $this->quota($vecchio, 2027);

        $this->assertTrue(AnnoProssimo::riguarda($nuovo, 2026));
        $this->assertFalse(AnnoProssimo::riguarda($vecchio, 2026));
        $campagna = fn (int $anno): array => app(CampagnaRinnoviService::class)->sociDaRinnovare($this->associazione, $anno)->pluck('cognome')->all();
        $this->assertSame(['Vecchio'], $campagna(2026));
        $this->assertSame(['Nuovo', 'Vecchio'], $campagna(2027));

        $rinnovi = app(RinnovoService::class);
        $this->assertSame([2027, 2026], [$rinnovi->annoRinnovo($nuovo), $rinnovi->annoRinnovo($vecchio)]);
        $this->assertSame([false, true], [$rinnovi->puoRinnovare($nuovo, 2026), $rinnovi->puoRinnovare($nuovo)]);
        $this->assertNull($rinnovi->quotaPerRinnovo($nuovo, 2026));
        $this->assertSame($quotaNuovo->id, $rinnovi->quotaPerRinnovo($nuovo)?->id);
        $this->assertSame([2027], $this->anni($nuovo));

        $apertura = app(AperturaAnnoService::class);
        $anteprima = $apertura->anteprima($this->associazione, 2026);
        $this->assertSame([2, 0, 1, 1], [$anteprima['soci_attivi'], $anteprima['gia_aperte'], $anteprima['anno_dopo'], $anteprima['da_generare']]);
        $this->get(route('apertura-anno.index', ['anno' => 2026]))->assertOk()->assertSee('Un socio ammesso direttamente per');
        $this->assertSame(1, $apertura->apri($this->associazione, 2026));
        $this->assertSame([[2027], [2026, 2027]], [$this->anni($nuovo), $this->anni($vecchio)]);
    }

    public function test_con_la_sola_tessera_dell_anno_dopo_vale_lo_stesso(): void
    {
        $nuovo = $this->socio(Socio::STATO_ATTIVO, '2026-11-18', ammessoPer: 2027);
        $tessera = fn (int $anno) => Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $nuovo->id, 'anno_validita' => $anno]);
        $tessera(2027);
        $this->assertTrue(AnnoProssimo::riguarda($nuovo, 2026));
        $this->assertFalse(app(RinnovoService::class)->puoRinnovare($nuovo));
        // Una tessera dell'anno in corso: è un socio come gli altri
        $tessera(2026);
        $this->assertFalse(AnnoProssimo::riguarda($nuovo, 2026));
    }

    public function test_aprire_prima_l_anno_dopo_non_toglie_i_soci_di_quest_anno(): void
    {
        // Iscritto quest'anno senza quota né tessera, per esempio importato
        $socio = $this->socio(Socio::STATO_ATTIVO, '2026-02-10', 'Febbraio');
        $this->assertSame(1, app(AperturaAnnoService::class)->apri($this->associazione, 2027));
        $this->assertSame([2027], $this->anni($socio));

        $this->assertFalse(AnnoProssimo::riguarda($socio, 2026));
        $this->assertSame(['Febbraio'], app(CampagnaRinnoviService::class)->sociDaRinnovare($this->associazione, 2026)->pluck('cognome')->all());
        $this->assertSame(2026, app(RinnovoService::class)->annoRinnovo($socio));
        $this->assertSame(1, app(AperturaAnnoService::class)->anteprima($this->associazione, 2026)['da_generare']);
    }

    public function test_un_ex_socio_riammesso_per_l_anno_dopo(): void
    {
        $domanda = $this->domanda();
        $this->quota($domanda->socio, 2022);
        $this->approva($domanda, ['anno_tesseramento' => 2027])->assertSessionHasNoErrors();
        $this->assertTrue(AnnoProssimo::riguarda($domanda->fresh()->socio, 2026));
        $this->assertCount(0, app(CampagnaRinnoviService::class)->sociDaRinnovare($this->associazione, 2026));
    }

    public function test_genera_tessere_salta_chi_e_ammesso_per_l_anno_dopo(): void
    {
        $nuovo = $this->socio(Socio::STATO_ATTIVO, '2026-11-18', 'Nuovo', 2027);
        $altro = $this->socio(Socio::STATO_ATTIVO, '2026-02-10', 'Febbraio');
        $anni = fn (Socio $socio): array => Tessera::query()->where('socio_id', $socio->id)->orderBy('anno_validita')->pluck('anno_validita')->all();

        $this->post(route('tessere.genera-massivo'), ['anno_validita' => 2026])->assertSessionHasNoErrors();
        $this->assertSame([[], [2026]], [$anni($nuovo), $anni($altro)]);
        $this->post(route('tessere.genera-massivo'), ['anno_validita' => 2027])->assertSessionHasNoErrors();
        $this->assertSame([[2027], [2026, 2027]], [$anni($nuovo), $anni($altro)]);
    }
}
