<?php

namespace Tests\Feature\Banca;

use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Notifications\Quote\PreavvisoAddebitoNotification;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class AddebitiSepaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private const IBAN = 'IT60X0542811101000000123456';

    private function impostazioni(string $versione = 'pain.008.001.08'): void
    {
        $this->put(route('sepa.impostazioni'), ['creditore' => 'DE98ZZZ09999999999', 'iban' => self::IBAN, 'versione' => $versione])->assertSessionHasNoErrors();
    }

    #[TestWith(['pain.008.001.08'])]
    #[TestWith(['pain.008.001.02'])]
    public function test_il_file_rispetta_lo_schema_iso_e_l_esito_segna_le_quote(string $versione): void
    {
        Notification::fake();
        $this->impostazioni($versione);
        $quote = [];
        foreach (['Bianchi', 'Nicolò & Figli'] as $n => $cognome) {
            $socio = $this->creaSocio(['cognome' => $cognome, 'numero_socio' => 'S'.$n, 'email' => "s$n@example.com"]);
            $this->post(route('sepa.mandati.store'), ['numero_socio' => 'S'.$n, 'intestatario' => $cognome, 'iban' => self::IBAN, 'firmato_il' => today()->toDateString()])->assertSessionHasNoErrors();
            $quote[] = $this->creaQuota($socio, ['importo' => 25.5]);
        }
        $this->assertNotSame(self::IBAN, DB::table('mandati_sepa')->value('iban'));

        $addebito = today()->addDays(15)->toDateString();
        $this->get(route('sepa.index'))->assertOk()->assertSee('Bianchi')->assertDontSee(self::IBAN.'</td>', false);
        $this->post(route('sepa.store'), ['addebito_il' => $addebito, 'quote' => [$quote[0]->id, $quote[1]->id], 'avvisa' => 1])->assertSessionHasNoErrors();
        Notification::assertSentOnDemandTimes(PreavvisoAddebitoNotification::class, 2);
        $distinta = DistintaSepa::query()->firstOrFail();
        $this->assertEquals(51, $distinta->totale);

        $xml = $this->get(route('sepa.file', $distinta))->assertOk()->getContent();
        $documento = new DOMDocument;
        $documento->loadXML($xml);
        $this->assertTrue($documento->schemaValidate(base_path("tests/fixtures/sepa/$versione.xsd")));
        $this->assertStringContainsString('<CtrlSum>51.00</CtrlSum>', $xml);

        // Già in distinta: non si addebita due volte
        $this->post(route('sepa.store'), ['addebito_il' => $addebito, 'quote' => [$quote[0]->id]])->assertSessionHasErrors('quote');
        $this->post(route('sepa.esito', $distinta))->assertForbidden();

        $this->travelTo(today()->addDays(16));
        $insoluto = $distinta->addebiti()->where('quota_id', $quote[1]->id)->value('id');
        $this->post(route('sepa.esito', $distinta), ['insoluti' => [$insoluto]])->assertSessionHasNoErrors();
        $this->assertSame('sepa', $quote[0]->refresh()->metodo_pagamento);
        $this->assertSame($addebito, $quote[0]->data_pagamento->toDateString());
        $this->assertNull($quote[1]->refresh()->data_pagamento);
        $this->get(route('sepa.show', $distinta))->assertOk()->assertSee('Insoluto');
        $this->delete(route('sepa.destroy', $distinta))->assertForbidden();
        // L'insoluto torna addebitabile
        $this->get(route('sepa.index'))->assertSee($quote[1]->id);
    }

    public function test_controlla_identificativo_iban_e_mandati_non_validi(): void
    {
        $this->put(route('sepa.impostazioni'), ['creditore' => 'IT00ZZZ0000001234567890', 'iban' => 'IT00', 'versione' => 'x'])->assertSessionHasErrors(['creditore', 'iban', 'versione']);
        $socio = $this->creaSocio(['numero_socio' => 'S1']);
        $quota = $this->creaQuota($socio, ['importo' => 20]);
        $this->impostazioni();
        $mandato = MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'X', 'iban' => self::IBAN, 'riferimento' => 'M1', 'firmato_il' => today()->subMonths(37)]);
        $corpo = ['addebito_il' => today()->addDays(15)->toDateString(), 'quote' => [$quota->id]];
        // Mai usato da oltre 36 mesi: scaduto
        $this->post(route('sepa.store'), $corpo)->assertSessionHasErrors('quote');
        $mandato->update(['firmato_il' => today()]);
        $this->post(route('sepa.mandati.revoca', $mandato))->assertSessionHasNoErrors();
        $this->post(route('sepa.store'), $corpo)->assertSessionHasErrors('quote');
        $this->assertSame(0, DistintaSepa::query()->count());
    }
}
