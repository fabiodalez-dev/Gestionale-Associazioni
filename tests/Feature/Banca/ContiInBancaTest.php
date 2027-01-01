<?php

namespace Tests\Feature\Banca;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\Conto;
use App\Models\DistintaSepa;
use App\Models\Donazione;
use App\Models\MandatoSepa;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Banca\LetturaEstrattoConto;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Pagamenti\PaymentService;
use App\Support\OraItaliana;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Estratti conto collegati al loro conto (#290). */
class ContiInBancaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const IBAN_A = 'IT60X0542811101000000123456';

    private const IBAN_B = 'DE89370400440532013000';

    private Conto $a;

    private Conto $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        // I bonifici vanno di solito sul primo
        $this->a = $this->conto(['nome' => 'Banca Alfa', 'iban' => self::IBAN_A, 'metodi' => 'bonifico']);
        $this->b = $this->conto(['nome' => 'Banca Beta', 'iban' => self::IBAN_B, 'metodi' => 'bonifico']);
    }

    /** @param  array<string, mixed>  $dati */
    private function conto(array $dati): Conto
    {
        return Conto::create($dati + ['associazione_id' => $this->associazione->id, 'tipo' => 'banca', 'saldo_iniziale' => 0, 'saldo_dal' => OraItaliana::giorno()->startOfYear()]);
    }

    private function importa(string $contenuto, ?Conto $conto, string $nome = 'estratto.csv'): TestResponse
    {
        return $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent($nome, $contenuto), 'conto_id' => $conto?->id]);
    }

    private function csv(string ...$righe): string
    {
        return "Data;Descrizione;Importo\n".implode("\n", array_map(fn (string $r) => OraItaliana::giorno()->subDay()->format('d/m/Y').';'.$r, $righe));
    }

    private function riga(float $importo, string $descrizione = 'Bonifico', ?Conto $conto = null): RigaBanca
    {
        return RigaBanca::create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno()->subDay(), 'importo' => $importo, 'descrizione' => $descrizione, 'impronta' => fake()->sha256(), 'conto_id' => ($conto ?? $this->b)->id]);
    }

    public function test_lo_stesso_canone_su_due_conti_sono_due_righe(): void
    {
        $file = $this->csv('Canone;-4,50', 'Canone;-4,50');
        $this->importa($file, $this->a)->assertSessionHas('success', '2 righe importate.');
        $this->importa($file, $this->b)->assertSessionHas('success', '2 righe importate.');
        foreach ([$this->a, $this->b] as $conto) {
            $this->importa($file, $conto)->assertSessionHas('success', '0 righe importate, 2 già presenti.');
        }
        // Un CSV non dice di quale conto è: con più conti va scelto
        $this->importa($file, null)->assertSessionHasErrors(['file' => 'Il file non dice di quale conto è: scegli il conto accanto al file.']);
        $this->b->update(['attivo' => false]);
        $this->importa($file, null)->assertSessionHas('success', '0 righe importate, 2 già presenti.');
        $this->assertSame([2, 2], [RigaBanca::query()->where('conto_id', $this->a->id)->count(), RigaBanca::query()->where('conto_id', $this->b->id)->count()]);
        $this->get(route('banca.index'))->assertOk()->assertSee('· Banca Alfa')->assertSee('· Banca Beta');
    }

    public function test_le_righe_importate_senza_conto_si_riconoscono_e_lo_prendono(): void
    {
        $file = $this->csv('Canone;-4,50', 'Bolletta;-30');
        Conto::query()->update(['attivo' => false]);
        $this->importa($file, null)->assertSessionHas('success', '2 righe importate.');
        Conto::query()->update(['attivo' => true]);
        $this->importa($file, $this->a)->assertSessionHas('success', '0 righe importate, 2 già presenti.');
        $this->assertSame(2, RigaBanca::query()->where('conto_id', $this->a->id)->count());
        // Le ha prese il primo conto: quelle del secondo sono altre
        $this->importa($file, $this->b)->assertSessionHas('success', '2 righe importate.');
    }

    public function test_reimportando_una_riga_gia_abbinata_si_sposta_anche_il_movimento(): void
    {
        $file = $this->csv('Canone;-4,50');
        $this->b->update(['attivo' => false]);
        $this->importa($file, null)->assertSessionHasNoErrors();
        $this->b->update(['attivo' => true]);
        $riga = RigaBanca::query()->sole();
        $this->post(route('banca.movimento', $riga), ['descrizione' => 'Canone'])->assertSessionHasNoErrors();
        $movimento = Movimento::query()->sole();
        $movimento->update(['conto_id' => $this->a->id]);

        // Chi non può spostare il movimento non dà il conto nemmeno alla riga
        $riletta = [['data' => $riga->data->toDateString(), 'importo' => -4.5, 'descrizione' => $riga->descrizione]];
        app(AbbinamentoBanca::class)->importa($riletta, 'e.csv', $this->creaUtenteSenzaPermessi(), $this->b);
        $this->assertSame([null, $this->a->id], [$riga->refresh()->conto_id, $movimento->refresh()->conto_id]);

        $this->importa($file, $this->b)->assertSessionHas('success', '0 righe importate, 1 già presenti.')
            ->assertSessionHas('warning', fn (string $avviso): bool => str_contains($avviso, 'un movimento di prima nota è passato sul conto dell\'estratto'));
        $this->importa($file, $this->b)->assertSessionMissing('warning');
        $this->assertSame([$this->b->id, $this->b->id], [$riga->refresh()->conto_id, $movimento->refresh()->conto_id]);
    }

    public function test_camt_riconosce_i_conti_dall_iban_di_ogni_estratto(): void
    {
        $voce = '<Ntry><Amt Ccy="EUR">4.50</Amt><CdtDbtInd>DBIT</CdtDbtInd><BookgDt><Dt>2026-03-01</Dt></BookgDt><AddtlNtryInf>Canone</AddtlNtryInf></Ntry>';
        $estratto = fn (string $iban) => "<Stmt><Acct><Id><IBAN>$iban</IBAN></Id></Acct>$voce</Stmt>";
        $xml = fn (string ...$iban) => '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt>'.implode('', array_map($estratto, $iban)).'</BkToCstmrStmt></Document>';

        $this->importa($xml(self::IBAN_A, self::IBAN_B), null, 'e.xml')->assertSessionHas('success', '2 righe importate.');
        $this->assertEqualsCanonicalizing([$this->a->id, $this->b->id], RigaBanca::query()->pluck('conto_id')->all());

        // Il conto scelto a mano non è quello del file: non si importa niente
        $this->importa($xml(self::IBAN_A), $this->b, 'e.xml')->assertSessionHasErrors('file');
        $this->importa($xml('FR1420041010050500013M02606'), $this->b, 'e.xml')->assertSessionHasErrors('file');
        $this->assertSame(2, RigaBanca::query()->count());
        // Un IBAN che non è in Conti è un altro conto: la riga uguale non è un doppione
        $ignoto = $xml('FR1420041010050500013M02606');
        $this->importa($ignoto, null, 'e.xml')->assertSessionHas('success', '1 righe importate.');
        $this->importa($ignoto, null, 'e.xml')->assertSessionHas('success', '0 righe importate, 1 già presenti.');
        $riga = RigaBanca::query()->whereNull('conto_id')->sole();
        // Quando il conto arriva in Conti la riga lo prende
        $c = $this->conto(['nome' => 'Banca Gamma', 'iban' => 'FR14 2004 1010 0505 0001 3M02 606']);
        $this->importa($ignoto, null, 'e.xml')->assertSessionHas('success', '0 righe importate, 1 già presenti.');
        $this->assertSame([$c->id, 3], [$riga->refresh()->conto_id, RigaBanca::query()->count()]);
    }

    public function test_conti_di_altri_e_cassa_non_si_scelgono(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Conto::withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'nome' => 'Estraneo', 'tipo' => 'banca', 'saldo_dal' => OraItaliana::giorno()]);
        foreach ([$estraneo, $this->conto(['nome' => 'Cassa', 'tipo' => Conto::CASSA])] as $conto) {
            $this->importa($this->csv('Canone;-4,50'), $conto)->assertNotFound();
        }
        $this->assertSame(0, RigaBanca::query()->count());
    }

    public function test_un_movimento_su_un_altro_conto_si_propone_ma_non_e_sicuro_e_poi_si_sposta(): void
    {
        $quota = $this->creaQuota($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['importo' => 30]);
        app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', OraItaliana::giorno()->subDay()->toDateString(), $this->admin);
        $movimento = Movimento::query()->sole();
        $this->assertSame($this->a->id, $movimento->conto_id);

        $proposta = fn (RigaBanca $r) => app(AbbinamentoBanca::class)->proposte(collect([$r]))[$r->id][0];
        $this->assertTrue($proposta($this->riga(30, 'BIANCHI LUCIA', $this->a))['sicura']);
        $riga = $this->riga(30, 'BIANCHI LUCIA');
        $voce = $proposta($riga);
        $this->assertSame(['movimento:'.$movimento->id, false], [$voce['valore'], $voce['sicura']]);
        $this->assertStringContainsString('ora su Banca Alfa', $voce['etichetta']);

        $this->post(route('banca.abbina', $riga), ['proposta' => $voce['valore']])->assertSessionHasNoErrors();
        $this->assertSame($this->b->id, $movimento->refresh()->conto_id);
    }

    public function test_chi_non_puo_modificare_la_prima_nota_non_sposta_movimenti(): void
    {
        $quota = $this->creaQuota($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['importo' => 30]);
        app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', OraItaliana::giorno()->subDay()->toDateString(), $this->admin);
        $movimento = Movimento::query()->sole();
        $riga = $this->riga(30, 'BIANCHI LUCIA');
        // Senza permesso di modifica anche se chiama direttamente il servizio, come fa «Abbina le righe sicure»
        $senza = $this->creaUtenteSenzaPermessi();
        $this->assertThrows(fn () => app(AbbinamentoBanca::class)->abbina($riga, 'movimento:'.$movimento->id, $senza), AuthorizationException::class);
        $this->assertSame([$this->a->id, RigaBanca::STATO_NUOVA, null], [$movimento->refresh()->conto_id, $riga->refresh()->stato, $riga->movimento_id]);
        // Se è già sul conto giusto non si sposta niente
        app(AbbinamentoBanca::class)->abbina($this->riga(30, 'BIANCHI LUCIA', $this->a), 'movimento:'.$movimento->id, $senza);
        $this->assertSame($this->a->id, $movimento->refresh()->conto_id);
    }

    public function test_cio_che_nasce_dalla_riga_va_sul_suo_conto(): void
    {
        $quota = $this->creaQuota($this->creaSocio(), ['importo' => 30]);
        $this->post(route('banca.abbina', $this->riga(30)), ['proposta' => 'quota:'.$quota->id])->assertSessionHasNoErrors();
        $this->post(route('banca.movimento', $this->riga(-4.5)), ['descrizione' => 'Canone'])->assertSessionHasNoErrors();
        $this->post(route('banca.donazione', $this->riga(50)), ['donatore_nome' => 'Mario Rossi'])->assertSessionHasNoErrors();
        $this->assertSame([3, 3], [Movimento::query()->count(), Movimento::query()->where('conto_id', $this->b->id)->where('metodo', 'bonifico')->count()]);
    }

    public function test_la_distinta_sepa_porta_sul_conto_solo_le_quote_incassate(): void
    {
        $distinta = DistintaSepa::create(['associazione_id' => $this->associazione->id, 'addebito_il' => OraItaliana::giorno()->subDay(), 'messaggio' => 'GA1', 'totale' => 60, 'esito_il' => OraItaliana::giorno()]);
        $quote = [];
        foreach ([AddebitoSepa::ESITO_INCASSATO, AddebitoSepa::ESITO_INSOLUTO] as $i => $esito) {
            $socio = $this->creaSocio();
            $quote[] = $quota = $this->creaQuota($socio, ['importo' => 30]);
            $mandato = MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'Socio', 'iban' => self::IBAN_A, 'riferimento' => 'M'.$i, 'firmato_il' => OraItaliana::giorno()->subMonth()]);
            AddebitoSepa::create(['associazione_id' => $this->associazione->id, 'distinta_id' => $distinta->id, 'mandato_id' => $mandato->id, 'quota_id' => $quota->id, 'importo' => 30, 'descrizione' => 'Quota', 'esito' => $esito]);
            app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', OraItaliana::giorno()->subDay()->toDateString(), $this->admin);
        }
        $conto = fn (Quota $q) => $q->movimento()->value('conto_id');
        $proposta = fn (RigaBanca $r) => collect(app(AbbinamentoBanca::class)->proposte(collect([$r]))[$r->id])->firstWhere('valore', 'distinta:'.$distinta->id);
        $this->assertTrue($proposta($suA = $this->riga(30, 'SDD', $this->a))['sicura']);
        $suA->delete();
        // Le quote sono su un altro conto: si propone, ma decide una persona
        $riga = $this->riga(30, 'SDD');
        $voce = $proposta($riga);
        $this->assertFalse($voce['sicura']);
        $this->assertStringContainsString('quote ora su Banca Alfa, si sposteranno qui', $voce['etichetta']);
        $this->post(route('banca.abbina-sicure'));
        $this->assertSame([$this->a->id, $this->a->id], array_map($conto, $quote));

        $this->post(route('banca.abbina', $riga), ['proposta' => 'distinta:'.$distinta->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->b->id, $this->a->id], array_map($conto, $quote));
    }

    public function test_un_pagamento_unico_gia_su_un_altro_conto_non_e_sicuro(): void
    {
        $socio = $this->creaSocio();
        $pagabile = fn (int $importo, int $anno): Quota => $this->creaQuota($socio, ['importo' => $importo, 'anno' => $anno, 'data_pagamento' => null, 'payment_token' => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addDays(3)]);
        $quote = [$pagabile(30, OraItaliana::giorno()->year), $pagabile(20, OraItaliana::giorno()->year + 1)];
        $unico = app(PagamentiCumulativi::class)->prepara($socio, array_map(fn (Quota $q): string => $q->id, $quote));
        app(PagamentiCumulativi::class)->registraBonifico($unico, OraItaliana::giorno()->subDay()->toDateString(), $this->admin);
        $this->assertSame([$this->a->id], Movimento::query()->pluck('conto_id')->unique()->values()->all());

        $proposta = fn (RigaBanca $r) => collect(app(AbbinamentoBanca::class)->proposte(collect([$r]))[$r->id])->firstWhere('valore', 'cumulativo:'.$unico->id);
        $this->assertTrue($proposta($this->riga(50, 'Bonifico '.$unico->codice, $this->a))['sicura']);
        $riga = $this->riga(50, 'Bonifico '.$unico->codice);
        $this->assertFalse($proposta($riga)['sicura']);
        $this->assertStringContainsString('quote ora su Banca Alfa', $proposta($riga)['etichetta']);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'cumulativo:'.$unico->id])->assertSessionHasNoErrors();
        $this->assertSame([$this->b->id], Movimento::query()->pluck('conto_id')->unique()->values()->all());
    }

    public function test_il_metodo_segue_il_tipo_di_conto(): void
    {
        foreach ([['banca', 'paypal', 'bonifico'], ['carta', null, 'carta'], ['online', 'PayPal, satispay', 'paypal'], ['online', null, 'bonifico']] as [$tipo, $metodi, $atteso]) {
            $this->assertSame($atteso, $this->riga(1, conto: $this->conto(['nome' => 'C', 'tipo' => $tipo, 'metodi' => $metodi]))->metodo());
        }
        $this->assertSame('bonifico', (new RigaBanca)->metodo());
        // Più servizi sullo stesso conto: quello nominato dalla riga, altrimenti PayPal
        $online = $this->conto(['nome' => 'Online', 'tipo' => 'online', 'metodi' => 'stripe, paypal, satispay']);
        $this->assertSame(['paypal', 'satispay'], [$this->riga(1, 'Mario Rossi Donazione', $online)->metodo(), $this->riga(1, 'Accredito Satispay', $online)->metodo()]);
        $this->assertSame('stripe', $this->riga(1, conto: $this->conto(['nome' => 'C', 'tipo' => 'online', 'metodi' => 'stripe, satispay']))->metodo());

        $paypal = $this->conto(['nome' => 'PayPal', 'tipo' => 'online', 'metodi' => 'paypal']);
        $this->post(route('banca.donazione', $this->riga(20, conto: $paypal)), ['donatore_nome' => 'Mario Rossi'])->assertSessionHasNoErrors();
        $this->assertSame('paypal', Donazione::query()->sole()->gateway);
        $this->assertSame([$paypal->id, 'paypal'], [Movimento::query()->sole()->conto_id, Movimento::query()->sole()->metodo]);
    }

    public function test_un_conto_con_righe_di_banca_non_si_elimina(): void
    {
        $riga = $this->riga(-4.5);
        $this->delete(route('conti.destroy', $this->b))->assertSessionHas('error');
        $this->assertModelExists($this->b);
        $riga->delete();
        $this->delete(route('conti.destroy', $this->b))->assertSessionMissing('error');
        $this->assertModelMissing($this->b);
    }

    /** @return list<array{string, float, string}> */
    private function leggi(string $csv): array
    {
        $file = UploadedFile::fake()->createWithContent('p.csv', $csv);

        return array_map(fn (array $r) => [$r['data'], $r['importo'], $r['descrizione']], app(LetturaEstrattoConto::class)->leggi((string) $file->getRealPath(), 'csv'));
    }

    public function test_csv_di_paypal_con_la_commissione_a_parte(): void
    {
        // Il segno della commissione non conta: vale la differenza fra lordo e netto
        foreach (['-1,50', '1,50'] as $commissione) {
            $righe = $this->leggi("\"Data\",\"Ora\",\"Nome\",\"Tipo\",\"Stato\",\"Valuta\",\"Lordo\",\"Tariffa\",\"Netto\"\n"
                ."\"02/03/2026\",\"10:00:00\",\"Mario Rossi\",\"Donazione\",\"Completata\",\"EUR\",\"50,00\",\"$commissione\",\"48,50\"\n"
                ."\"03/03/2026\",\"10:00:00\",\"Ada Alfa\",\"Donazione\",\"In sospeso\",\"EUR\",\"20,00\",\"0,00\",\"20,00\"\n"
                ."\"04/03/2026\",\"10:00:00\",\"John Doe\",\"Donazione\",\"Completata\",\"USD\",\"20,00\",\"0,00\",\"20,00\"\n"
                .'"05/03/2026","10:00:00","","Bonifico sul conto","Completata","EUR","-48,50","0,00","-48,50"');
            $this->assertSame([
                ['2026-03-02', 50.0, 'Mario Rossi Donazione'],
                ['2026-03-02', -1.5, 'Commissione: Mario Rossi Donazione'],
                ['2026-03-05', -48.5, 'Bonifico sul conto'],
            ], $righe);
        }

        $inglese = $this->leggi("Date,Name,Type,Status,Currency,Gross,Fee,Net,Balance Impact\n02/03/2026,Mario Rossi,Donation,Completed,EUR,50.00,-1.50,48.50,Credit\n02/03/2026,Mario Rossi,Hold,Completed,EUR,50.00,0.00,50.00,Memo");
        $this->assertSame([50.0, -1.5], array_column($inglese, 1));
        // Solo il netto: niente commissione
        $this->assertSame([['2026-03-02', 48.5, 'Mario Rossi']], $this->leggi("Data;Nome;Netto\n02/03/2026;Mario Rossi;48,50"));
        // In un estratto della banca «Valuta» è una data e lo stato non filtra niente
        $this->assertSame([['2026-03-02', -4.5, 'Canone']], $this->leggi("Data;Valuta;Stato;Descrizione;Importo\n02/03/2026;03/03/2026;In corso;Canone;-4,50"));
    }
}
