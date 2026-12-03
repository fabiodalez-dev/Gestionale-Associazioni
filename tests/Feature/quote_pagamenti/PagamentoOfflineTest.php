<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\EstrattoContoRiga;
use App\Models\PagamentoDaVerificare;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\StoricoAttivitaSocio;
use App\Models\Utente;
use App\Notifications\Quote\PagamentoQuotaNotification;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\QuotaGiaPagataException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PagamentoOfflineTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        Notification::fake();
    }

    public function test_registra_pagamento_offline(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio);

        $response = $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico',
            'payment_date' => '2026-06-01',
        ]);

        $response->assertRedirect(route('quote.index'));
        $response->assertSessionHas('success', 'Pagamento registrato con successo.');

        $quota->refresh();
        $this->assertSame('2026-06-01', $quota->data_pagamento?->toDateString());
        $this->assertSame('bonifico', $quota->metodo_pagamento);
        // Parità legacy: la colonna stato NON viene toccata dal pagamento manuale
        $this->assertSame(Quota::STATO_DA_PAGARE, $quota->getRawOriginal('stato'));
        // ...ma lo stato calcolato è Pagata (data_pagamento è la fonte di verità)
        $this->assertSame(Quota::STATO_PAGATA, $quota->statoCalcolato());

        $this->assertDatabaseHas('storico_attivita_socio', [
            'socio_id' => $socio->id,
            'tipo_attivita' => 'Pagamento Quota',
        ]);

        Notification::assertSentTo($socio, PagamentoQuotaNotification::class);
    }

    public function test_pagamento_rifiutato_se_quota_gia_pagata(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, [
            'data_pagamento' => '2026-01-15',
            'metodo_pagamento' => 'contanti',
        ]);

        $response = $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico',
            'payment_date' => '2026-06-01',
        ]);

        // Issue #62: il rifiuto mostra data e metodo del pagamento esistente
        $response->assertSessionHas('error', fn (string $m) => str_contains($m, 'già pagata') && str_contains($m, '15/01/2026') && str_contains($m, 'contanti'));
        $response->assertSessionHas('pagamento_doppio', fn (array $d) => $d['quota_id'] === $quota->id && $d['payment_method'] === 'bonifico');
        $this->assertSame('2026-01-15', $quota->fresh()->data_pagamento?->toDateString());
        $this->assertSame(0, PagamentoDaVerificare::query()->count());

        $this->actingAs($this->admin)->get(route('quote.index'))
            ->assertOk()
            ->assertSee('Registra comunque');
    }

    public function test_registra_comunque_crea_un_pagamento_da_verificare_senza_toccare_la_quota(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, [
            'data_pagamento' => '2026-01-15',
            'metodo_pagamento' => 'contanti',
        ]);

        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico',
            'payment_date' => '2026-06-01',
            'conferma_doppio' => '1',
        ])->assertRedirect(route('quote.da-verificare'));

        $quota->refresh();
        $this->assertSame('2026-01-15', $quota->data_pagamento?->toDateString());
        $this->assertSame('contanti', $quota->metodo_pagamento);

        $record = PagamentoDaVerificare::query()->sole();
        $this->assertSame('bonifico', $record->gateway);
        $this->assertSame(PagamentoDaVerificare::STATO_DA_VERIFICARE, $record->stato);
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $socio->id, 'tipo_attivita' => 'Pagamento doppio da verificare']);

        $this->actingAs($this->admin)->get(route('quote.index'))->assertSee('data-da-verificare="1"', false);
        $this->actingAs($this->admin)->get(route('quote.da-verificare'))->assertOk()->assertSee('bonifico');

        $this->actingAs($this->admin)->post(route('quote.da-verificare.risolvi', $record->id), ['esito' => 'rimborsato', 'nota' => 'Restituiti in sede'])
            ->assertRedirect(route('quote.da-verificare'));
        $record->refresh();
        $this->assertSame(PagamentoDaVerificare::STATO_RIMBORSATO, $record->stato);
        $this->assertSame($this->admin->id, $record->risolto_da);

        // Già risolto: non si cambia più
        $this->actingAs($this->admin)->post(route('quote.da-verificare.risolvi', $record->id), ['esito' => 'credito'])
            ->assertSessionHas('error');
    }

    public function test_pagamento_doppio_tenuto_come_credito_entra_nell_estratto_conto(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, [
            'importo' => 40,
            'data_pagamento' => '2026-01-15',
            'metodo_pagamento' => 'contanti',
        ]);
        $estrattoConto = app(EstrattoContoService::class);
        $this->assertSame(0.0, $estrattoConto->saldo($socio));

        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico',
            'payment_date' => '2026-06-01',
            'conferma_doppio' => '1',
        ])->assertRedirect(route('quote.da-verificare'));
        $record = PagamentoDaVerificare::query()->sole();
        // Da verificare: ancora nessuna riga
        $this->assertSame(0.0, $estrattoConto->saldo($socio));

        $this->actingAs($this->admin)->post(route('quote.da-verificare.risolvi', $record->id), ['esito' => 'credito'])
            ->assertRedirect(route('quote.da-verificare'));

        $this->assertSame(-40.0, $estrattoConto->saldo($socio));
        $riga = EstrattoContoRiga::query()->withoutGlobalScopes()->where('origine_id', $record->id)->sole();
        $this->assertSame(EstrattoContoRiga::TIPO_PAGAMENTO, $riga->tipo);
        $this->assertSame('bonifico', $riga->metodo);
        $this->assertSame('2026-06-01', $riga->data->toDateString());
    }

    public function test_pagamento_doppio_rimborsato_non_lascia_righe(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['data_pagamento' => '2026-01-15', 'metodo_pagamento' => 'contanti']);
        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico',
            'payment_date' => '2026-06-01',
            'conferma_doppio' => '1',
        ]);
        $record = PagamentoDaVerificare::query()->sole();

        $this->actingAs($this->admin)->post(route('quote.da-verificare.risolvi', $record->id), ['esito' => 'rimborsato']);

        $this->assertSame(0, EstrattoContoRiga::query()->withoutGlobalScopes()->where('origine_id', $record->id)->count());
        $this->assertSame(0.0, app(EstrattoContoService::class)->saldo($socio));
    }

    public function test_doppia_registrazione_concorrente_rifiutata_dal_servizio(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio);
        // Un altro operatore ha già registrato il pagamento: l'istanza in mano
        // al secondo è ancora "da pagare"
        $vecchia = $quota->replicate();
        $vecchia->id = $quota->id;
        $vecchia->exists = true;
        Quota::query()->whereKey($quota->id)->update(['data_pagamento' => '2026-02-01', 'metodo_pagamento' => 'carta']);

        try {
            app(PaymentService::class)->registerOfflinePayment($vecchia, 'contanti', '2026-03-01');
            $this->fail('Il secondo pagamento doveva essere rifiutato');
        } catch (QuotaGiaPagataException $e) {
            $this->assertSame('carta', $e->quota->metodo_pagamento);
        }

        $this->assertSame('2026-02-01', $quota->fresh()->data_pagamento?->toDateString());
    }

    public function test_registra_comunque_reinviato_non_duplica_il_pagamento(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['data_pagamento' => '2026-01-15', 'metodo_pagamento' => 'contanti']);
        $dati = ['payment_method' => 'bonifico', 'payment_date' => '2026-06-01', 'conferma_doppio' => '1'];

        // Doppio clic / reinvio del form: un solo pagamento da verificare
        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), $dati)->assertRedirect(route('quote.da-verificare'));
        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), $dati)->assertRedirect(route('quote.da-verificare'));
        $this->assertSame(1, PagamentoDaVerificare::query()->count());
        $this->assertSame(1, StoricoAttivitaSocio::query()->where('socio_id', $socio->id)->where('tipo_attivita', 'Pagamento doppio da verificare')->count());

        // Una volta risolto, un nuovo incasso uguale è un nuovo caso da verificare
        PagamentoDaVerificare::query()->sole()->forceFill(['stato' => PagamentoDaVerificare::STATO_ARCHIVIATO])->save();
        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), $dati);
        $this->assertSame(2, PagamentoDaVerificare::query()->count());

        // Metodo o data diversi: incasso diverso
        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [...$dati, 'payment_method' => 'contanti']);
        $this->assertSame(3, PagamentoDaVerificare::query()->count());
    }

    public function test_conferma_doppio_ignorata_con_metodo_online(): void
    {
        $this->configuraStripe();
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['data_pagamento' => '2026-01-15', 'metodo_pagamento' => 'contanti']);

        $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'stripe',
            'payment_date' => '2026-06-01',
            'conferma_doppio' => '1',
        ])->assertRedirect(route('quote.index'))->assertSessionHas('error');

        $this->assertSame(0, PagamentoDaVerificare::query()->count());
        $this->assertNull($quota->fresh()->payment_token);
    }

    public function test_da_verificare_riservata_a_chi_registra_pagamenti(): void
    {
        $this->get(route('quote.da-verificare'))->assertRedirect();

        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['data_pagamento' => '2026-01-15', 'metodo_pagamento' => 'contanti']);
        $record = app(PaymentService::class)->registraPagamentoDoppioManuale($quota, 'bonifico', '2026-06-01');

        // Consigliere: quote in sola lettura, niente quote.update
        $consigliere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $consigliere->assignRole('consigliere');

        $this->actingAs($consigliere)->get(route('quote.da-verificare'))->assertForbidden();
        $this->actingAs($consigliere)->post(route('quote.da-verificare.risolvi', $record->id), ['esito' => 'archiviato'])->assertForbidden();
        $this->actingAs($consigliere)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico', 'payment_date' => '2026-06-02', 'conferma_doppio' => '1',
        ])->assertForbidden();

        $this->assertTrue($record->fresh()->isDaVerificare());
        $this->assertSame(1, PagamentoDaVerificare::query()->count());
    }

    public function test_da_verificare_nel_perimetro_delle_sedi(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $socioPadova = $this->creaSocio(['sede_id' => $padova->id, 'cognome' => 'Padovani']);
        $socioVicenza = $this->creaSocio(['sede_id' => $vicenza->id, 'cognome' => 'Vicentini']);

        $records = [];
        foreach ([$socioPadova, $socioVicenza] as $socio) {
            $quota = $this->creaQuota($socio, ['data_pagamento' => '2026-01-15', 'metodo_pagamento' => 'contanti']);
            $records[$socio->cognome] = app(PaymentService::class)->registraPagamentoDoppioManuale($quota, 'bonifico', '2026-06-01');
        }

        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->assignRole('responsabile_sede');
        $responsabile->assegnaSedi([$padova->id]);

        $this->actingAs($responsabile)->get(route('quote.da-verificare'))
            ->assertOk()->assertSee('Padovani')->assertDontSee('Vicentini');
        $this->actingAs($responsabile)->get(route('quote.index'))->assertSee('data-da-verificare="1"', false);

        $this->actingAs($responsabile)->post(route('quote.da-verificare.risolvi', $records['Vicentini']->id), ['esito' => 'archiviato'])
            ->assertNotFound();
        $this->assertTrue($records['Vicentini']->fresh()->isDaVerificare());

        $this->actingAs($responsabile)->post(route('quote.da-verificare.risolvi', $records['Padovani']->id), ['esito' => 'archiviato'])
            ->assertRedirect(route('quote.da-verificare'));
        $this->assertSame(PagamentoDaVerificare::STATO_ARCHIVIATO, $records['Padovani']->fresh()->stato);

        // L'admin non è limitato: vede entrambi, anche con il socio eliminato
        $socioVicenza->delete();
        $this->actingAs($this->admin)->get(route('quote.da-verificare', ['tutti' => 1]))
            ->assertOk()->assertSee('Padovani')->assertSee('Vicentini');
    }

    public function test_validazione_metodo_e_data(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio);

        $this->actingAs($this->admin)
            ->post(route('quote.pagamento', $quota), ['payment_method' => 'assegno'])
            ->assertSessionHasErrors('payment_method');

        $this->actingAs($this->admin)
            ->post(route('quote.pagamento', $quota), ['payment_method' => 'contanti'])
            ->assertSessionHasErrors('payment_date');

        $this->assertNull($quota->fresh()->data_pagamento);
    }

    public function test_metodo_online_genera_link_invece_di_registrare(): void
    {
        $this->configuraStripe();
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio);

        $response = $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'stripe',
        ]);

        $response->assertRedirect(route('quote.index'));
        $response->assertSessionHas('payment_link');

        $quota->refresh();
        // Il pagamento NON viene registrato: viene solo generato il token
        $this->assertNull($quota->data_pagamento);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $quota->payment_token);
    }

    public function test_metodo_online_senza_gateway_configurato_da_errore(): void
    {
        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio);

        $response = $this->actingAs($this->admin)->post(route('quote.pagamento', $quota), [
            'payment_method' => 'paypal',
        ]);

        $response->assertSessionHas('error');
        $this->assertNull($quota->fresh()->payment_token);
    }
}
