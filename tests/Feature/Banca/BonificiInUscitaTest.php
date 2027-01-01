<?php

namespace Tests\Feature\Banca;

use App\Models\Associazione;
use App\Models\Bonifico;
use App\Models\ContattoEsterno;
use App\Models\Conto;
use App\Models\DistintaBonifici;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\RegolaConservazione;
use App\Models\RigaBanca;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Services\Economia\RimborsiVolontari;
use App\Services\Fatture\FattureService;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\Conservazione;
use App\Services\Privacy\DatiPersonali;
use App\Services\Sepa\BonificiInUscita;
use DOMDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Rimborsi e fatture pagati con un file di bonifici per la banca (#407). */
class BonificiInUscitaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const IBAN = 'IT60X0542811101000000123456';

    private const ALTRO = 'DE89370400440532013000';

    private Conto $conto;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->travelTo('2027-03-10 09:00:00');
        $this->configuraTenant();
        $this->associazione->update(['nome' => 'Circolo Prova']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->conto = Conto::create(['associazione_id' => $this->associazione->id, 'nome' => 'Banca', 'tipo' => 'banca', 'iban' => self::IBAN, 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01']);
        $this->socio = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Alfa']);
    }

    /** @param  array<string, mixed>  $dati */
    private function rimborso(array $dati = []): RimborsoSpese
    {
        return RimborsoSpese::create($dati + ['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'descrizione' => 'Turno in mensa', 'stato' => RimborsoSpese::STATO_APPROVATO, 'totale' => 24.5, 'iban' => self::ALTRO,
            'voci' => [['data' => '2027-03-01', 'descrizione' => 'Treno', 'importo' => 24.5, 'autocertificata' => false]]]);
    }

    /** @param  array<string, mixed>  $dati */
    private function fattura(array $dati = []): FatturaRicevuta
    {
        return FatturaRicevuta::create($dati + ['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia Verdi', 'numero' => '12', 'data' => '2027-03-01', 'totale' => 122, 'iban' => self::ALTRO]);
    }

    private function valore(RimborsoSpese|FatturaRicevuta $documento): string
    {
        return (string) app(BonificiInUscita::class)->daPagare()->first(fn (array $v): bool => $v['documento']->is($documento))['valore'];
    }

    private function distinta(RimborsoSpese|FatturaRicevuta ...$documenti): DistintaBonifici
    {
        $prima = DistintaBonifici::query()->pluck('id');
        $this->post(route('bonifici.store'), ['conto_id' => $this->conto->id, 'esecuzione_il' => '2027-03-11',
            'voci' => array_map($this->valore(...), $documenti)])->assertSessionHasNoErrors();

        return DistintaBonifici::query()->whereNotIn('id', $prima)->sole();
    }

    private function bonifico(RimborsoSpese|FatturaRicevuta $documento): Bonifico
    {
        return $documento->bonifici()->sole();
    }

    private function riga(float $importo, string $descrizione, ?string $riferimento = null, string $data = '2027-03-12'): RigaBanca
    {
        return RigaBanca::create(['associazione_id' => $this->associazione->id, 'conto_id' => $this->conto->id, 'data' => $data, 'importo' => $importo, 'descrizione' => $descrizione, 'riferimento' => $riferimento, 'impronta' => fake()->sha256()]);
    }

    /** @return array<string, bool> proposta => sicura */
    private function proposte(RigaBanca $riga): array
    {
        return array_column(app(AbbinamentoBanca::class)->proposte(collect([$riga]))[$riga->id], 'sicura', 'valore');
    }

    #[TestWith(['pain.001.001.09', '#<ReqdExctnDt>\s*<Dt>2027-03-11</Dt>\s*</ReqdExctnDt>#'])]
    #[TestWith(['pain.001.001.03', '#<ReqdExctnDt>2027-03-11</ReqdExctnDt>#'])]
    public function test_il_file_rispetta_lo_schema_iso(string $versione, string $data): void
    {
        $this->put(route('bonifici.impostazioni'), ['versione_bonifici' => $versione])->assertSessionHasNoErrors();
        $rimborso = $this->rimborso(['intestatario_conto' => 'Niccolò Àlfa & figli']);
        $distinta = $this->distinta($rimborso, $this->fattura(['ritenuta' => 20]));
        $this->assertEquals(126.5, $distinta->totale);

        $risposta = $this->get(route('bonifici.file', $distinta))->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="bonifici-2027-03-11.xml"');
        $xml = (string) $risposta->getContent();
        $documento = new DOMDocument;
        $documento->loadXML($xml);
        $this->assertTrue($documento->schemaValidate(base_path("tests/fixtures/sepa/$versione.xsd")));
        foreach (['<CtrlSum>126.50</CtrlSum>', '<NbOfTxs>2</NbOfTxs>', '<InstdAmt Ccy="EUR">102.00</InstdAmt>', '<IBAN>'.self::ALTRO.'</IBAN>', '<IBAN>'.self::IBAN.'</IBAN>', '<Nm>Niccolo Alfa figli</Nm>',
            '<Ustrd>Fattura 12 del 01/03/2027</Ustrd>', '<EndToEndId>'.str_replace('-', '', $this->bonifico($rimborso)->id).'</EndToEndId>'] as $atteso) {
            $this->assertStringContainsString($atteso, $xml);
        }
        $this->assertMatchesRegularExpression($data, $xml);
        // Scaricarlo non paga niente
        $this->assertSame(RimborsoSpese::STATO_APPROVATO, $rimborso->refresh()->stato);
        $this->assertSame(0, Movimento::query()->count());
    }

    public function test_una_versione_del_file_sconosciuta_si_rifiuta(): void
    {
        $this->put(route('bonifici.impostazioni'), ['versione_bonifici' => 'pain.001.001.99'])->assertSessionHasErrors('versione_bonifici');
        $this->assertSame('pain.001.001.09', $this->associazione->refresh()->sepa()->versione_bonifici);
    }

    public function test_la_pagina_propone_solo_cio_che_si_paga_con_un_bonifico(): void
    {
        $this->rimborso();
        $this->rimborso(['stato' => RimborsoSpese::STATO_RICHIESTO, 'descrizione' => 'Non ancora approvato']);
        $this->rimborso(['iban' => null, 'descrizione' => 'Senza conto']);
        $this->fattura(['modalita_pagamento' => 'MP08', 'numero' => 'CARTA']);
        $this->fattura(['pagamento_diverso' => true, 'numero' => 'RATE']);
        $this->fattura(['pagata_il' => '2027-03-02', 'numero' => 'ZZPAGATA']);
        $this->fattura(['tipo' => FatturaRicevuta::TIPO_NOTA_CREDITO, 'numero' => 'ZZNOTA']);
        // Senza IBAN in fattura vale quello della scheda
        $scheda = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Idraulica Blu', 'iban' => 'IT60 X054 2811 1010 0000 0123 456']);
        $this->fattura(['fornitore' => 'Idraulica Blu', 'numero' => 'SCHEDA', 'iban' => null, 'contatto_esterno_id' => $scheda->id]);

        $pagina = $this->get(route('bonifici.index'))->assertOk()->assertSeeInOrder(['Turno in mensa', 'Fattura SCHEDA', self::IBAN, 'Non si possono pagare da qui: 3', 'Senza conto', "manca l'IBAN"], false)
            ->assertSee('Fattura CARTA del 01/03/2027, € 122,00: si paga con carta')->assertSee('Fattura RATE del 01/03/2027, € 122,00: è a rate');
        foreach (['Non ancora approvato', 'ZZPAGATA', 'ZZNOTA'] as $assente) {
            $pagina->assertDontSee($assente);
        }
    }

    public function test_un_iban_diverso_dal_solito_non_e_gia_scelto(): void
    {
        ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Tipografia Verdi', 'iban' => self::IBAN]);
        $this->fattura();
        $pagina = (string) $this->get(route('bonifici.index'))->assertOk()->assertSee('è diverso da quello conosciuto del fornitore')->getContent();
        $this->assertSame(0, preg_match('/name="voci\[\]"[^>]*checked/', $pagina));

        // Un rimborso su un conto già usato per la stessa persona invece sì
        $this->post(route('bonifici.esegui', $this->distinta($this->rimborso())), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->rimborso();
        $this->assertSame(1, preg_match_all('/name="voci\[\]"[^>]*checked/', (string) $this->get(route('bonifici.index'))->getContent()));
    }

    /** Chi entra nell'account di un volontario può scriverci il proprio IBAN: la tesoreria se ne deve accorgere. */
    public function test_il_conto_di_un_rimborso_nuovo_o_cambiato_si_sceglie_a_mano(): void
    {
        $voce = fn (RimborsoSpese $r): array => (array) app(BonificiInUscita::class)->daPagare()->first(fn (array $v): bool => $v['documento']->is($r));
        $primo = $this->rimborso();
        $this->assertSame([[], true], [$voce($primo)['avvisi'], $voce($primo)['nuovo']]);
        $this->get(route('bonifici.index'))->assertOk()->assertSee('Primo pagamento su questo conto');

        // Registrato a mano, anche come bonifico, non dice su quale conto sono andati i soldi
        $this->post(route('rimborsi.paga', $primo), ['data' => '2027-03-10', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();
        $secondo = $this->rimborso();
        $this->assertTrue($voce($secondo)['nuovo']);
        $this->post(route('bonifici.esegui', $this->distinta($secondo)), ['data' => '2027-03-10'])->assertSessionHasNoErrors();

        $uguale = $this->rimborso();
        $this->assertSame([[], false], [$voce($uguale)['avvisi'], $voce($uguale)['nuovo']]);
        $diverso = $this->rimborso(['iban' => self::IBAN]);
        $this->assertFalse($voce($diverso)['nuovo']);
        $this->assertStringContainsString(self::ALTRO, $voce($diverso)['avvisi'][0]);
        $coperto = (array) app(BonificiInUscita::class)->daPagare(coperti: true)->first(fn (array $v): bool => $v['documento']->is($diverso));
        $this->assertStringNotContainsString(self::ALTRO, $coperto['avvisi'][0]);
        $this->assertStringNotContainsString(self::IBAN, $coperto['avvisi'][0]);
        // I conti di un'altra persona non c'entrano
        $altra = $this->rimborso(['socio_id' => $this->creaSocio(['nome' => 'Bea', 'cognome' => 'Beta'])->id]);
        $this->assertTrue($voce($altra)['nuovo']);
        $this->assertSame(1, preg_match_all('/name="voci\[\]"[^>]*checked/', (string) $this->get(route('bonifici.index'))->getContent()));
    }

    public function test_il_conto_preso_dalla_scheda_si_confronta_con_i_pagamenti_gia_fatti(): void
    {
        $scheda = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Idraulica Blu', 'iban' => self::ALTRO]);
        $crea = fn (string $numero) => $this->fattura(['fornitore' => 'Idraulica Blu', 'numero' => $numero, 'iban' => null, 'contatto_esterno_id' => $scheda->id]);
        $prima = $crea('1');
        $this->get(route('bonifici.index'))->assertSee('Primo pagamento su questo conto');
        $this->post(route('bonifici.esegui', $this->distinta($prima)), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        $dopo = $crea('2');
        $this->assertSame([[], false], [$dopo->avvisiPagamento(), $dopo->ibanMaiUsato()]);

        // Qualcuno cambia l'IBAN sulla scheda: la fattura non dice niente, il conto già pagato sì
        $scheda->update(['iban' => self::IBAN]);
        $avviso = $dopo->fresh()->avvisiPagamento()[0];
        $this->assertStringContainsString('della scheda del fornitore ('.self::IBAN.') è diverso', $avviso);
        $this->assertStringContainsString(self::ALTRO, $avviso);
        $this->assertSame(0, preg_match('/name="voci\[\]"[^>]*checked/', (string) $this->get(route('bonifici.index'))->getContent()));

        // Una scheda con lo stesso nome e il conto nuovo non copre la differenza
        ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Idraulica Blu', 'iban' => self::IBAN]);
        $this->assertStringContainsString(self::ALTRO, $dopo->fresh()->avvisiPagamento()[0]);
    }

    public function test_un_conto_mai_pagato_si_sceglie_a_mano_anche_se_la_rubrica_lo_conferma(): void
    {
        $scheda = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Tipografia Verdi', 'iban' => self::ALTRO]);
        $fattura = $this->fattura(['contatto_esterno_id' => $scheda->id]);
        $this->assertSame([[], true], [$fattura->avvisiPagamento(), $fattura->ibanMaiUsato()]);
        $scelte = fn (): int => (int) preg_match_all('/name="voci\[\]"[^>]*checked/', (string) $this->get(route('bonifici.index'))->assertOk()->getContent());
        $this->assertSame(0, $scelte());

        $this->fattura(['numero' => '1', 'pagata_il' => '2027-03-02']);
        $this->assertSame(0, $scelte(), 'Pagata, ma nessuno ha detto che era su questo conto');
        $this->fattura(['numero' => '2', 'pagata_il' => '2027-03-02', 'iban_confermato' => true]);
        $this->assertSame(1, $scelte());
    }

    public function test_un_documento_non_finisce_in_due_distinte(): void
    {
        $rimborso = $this->rimborso();
        $dati = ['conto_id' => $this->conto->id, 'esecuzione_il' => '2027-03-11', 'voci' => [$this->valore($rimborso)]];
        $distinta = $this->distinta($rimborso);
        $this->post(route('bonifici.store'), $dati)->assertSessionHasErrors('voci');
        $this->post(route('bonifici.store'), ['voci' => []] + $dati)->assertSessionHasErrors('voci');
        $this->post(route('bonifici.store'), ['esecuzione_il' => '2027-03-09'] + $dati)->assertSessionHasErrors('esecuzione_il');
        $this->assertSame(1, DistintaBonifici::query()->count());

        // Eliminata la distinta torna libero
        $this->delete(route('bonifici.destroy', $distinta))->assertSessionHasNoErrors();
        $this->post(route('bonifici.store'), $dati)->assertSessionHasNoErrors();
    }

    public function test_serve_un_conto_con_un_iban_valido_della_propria_associazione(): void
    {
        $voci = [$this->valore($this->rimborso())];
        $dati = ['esecuzione_il' => '2027-03-11', 'voci' => $voci];
        $rotto = Conto::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vecchio', 'tipo' => 'banca', 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01']);
        DB::table('conti')->where('id', $rotto->id)->update(['iban' => 'IT00X']);
        $this->post(route('bonifici.store'), $dati + ['conto_id' => $rotto->id])->assertSessionHasErrors('conto_id');

        $altra = Associazione::factory()->create();
        $estraneo = Conto::withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'nome' => 'Altrui', 'tipo' => 'banca', 'iban' => self::ALTRO, 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01']);
        $this->post(route('bonifici.store'), $dati + ['conto_id' => $estraneo->id])->assertNotFound();
        $this->assertSame(0, DistintaBonifici::query()->count());
    }

    public function test_le_distinte_di_un_altra_associazione_non_si_vedono(): void
    {
        $altra = Associazione::factory()->create();
        $altrui = DistintaBonifici::withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'iban' => self::ALTRO, 'esecuzione_il' => '2027-03-11', 'messaggio' => 'GAALTRUI', 'totale' => 1]);
        $this->get(route('bonifici.show', $altrui))->assertNotFound();
        $this->get(route('bonifici.file', $altrui))->assertNotFound();
        $this->post(route('bonifici.esegui', $altrui), ['data' => '2027-03-10'])->assertNotFound();

        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('bonifici.index'))->assertForbidden();
    }

    public function test_nella_distinta_il_documento_non_si_cambia_e_non_si_paga_a_mano(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);

        $this->post(route('rimborsi.paga', $rimborso), ['data' => '2027-03-10', 'metodo' => 'contanti'])->assertSessionHasErrors('data');
        $this->put(route('rimborsi.iban', $rimborso), ['iban' => self::IBAN])->assertSessionHasErrors('iban');
        $this->assertThrows(fn () => app(RimborsiVolontari::class)->decidi($rimborso, RimborsoSpese::STATO_RIFIUTATO, 'No', $this->admin->id), ValidationException::class);
        $this->post(route('fatture-ricevute.paga', $fattura), ['data' => '2027-03-10'])->assertSessionHasErrors('fattura');
        $this->put(route('fatture-ricevute.update', $fattura), ['fornitore' => 'Altri', 'numero' => '12', 'data' => '2027-03-01', 'totale' => 5])->assertSessionHasErrors('fattura');
        $this->delete(route('fatture-ricevute.destroy', $fattura))->assertSessionHasErrors('fattura');
        $this->assertSame([self::ALTRO, RimborsoSpese::STATO_APPROVATO], [$rimborso->refresh()->iban, $rimborso->stato]);
        $this->assertEquals(122, $fattura->refresh()->totale);

        // Le loro pagine dicono dove si registra
        $this->get(route('rimborsi.show', $rimborso))->assertOk()->assertSee(route('bonifici.show', $distinta))->assertDontSee('Registra pagamento');
        $this->get(route('fatture-ricevute.index', ['anno' => 2027]))->assertOk()->assertSee(route('bonifici.show', $distinta))->assertDontSee('Salva modifiche');
    }

    public function test_eseguita_paga_tutto_tranne_i_respinti_sul_conto_della_distinta(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $respinta = $this->fattura(['numero' => '13', 'totale' => 40]);
        $distinta = $this->distinta($rimborso, $fattura, $respinta);
        $this->travelTo('2027-03-12 09:00:00');
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-13'])->assertSessionHasErrors('data');
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-09'])->assertSessionHasErrors('data');

        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-11', 'respinti' => [$this->bonifico($respinta)->id]])->assertSessionHasNoErrors();
        $this->assertSame([RimborsoSpese::STATO_PAGATO, '2027-03-11'], [$rimborso->refresh()->stato, $rimborso->pagato_il?->toDateString()]);
        $this->assertSame('2027-03-11', $fattura->refresh()->pagata_il?->toDateString());
        $this->assertNull($respinta->refresh()->pagata_il);
        $this->assertSame('2027-03-11', $distinta->refresh()->eseguita_il?->toDateString());
        $this->assertEquals(146.5, $distinta->addebitato());
        foreach ([route('bonifici.index'), route('bonifici.show', $distinta)] as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('€ 146,50 su € 186,50 (1 respinto)');
        }
        $movimenti = Movimento::query()->get();
        $this->assertEqualsCanonicalizing([24.5, 122.0], $movimenti->map(fn (Movimento $m) => (float) $m->importo)->all());
        $this->assertSame([[$this->conto->id, 'bonifico', '2027-03-11']], $movimenti->map(fn (Movimento $m) => [$m->conto_id, $m->metodo, $m->data->toDateString()])->unique()->values()->all());

        // Chiusa: non si ripete, non si elimina e il file non si riscarica
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-11'])->assertForbidden();
        $this->delete(route('bonifici.destroy', $distinta))->assertForbidden();
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        // La respinta si rimette in una distinta nuova
        $this->get(route('bonifici.index'))->assertSee('Fattura 13');
    }

    public function test_quello_che_non_si_registra_resta_in_corso_con_il_motivo(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);
        // Pagata intanto da un'altra parte
        DB::table('rimborsi_spese')->where('id', $rimborso->id)->update(['stato' => RimborsoSpese::STATO_PAGATO]);

        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10'])->assertSessionHasErrors();
        $this->assertSame(Bonifico::ESITO_IN_CORSO, $this->bonifico($rimborso)->esito);
        $this->assertSame(Bonifico::ESITO_ESEGUITO, $this->bonifico($fattura)->esito);
        $this->assertNull($distinta->refresh()->eseguita_il);
        // Iniziata: il file non si riscarica e la distinta non si elimina
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        $this->delete(route('bonifici.destroy', $distinta))->assertForbidden();
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10', 'respinti' => [$this->bonifico($rimborso)->id]])->assertSessionHasNoErrors();
        $this->assertNotNull($distinta->refresh()->eseguita_il);
    }

    public function test_con_un_respinto_e_gli_altri_non_registrati_la_distinta_resta_iniziata(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);
        DB::table('rimborsi_spese')->where('id', $rimborso->id)->update(['stato' => RimborsoSpese::STATO_PAGATO]);

        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10', 'respinti' => [$this->bonifico($fattura)->id]])->assertSessionHasErrors();
        $this->assertSame([Bonifico::ESITO_RESPINTO, Bonifico::ESITO_IN_CORSO], [$this->bonifico($fattura)->esito, $this->bonifico($rimborso)->esito]);
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        $this->delete(route('bonifici.destroy', $distinta))->assertForbidden();
        $this->get(route('bonifici.show', $distinta))->assertOk()->assertDontSee('Scarica il file')->assertSee('Registra i bonifici');
    }

    public function test_un_documento_sparito_si_dice_e_non_ferma_gli_altri(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);
        DB::table('fatture_ricevute')->where('id', $fattura->id)->delete();

        $this->followingRedirects()->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10'])->assertOk()->assertSee("il documento non c'è più")->assertDontSee('Bonifici registrati, anche');
        $this->assertSame(RimborsoSpese::STATO_PAGATO, $rimborso->refresh()->stato);
        $this->assertNotNull($distinta->refresh()->eseguita_il);
        $this->get(route('bonifici.show', $distinta))->assertOk()->assertSee('Fattura 12');
    }

    public function test_annullato_il_pagamento_il_documento_si_puo_ripagare(): void
    {
        $fattura = $this->fattura();
        $rimborso = $this->rimborso();
        $distinta = $this->distinta($fattura, $rimborso);
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        app(FattureService::class)->annullaPagamento($fattura->refresh());
        app(RimborsiVolontari::class)->annullaPagamento($rimborso->refresh());

        $this->assertSame([Bonifico::ESITO_ANNULLATO, Bonifico::ESITO_ANNULLATO], [$this->bonifico($fattura)->esito, $this->bonifico($rimborso)->esito]);
        // Il file era già in banca: non si riscarica e la distinta resta
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        $this->delete(route('bonifici.destroy', $distinta))->assertForbidden();
        $this->get(route('bonifici.show', $distinta))->assertOk()->assertSee('Annullato')->assertDontSee('Scarica il file')
            ->assertSee('€ 0,00 su € 146,50 (2 annullati)');
        $this->assertNotSame($distinta->id, $this->distinta($fattura, $rimborso)->id);
    }

    public function test_annullato_un_bonifico_con_altri_in_corso_il_file_non_torna_scaricabile(): void
    {
        $fattura = $this->fattura();
        $distinta = $this->distinta($fattura, $this->rimborso());
        app(FattureService::class)->paga($fattura->refresh(), '2027-03-10', 'bonifico', null, null, conBonifico: true);
        app(FattureService::class)->annullaPagamento($fattura->refresh());

        $this->assertNull($distinta->refresh()->eseguita_il);
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        $this->delete(route('bonifici.destroy', $distinta))->assertForbidden();
        $this->assertSame(24.5, $distinta->load('bonifici')->addebitato());
        $this->get(route('bonifici.index'))->assertOk()->assertSee('€ 24,50 su € 146,50 (1 annullato)');
    }

    public function test_se_conto_o_importo_cambiano_dopo_aver_letto_la_pagina_la_scelta_non_vale_piu(): void
    {
        $scheda = ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Idraulica Blu', 'iban' => self::ALTRO]);
        $fattura = $this->fattura(['fornitore' => 'Idraulica Blu', 'iban' => null, 'contatto_esterno_id' => $scheda->id]);
        $crea = fn (string $valore) => $this->post(route('bonifici.store'), ['conto_id' => $this->conto->id, 'esecuzione_il' => '2027-03-11', 'voci' => [$valore]]);
        $letto = $this->valore($fattura);
        $this->get(route('bonifici.index'))->assertSee($letto);

        $scheda->update(['iban' => self::IBAN]);
        $crea($letto)->assertSessionHasErrors('voci');
        $scheda->update(['iban' => self::ALTRO]);
        $fattura->update(['totale' => 999]);
        $crea($letto)->assertSessionHasErrors('voci');
        // Un avviso comparso dopo: il fornitore ha già un pagamento su un altro conto
        $fattura->update(['totale' => 122]);
        $pagata = $this->fattura(['fornitore' => 'Idraulica Blu', 'numero' => '1', 'iban' => self::IBAN, 'pagata_il' => '2027-03-02', 'iban_confermato' => true]);
        $crea($letto)->assertSessionHasErrors('voci');
        $crea('fattura:'.$fattura->id)->assertSessionHasErrors('voci.0');
        $this->assertSame(0, DistintaBonifici::query()->count());

        $pagata->delete();
        $crea($letto)->assertSessionHasNoErrors();
        $this->assertSame(self::ALTRO, $this->bonifico($fattura)->iban);
    }

    public function test_l_addebito_unico_della_banca_chiude_la_distinta(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);
        $valore = 'bonifici:'.$distinta->id;

        // Senza parole che la nominano decide una persona, con il codice è sicura, con un altro importo niente
        $this->assertSame([$valore => false], $this->proposte($this->riga(-146.5, 'Disposizione')));
        $this->assertSame([$valore => true], $this->proposte($this->riga(-146.5, 'Addebito '.$distinta->messaggio)));
        $this->assertSame([], $this->proposte($this->riga(-146, 'Distinta bonifici')));
        $this->assertSame([], $this->proposte($this->riga(146.5, 'Distinta bonifici')));
        $riga = $this->riga(-146.5, 'Disposizione', $distinta->messaggio.'-1');
        $this->assertSame([$valore => true], $this->proposte($riga));

        $this->post(route('banca.abbina', $riga), ['proposta' => $valore])->assertSessionHasNoErrors();
        $this->assertSame([RigaBanca::STATO_ABBINATA, $distinta->id], [$riga->refresh()->stato, $riga->distinta_bonifici_id]);
        $this->assertSame('2027-03-12', $rimborso->refresh()->pagato_il?->toDateString());
        $this->assertNotNull($distinta->refresh()->eseguita_il);
        $this->assertSame(2, Movimento::query()->where('conto_id', $this->conto->id)->count());
        // I suoi pagamenti sono già in quell'addebito: un secondo bonifico uguale non si abbina a loro
        $this->assertSame([], $this->proposte($this->riga(-122, 'Bonifico a Tipografia Verdi', data: '2027-03-13')));
        // Una riga sola per distinta
        $altra = $this->riga(-146.5, 'Distinta bonifici');
        $this->assertArrayNotHasKey($valore, $this->proposte($altra));
        $this->post(route('banca.abbina', $altra), ['proposta' => $valore])->assertSessionHasErrors('riga');

        // Riaperta la riga, la distinta resta eseguita e si riabbina
        $this->post(route('banca.riapri', $riga))->assertSessionHasNoErrors();
        $this->assertNull($riga->refresh()->distinta_bonifici_id);
        $this->post(route('banca.abbina', $riga), ['proposta' => $valore])->assertSessionHasNoErrors();
        $this->assertSame(2, Movimento::query()->count());
        $this->get(route('banca.index', ['stato' => 'abbinata']))->assertOk();
    }

    public function test_se_un_bonifico_non_si_registra_la_riga_resta_libera(): void
    {
        $rimborso = $this->rimborso();
        $fattura = $this->fattura();
        $distinta = $this->distinta($rimborso, $fattura);
        DB::table('rimborsi_spese')->where('id', $rimborso->id)->update(['stato' => RimborsoSpese::STATO_PAGATO]);
        $riga = $this->riga(-146.5, 'Distinta bonifici');

        $this->post(route('banca.abbina', $riga), ['proposta' => 'bonifici:'.$distinta->id])->assertSessionHasErrors('riga');
        $this->assertSame(RigaBanca::STATO_NUOVA, $riga->refresh()->stato);
        $this->assertNull($fattura->refresh()->pagata_il);
        $this->assertSame(0, Movimento::query()->count());
    }

    public function test_gli_addebiti_uno_per_uno_si_riconoscono_dal_nostro_identificativo(): void
    {
        // Stesso importo e stesso nome: solo l'identificativo dice quale dei due è
        $primo = $this->rimborso(['descrizione' => 'Marzo']);
        $secondo = $this->rimborso(['descrizione' => 'Aprile']);
        $distinta = $this->distinta($primo, $secondo);
        $riga = $this->riga(-24.5, 'Bonifico Ada Alfa', $this->bonifico($secondo)->riferimento());
        $proposte = $this->proposte($riga);
        $this->assertTrue($proposte['rimborso:'.$secondo->id]);
        $this->assertFalse($proposte['rimborso:'.$primo->id]);

        $this->post(route('banca.abbina', $riga), ['proposta' => 'rimborso:'.$secondo->id])->assertSessionHasNoErrors();
        $this->assertSame(Bonifico::ESITO_ESEGUITO, $this->bonifico($secondo)->esito);
        $this->assertNull($distinta->refresh()->eseguita_il);
        // Già cominciata una per una: il totale non si propone più
        $this->assertSame([], $this->proposte($this->riga(-49, 'Distinta bonifici')));

        $this->post(route('banca.abbina', $this->riga(-24.5, 'Bonifico Ada Alfa')), ['proposta' => 'rimborso:'.$primo->id])->assertSessionHasNoErrors();
        $this->assertSame('2027-03-12', $distinta->refresh()->eseguita_il?->toDateString());
    }

    public function test_il_camt_riporta_l_identificativo_solo_se_e_uno(): void
    {
        $voce = fn (string $dettagli, string $segno = 'DBIT'): string => '<Ntry><Amt Ccy="EUR">24.50</Amt><CdtDbtInd>'.$segno.'</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2027-03-12</Dt></BookgDt><NtryDtls>'.$dettagli.'</NtryDtls></Ntry>';
        $uno = fn (string $id): string => '<TxDtls><Refs><EndToEndId>'.$id.'</EndToEndId></Refs></TxDtls>';
        $file = tempnam(sys_get_temp_dir(), 'camt');
        file_put_contents($file, '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt>'
            .$voce($uno('ABC123')).$voce('<Btch><PmtInfId>GA1-1</PmtInfId></Btch>'.$uno('A').$uno('B')).$voce($uno('NOTPROVIDED')).$voce($uno('ABC123'), 'CRDT').'</Stmt></BkToCstmrStmt></Document>');
        try {
            $righe = app(LetturaEstrattoConto::class)->leggi($file, 'xml');
        } finally {
            unlink($file);
        }
        $this->assertSame(['ABC123', 'GA1-1', null, null], array_map(fn (array $r): ?string => $r['riferimento'] ?? null, $righe));
    }

    public function test_iban_e_nome_non_restano_nella_copia_ne_nel_registro(): void
    {
        $rimborso = $this->rimborso(['intestatario_conto' => 'Zoe Intestataria']);
        $distinta = $this->distinta($rimborso);
        $this->assertStringNotContainsString(self::ALTRO, (string) DB::table('bonifici')->value('iban'));
        $registro = (string) json_encode(DB::table('activity_log')->get());
        $this->assertStringNotContainsString(self::ALTRO, $registro);
        $this->assertStringNotContainsString('Zoe Intestataria', $registro);
        $this->assertSame([self::ALTRO], array_column(app(DatiPersonali::class)->socio($this->socio)['bonifici_dei_rimborsi'], 'iban'));

        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10'])->assertSessionHasNoErrors();
        // Il volontario l'ha già tolto dal rimborso: la copia si cancella lo stesso
        DB::table('rimborsi_spese')->update(['iban' => null, 'intestatario_conto' => null]);
        RegolaConservazione::create(['associazione_id' => $this->associazione->id, 'categoria' => 'iban_rimborsi', 'mesi' => 24]);
        $this->travelTo('2029-04-01 09:00:00');
        $servizio = app(Conservazione::class);
        $servizio->applica($this->associazione->id, $servizio->anteprima($this->associazione->id));
        $bonifico = $this->bonifico($rimborso);
        $this->assertSame([null, null], [$bonifico->iban, $bonifico->beneficiario]);
        $this->actingAs($this->admin->fresh())->withSession(['associazione_id' => $this->associazione->id])->get(route('bonifici.show', $distinta))->assertOk()->assertSee('Dati cancellati');
    }

    public function test_anonimizzando_il_socio_spariscono_anche_dalla_distinta_e_il_file_non_si_rifa(): void
    {
        $distinta = $this->distinta($rimborso = $this->rimborso());
        app(AnonimizzaSocio::class)->riduci($this->socio);

        $this->assertNull($this->bonifico($rimborso)->iban);
        $this->get(route('bonifici.file', $distinta))->assertRedirect(route('bonifici.show', $distinta))->assertSessionHasErrors('distinta');
    }

    public function test_chi_legge_soltanto_vede_gli_iban_coperti(): void
    {
        $distinta = $this->distinta($this->rimborso());
        $this->rimborso(['descrizione' => 'Altro turno']);
        // Anche negli avvisi
        ContattoEsterno::create(['associazione_id' => $this->associazione->id, 'tipo' => 'fornitore', 'nome' => 'Tipografia Verdi', 'iban' => self::IBAN]);
        $this->fattura();
        $lettore = $this->creaUtenteSenzaPermessi();
        $lettore->givePermissionTo('economia.view');
        $this->actingAs($lettore)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('bonifici.index'))->assertOk()->assertSee('DE89 … 3000')->assertSee('è diverso da quello conosciuto del fornitore (IT60 … 3456)')->assertDontSee(self::ALTRO)->assertDontSee(self::IBAN)->assertDontSee('Crea distinta');
        $this->get(route('bonifici.show', $distinta))->assertOk()->assertSee('DE89 … 3000')->assertDontSee(self::ALTRO)->assertDontSee('Registra i bonifici');
        $this->get(route('bonifici.file', $distinta))->assertForbidden();
        $this->post(route('bonifici.esegui', $distinta), ['data' => '2027-03-10'])->assertForbidden();
    }
}
