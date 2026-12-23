<?php

namespace Tests\Feature\Fatture;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ContattoEsterno;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Rules\Iban;
use App\Services\Fatture\FatturaXml;
use App\Services\Fatture\LetturaFattura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Fatture elettroniche: file XML valido, numerazione, scarto e nuova
 * emissione, incassi e pagamenti in prima nota, lettura dei file ricevuti.
 */
class FattureTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private ContattoEsterno $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->update(['nome' => 'Circolo “Àncora” – APS', 'partita_iva' => '01234567890', 'codice_fiscale' => '90012345678', 'indirizzo' => 'Via Roma 1', 'cap' => '35100', 'citta' => 'Padova', 'provincia' => 'PD']);
        $this->cliente = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'sponsor', 'nome' => 'Rossi & Figli S.r.l.', 'partita_iva' => '09876543210', 'indirizzo' => 'Corso Italia 2', 'cap' => '20100', 'comune' => 'Milano', 'provincia' => 'MI', 'codice_destinatario' => 'ABC1234']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $dati */
    private function bozza(array $dati = []): FatturaEmessa
    {
        $this->post(route('fatture.store'), $dati + [
            'tipo' => 'TD01', 'contatto_esterno_id' => $this->cliente->id, 'data' => '2027-03-10', 'aliquota_iva' => 22, 'esigibilita' => 'I',
            'righe' => [['descrizione' => 'Sponsorizzazione torneo', 'quantita' => '1', 'prezzo' => '500'], ['descrizione' => 'Striscione', 'quantita' => '3', 'prezzo' => '33.33'], ['descrizione' => '', 'quantita' => '1', 'prezzo' => '']],
        ])->assertSessionHasNoErrors();

        return FatturaEmessa::query()->latest('created_at')->orderByDesc('id')->where('stato', 'bozza')->firstOrFail();
    }

    private function emessa(array $dati = []): FatturaEmessa
    {
        $fattura = $this->bozza($dati);
        $this->post(route('fatture.emetti', $fattura))->assertSessionHasNoErrors();

        return $fattura->fresh();
    }

    public function test_emette_un_file_valido_e_numera_in_ordine(): void
    {
        $fattura = $this->emessa();
        $this->assertSame(['599.99', '132.00', '731.99'], [$fattura->imponibile, $fattura->imposta, $fattura->totale]);
        $this->assertSame('1/2027', $fattura->numeroCompleto());

        $xml = simplexml_load_string((string) $fattura->xml);
        $this->assertSame('FPR12', (string) $xml['versione']);
        $this->assertSame('ABC1234', (string) $xml->FatturaElettronicaHeader->DatiTrasmissione->CodiceDestinatario);
        // Trasmittente con il codice fiscale, cedente con la partita IVA
        $this->assertSame('90012345678', (string) $xml->FatturaElettronicaHeader->DatiTrasmissione->IdTrasmittente->IdCodice);
        $this->assertSame('01234567890', (string) $xml->FatturaElettronicaHeader->CedentePrestatore->DatiAnagrafici->IdFiscaleIVA->IdCodice);
        $this->assertSame('Circolo "Àncora" - APS', (string) $xml->FatturaElettronicaHeader->CedentePrestatore->DatiAnagrafici->Anagrafica->Denominazione);
        $this->assertCount(2, $xml->FatturaElettronicaBody->DatiBeniServizi->DettaglioLinee);
        $this->get(route('fatture.xml', $fattura))->assertOk()->assertDownload('IT90012345678_00001.xml');
        $this->get(route('fatture.pdf', $fattura))->assertOk();
        $this->get(route('fatture.show', $fattura))->assertOk()->assertSee('IT90012345678_00001.xml');

        $this->assertSame('2/2027', $this->emessa()->numeroCompleto());
        $vecchia = $this->bozza(['data' => '2027-03-09']);
        $this->post(route('fatture.emetti', $vecchia))->assertSessionHasErrors('fattura');
        $this->assertNull($vecchia->fresh()->numero);
        $this->put(route('fatture.update', $fattura), [])->assertRedirect();
        $this->delete(route('fatture.destroy', $fattura))->assertForbidden();
    }

    public function test_scartata_si_corregge_con_lo_stesso_numero_e_un_altro_file(): void
    {
        $fattura = $this->emessa();
        $this->post(route('fatture.riapri', $fattura))->assertRedirect(route('fatture.edit', $fattura));
        $this->cliente->update(['indirizzo' => 'Corso Italia 22']);
        $this->get(route('fatture.show', $fattura))->assertSee('Corso Italia 22');
        $this->delete(route('fatture.destroy', $fattura))->assertForbidden();
        $this->post(route('fatture.emetti', $fattura))->assertSessionHasNoErrors();
        $fattura->refresh();
        $this->assertSame('1/2027', $fattura->numeroCompleto());
        $this->get(route('fatture.xml', $fattura))->assertDownload('IT90012345678_00002.xml');
    }

    public function test_dati_mancanti_ed_ente_pubblico_con_scissione(): void
    {
        $this->cliente->update(['cap' => null, 'codice_destinatario' => 'UF1234']);
        $fattura = $this->bozza(['esigibilita' => 'S']);
        $this->get(route('fatture.show', $fattura))->assertSee('CAP del cliente');
        $this->post(route('fatture.emetti', $fattura))->assertSessionHasErrors('fattura');

        $this->cliente->update(['cap' => '20100']);
        $this->post(route('fatture.emetti', $fattura))->assertSessionHasNoErrors();
        $this->assertStringContainsString('versione="FPA12"', (string) $fattura->fresh()->xml);
        $this->assertSame(599.99, $fattura->fresh()->daIncassare());
    }

    public function test_senza_iva_serve_la_natura_e_la_nota_di_credito_richiama_la_fattura(): void
    {
        $dati = ['tipo' => 'TD01', 'contatto_esterno_id' => $this->cliente->id, 'data' => '2027-03-10', 'aliquota_iva' => 0, 'esigibilita' => 'I', 'righe' => [['descrizione' => 'Corso', 'quantita' => 1, 'prezzo' => 100]]];
        $this->post(route('fatture.store'), $dati)->assertSessionHasErrors('natura_iva');
        $fattura = $this->emessa(['aliquota_iva' => 0, 'natura_iva' => 'N4', 'riferimento_normativo' => 'Art. 10', 'bollo' => 1]);
        $this->assertSame('0.00', $fattura->imposta);
        $this->assertStringContainsString('<BolloVirtuale>SI', (string) $fattura->xml);

        $this->post(route('fatture.store'), ['tipo' => 'TD04'] + $dati)->assertSessionHasErrors('fattura_collegata_id');
        $this->get(route('fatture.create', ['rettifica' => $fattura->id]))->assertOk()->assertSee('Storno della fattura 1/2027');
        $nota = $this->emessa(['tipo' => 'TD04', 'fattura_collegata_id' => $fattura->id, 'aliquota_iva' => 0, 'natura_iva' => 'N4', 'riferimento_normativo' => 'Art. 10']);
        $this->assertStringContainsString('<IdDocumento>1/2027</IdDocumento>', (string) $nota->xml);
        // La fattura non era incassata: si chiudono a vicenda, senza movimenti
        $this->assertSame([0.0, 0.0], [$nota->daIncassare(), $fattura->fresh()->daIncassare()]);
        $this->post(route('fatture.incassa', $nota), ['data' => '2027-03-10'])->assertSessionHasErrors('fattura');
        $this->post(route('fatture.incassa', $fattura), ['data' => '2027-03-10'])->assertSessionHasErrors('fattura');
        $this->assertSame(0, Movimento::query()->count());
        $this->get(route('fatture.index'))->assertSee('Stornata')->assertDontSee('Da saldare');
        $this->get(route('fatture.show', $fattura))->assertSee('Stornata per intero');
        $this->post(route('fatture.riapri', $fattura))->assertSessionHasErrors('fattura');
    }

    public function test_nota_parziale_e_nota_dopo_l_incasso(): void
    {
        $riga = fn (int $prezzo) => ['righe' => [['descrizione' => 'Sponsor', 'quantita' => 1, 'prezzo' => $prezzo]]];
        $fattura = $this->emessa($riga(100) + ['scadenza' => '2027-03-31']);
        $nota = $this->emessa(['tipo' => 'TD04', 'fattura_collegata_id' => $fattura->id] + $riga(30));
        $this->assertSame(85.4, $fattura->fresh()->daIncassare());
        $troppo = $this->bozza(['tipo' => 'TD04', 'fattura_collegata_id' => $fattura->id] + $riga(80));
        $this->post(route('fatture.emetti', $troppo))->assertSessionHasErrors('fattura');

        $this->post(route('fatture.incassa', $fattura), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->assertSame('85.40', Movimento::query()->sole()->importo);
        $this->post(route('fatture.riapri', $nota))->assertSessionHasErrors('fattura');

        // Dopo l'incasso il denaro va restituito davvero
        $rimborso = $this->emessa(['tipo' => 'TD04', 'fattura_collegata_id' => $fattura->id] + $riga(10));
        $this->assertSame(12.2, $rimborso->daIncassare());
        $this->post(route('fatture.incassa', $rimborso), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->assertSame('12.20', Movimento::query()->where('tipo', 'uscita')->sole()->importo);
    }

    public function test_numerazione_da_un_altro_programma_e_cliente_estero(): void
    {
        $this->put(route('fatture.impostazioni'), ['regime_fiscale' => 'RF01', 'ultimo_numero' => 14, 'ultimo_numero_anno' => 2027, 'ultimo_progressivo' => '0004z'])->assertSessionHasNoErrors();
        $this->get(route('fatture.index'))->assertSee('value="0004Z"', false);
        $fattura = $this->emessa();
        $this->assertSame('15/2027', $fattura->numeroCompleto());
        $this->get(route('fatture.xml', $fattura))->assertDownload('IT90012345678_00050.xml');
        $this->put(route('fatture.impostazioni'), ['regime_fiscale' => 'RF01', 'ultimo_progressivo' => '0-1'])->assertSessionHasErrors('ultimo_progressivo');
        $this->assertSame('16/2027', $this->emessa()->numeroCompleto());

        // All'estero il codice fiscale non finisce nel file: serve l'identificativo
        $this->cliente->update(['nazione' => 'FR', 'partita_iva' => null, 'codice_fiscale' => '1234567']);
        $this->post(route('fatture.emetti', $this->bozza()))->assertSessionHasErrors('fattura');
    }

    public function test_ritenuta_e_iva_della_fattura_scritta_a_mano(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true, 'aliquota_iva_default' => 22]);
        $categoria = CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'nome' => 'Consulenze', 'natura' => 'commerciale']);
        // 1000 + IVA 220, ritenuta 200: si pagano 1020
        $this->post(route('fatture-ricevute.store'), ['fornitore' => 'Studio Neri', 'numero' => '3', 'data' => '2027-03-01', 'totale' => 1220, 'imposta' => 220, 'ritenuta' => 200])->assertSessionHasNoErrors();
        $fattura = FatturaRicevuta::query()->sole();
        $this->get(route('fatture-ricevute.index'))->assertOk()->assertSee('1.020,00');
        $this->post(route('fatture-ricevute.paga', $fattura), ['data' => '2027-03-10', 'categoria_id' => $categoria->id])->assertSessionHasNoErrors();
        $movimento = Movimento::query()->sole();
        $this->assertSame(['1020.00', '1000.00', '220.00', '220.00', '22.00'], [$movimento->importo, $movimento->imponibile, $movimento->imposta, $movimento->imposta_detraibile, $movimento->aliquota_iva]);

        $xml = str_replace('<ImportoTotaleDocumento>', '<DatiRitenuta><TipoRitenuta>RT01</TipoRitenuta><ImportoRitenuta>20.00</ImportoRitenuta><AliquotaRitenuta>20.00</AliquotaRitenuta><CausalePagamento>A</CausalePagamento></DatiRitenuta><ImportoTotaleDocumento>', $this->fileRicevuto());
        $this->assertSame('20.00', (new LetturaFattura)->leggi($xml)['fatture'][0]['ritenuta']);

        // Una ritenuta che supera il totale non entra, né dal file né al pagamento
        $prima = FatturaRicevuta::query()->count();
        $falsa = UploadedFile::fake()->createWithContent('f.xml', str_replace('<ImportoRitenuta>20.00', '<ImportoRitenuta>99999.00', $xml));
        $this->followingRedirects()->post(route('fatture-ricevute.importa'), ['file' => [$falsa]])->assertSee('la ritenuta non può raggiungere il totale');
        $this->assertSame($prima, FatturaRicevuta::query()->count());
        $anomala = FatturaRicevuta::create(['fornitore' => 'X', 'numero' => '9', 'data' => '2027-03-01', 'totale' => 10, 'ritenuta' => 50]);
        $this->post(route('fatture-ricevute.paga', $anomala), ['data' => '2027-03-02'])->assertSessionHasErrors('fattura');
        $this->assertNull($anomala->fresh()->pagata_il);

        // Totale zero: si chiude senza movimento
        $movimenti = Movimento::query()->count();
        $azzerata = FatturaRicevuta::create(['fornitore' => 'Luce', 'numero' => '10', 'data' => '2027-03-01', 'totale' => 0]);
        $this->post(route('fatture-ricevute.paga', $azzerata), ['data' => '2027-03-02'])->assertSessionHasNoErrors();
        $this->assertNotNull($azzerata->fresh()->pagata_il);
        $this->assertSame($movimenti, Movimento::query()->count());
    }

    public function test_incasso_in_prima_nota_con_l_iva_della_fattura(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true, 'aliquota_iva_default' => 22]);
        $fattura = $this->emessa(['aliquota_iva' => 10]);
        $this->post(route('fatture.incassa', $fattura), ['data' => '2027-03-10', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();
        $movimento = Movimento::query()->sole();
        $this->assertSame([$fattura->totale, $fattura->imponibile, $fattura->imposta, '10.00'], [$movimento->importo, $movimento->imponibile, $movimento->imposta, $movimento->aliquota_iva]);

        $this->post(route('fatture.incassa', $fattura), ['data' => '2027-03-10'])->assertSessionHasErrors('fattura');
        $this->post(route('fatture.riapri', $fattura))->assertSessionHasErrors('fattura');
        $this->post(route('fatture.annulla-incasso', $fattura))->assertRedirect();
        $this->assertSame(0, Movimento::query()->count());
    }

    /** Fattura del fornitore costruita con lo stesso generatore. */
    private function fileRicevuto(): string
    {
        $fornitore = Associazione::factory()->create(['nome' => 'Tipografia Verdi', 'partita_iva' => '11223344556', 'codice_fiscale' => '11223344556', 'indirizzo' => 'Via Po 3', 'cap' => '10100', 'citta' => 'Torino', 'provincia' => 'TO']);
        $fattura = new FatturaEmessa(['tipo' => 'TD01', 'data' => '2027-02-01', 'scadenza' => '2027-03-31', 'anno' => 2027, 'numero' => 7, 'progressivo_invio' => 1, 'aliquota_iva' => 22, 'imponibile' => '100.00', 'imposta' => '22.00', 'totale' => '122.00',
            'righe' => [['descrizione' => 'Volantini', 'quantita' => '1.00', 'prezzo' => '100.00', 'totale' => '100.00']],
            'cliente' => ['nome' => 'Circolo', 'codice_fiscale' => '90012345678', 'indirizzo' => 'Via Roma 1', 'cap' => '35100', 'comune' => 'Padova', 'provincia' => 'PD', 'nazione' => 'IT']]);
        $fornitore->fatturazione()->aggiorna(['iban' => 'IT60X0542811101000000123456']);

        return app(FatturaXml::class)->genera($fattura, $fornitore);
    }

    public function test_importa_paga_e_annulla_una_fattura_ricevuta(): void
    {
        $xml = $this->fileRicevuto();
        $this->post(route('fatture-ricevute.importa'), ['file' => [UploadedFile::fake()->createWithContent('a.xml', $xml), UploadedFile::fake()->createWithContent('b.xml', $xml), UploadedFile::fake()->createWithContent('c.xml', '<x/>')]])
            ->assertSessionHasErrors();
        $fattura = FatturaRicevuta::query()->sole();
        $this->assertSame(['Tipografia Verdi', '7/2027', '122.00', '22.00', '2027-03-31'], [$fattura->fornitore, $fattura->numero, $fattura->totale, $fattura->imposta, $fattura->scadenza?->toDateString()]);
        $this->assertSame('11223344556', $fattura->contattoEsterno?->partita_iva);
        $this->get(route('scadenzario.index', ['tipo' => 'fattura']))->assertOk()->assertSee('Pagare fattura 7/2027 di Tipografia Verdi');
        $this->get(route('allegati.index', ['fatture-ricevute', $fattura->id]))->assertOk();

        $this->post(route('fatture-ricevute.paga', $fattura), ['data' => '2027-03-10', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();
        $this->assertSame(['uscita', '122.00'], [Movimento::query()->sole()->tipo, Movimento::query()->sole()->importo]);
        $this->delete(route('fatture-ricevute.destroy', $fattura))->assertForbidden();
        $this->post(route('fatture-ricevute.annulla', $fattura));
        $this->assertSame(0, Movimento::query()->count());
        $this->get(route('fatture-ricevute.index'))->assertOk()->assertSee('Tipografia Verdi');
    }

    public function test_non_importa_file_di_altri_o_con_doctype_e_legge_i_firmati(): void
    {
        $xml = $this->fileRicevuto();
        $this->associazione->update(['codice_fiscale' => '90099999999']);
        $this->post(route('fatture-ricevute.importa'), ['file' => [UploadedFile::fake()->createWithContent('a.xml', $xml)]])->assertSessionHasErrors();
        $this->assertSame(0, FatturaRicevuta::query()->count());

        $lettura = new LetturaFattura;
        $chiave = openssl_pkey_new(['private_key_bits' => 2048]);
        $certificato = openssl_csr_sign(openssl_csr_new(['commonName' => 'Prova'], $chiave), null, $chiave, 1);
        [$da, $a] = [tempnam(sys_get_temp_dir(), 'x'), tempnam(sys_get_temp_dir(), 'p')];
        file_put_contents($da, $xml);
        openssl_cms_sign($da, $a, $certificato, $chiave, [], OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
        $firmata = (string) file_get_contents($a);
        unlink($da);
        unlink($a);
        $this->assertSame('7/2027', $lettura->leggi($firmata)['fatture'][0]['numero']);
        $this->assertSame('7/2027', $lettura->leggi(chunk_split(base64_encode($firmata)))['fatture'][0]['numero']);

        $this->expectException(InvalidArgumentException::class);
        $lettura->leggi('<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><FatturaElettronica>&e;</FatturaElettronica>');
    }

    public function test_permessi_tenant_e_iban(): void
    {
        $fattura = $this->emessa();
        $altra = FatturaEmessa::create(['associazione_id' => Associazione::factory()->create()->id, 'data' => '2027-01-01', 'righe' => [], 'aliquota_iva' => 22]);
        $this->get(route('fatture.show', $altra))->assertNotFound();
        $this->put(route('fatture.impostazioni'), ['regime_fiscale' => 'RF01', 'iban' => 'IT60X0542811101000000123457'])->assertSessionHasErrors('iban');
        $this->put(route('fatture.impostazioni'), ['regime_fiscale' => 'RF19', 'iban' => 'IT60 X054 2811 1010 0000 0123 456'])->assertSessionHasNoErrors();
        $this->assertSame(['RF19', 'IT60X0542811101000000123456'], [$this->associazione->fresh()->fatturazione()->regime_fiscale, $this->associazione->fresh()->fatturazione()->iban]);
        $this->assertTrue(Iban::valido('DE89370400440532013000'));

        $lettore = $this->creaUtenteSenzaPermessi();
        $this->actingAs($lettore)->get(route('fatture.index'))->assertForbidden();
        $lettore->givePermissionTo('economia.view');
        $this->get(route('fatture.show', $fattura))->assertOk();
        $this->post(route('fatture.riapri', $fattura))->assertForbidden();
        $this->put(route('fatture.impostazioni'), [])->assertForbidden();
        $this->post(route('fatture-ricevute.importa'), [])->assertForbidden();
    }
}
