<?php

namespace Tests\Feature\Banca;

use App\Models\AddebitoSepa;
use App\Models\DistintaSepa;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Models\Tessera;
use App\Notifications\Quote\PreavvisoAddebitoNotification;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RiepilogoIva;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Carbon\CarbonImmutable;
use DOMDocument;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
            $this->post(route('sepa.mandati.store'), ['numero_socio' => 'S'.$n, 'intestatario' => $cognome, 'iban' => self::IBAN, 'firmato_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
            $quote[] = $this->creaQuota($socio, ['importo' => 25.5]);
        }
        $this->assertNotSame(self::IBAN, DB::table('mandati_sepa')->value('iban'));

        $addebito = OraItaliana::giorno()->addDays(15)->toDateString();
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

        $this->travelTo(OraItaliana::giorno()->addDays(16));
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
        $mandato = MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'X', 'iban' => self::IBAN, 'riferimento' => 'M1', 'firmato_il' => OraItaliana::giorno()->subMonths(37)]);
        $corpo = ['addebito_il' => OraItaliana::giorno()->addDays(15)->toDateString(), 'quote' => [$quota->id]];
        // Mai usato da oltre 36 mesi: scaduto
        $this->post(route('sepa.store'), $corpo)->assertSessionHasErrors('quote');
        $mandato->update(['firmato_il' => OraItaliana::giorno()]);
        $this->post(route('sepa.mandati.revoca', $mandato))->assertSessionHasNoErrors();
        $this->post(route('sepa.store'), $corpo)->assertSessionHasErrors('quote');
        $this->assertSame(0, DistintaSepa::query()->count());
    }

    /** @return array{0: DistintaSepa, 1: list<Quota>} */
    private function distinta(float ...$importi): array
    {
        $this->impostazioni();
        $quote = [];
        foreach ($importi as $n => $importo) {
            $socio = $this->creaSocio(['numero_socio' => 'S'.$n]);
            MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'X', 'iban' => self::IBAN, 'riferimento' => 'M'.$n, 'firmato_il' => OraItaliana::giorno()]);
            $quote[] = $this->creaQuota($socio, ['importo' => $importo]);
        }
        $this->post(route('sepa.store'), ['addebito_il' => OraItaliana::giorno()->addDays(15)->toDateString(), 'quote' => array_column($quote, 'id')])->assertSessionHasNoErrors();

        return [DistintaSepa::query()->sole(), $quote];
    }

    public function test_quote_pagate_e_mandati_revocati_non_finiscono_nel_file(): void
    {
        [$distinta, $quote] = $this->distinta(10, 20, 30);
        $quote[0]->update(['data_pagamento' => OraItaliana::giorno(), 'metodo_pagamento' => 'contanti']);
        $this->post(route('sepa.mandati.revoca', MandatoSepa::query()->where('socio_id', $quote[1]->socio_id)->sole()));

        $this->get(route('sepa.file', $distinta))->assertRedirect(route('sepa.show', $distinta))->assertSessionHasErrors('distinta');
        $this->get(route('sepa.show', $distinta))->assertSee('la quota è già pagata')->assertSee('il mandato è revocato');
        $this->post(route('sepa.togli', $distinta))->assertSessionHasNoErrors();
        $this->assertSame('30.00', $distinta->refresh()->totale);
        $this->assertStringContainsString('<NbOfTxs>1</NbOfTxs>', (string) $this->get(route('sepa.file', $distinta))->assertOk()->getContent());

        $quote[2]->update(['data_pagamento' => OraItaliana::giorno(), 'metodo_pagamento' => 'contanti']);
        $this->post(route('sepa.togli', $distinta))->assertRedirect(route('sepa.index'));
        $this->assertSame(0, DistintaSepa::query()->count());
    }

    public function test_un_errore_a_meta_esito_non_perde_l_incasso(): void
    {
        [$distinta, $quote] = $this->distinta(25, 40);
        $quote[0]->update(['importo' => 35]);
        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $evento = 'eloquent.creating: '.Movimento::class;
        Event::listen($evento, fn () => throw new QueryException('mysql', 'insert', [], new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction')));
        $this->post(route('sepa.esito', $distinta))->assertStatus(500);
        Event::forget($evento);
        $this->assertSame(['in_corso'], $distinta->addebiti()->distinct()->pluck('esito')->all());
        $this->assertSame(['35.00', null], [$quote[0]->refresh()->importo, $quote[0]->data_pagamento]);

        // Ripetendo l'operazione l'esito si registra per intero
        $this->post(route('sepa.esito', $distinta));
        $this->assertNotNull($quote[0]->refresh()->data_pagamento);
        $this->assertNotNull($quote[1]->refresh()->data_pagamento);
        $this->assertSame(65.0, (float) Movimento::query()->sum('importo'));
    }

    public function test_il_totale_toglie_gli_insoluti_solo_dopo_l_esito(): void
    {
        [$distinta] = $this->distinta(25, 40);
        $pagine = [route('sepa.index'), route('sepa.show', $distinta)];
        foreach ($pagine as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('€ 65,00')->assertDontSee(' su € 65,00');
        }

        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $insoluto = $distinta->addebiti()->where('importo', 40)->sole();
        $this->post(route('sepa.esito', $distinta), ['insoluti' => [$insoluto->id]])->assertSessionHasNoErrors();
        foreach ($pagine as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('€ 25,00 su € 65,00 (1 insoluto)');
        }

        // Restituita dopo: l'accredito della banca resta quello
        $incassato = $distinta->addebiti()->where('importo', 25)->sole();
        $this->post(route('sepa.contesta', $incassato), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->get(route('sepa.show', $distinta))->assertOk()->assertSee('€ 25,00 su € 65,00 (1 insoluto)')->assertSee('Restituito');

        // Il socio si elimina per sempre, e con lui il suo addebito: era stato incassato, il totale non scende
        $incassato->mandato->socio->forceDelete();
        $this->assertSame(1, $distinta->addebiti()->count());
        foreach ($pagine as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('€ 25,00 su € 65,00 (1 insoluto)');
        }
    }

    public function test_l_elenco_non_carica_gli_addebiti_di_ogni_distinta(): void
    {
        $this->distinta(25, 40);
        $caricati = 0;
        AddebitoSepa::retrieved(function () use (&$caricati): void {
            $caricati++;
        });

        $this->get(route('sepa.index'))->assertOk()->assertSee('€ 65,00')->assertSee('<td>2</td>', false);
        $this->assertSame(0, $caricati);
    }

    public function test_conta_l_importo_addebitato_e_la_restituzione_riapre_la_quota(): void
    {
        [$distinta, $quote] = $this->distinta(25, 40);
        $quote[0]->update(['importo' => 35]);
        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $this->post(route('sepa.esito', $distinta))->assertSessionHasErrors();
        $this->assertSame('25.00', $quote[0]->refresh()->importo);
        $this->assertSame(65.0, (float) Movimento::query()->sum('importo'));

        // In banca arriva un accredito unico
        $csv = UploadedFile::fake()->createWithContent('e.csv', "Data contabile;Descrizione;Dare;Avere\n".OraItaliana::oggi()->format('d/m/Y').';Accredito SDD;;65,00');
        $this->post(route('banca.importa'), ['file' => $csv])->assertSessionHasNoErrors();
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertSame($distinta->id, RigaBanca::query()->sole()->distinta_id);
        $this->get(route('banca.index', ['stato' => 'abbinata']))->assertOk()->assertSee('Addebiti SEPA del');

        $this->travelTo(OraItaliana::giorno()->addDays(20));
        $addebito = $distinta->addebiti()->where('quota_id', $quote[1]->id)->sole();
        $this->get(route('sepa.show', $distinta))->assertOk()->assertSee('Registra restituzione');
        $this->post(route('sepa.contesta', $addebito), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->post(route('sepa.contesta', $addebito), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasErrors('data');
        $this->assertNull($quote[1]->refresh()->data_pagamento);
        $this->assertNull($quote[1]->ricevuta()->first());
        $this->assertSame('40.00', Movimento::query()->where('tipo', 'uscita')->sole()->importo);

        // Pagata di nuovo, il nuovo incasso entra in prima nota
        app(PaymentService::class)->registerOfflinePayment($quote[1], 'bonifico', OraItaliana::oggi()->toDateString());
        $this->assertSame(2, Movimento::query()->where('tipo', 'entrata')->where('importo', 40)->count());
    }

    public function test_restituita_la_quota_associativa_ricorda_la_tessera(): void
    {
        [$distinta, $quote] = $this->distinta(25, 40);
        Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $quote[0]->socio_id, 'anno_validita' => $quote[0]->anno]);
        $quote[1]->forceFill(['categoria' => Quota::CATEGORIA_ALTRO])->save();
        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $this->post(route('sepa.esito', $distinta))->assertSessionHasNoErrors();
        $contesta = fn (Quota $q): string => (string) $this->post(route('sepa.contesta', $distinta->addebiti()->where('quota_id', $q->id)->sole()), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors()->getSession()->get('success');
        $this->assertStringContainsString('Resta valida la tessera '.$quote[0]->annoScritto(), $contesta($quote[0]));
        $this->assertStringNotContainsString('Resta valida', $contesta($quote[1]));
    }

    public function test_restituita_non_dice_valida_una_tessera_annullata(): void
    {
        [$distinta, $quote] = $this->distinta(25);
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $quote[0]->socio_id, 'anno_validita' => $quote[0]->anno]);
        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $this->post(route('sepa.esito', $distinta))->assertSessionHasNoErrors();
        $tessera->update(['stato' => Tessera::STATO_ANNULLATA]);
        $risposta = $this->post(route('sepa.contesta', $distinta->addebiti()->sole()), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('Resta valida', (string) $risposta->getSession()->get('success'));
    }

    public function test_restituzione_prima_dell_estratto_conto_e_con_iva(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true, 'aliquota_iva_default' => 22]);
        $this->associazione->update(['partita_iva' => '12345678903']);
        [$distinta, $quote] = $this->distinta(25, 40);
        foreach ($quote as $quota) {
            $quota->update(['natura' => 'commerciale']);
        }
        $this->travelTo(OraItaliana::giorno()->addDays(16));
        $this->post(route('sepa.esito', $distinta))->assertSessionHasNoErrors();
        $iva = fn () => (new RiepilogoIva(CarbonImmutable::now()->subMonth(), CarbonImmutable::now()->addMonth()))->saldo()['saldo'];
        $this->assertSame(11.72, $iva());

        $this->post(route('sepa.contesta', $distinta->addebiti()->where('importo', 40)->sole()), ['data' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(4.51, $iva());
        $this->get(route('sepa.show', $distinta))->assertSee('Restituito');

        // L'accredito della banca resta di 65 €
        $csv = UploadedFile::fake()->createWithContent('e.csv', "Data contabile;Descrizione;Dare;Avere\n".OraItaliana::oggi()->format('d/m/Y').';Accredito SDD;;65,00');
        $this->post(route('banca.importa'), ['file' => $csv])->assertSessionHasNoErrors();
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');

        // Rinominata, alla prossima restituzione si sdoppierebbe
        $this->assertContains(PrimaNotaService::CATEGORIA_SEPA_RESTITUITI, PrimaNotaService::CATEGORIE_AUTOMATICHE['uscita']);
    }
}
