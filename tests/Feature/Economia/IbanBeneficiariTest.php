<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\ContattoEsterno;
use App\Models\FatturaRicevuta;
use App\Models\RegolaConservazione;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Fatture\LetturaFattura;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** IBAN di volontari da rimborsare e fornitori da pagare (#407). */
class IbanBeneficiariTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const IBAN = 'IT60X0542811101000000123456';

    private const ALTRO = 'DE89370400440532013000';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->travelTo('2027-03-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->update(['codice_fiscale' => '90012345678', 'partita_iva' => null]);
        $this->segreteria();
    }

    private function segreteria(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function rimborso(Socio $socio, array $dati = []): RimborsoSpese
    {
        return RimborsoSpese::create($dati + ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'descrizione' => 'Turno in mensa',
            'voci' => [['data' => '2027-03-01', 'descrizione' => 'Autobus', 'importo' => 8, 'autocertificata' => true]], 'totale' => 8]);
    }

    public function test_il_volontario_scrive_l_iban_nella_richiesta_e_resta_cifrato(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi', 'password_hash' => 'segreta-123']);
        $chiedi = fn (array $altro) => $this->actingAs($socio, 'socio')->post(route('area-soci.rimborsi.store'), $altro + ['descrizione' => 'Turno in mensa', 'dichiaro' => 1,
            'voci' => [['data' => '2027-03-01', 'descrizione' => 'Autobus', 'importo' => 8, 'autocertificata' => 1]]]);

        $chiedi(['iban' => 'IT60X0542811101000000123457'])->assertSessionHasErrors('iban');
        $this->assertSame(0, RimborsoSpese::query()->count());
        $chiedi(['iban' => 'it60 X054 2811 1010 0000 0123 456', 'intestatario_conto' => 'Marco Bianchi'])->assertSessionHasNoErrors();

        $rimborso = RimborsoSpese::query()->sole();
        $this->assertSame([self::IBAN, 'Marco Bianchi'], [$rimborso->iban, $rimborso->intestatario_conto]);
        $this->assertStringNotContainsString('0542811101', (string) DB::table('rimborsi_spese')->value('iban'));
        // Nemmeno nel registro delle modifiche
        $registro = (string) json_encode(DB::table('activity_log')->get());
        $this->assertStringNotContainsString('0542811101', $registro);
        $this->assertStringNotContainsString('Marco Bianchi', $registro);
        $this->get(route('area-soci.rimborsi'))->assertOk()->assertSee('IT60 … 3456')->assertDontSee('Bonifico su '.self::IBAN);
    }

    public function test_senza_iban_la_richiesta_vale_lo_stesso_e_l_intestatario_da_solo_non_si_tiene(): void
    {
        $this->post(route('rimborsi.store'), ['socio_id' => $this->creaSocio()->id, 'descrizione' => 'Consegne', 'intestatario_conto' => 'Qualcuno', 'iban' => '',
            'voci' => [['data' => '2027-03-01', 'descrizione' => 'Autobus', 'importo' => 8, 'autocertificata' => 1]], 'modulo' => UploadedFile::fake()->create('m.pdf', 5, 'application/pdf')])->assertSessionHasNoErrors();

        $rimborso = RimborsoSpese::query()->sole();
        $this->assertSame([null, null], [$rimborso->iban, $rimborso->intestatario_conto]);
    }

    public function test_il_volontario_non_cambia_il_conto_gia_approvato_ma_puo_aggiungerlo(): void
    {
        $socio = $this->creaSocio(['password_hash' => 'segreta-123']);
        $rimborso = $this->rimborso($socio);
        $scrivi = fn (string $iban, ?Socio $chi = null) => $this->actingAs($chi ?? $socio, 'socio')->put(route('area-soci.rimborsi.iban', $rimborso), ['iban' => $iban]);

        $scrivi(self::ALTRO)->assertSessionHasNoErrors();
        $scrivi(self::IBAN)->assertSessionHasNoErrors();
        $rimborso->refresh()->update(['stato' => RimborsoSpese::STATO_APPROVATO]);
        $scrivi(self::ALTRO)->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $rimborso->refresh()->iban);
        $this->get(route('area-soci.rimborsi'))->assertOk()->assertDontSee('Cambia il conto');

        $rimborso->update(['iban' => null]);
        $scrivi(self::ALTRO)->assertSessionHasNoErrors();
        $this->assertSame(self::ALTRO, $rimborso->refresh()->iban);

        $scrivi(self::IBAN, $this->creaSocio(['password_hash' => 'segreta-123']))->assertNotFound();
    }

    public function test_chi_cambia_il_conto_resta_nel_registro_senza_l_iban_intero(): void
    {
        $socio = $this->creaSocio(['password_hash' => 'segreta-123']);
        $rimborso = $this->rimborso($socio);
        $righe = fn () => DB::table('activity_log')->where('event', 'conto')->where('subject_id', $rimborso->id)->orderBy('id')->get();
        $this->actingAs($socio, 'socio')->put(route('area-soci.rimborsi.iban', $rimborso), ['iban' => self::IBAN])->assertSessionHasNoErrors();
        $this->segreteria();
        $this->put(route('rimborsi.iban', $rimborso), ['iban' => self::ALTRO])->assertSessionHasNoErrors();
        // Salvare lo stesso conto non è un cambio
        $this->put(route('rimborsi.iban', $rimborso), ['iban' => self::ALTRO])->assertSessionHasNoErrors();

        $this->assertSame([$socio->id, $this->admin->id], $righe()->pluck('causer_id')->all());
        $this->assertSame(['da' => 'IT60 … 3456', 'a' => 'DE89 … 3000'], array_intersect_key((array) json_decode((string) $righe()[1]->properties, true), ['da' => 1, 'a' => 1]));
        $this->assertStringNotContainsString(self::ALTRO, (string) json_encode($righe()));
    }

    public function test_la_segreteria_corregge_il_conto_finche_il_rimborso_non_e_chiuso(): void
    {
        $rimborso = $this->rimborso($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['stato' => RimborsoSpese::STATO_APPROVATO, 'iban' => self::ALTRO]);
        $this->put(route('rimborsi.iban', $rimborso), ['iban' => self::IBAN])->assertSessionHasNoErrors();
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee(self::IBAN)->assertSee('intestato a Lucia Bianchi');

        $lettore = $this->creaUtenteSenzaPermessi();
        $lettore->givePermissionTo('economia.view');
        $this->actingAs($lettore)->put(route('rimborsi.iban', $rimborso), ['iban' => self::ALTRO])->assertForbidden();
        // Chi può solo leggere vede l'inizio e la fine
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee('IT60 … 3456')->assertDontSee(self::IBAN);

        $this->segreteria();
        $this->post(route('rimborsi.paga', $rimborso), ['data' => '2027-03-10', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();
        $this->put(route('rimborsi.iban', $rimborso), ['iban' => self::ALTRO])->assertSessionHasErrors('iban');
        $this->assertSame(self::IBAN, $rimborso->refresh()->iban);

        $altrove = Associazione::factory()->create();
        $straniero = RimborsoSpese::create(['associazione_id' => $altrove->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $altrove->id])->id, 'descrizione' => 'X', 'voci' => [], 'totale' => 1]);
        $this->put(route('rimborsi.iban', $straniero), ['iban' => self::IBAN])->assertNotFound();
    }

    /** @param  list<array{0: string, 1: string, 2: string}>  $pagamenti  modalità, importo, IBAN */
    private function xml(array $pagamenti, string $condizioni = 'TP02', string $numero = '7', string $ritenuta = ''): string
    {
        $dettagli = implode('', array_map(fn (array $p) => "<DettaglioPagamento><ModalitaPagamento>{$p[0]}</ModalitaPagamento><ImportoPagamento>{$p[1]}</ImportoPagamento>".($p[2] !== '' ? "<IBAN>{$p[2]}</IBAN>" : '').'</DettaglioPagamento>', $pagamenti));
        $trattenuta = $ritenuta !== '' ? "<DatiRitenuta><ImportoRitenuta>{$ritenuta}</ImportoRitenuta></DatiRitenuta>" : '';

        return '<p:FatturaElettronica xmlns:p="http://ivaservizi.agenziaentrate.gov.it/docs/xsd/fatture/v1.2"><FatturaElettronicaHeader><CedentePrestatore><DatiAnagrafici><IdFiscaleIVA><IdCodice>11223344556</IdCodice></IdFiscaleIVA><Anagrafica><Denominazione>Tipografia Verdi</Denominazione></Anagrafica></DatiAnagrafici></CedentePrestatore><CessionarioCommittente><DatiAnagrafici><CodiceFiscale>90012345678</CodiceFiscale></DatiAnagrafici></CessionarioCommittente></FatturaElettronicaHeader>'
            ."<FatturaElettronicaBody><DatiGenerali><DatiGeneraliDocumento><TipoDocumento>TD01</TipoDocumento><Data>2027-02-01</Data><Numero>{$numero}</Numero>{$trattenuta}<ImportoTotaleDocumento>122.00</ImportoTotaleDocumento></DatiGeneraliDocumento></DatiGenerali>"
            .'<DatiBeniServizi><DettaglioLinee><Descrizione>Volantini</Descrizione></DettaglioLinee><DatiRiepilogo><AliquotaIVA>22.00</AliquotaIVA><ImponibileImporto>100.00</ImponibileImporto><Imposta>22.00</Imposta></DatiRiepilogo></DatiBeniServizi>'
            .($dettagli !== '' ? "<DatiPagamento><CondizioniPagamento>{$condizioni}</CondizioniPagamento>{$dettagli}</DatiPagamento>" : '').'</FatturaElettronicaBody></p:FatturaElettronica>';
    }

    public function test_dal_file_della_fattura_si_leggono_iban_modalita_e_rate(): void
    {
        $leggi = function (string $xml): array {
            $f = (new LetturaFattura)->leggi($xml)['fatture'][0];

            return [$f['iban'], $f['modalita_pagamento'], $f['pagamento_diverso']];
        };

        $this->assertSame([self::IBAN, 'MP05', false], $leggi($this->xml([['MP05', '122.00', 'IT60 X054 2811 1010 0000 0123 456']])));
        // Al netto della ritenuta l'importo torna
        $this->assertSame([self::IBAN, 'MP05', false], $leggi($this->xml([['MP05', '102.00', self::IBAN]], ritenuta: '20.00')));
        $this->assertSame([null, 'MP12', false], $leggi($this->xml([['MP12', '122.00', '']])));
        // Rate, conti diversi, importo diverso, IBAN sbagliato, codice sconosciuto, nessun dato
        $this->assertSame([self::IBAN, 'MP05', true], $leggi($this->xml([['MP05', '61.00', self::IBAN], ['MP05', '61.00', self::IBAN]], 'TP01')));
        $this->assertSame([null, 'MP05', true], $leggi($this->xml([['MP05', '61.00', self::IBAN], ['MP05', '61.00', self::ALTRO]])));
        $this->assertSame([self::IBAN, null, true], $leggi($this->xml([['MP05', '61.00', self::IBAN], ['MP01', '61.00', '']])));
        $this->assertSame([self::IBAN, 'MP05', true], $leggi($this->xml([['MP05', '50.00', self::IBAN]])));
        $this->assertSame([null, 'MP05', false], $leggi($this->xml([['MP05', '122.00', 'IT60X0542811101000000123457']])));
        $this->assertSame([null, null, false], $leggi($this->xml([['MP99', '122.00', '']])));
        $this->assertSame([null, null, false], $leggi($this->xml([])));
    }

    public function test_un_iban_diverso_da_quello_del_fornitore_si_segnala_e_non_lo_sostituisce(): void
    {
        $contatto = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Tipografia Verdi', 'partita_iva' => '11223344556', 'iban' => self::IBAN]);
        $importa = fn (string $xml) => $this->post(route('fatture-ricevute.importa'), ['file' => [UploadedFile::fake()->createWithContent('a.xml', $xml)]]);

        $importa($this->xml([['MP05', '122.00', self::IBAN]]))->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $importa($this->xml([['MP05', '122.00', self::ALTRO]], numero: '8'))->assertSessionHasNoErrors()->assertSessionHas('warning', fn (string $w) => str_contains($w, 'Fattura 8') && str_contains($w, self::ALTRO));
        $this->assertSame(self::IBAN, $contatto->refresh()->iban);
        $this->get(route('fatture-ricevute.index'))->assertOk()->assertSee('è diverso da quello conosciuto del fornitore');

        // Pagata o annullata, l'avviso non serve più
        $sospetta = FatturaRicevuta::query()->where('numero', '8')->sole();
        $this->assertCount(1, $sospetta->avvisiPagamento());
        $sospetta->update(['pagata_il' => '2027-03-10']);
        $this->assertSame([], $sospetta->refresh()->avvisiPagamento());
    }

    public function test_senza_scheda_il_confronto_e_con_l_ultima_fattura_pagata(): void
    {
        $crea = fn (string $numero, string $iban, array $altro = []) => FatturaRicevuta::create($altro + ['associazione_id' => $this->associazione->id, 'fornitore' => 'Studio Neri', 'numero' => $numero, 'data' => '2027-03-01', 'totale' => 100, 'iban' => $iban]);

        $this->assertSame([], $crea('1', self::IBAN)->avvisiPagamento());
        $crea('2', self::IBAN, ['pagata_il' => '2027-03-05', 'iban_confermato' => true]);
        $this->assertSame([], $crea('3', self::IBAN)->avvisiPagamento());
        $this->assertStringContainsString(self::IBAN, $crea('4', self::ALTRO)->avvisiPagamento()[0]);
        $this->assertSame([], $crea('5', self::ALTRO, ['tipo' => FatturaRicevuta::TIPO_NOTA_CREDITO])->avvisiPagamento());
        $altri = $crea('6', self::IBAN, ['modalita_pagamento' => 'MP12', 'pagamento_diverso' => true])->avvisiPagamento();
        $this->assertCount(2, $altri);
        $this->assertStringContainsString('RiBa', $altri[0]);
        $this->assertFalse(FatturaRicevuta::query()->where('numero', '3')->sole()->ibanMaiUsato());
    }

    /** Pagata in contanti, o altrove perché il conto era sospetto: quel conto non diventa «conosciuto». */
    public function test_un_conto_diventa_conosciuto_solo_se_il_bonifico_e_andato_li(): void
    {
        $crea = fn (string $numero): FatturaRicevuta => FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Studio Neri', 'numero' => $numero, 'data' => '2027-03-01', 'totale' => 100, 'iban' => self::ALTRO]);
        $prima = $crea('1');
        $this->get(route('fatture-ricevute.index'))->assertOk()->assertSee('Ho fatto il bonifico su '.self::ALTRO);
        $this->post(route('fatture-ricevute.paga', $prima), ['data' => '2027-03-10', 'metodo' => 'contanti'])->assertSessionHasNoErrors();
        $this->assertFalse($prima->refresh()->iban_confermato);
        $dopo = $crea('2');
        $this->assertTrue($dopo->ibanMaiUsato());

        // Annullata e registrata di nuovo, questa volta con la conferma
        $this->post(route('fatture-ricevute.annulla', $prima))->assertSessionHasNoErrors();
        $this->post(route('fatture-ricevute.paga', $prima), ['data' => '2027-03-10', 'metodo' => 'bonifico', 'conto_confermato' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($prima->refresh()->iban_confermato);
        $this->assertFalse($dopo->fresh()->ibanMaiUsato());
        $this->post(route('fatture-ricevute.annulla', $prima))->assertSessionHasNoErrors();
        $this->assertFalse($prima->refresh()->iban_confermato);

        // Senza un IBAN non c'è niente da confermare
        $senza = FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Studio Neri', 'numero' => '3', 'data' => '2027-03-01', 'totale' => 100]);
        $this->post(route('fatture-ricevute.paga', $senza), ['data' => '2027-03-10', 'conto_confermato' => '1'])->assertSessionHasNoErrors();
        $this->assertFalse($senza->refresh()->iban_confermato);
    }

    /** Chi registra il pagamento senza la spunta non perde l'avviso sul conto cambiato, ma quel conto non diventa conosciuto. */
    public function test_un_conto_cambiato_si_segnala_anche_se_il_pagamento_di_prima_non_era_confermato(): void
    {
        $crea = fn (string $numero, string $iban): FatturaRicevuta => FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Studio Neri', 'numero' => $numero, 'data' => '2027-03-01', 'totale' => 100, 'iban' => $iban]);
        $this->post(route('fatture-ricevute.paga', $crea('1', self::IBAN)), ['data' => '2027-03-10', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();

        $cambiato = $crea('2', self::ALTRO);
        $this->assertStringContainsString('fatture già pagate a questo fornitore ('.self::IBAN.')', $cambiato->avvisiPagamento()[0]);
        $this->assertSame([1, true], [count($cambiato->avvisiPagamento()), $cambiato->ibanMaiUsato()]);
        $uguale = $crea('3', self::IBAN);
        $this->assertSame([[], true], [$uguale->avvisiPagamento(), $uguale->ibanMaiUsato()]);

        // Appena uno dei due è confermato conta solo quello
        $this->post(route('fatture-ricevute.paga', $cambiato), ['data' => '2027-03-10', 'metodo' => 'bonifico', 'conto_confermato' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([], $crea('4', self::ALTRO)->avvisiPagamento());
        $this->assertStringContainsString('diverso da quello conosciuto', $uguale->fresh()->avvisiPagamento()[0]);
    }

    public function test_l_elenco_cerca_i_conti_conosciuti_una_volta_per_fattura(): void
    {
        foreach (['1', '2', '3'] as $numero) {
            FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Studio Neri', 'numero' => $numero, 'data' => '2027-03-01', 'totale' => 100, 'iban' => self::ALTRO]);
        }
        DB::enableQueryLog();
        $this->get(route('fatture-ricevute.index'))->assertOk();
        $this->assertCount(3, array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'iban_confermato')));
    }

    public function test_un_iban_sbagliato_si_vede_nella_richiesta_che_lo_aveva(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi', 'password_hash' => 'segreta-123']);
        $rimborso = $this->rimborso($socio, ['iban' => self::IBAN]);
        $altro = $this->rimborso($socio, ['iban' => self::ALTRO]);
        $this->actingAs($socio, 'socio')->from(route('area-soci.rimborsi'));
        $html = (string) $this->followingRedirects()->put(route('area-soci.rimborsi.iban', $rimborso), ['conto_di' => $rimborso->id, 'iban' => 'IT60SBAGLIATO'])->assertOk()->getContent();
        $campo = fn (string $k): string => Str::betweenFirst($html, 'id="iban-'.$k.'"', '</div>');
        $this->assertStringContainsString('value="IT60SBAGLIATO"', $campo($rimborso->id));
        $this->assertStringContainsString('invalid-feedback', $campo($rimborso->id));
        foreach (['nuovo' => '', $altro->id => self::ALTRO] as $k => $valore) {
            $this->assertStringContainsString('value="'.$valore.'"', $campo($k));
            $this->assertStringNotContainsString('invalid-feedback', $campo($k));
        }
        $this->assertSame(1, preg_match_all('/<details\s+open/', $html));
    }

    public function test_una_scheda_nuova_con_lo_stesso_nome_non_nasconde_il_conto_gia_noto(): void
    {
        ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Tipografia Verdi', 'partita_iva' => '99999999999', 'iban' => self::IBAN]);
        // Stesso nome, altra partita IVA: nasce un'altra scheda, senza IBAN
        $this->post(route('fatture-ricevute.importa'), ['file' => [UploadedFile::fake()->createWithContent('a.xml', $this->xml([['MP05', '122.00', self::ALTRO]]))]])
            ->assertSessionHas('warning', fn (string $w) => str_contains($w, self::IBAN));
        $this->assertSame(2, ContattoEsterno::query()->count());

        // Nome di un fornitore noto, ma scheda collegata di un altro che ha proprio quell'IBAN
        $altro = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Ditta Furba', 'iban' => self::ALTRO]);
        $falsa = FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia Verdi', 'contatto_esterno_id' => $altro->id, 'numero' => '9', 'data' => '2027-03-01', 'totale' => 10, 'iban' => self::ALTRO]);
        $this->assertStringContainsString(self::IBAN, $falsa->avvisiPagamento()[0]);

        // Senza niente da confrontare lo dice
        $nuovo = FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Mai Visto', 'numero' => '1', 'data' => '2027-03-01', 'totale' => 10, 'iban' => self::ALTRO]);
        $this->assertSame([[], true], [$nuovo->avvisiPagamento(), $nuovo->ibanMaiUsato()]);
        $this->get(route('fatture-ricevute.index'))->assertOk()->assertSee('Nessun pagamento precedente sul conto '.self::ALTRO);
    }

    public function test_iban_e_modalita_si_scrivono_anche_a_mano(): void
    {
        $dati = ['fornitore' => 'Studio Neri', 'numero' => '3', 'data' => '2027-03-01', 'totale' => 100];
        $this->post(route('fatture-ricevute.store'), $dati + ['iban' => 'IT00X0542811101000000123456'])->assertSessionHasErrors('iban');
        $this->post(route('fatture-ricevute.store'), $dati + ['modalita_pagamento' => 'XX'])->assertSessionHasErrors('modalita_pagamento');
        $this->post(route('fatture-ricevute.store'), $dati + ['iban' => 'it60 x054 2811 1010 0000 0123 456', 'modalita_pagamento' => 'MP05', 'pagamento_diverso' => '1'])->assertSessionHasNoErrors();
        $fattura = FatturaRicevuta::query()->sole();
        $this->assertSame([self::IBAN, 'MP05', true], [$fattura->iban, $fattura->modalita_pagamento, $fattura->pagamento_diverso]);

        // Senza la spunta la fattura torna normale
        $this->put(route('fatture-ricevute.update', $fattura), $dati + ['iban' => self::IBAN])->assertSessionHasNoErrors();
        $this->assertFalse($fattura->refresh()->pagamento_diverso);
    }

    public function test_dopo_il_tempo_scelto_l_iban_dei_rimborsi_si_cancella(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $pagato = $this->rimborso($socio, ['stato' => 'pagato', 'pagato_il' => '2026-10-01', 'iban' => self::IBAN, 'intestatario_conto' => 'Marco Bianchi']);
        $rifiutato = $this->rimborso($socio, ['stato' => 'rifiutato', 'deciso_il' => '2026-10-01 10:00:00', 'iban' => self::IBAN]);
        $recente = $this->rimborso($socio, ['stato' => 'pagato', 'pagato_il' => '2027-02-01', 'iban' => self::IBAN]);
        $aperto = $this->rimborso($socio, ['stato' => 'approvato', 'deciso_il' => '2026-10-01 10:00:00', 'iban' => self::IBAN]);
        $this->rimborso($socio, ['stato' => 'pagato', 'pagato_il' => '2026-10-01']);
        $servizio = app(Conservazione::class);
        $this->assertArrayNotHasKey('iban_rimborsi', $servizio->anteprima($this->associazione->id));

        RegolaConservazione::create(['associazione_id' => $this->associazione->id, 'categoria' => 'iban_rimborsi', 'mesi' => 3]);
        $anteprima = $servizio->anteprima($this->associazione->id);
        $this->assertSame(2, $anteprima['iban_rimborsi']['totale']);
        $this->assertEqualsCanonicalizing(['pagato il 01/10/2026', 'rifiutato il 01/10/2026'], array_column($anteprima['iban_rimborsi']['righe'], 'dettaglio'));
        $this->assertSame(2, $servizio->applica($this->associazione->id, $anteprima)['iban_rimborsi']);

        $this->assertSame([null, null, '8.00', 'pagato'], [$pagato->refresh()->iban, $pagato->intestatario_conto, $pagato->totale, $pagato->stato]);
        $this->assertNull($rifiutato->refresh()->iban);
        $this->assertSame([self::IBAN, self::IBAN], [$recente->refresh()->iban, $aperto->refresh()->iban]);
    }

    public function test_riducendo_la_scheda_del_socio_spariscono_gli_iban(): void
    {
        $socio = $this->creaSocio();
        $rimborso = $this->rimborso($socio, ['stato' => 'pagato', 'pagato_il' => '2027-02-01', 'iban' => self::IBAN, 'intestatario_conto' => 'Marco Bianchi']);
        app(AnonimizzaSocio::class)->riduci($socio);
        $this->assertSame([null, null, '8.00'], [$rimborso->refresh()->iban, $rimborso->intestatario_conto, $rimborso->totale]);
    }
}
