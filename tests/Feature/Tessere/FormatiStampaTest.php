<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\TesseraPdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Issue #47 — formati di stampa delle tessere: A4 (default, quello storico),
 * card CR80 una per pagina, A4 da 10 biglietti per foglio.
 */
class FormatiStampaTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $assoc;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assoc = Associazione::factory()->create();
        $this->admin = $this->creaAdmin($this->assoc);
    }

    private function creaTessere(int $quante): void
    {
        for ($i = 0; $i < $quante; $i++) {
            $socio = Socio::factory()->create(['associazione_id' => $this->assoc->id]);
            Tessera::factory()->create([
                'socio_id' => $socio->id,
                'associazione_id' => $this->assoc->id,
            ]);
        }
    }

    private function contaPagine(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $pdf);
    }

    /** @return array{0: float, 1: float} larghezza e altezza della prima MediaBox */
    private function mediaBox(string $pdf): array
    {
        $this->assertSame(1, preg_match('#/MediaBox\s*\[\s*([\d.\-]+)\s+([\d.\-]+)\s+([\d.]+)\s+([\d.]+)\s*\]#', $pdf, $m));

        return [(float) $m[3] - (float) $m[1], (float) $m[4] - (float) $m[2]];
    }

    private function stampaMassiva(array $parametri): string
    {
        $response = $this->actingAs($this->admin)
            ->withSession(['associazione_id' => $this->assoc->id])
            ->get(route('tessere.stampa-massiva', ['anno' => now()->year, ...$parametri]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');

        // Stampa a blocchi (#58): fino a un blocco il PDF arriva come file su disco
        return (string) $response->streamedContent();
    }

    public function test_a4_10_raggruppa_23_tessere_in_3_fogli(): void
    {
        $this->creaTessere(23);

        $pdf = $this->stampaMassiva(['formato' => 'a4-10']);

        $this->assertSame(3, $this->contaPagine($pdf));
        [$larghezza, $altezza] = $this->mediaBox($pdf);
        $this->assertEqualsWithDelta(595.28, $larghezza, 0.5);
        $this->assertEqualsWithDelta(841.89, $altezza, 0.5);
    }

    public function test_cr80_una_card_per_pagina_con_la_carta_giusta(): void
    {
        $this->creaTessere(3);

        $pdf = $this->stampaMassiva(['formato' => 'cr80']);

        $this->assertSame(3, $this->contaPagine($pdf));
        [$larghezza, $altezza] = $this->mediaBox($pdf);
        $this->assertEqualsWithDelta(242.65, $larghezza, 0.5);
        $this->assertEqualsWithDelta(153.01, $altezza, 0.5);
    }

    public function test_senza_formato_resta_l_a4_con_una_tessera_per_pagina(): void
    {
        $this->creaTessere(3);

        $pdf = $this->stampaMassiva([]);

        $this->assertSame(3, $this->contaPagine($pdf));
        [$larghezza, $altezza] = $this->mediaBox($pdf);
        $this->assertEqualsWithDelta(595.28, $larghezza, 0.5);
        $this->assertEqualsWithDelta(841.89, $altezza, 0.5);
    }

    public function test_formato_non_valido_nella_stampa_massiva_e_un_errore_di_validazione(): void
    {
        $this->creaTessere(1);

        $this->actingAs($this->admin)
            ->withSession(['associazione_id' => $this->assoc->id])
            ->get(route('tessere.stampa-massiva', ['formato' => 'a3']))
            ->assertRedirect()
            ->assertSessionHasErrors('formato');
    }

    public function test_pdf_singolo_in_cr80(): void
    {
        $this->creaTessere(1);
        $tessera = Tessera::allTenants()->firstOrFail();

        $response = $this->actingAs($this->admin)->get(route('tessere.pdf', ['tessera' => $tessera, 'formato' => 'cr80']));

        $response->assertOk();
        $pdf = (string) $response->getContent();
        $this->assertSame(1, $this->contaPagine($pdf));
        [$larghezza, $altezza] = $this->mediaBox($pdf);
        $this->assertEqualsWithDelta(242.65, $larghezza, 0.5);
        $this->assertEqualsWithDelta(153.01, $altezza, 0.5);
    }

    public function test_pdf_singolo_in_a4_10_e_senza_formato(): void
    {
        $this->creaTessere(1);
        $tessera = Tessera::allTenants()->firstOrFail();

        foreach (['a4-10', null] as $formato) {
            $response = $this->actingAs($this->admin)->get(route('tessere.pdf', array_filter(['tessera' => $tessera, 'formato' => $formato])));
            $response->assertOk();
            $pdf = (string) $response->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertSame(1, $this->contaPagine($pdf));
            [$larghezza] = $this->mediaBox($pdf);
            $this->assertEqualsWithDelta(595.28, $larghezza, 0.5);
        }
    }

    public function test_formato_non_valido_nel_pdf_singolo_e_un_errore_di_validazione(): void
    {
        $this->creaTessere(1);
        $tessera = Tessera::allTenants()->firstOrFail();

        $this->actingAs($this->admin)
            ->get(route('tessere.pdf', ['tessera' => $tessera, 'formato' => 'busta']))
            ->assertRedirect()
            ->assertSessionHasErrors('formato');
    }

    public function test_la_lista_offre_i_tre_formati(): void
    {
        $this->creaTessere(1);

        $response = $this->actingAs($this->admin)
            ->withSession(['associazione_id' => $this->assoc->id])
            ->get(route('tessere.index'));

        $response->assertOk();
        foreach (FormatoStampaTessera::cases() as $formato) {
            $response->assertSee('formato='.$formato->value, false);
            $response->assertSee($formato->etichetta());
        }
    }

    public function test_testo_ridotto_toglie_markup_e_tronca(): void
    {
        $renderer = app(TesseraPdfRenderer::class);

        $this->assertSame('', $renderer->testoRidotto(''));
        $this->assertSame('Riga uno Riga due & tre', $renderer->testoRidotto(nl2br(e("Riga uno\nRiga due & tre"))));
        $this->assertSame('Prima dopo', $renderer->testoRidotto(nl2br(e('Prima <svg viewBox="0 0 1 1"><rect/></svg> dopo'))));
        $this->assertSame(20, mb_strlen($renderer->testoRidotto(str_repeat('a', 50), 17)));
    }

    public function test_l_a4_storico_non_prepara_le_immagini_delle_card(): void
    {
        $this->creaTessere(1);
        $tessera = Tessera::allTenants()->firstOrFail();
        $renderer = app(TesseraPdfRenderer::class);

        $a4 = $renderer->datiCard($tessera, $this->assoc, false);
        $this->assertSame('', $a4['qrUri']);
        $this->assertSame('', $a4['fotoUri']);
        $this->assertNotSame('', $a4['qrSvg']);

        $card = $renderer->datiCard($tessera, $this->assoc);
        $this->assertStringStartsWith('data:image/png;base64,', $card['qrUri']);
    }
}
