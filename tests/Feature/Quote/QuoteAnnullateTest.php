<?php

namespace Tests\Feature\Quote;

use App\Models\AddebitoSepa;
use App\Models\Associazione;
use App\Models\DistintaSepa;
use App\Models\EstrattoContoRiga;
use App\Models\Lettera;
use App\Models\MandatoSepa;
use App\Models\PagamentoDaVerificare;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\RigaBanca;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Sepa\AddebitiSepa;
use App\Settings\BonificoSettings;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** Una quota annullata (#404) non è più dovuta da nessuna parte, ma resta in elenco con il motivo e si può ripristinare. */
class QuoteAnnullateTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2027-03-10 10:00:00');
        $this->configuraTenant();
        $this->socio = $this->creaSocio(['nome' => 'Ada', 'cognome' => 'Neri', 'stato' => Socio::STATO_ATTIVO]);
        $this->entra($this->admin);
    }

    private function entra(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function quota(array $dati = []): Quota
    {
        return $this->creaQuota($this->socio, $dati + ['importo' => 30, 'anno' => 2027, 'data_scadenza' => '2027-04-30', 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);
    }

    private function annulla(Quota $quota, string $motivo = 'Inserita per errore'): void
    {
        $this->post(route('quote.annulla', $quota), ['motivo' => $motivo])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function riletta(Quota $quota): Quota
    {
        return Quota::query()->conAnnullate()->findOrFail($quota->id);
    }

    public function test_si_annulla_con_un_motivo_resta_in_elenco_e_si_ripristina(): void
    {
        $quota = $this->quota(['payment_token' => str_repeat('a1', 32), 'payment_token_expires' => now()->addMonth()]);
        $this->get(route('quote.index', ['year' => 2027]))->assertOk()->assertDontSee('status='.Quota::STATO_ANNULLATA, false);
        $this->post(route('quote.annulla', $quota), ['motivo' => ''])->assertSessionHasErrors('motivo');
        $this->annulla($quota);

        $annullata = $this->riletta($quota);
        $this->assertSame([Quota::STATO_ANNULLATA, $this->admin->id, 'Inserita per errore', null], [$annullata->statoCalcolato(), $annullata->annullata_da, $annullata->motivo_annullamento, $annullata->payment_token]);
        $this->assertNull(Quota::query()->find($quota->id));

        $this->get(route('quote.index', ['year' => 2027]))->assertOk()->assertSee('status='.Quota::STATO_ANNULLATA, false)->assertDontSee('Inserita per errore');
        $this->get(route('quote.index', ['year' => 2027, 'status' => Quota::STATO_ANNULLATA]))->assertOk()
            ->assertSee('annullata il 10/03/2027')->assertSee('Inserita per errore')->assertSee(route('quote.ripristina', $quota->id));
        // Una seconda volta non si trova più
        $this->post(route('quote.annulla', $quota->id), ['motivo' => 'x'])->assertNotFound();

        $this->post(route('quote.ripristina', $quota->id))->assertSessionHas('success');
        $ripristinata = Quota::query()->findOrFail($quota->id);
        $this->assertSame([null, null, null], [$ripristinata->annullata_at, $ripristinata->annullata_da, $ripristinata->motivo_annullamento]);
        // Il link spedito prima non torna valido
        $this->assertNull($ripristinata->payment_token);
        $this->post(route('quote.ripristina', $quota->id))->assertSessionHas('error');
    }

    public function test_il_motivo_non_finisce_nel_registro_attivita(): void
    {
        $this->annulla($this->quota(), 'Ada ha perso il lavoro');
        $this->assertStringNotContainsString('perso il lavoro', (string) json_encode(DB::table('activity_log')->get()));
    }

    public function test_senza_permesso_o_di_un_altra_associazione_non_si_tocca(): void
    {
        $quota = $this->quota();
        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $senza->syncRoles([]);
        $this->entra($senza);
        $this->post(route('quote.annulla', $quota), ['motivo' => 'x'])->assertForbidden();

        $altra = Associazione::factory()->create();
        $estranea = Quota::factory()->create(['associazione_id' => $altra->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $altra->id])->id, 'data_pagamento' => null]);
        DB::table('quote')->where('id', $estranea->id)->update(['annullata_at' => now()]);
        $this->entra($this->admin);
        $this->post(route('quote.ripristina', $estranea->id))->assertNotFound();
        $this->assertNotNull(DB::table('quote')->where('id', $estranea->id)->value('annullata_at'));
        $this->assertNull($quota->fresh()?->annullata_at);
    }

    public function test_pagata_o_in_addebito_sepa_non_si_annulla(): void
    {
        $pagata = $this->quota(['data_pagamento' => '2027-03-01', 'stato' => Quota::STATO_PAGATA]);
        $this->post(route('quote.annulla', $pagata), ['motivo' => 'x'])->assertSessionHas('error', 'La quota risulta pagata: non si può annullare.');

        $quota = $this->quota();
        $mandato = MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'intestatario' => 'X', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M1', 'firmato_il' => OraItaliana::giorno()->subMonth()]);
        $this->put(route('sepa.impostazioni'), ['creditore' => 'DE98ZZZ09999999999', 'iban' => 'IT60X0542811101000000123456', 'versione' => 'pain.008.001.08'])->assertSessionHasNoErrors();
        $this->post(route('sepa.store'), ['addebito_il' => OraItaliana::giorno()->addDays(15)->toDateString(), 'quote' => [$quota->id]])->assertSessionHasNoErrors();
        $this->assertSame([1, $mandato->id], [DistintaSepa::query()->count(), AddebitoSepa::query()->sole()->mandato_id]);
        $this->post(route('quote.annulla', $quota), ['motivo' => 'x'])->assertSessionHas('error');
        $this->assertSame([null, null], [$this->riletta($pagata)->annullata_at, $this->riletta($quota)->annullata_at]);
    }

    public function test_annullata_esce_da_addebiti_area_soci_e_sportello(): void
    {
        $quota = $this->quota(['payment_token' => str_repeat('a1', 32), 'payment_token_expires' => now()->addMonth()]);
        MandatoSepa::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'intestatario' => 'X', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M1', 'firmato_il' => OraItaliana::giorno()->subMonth()]);
        $quante = fn (): array => [
            app(AddebitiSepa::class)->addebitabili(OraItaliana::giorno()->addDays(15))->count(),
            app(PagamentiCumulativi::class)->pagabili($this->socio)->count(),
            PagamentiCumulativi::daIncassare($this->socio)->count(),
            $this->socio->quote()->count(),
        ];
        $this->assertSame([1, 1, 1, 1], $quante());
        $link = route('pagamento.show', ['token' => str_repeat('a1', 32)]);
        $this->get($link)->assertOk();
        $this->annulla($quota);
        $this->assertSame([0, 0, 0, 0], $quante());
        $this->get($link)->assertNotFound();
    }

    public function test_l_estratto_conto_si_azzera_e_torna_come_prima_col_ripristino(): void
    {
        $conto = app(EstrattoContoService::class);
        $quota = $this->quota();
        $dovuto = $conto->saldo($this->socio);
        $this->assertNotSame(0.0, $dovuto);
        $this->annulla($quota);
        $this->assertSame(0.0, $conto->saldo($this->socio));
        $this->post(route('quote.ripristina', $quota->id))->assertSessionHas('success');
        $this->assertSame($dovuto, $conto->saldo($this->socio));
    }

    public function test_un_pagamento_online_arrivato_dopo_l_annullo_non_va_perso(): void
    {
        $quota = $this->quota();
        $this->annulla($quota);
        $this->configuraStripe();
        $this->mock(StripeGatewayInterface::class, fn ($mock) => $mock->shouldReceive('constructWebhookEvent')->andReturnUsing(fn (string $payload) => json_decode($payload, true)));
        $this->postJson(route('webhooks.stripe'), ['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => [
            'id' => 'cs_1', 'payment_intent' => 'pi_1', 'payment_status' => 'paid', 'amount_total' => 3000, 'currency' => 'eur',
            'metadata' => ['quota_id' => $quota->id, 'associazione_id' => $this->associazione->id],
        ]]], ['Stripe-Signature' => 't=1,v1=abc'])->assertOk();

        $this->assertNull($this->riletta($quota)->data_pagamento);
        $pagamento = PagamentoDaVerificare::allTenants()->sole();
        $this->assertSame([$quota->id, $this->socio->id, '30.00'], [$pagamento->quota_id, $pagamento->socio_id, $pagamento->importo]);
        $this->assertTrue($pagamento->suAnnullata());
        $this->assertSame(0, Ricevuta::allTenants()->count());
        $this->actingAs($this->admin)->get(route('quote.da-verificare'))->assertOk()
            ->assertSee('annullata il '.$this->riletta($quota)->annullata_at->format('d/m/Y').', si può ripristinare')
            ->assertSee($this->socio->nome_completo)->assertDontSee('Quota eliminata');

        // Tenuto come credito arriva nell'estratto conto del socio, senza chiamarlo doppio
        $this->post(route('quote.da-verificare.risolvi', $pagamento->id), ['esito' => PagamentoDaVerificare::STATO_CREDITO])->assertSessionHasNoErrors();
        $riga = EstrattoContoRiga::allTenants()->where('socio_id', $this->socio->id)->where('tipo', EstrattoContoRiga::TIPO_PAGAMENTO)->sole();
        $this->assertStringStartsWith("Pagamento dopo l'annullo della quota", $riga->descrizione);
        $this->assertSame(-30.0, app(EstrattoContoService::class)->saldo($this->socio));
    }

    public function test_segue_la_persona_nell_unione_e_nei_suoi_dati(): void
    {
        $quota = $this->quota();
        $this->annulla($quota);
        $principale = $this->creaSocio();
        app(MergeSociService::class)->merge($principale, $this->socio, $this->admin);
        $annullata = $this->riletta($quota);
        $this->assertSame([$principale->id, true], [$annullata->socio_id, $annullata->isAnnullata()]);
        $this->assertStringContainsString('Inserita per errore', (string) json_encode(app(DatiPersonali::class)->socio($principale->fresh())['quote']));
    }

    public function test_l_apertura_dell_anno_non_la_ricrea(): void
    {
        $this->annulla($this->quota(['anno' => 2028, 'categoria' => Quota::CATEGORIA_ASSOCIATIVA]));
        $altro = $this->creaSocio(['stato' => Socio::STATO_ATTIVO]);
        app(AperturaAnnoService::class)->apri($this->associazione, 2028);
        $this->assertSame(0, Quota::query()->where('socio_id', $this->socio->id)->where('anno', 2028)->count());
        $this->assertSame(1, Quota::query()->where('socio_id', $altro->id)->where('anno', 2028)->count());
    }

    public function test_la_campagna_rinnovi_e_le_lettere_non_la_richiedono(): void
    {
        $this->associazione->update(['costo_tessera' => 30]);
        $altro = $this->creaSocio(['nome' => 'Ugo', 'cognome' => 'Bruni', 'stato' => Socio::STATO_ATTIVO]);
        $annullata = $this->quota(['categoria' => Quota::CATEGORIA_ASSOCIATIVA]);
        $campagna = app(CampagnaRinnoviService::class);
        $this->assertCount(2, $campagna->sociDaRinnovare($this->associazione, 2027));
        $this->annulla($annullata);

        $this->assertSame([$altro->id], $campagna->sociDaRinnovare($this->associazione, 2027)->pluck('id')->all());
        // Anche con una pagina rimasta aperta da prima
        $this->assertSame(['accodate' => 1, 'saltati' => 1], $campagna->inviaMassivo($this->associazione, 2027, [$this->socio->id, $altro->id]));
        $this->post(route('lettere.store'), ['rinnovi' => '1', 'oggetto' => 'Rinnovo', 'testo' => 'Gentile {NOME}'])->assertSessionHasNoErrors();
        $this->assertSame([$altro->id], Lettera::query()->sole()->destinatari()->pluck('socio_id')->all());
        $this->assertSame([$altro->id], Quota::query()->pluck('socio_id')->all());

        // Con un'altra quota dell'anno, o quella di un altro anno annullata, si rinnova come sempre
        $this->quota(['categoria' => Quota::CATEGORIA_ASSOCIATIVA]);
        $this->assertCount(2, $campagna->sociDaRinnovare($this->associazione, 2027));
        $this->assertCount(2, $campagna->sociDaRinnovare($this->associazione, 2026));
    }

    public function test_un_bonifico_unico_paga_le_altre_e_la_sua_parte_va_da_verificare(): void
    {
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456', 'intestatario' => 'Circolo Prova APS']);
        $link = fn (): array => ['payment_token' => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addDays(3)];
        [$resta, $annullata] = [$this->quota($link() + ['importo' => 20]), $this->quota($link() + ['importo' => 35, 'tipo' => 'Quota corso', 'categoria' => Quota::CATEGORIA_CORSO])];
        $unico = app(PagamentiCumulativi::class)->prepara($this->socio, [$resta->id, $annullata->id]);
        $this->annulla($annullata);
        $riga = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => '55.00', 'descrizione' => 'Bonifico '.$unico->codice, 'impronta' => hash('sha256', 'x'), 'nome_file' => 'x.csv']);
        $proposta = app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->get())[$riga->id][0];
        $this->assertSame(['cumulativo:'.$unico->id, false], [$proposta['valore'], $proposta['sicura']]);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'cumulativo:'.$unico->id])->assertSessionHasNoErrors();

        $this->assertNotNull($resta->fresh()?->data_pagamento);
        $this->assertNull($this->riletta($annullata)->data_pagamento);
        $parte = PagamentoDaVerificare::query()->sole();
        $this->assertSame([$annullata->id, '35.00'], [$parte->quota_id, (string) $parte->importo]);
        $this->assertStringContainsString('annullata o eliminata', (string) $parte->nota);
    }

    public function test_il_suo_codice_in_una_causale_non_fa_pagare_un_altra_quota(): void
    {
        [$annullata, $aperta] = [$this->quota(['anno' => 2026]), $this->quota()];
        $riga = RigaBanca::query()->create(['associazione_id' => $this->associazione->id, 'data' => OraItaliana::giorno(), 'importo' => '30.00', 'descrizione' => 'Bonifico di Ada Neri '.$annullata->codice_pagamento, 'impronta' => hash('sha256', 'x'), 'nome_file' => 'x.csv']);
        $this->annulla($annullata);
        $voce = collect(app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->get())[$riga->id])->firstWhere('valore', 'quota:'.$aperta->id);
        $this->assertFalse($voce['sicura'] ?? null);
    }

    public function test_il_motivo_si_toglie_con_i_dati_di_chi_non_e_piu_socio(): void
    {
        $quota = $this->quota();
        $this->annulla($quota, 'Ada ha perso il lavoro');
        app(AnonimizzaSocio::class)->riduci($this->socio);
        $this->assertSame([true, null], [$this->riletta($quota)->isAnnullata(), $this->riletta($quota)->motivo_annullamento]);
        $this->get(route('quote.index', ['year' => 2027, 'status' => Quota::STATO_ANNULLATA]))->assertOk()->assertSee('annullata il 10/03/2027')->assertDontSee('10/03/2027:');
    }

    public function test_nella_scheda_del_socio_si_vede_con_il_suo_filtro(): void
    {
        $this->annulla($this->quota());
        $this->get(route('soci.show', $this->socio))->assertOk()->assertSee('value="'.Quota::STATO_ANNULLATA.'"', false)->assertDontSee('Inserita per errore');
    }
}
