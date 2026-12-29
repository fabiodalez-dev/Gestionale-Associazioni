<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Struttura\ConvocazioneRiunioneNotification;
use App\Support\Media\CaricaAllegato;
use App\Support\Media\PdfNelBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/** Videoconferenza, ordine del giorno e documenti per i convocati (#321). */
class RiunioniDistanzaTest extends TestCase
{
    use RefreshDatabase;

    private const STANZA = 'https://meet.example.com/stanza?pwd=segreta1';

    private Associazione $associazione;

    private Riunione $riunione;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create();
        $this->riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id, 'url_remoto' => self::STANZA,
            'odg' => [['punto' => 'Rendiconto', 'descrizione' => 'Relazione <del> tesoriere'], ['punto' => 'Varie', 'descrizione' => null]],
        ]);
    }

    private function segreteria(): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]))->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function socio(bool $convocato = true, ?Riunione $riunione = null): Socio
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        if ($convocato) {
            RiunionePartecipante::factory()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => ($riunione ?? $this->riunione)->id, 'socio_id' => $socio->id, 'carica_ruolo' => null]);
        }
        $this->app['auth']->forgetGuards();
        $this->actingAs($socio, 'socio');

        return $socio;
    }

    private function allegato(string $nome = 'rendiconto.pdf', string $contenuto = "%PDF-1.4\n%%EOF", ?Riunione $riunione = null): Media
    {
        $riunione ??= $this->riunione;
        CaricaAllegato::su($riunione, UploadedFile::fake()->createWithContent($nome, $contenuto));

        return $riunione->refresh()->getMedia(Riunione::COLLEZIONE_ALLEGATI)->last();
    }

    /** @return array<string, mixed> */
    private function dati(string $url): array
    {
        return ['titolo' => 'Assemblea', 'organo' => Riunione::ORGANO_ASSEMBLEA_ORDINARIA, 'data_ora' => now()->addWeek()->format('Y-m-d H:i'), 'stato' => 'pianificata', 'url_remoto' => $url];
    }

    public function test_il_collegamento_si_salva_e_non_finisce_nel_registro(): void
    {
        $this->segreteria();
        foreach (['http://meet.example.com/a', 'https://utente:segreto@meet.example.com/a', 'https://utente@meet.example.com/a', 'javascript:alert(1)', 'https://meet.example.com/'.str_repeat('a', 500)] as $no) {
            $this->put(route('riunioni.update', $this->riunione), $this->dati($no))->assertSessionHasErrors('url_remoto');
        }
        $nuovo = 'https://zoom.example.com/j/1?pwd=altra2';
        $this->put(route('riunioni.update', $this->riunione), $this->dati($nuovo))->assertSessionHasNoErrors();
        $this->assertSame($nuovo, $this->riunione->refresh()->url_remoto);
        $this->get(route('riunioni.show', $this->riunione))->assertOk()->assertSee($nuovo);

        $registro = Activity::query()->get()->toJson();
        $this->assertStringNotContainsString('segreta1', $registro);
        $this->assertStringNotContainsString('altra2', $registro);
        $this->assertArrayNotHasKey('url_remoto', $this->riunione->toArray());

        $this->put(route('riunioni.update', $this->riunione), $this->dati(''))->assertSessionHasNoErrors();
        $this->assertNull($this->riunione->refresh()->url_remoto);
    }

    public function test_nella_convocazione_solo_se_la_riunione_e_da_tenere(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $email = fn (Riunione $r): string => (string) (new ConvocazioneRiunioneNotification($r))->toMail($socio)->render();

        $this->assertStringContainsString('meet.example.com/stanza', $email($this->riunione));
        $this->assertStringNotContainsString('meet.example.com', json_encode((new ConvocazioneRiunioneNotification($this->riunione))->toArray($socio)));
        $direttivo = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'url_remoto' => self::STANZA]);
        $this->assertStringContainsString('meet.example.com/stanza', $email($direttivo));

        foreach ([Riunione::STATO_SVOLTA, Riunione::STATO_ANNULLATA] as $stato) {
            $this->riunione->update(['stato' => $stato]);
            $this->assertNull($this->riunione->collegamentoRemoto());
            $this->assertStringNotContainsString('meet.example.com', $email($this->riunione));
        }
        $this->assertStringNotContainsString('videoconferenza', $email(Riunione::factory()->create(['associazione_id' => $this->associazione->id])));
    }

    public function test_in_area_soci_lo_vede_solo_chi_e_convocato(): void
    {
        $this->socio();
        $this->get(route('area-soci.assemblee'))->assertOk()->assertSee('meet.example.com/stanza')->assertSee('referrerpolicy="no-referrer"', false);
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertSee('meet.example.com/stanza');

        $this->riunione->update(['stato' => Riunione::STATO_SVOLTA]);
        $this->get(route('area-soci.assemblee'))->assertOk()->assertDontSee('meet.example.com');
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertDontSee('meet.example.com');

        $this->riunione->update(['stato' => Riunione::STATO_PIANIFICATA]);
        $this->socio(convocato: false);
        $this->get(route('area-soci.assemblee'))->assertOk()->assertDontSee('meet.example.com');
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertRedirect(route('area-soci.assemblee'));
    }

    public function test_l_ordine_del_giorno_e_nella_pagina_del_voto(): void
    {
        $this->socio();
        $pagina = $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertSee('Ordine del giorno')
            ->assertSee('Rendiconto')->assertSee('Varie')->assertSee('Relazione &lt;del&gt; tesoriere', false)->getContent();
        // Senza votazioni è già aperto
        $this->assertMatchesRegularExpression('/<details class="card mb-4"\s+open\s*>/', (string) $pagina);

        // Di quelle già tenute si vedono solo i titoli, come prima
        $this->riunione->update(['stato' => Riunione::STATO_SVOLTA]);
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertSee('Rendiconto')->assertDontSee('tesoriere');
        $this->riunione->update(['odg' => null]);
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertDontSee('Ordine del giorno');
    }

    public function test_la_segreteria_sceglie_i_pdf_da_mostrare(): void
    {
        $pdf = $this->allegato();
        $testo = $this->allegato('appunti.txt', 'Appunti');
        $this->segreteria();
        $mostra = fn (Media $m, int $visibile = 1, ?Riunione $r = null) => $this->put(route('riunioni.documenti.mostra', [$r ?? $this->riunione, $m->id]), ['visibile' => $visibile]);

        $this->get(route('riunioni.show', $this->riunione))->assertOk()->assertSee('Mostra ai convocati');
        $this->assertCount(0, $this->riunione->documentiPartecipanti());
        $mostra($pdf)->assertRedirect()->assertSessionHas('success');
        $this->assertSame([$pdf->id], $this->riunione->refresh()->documentiPartecipanti()->pluck('id')->all());
        $this->get(route('riunioni.show', $this->riunione))->assertOk()->assertSee('Lo vedono i convocati');
        $mostra($pdf, 0);
        $this->assertCount(0, $this->riunione->refresh()->documentiPartecipanti());

        // Solo PDF, della riunione giusta e di un'assemblea
        $mostra($testo)->assertNotFound();
        $altra = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id]);
        $mostra($pdf, 1, $altra)->assertNotFound();
        $direttivo = Riunione::factory()->create(['associazione_id' => $this->associazione->id]);
        $mostra($this->allegato(riunione: $direttivo), 1, $direttivo)->assertNotFound();

        $this->actingAs(Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]));
        $mostra($pdf)->assertForbidden();
    }

    public function test_un_convocato_apre_solo_i_documenti_mostrati(): void
    {
        $pdf = $this->allegato();
        $delega = $this->allegato('delega-firmata.pdf');
        $pdf->setCustomProperty(Riunione::PER_I_PARTECIPANTI, true)->save();
        $apri = fn (Media $m) => $this->get(route('area-soci.assemblee.documento', [$this->riunione, $m->id]));

        $this->socio();
        $this->get(route('area-soci.assemblee'))->assertOk()->assertSee('rendiconto.pdf')->assertDontSee('delega-firmata.pdf');
        $this->get(route('area-soci.assemblee.show', $this->riunione))->assertOk()->assertSee('rendiconto.pdf')->assertDontSee('delega-firmata.pdf');
        $risposta = $apri($pdf)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("script-src 'none'", (string) $risposta->headers->get('Content-Security-Policy'));
        $this->assertStringStartsWith('%PDF', $risposta->streamedContent());
        $apri($delega)->assertNotFound();

        $this->riunione->update(['stato' => Riunione::STATO_ANNULLATA]);
        $apri($pdf)->assertNotFound();
        $this->riunione->update(['stato' => Riunione::STATO_SVOLTA]);
        $apri($pdf)->assertOk();

        $this->socio(convocato: false);
        $apri($pdf)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $apri($pdf)->assertRedirect();
    }

    public function test_un_file_che_non_c_e_piu_da_pagina_non_trovata(): void
    {
        $pdf = $this->allegato();
        $this->assertSame(200, PdfNelBrowser::rispondi($pdf)->getStatusCode());
        Storage::disk($pdf->disk)->delete($pdf->getPathRelativeToRoot());
        $this->expectException(NotFoundHttpException::class);
        PdfNelBrowser::rispondi($pdf);
    }
}
