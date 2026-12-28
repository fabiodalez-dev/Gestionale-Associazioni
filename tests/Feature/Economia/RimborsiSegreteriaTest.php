<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Economia\DistintaRimborso;
use App\Services\Economia\RimborsiVolontari;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Rimborsi dei volontari registrati dalla segreteria e nota spese in PDF (#287). */
class RimborsiSegreteriaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->travelTo('2026-12-22 10:00:00');
        $this->configuraTenant();
        $this->comeSegreteria();
    }

    private function comeSegreteria(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function pdf(string $nome): UploadedFile
    {
        return UploadedFile::fake()->create($nome, 10, 'application/pdf');
    }

    /** @return array<string, mixed> */
    private function voce(float $importo, bool $auto, string $data = '2026-12-10'): array
    {
        return ['data' => $data, 'descrizione' => 'Autobus', 'importo' => $importo, 'autocertificata' => $auto ? '1' : '0'];
    }

    /**
     * @param  list<array<string, mixed>>  $voci
     * @param  array<string, mixed>  $altro
     */
    private function registra(Socio $socio, array $voci, array $altro = []): TestResponse
    {
        return $this->post(route('rimborsi.store'), $altro + ['socio_id' => $socio->id, 'descrizione' => 'Turno in mensa', 'voci' => $voci, 'modulo' => $this->pdf('modulo.pdf')]);
    }

    private function pagato(Socio $socio): RimborsoSpese
    {
        $this->registra($socio, [$this->voce(30, false)], ['file' => [$this->pdf('scontrino.pdf')]])->assertSessionHasNoErrors();
        $rimborso = RimborsoSpese::query()->where('socio_id', $socio->id)->sole();
        $this->post(route('rimborsi.decidi', $rimborso), ['stato' => 'approvato'])->assertSessionHasNoErrors();
        $this->post(route('rimborsi.paga', $rimborso), ['data' => '2026-12-22', 'metodo' => 'contanti'])->assertSessionHasNoErrors();

        return $rimborso->refresh();
    }

    /** Testo del PDF, dalla sua vista. */
    private function testo(RimborsoSpese $rimborso): string
    {
        $testo = '';
        view()->composer('economia.rimborsi.distinta-pdf', function ($vista) use (&$testo): void {
            $testo = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(view()->file(resource_path('views/economia/rimborsi/distinta-pdf.blade.php'), $vista->getData())->render()), ENT_QUOTES));
        });
        $this->assertStringStartsWith('%PDF', app(DistintaRimborso::class)->pdf($rimborso));

        return $testo;
    }

    public function test_la_segreteria_registra_la_richiesta_su_carta(): void
    {
        $socio = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Alfa']);
        $this->get(route('rimborsi.index'))->assertOk()->assertSee(route('rimborsi.create'), false);
        $this->get(route('rimborsi.create'))->assertOk()->assertSee('Alfa Ada')->assertSee('Modulo firmato dal volontario');

        $this->registra($socio, [$this->voce(5, true), ['data' => '', 'descrizione' => '', 'importo' => '']])->assertSessionHasNoErrors()->assertSessionHas('success');
        $rimborso = RimborsoSpese::query()->sole();
        $this->assertSame([$socio->id, 'richiesto', '5.00', true], [$rimborso->socio_id, $rimborso->stato, $rimborso->totale, $rimborso->su_carta]);
        $modulo = $rimborso->getMedia('allegati')->sole();
        $this->assertSame(['modulo.pdf', $this->admin->id], [$modulo->getCustomProperty('nome_originale'), $modulo->getCustomProperty('caricato_da')]);
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee('Registrato dalla segreteria con il modulo firmato');
    }

    public function test_il_modulo_firmato_non_si_elimina(): void
    {
        $this->registra($this->creaSocio(), [$this->voce(30, false)], ['file' => [$this->pdf('scontrino.pdf')]])->assertSessionHasNoErrors();
        $rimborso = RimborsoSpese::query()->sole();
        [$modulo, $scontrino] = $rimborso->getMedia('allegati')->all();
        $this->get(route('rimborsi.show', $rimborso))->assertOk()
            ->assertDontSee('Elimina modulo.pdf')
            ->assertSee('Elimina scontrino.pdf');
        $this->delete(route('allegati.destroy', ['rimborsi', $rimborso->id, $modulo->id]))->assertSessionHasErrors('file');
        $this->delete(route('allegati.destroy', ['rimborsi', $rimborso->id, $scontrino->id]))->assertSessionHasNoErrors();
        $this->assertSame([$modulo->id], $rimborso->fresh()->getMedia('allegati')->pluck('id')->all());
    }

    public function test_senza_modulo_firmato_o_oltre_i_limiti_non_si_registra(): void
    {
        $socio = $this->creaSocio();
        $this->registra($socio, [$this->voce(5, true)], ['modulo' => null])->assertSessionHasErrors('modulo');
        $this->registra($socio, [$this->voce(20, false)])->assertSessionHasErrors('file');
        $this->registra($socio, [$this->voce(11, true)])->assertSessionHasErrors('voci');
        $this->registra($socio, [])->assertSessionHasErrors('voci');
        $this->registra($socio, [$this->voce(5, true, '2026-12-23')])->assertSessionHasErrors('voci.0.data');
        $this->assertSame(0, RimborsoSpese::query()->count());

        // Il limite del giorno conta anche quello che il volontario ha già chiesto dall'area soci
        RimborsoSpese::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'descrizione' => 'Altro', 'voci' => [['data' => '2026-12-10', 'descrizione' => 'Bus', 'importo' => 8, 'autocertificata' => true]], 'totale' => 8]);
        $this->registra($socio, [$this->voce(5, true)])->assertSessionHasErrors('voci');
    }

    public function test_volontari_di_altre_associazioni_o_usciti_e_permessi(): void
    {
        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->registra($estraneo, [$this->voce(5, true)])->assertNotFound();
        $this->registra($this->creaSocio(['stato' => Socio::STATI_FUORI[0]]), [$this->voce(5, true)])->assertNotFound();

        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->get(route('rimborsi.create'))->assertForbidden();
        $this->post(route('rimborsi.store'))->assertForbidden();
        $this->assertSame(0, RimborsoSpese::query()->count());
    }

    public function test_nota_spese_in_ogni_stato(): void
    {
        $rimborso = $this->pagato($this->creaSocio(['nome' => 'Ada', 'cognome' => 'Alfa']));
        $testo = $this->testo($rimborso);
        foreach (['Ada Alfa', 'Turno in mensa', '10/12/2026', 'Giustificativo', '30,00 €', 'Approvata il 22/12/2026 da '.$this->admin->nome_completo, 'Pagata il 22/12/2026, contanti', 'è sul modulo firmato'] as $atteso) {
            $this->assertStringContainsString($atteso, $testo);
        }

        $chiesto = RimborsoSpese::create(['associazione_id' => $this->associazione->id, 'socio_id' => $rimborso->socio_id, 'descrizione' => 'Bus', 'voci' => [['data' => '2026-12-11', 'descrizione' => 'Bus', 'importo' => 2, 'autocertificata' => true]], 'totale' => 2]);
        $testo = $this->testo($chiesto);
        $this->assertStringContainsString('Da approvare', $testo);
        $this->assertStringContainsString('dall\'area soci con la dichiarazione', $testo);
        $this->assertStringContainsString('Autocertificazione, D.P.R. 445/2000', $testo);
        $chiesto->update(['stato' => 'rifiutato', 'motivazione' => 'Non prevista', 'deciso_il' => now()]);
        $testo = $this->testo($chiesto);
        $this->assertStringContainsString('Non prevista', $testo);
        $this->assertStringNotContainsString('quietanza', $testo);
    }

    public function test_al_pagamento_la_nota_si_salva_e_se_si_annulla_sparisce(): void
    {
        $rimborso = $this->pagato($this->creaSocio());
        $salvata = $rimborso->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA)->sole();
        $this->assertSame('media_private', $salvata->disk);
        $scaricata = $this->get(route('rimborsi.distinta', $rimborso))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(stream_get_contents($salvata->stream()), $scaricata->getContent());
        // Fra gli allegati caricati a mano non compare
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertDontSee($salvata->getCustomProperty('nome_originale'));

        // Se il salvataggio era fallito si rifà scaricandola
        $rimborso->clearMediaCollection(RimborsoSpese::COLLEZIONE_DISTINTA);
        $this->get(route('rimborsi.distinta', $rimborso))->assertOk();
        $this->assertCount(1, $rimborso->fresh()->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA));

        // Manca solo il file, per esempio dopo un ripristino: si rifà anche quello
        $orfana = $rimborso->fresh()->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA)->sole();
        Storage::disk('media_private')->delete($orfana->getPathRelativeToRoot());
        $this->assertStringStartsWith('%PDF', (string) $this->get(route('rimborsi.distinta', $rimborso))->assertOk()->getContent());
        $rifatta = $rimborso->fresh()->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA)->sole();
        Storage::disk('media_private')->assertExists($rifatta->getPathRelativeToRoot());
        // Solo i caratteri usati, non l'intero font
        $this->assertLessThan(200_000, $rifatta->size);

        $this->post(route('rimborsi.annulla', $rimborso))->assertSessionHasNoErrors();
        $this->assertCount(0, $rimborso->fresh()->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA));
        $this->assertCount(2, $rimborso->fresh()->getMedia('allegati'));
        // Non pagata: si scarica ma non si salva
        $this->get(route('rimborsi.distinta', $rimborso))->assertOk();
        $this->assertCount(0, $rimborso->fresh()->getMedia(RimborsoSpese::COLLEZIONE_DISTINTA));
    }

    public function test_la_nota_entra_nell_archivio_ma_non_vale_come_giustificativo(): void
    {
        $rimborso = $this->pagato($this->creaSocio());
        $file = $this->get(route('prima-nota.giustificativi', ['anno' => 2026]))->assertOk()->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($file));
        // Modulo firmato, scontrino, nota spese ed elenco
        $this->assertSame(4, $zip->numFiles);
        $this->assertStringStartsWith('%PDF', (string) $zip->getFromIndex(2));
        $zip->close();
        $this->assertSame(0, Movimento::query()->senzaGiustificativo()->count());
        $rimborso->clearMediaCollection('allegati');
        $this->assertSame(1, Movimento::query()->senzaGiustificativo()->count());
    }

    public function test_in_prima_nota_la_nota_non_conta_fra_gli_allegati(): void
    {
        $rimborso = $this->pagato($this->creaSocio());
        $conta = fn (): int => (int) $this->get(route('prima-nota.index'))->assertOk()->viewData('movimenti')->sole()->origine->media_count;
        // Modulo firmato e scontrino
        $this->assertSame(2, $conta());
        $this->get(route('prima-nota.index'))->assertSee('Allegati del rimborso');
        $rimborso->clearMediaCollection('allegati');
        $this->assertSame(0, $conta());
        $this->get(route('prima-nota.index'))->assertDontSee('Allegati del rimborso');
    }

    public function test_nell_area_soci_solo_le_proprie(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $mio = $this->pagato($socio);
        $altrui = $this->pagato($this->creaSocio());
        $this->actingAs($socio, 'socio');
        $this->get(route('area-soci.rimborsi'))->assertOk()->assertSee(route('area-soci.rimborsi.distinta', $mio), false);
        $this->get(route('area-soci.rimborsi.distinta', $mio))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('area-soci.rimborsi.distinta', $altrui))->assertNotFound();
    }

    public function test_i_forfettari_non_hanno_la_nota_spese(): void
    {
        $sportivo = RimborsoSpese::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'descrizione' => 'Gara', 'voci' => [['data' => '2026-12-11', 'descrizione' => 'Gara', 'importo' => 50, 'autocertificata' => false]], 'totale' => 50, 'tipo' => RimborsoSpese::TIPO_FORFETTARIO]);
        $this->get(route('rimborsi.distinta', $sportivo))->assertNotFound();
        $this->get(route('rimborsi.show', $sportivo))->assertOk()->assertDontSee('Nota spese in PDF');
    }

    public function test_annullare_un_pagamento_mai_fatto_non_cambia_nulla(): void
    {
        $this->registra($socio = $this->creaSocio(), [$this->voce(30, false)], ['file' => [$this->pdf('scontrino.pdf')]])->assertSessionHasNoErrors();
        $rimborso = RimborsoSpese::query()->where('socio_id', $socio->id)->sole();
        app(RimborsiVolontari::class)->annullaPagamento($rimborso);
        $this->assertSame(RimborsoSpese::STATO_RICHIESTO, $rimborso->fresh()->stato);
        $this->assertSame(0, Movimento::query()->count());
    }

    public function test_ogni_spesa_ha_data_descrizione_e_importo_giusti(): void
    {
        $socio = $this->creaSocio();
        $casi = [
            ['data' => null, 'data'], ['data' => '10/12/2026', 'data'], ['descrizione' => null, 'descrizione'], ['descrizione' => str_repeat('a', 201), 'descrizione'],
            ['importo' => null, 'importo'], ['importo' => 0, 'importo'], ['importo' => -3, 'importo'], ['importo' => '3.123', 'importo'], ['importo' => 100000, 'importo'],
        ];
        foreach ($casi as $caso) {
            $campo = array_pop($caso);
            $this->registra($socio, [$caso + $this->voce(5, true)])->assertSessionHasErrors("voci.0.{$campo}");
        }
        $this->registra($socio, [])->assertSessionHasErrors(['voci' => 'Scrivi almeno una spesa.']);
        $this->registra($socio, [$this->voce(5, true)], ['socio_id' => ''])->assertSessionHasErrors(['socio_id' => 'Scegli il volontario.']);
        $this->registra($socio, array_fill(0, 31, $this->voce(1, false)), ['file' => [$this->pdf('scontrino.pdf')]])->assertSessionHasErrors('voci');
        $this->registra($socio, [$this->voce(5, false)], ['file' => array_fill(0, 11, $this->pdf('scontrino.pdf'))])->assertSessionHasErrors('file');
        $this->assertSame(0, RimborsoSpese::query()->count());

        // Ai limiti si registra, con i centesimi giusti
        $this->registra($socio, array_fill(0, 30, $this->voce(0.07, false)), ['file' => array_map(fn (int $i): UploadedFile => $this->pdf("scontrino-{$i}.pdf"), range(1, 10))])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['2.10', 11], [RimborsoSpese::query()->sole()->totale, RimborsoSpese::query()->sole()->getMedia('allegati')->count()]);
    }

    public function test_la_nota_spese_la_scarica_solo_chi_vede_i_rimborsi(): void
    {
        $rimborso = $this->pagato($this->creaSocio());
        $this->get(route('rimborsi.distinta', $rimborso))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="nota-spese-2026-12-22-'.substr($rimborso->id, 0, 8).'.pdf"');
        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('rimborsi.distinta', $rimborso))->assertForbidden();
    }
}
