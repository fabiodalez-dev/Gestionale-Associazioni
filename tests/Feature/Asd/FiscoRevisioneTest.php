<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Corso;
use App\Models\Movimento;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\RicevutaService;
use App\Settings\AsdFiscoSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 6: correzioni dalla revisione CodeRabbit di #92 (ricevute
 * e fisco della modalità ASD/SSD).
 */
class FiscoRevisioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Notification::fake();
        $this->travelTo('2026-11-10 09:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);
    }

    private function come(): static
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + ['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-01-01']);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function quota(Socio $socio, array $attributi = []): Quota
    {
        return Quota::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'anno' => 2026,
            'importo' => 80,
            'tipo' => 'Carnet 10 ingressi',
            'categoria' => Quota::CATEGORIA_CARNET,
            'data_scadenza' => '2026-12-31',
            'data_pagamento' => null,
            'metodo_pagamento' => null,
        ]);
    }

    public function test_il_codice_fiscale_del_pagante_richiede_il_nome(): void
    {
        $quota = $this->quota($this->socio());

        $this->come()->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico', 'payment_date' => '2026-11-09',
            'pagante_nome' => '', 'pagante_codice_fiscale' => 'BNCPLA75C10H501I',
        ])->assertSessionHasErrors('pagante_nome');
        $this->assertNull($quota->fresh()->data_pagamento);

        // Solo il nome, o nessuno dei due: validi
        $this->come()->post(route('quote.pagamento', $quota), [
            'payment_method' => 'bonifico', 'payment_date' => '2026-11-09', 'pagante_nome' => 'Paolo Bianchi',
        ])->assertSessionHasNoErrors();
        $this->come()->post(route('quote.pagamento', $this->quota($this->socio()->refresh())), [
            'payment_method' => 'bonifico', 'payment_date' => '2026-11-09',
        ])->assertSessionHasNoErrors();
    }

    public function test_il_pagante_resta_con_il_pagamento_e_ogni_emissione_lo_ritrova(): void
    {
        $quota = $this->quota($this->socio());

        app(PaymentService::class)->registerOfflinePayment($quota, 'bonifico', '2026-11-09', $this->admin, ['nome' => 'Paolo Bianchi', 'codice_fiscale' => 'BNCPLA75C10H501I']);

        $quota->refresh();
        $this->assertSame('Paolo Bianchi', $quota->pagante_nome);
        $this->assertSame('BNCPLA75C10H501I', $quota->pagante_codice_fiscale);

        // Emissione fallita o anticipata da un download: chi emette senza
        // pagante (RicevutaController) trova quello salvato
        Ricevuta::query()->withoutGlobalScopes()->where('quota_id', $quota->id)->delete();
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertSame('Paolo Bianchi', $ricevuta->pagante_nome);
        $this->assertSame('BNCPLA75C10H501I', $ricevuta->pagante_codice_fiscale);

        // Senza pagante indicato: colonne vuote, vale il socio o il tutore
        $altra = $this->quota($this->socio());
        app(PaymentService::class)->registerOfflinePayment($altra, 'bonifico', '2026-11-09', $this->admin);
        $this->assertNull($altra->fresh()->pagante_nome);
    }

    public function test_il_carnet_prende_la_natura_del_corso_anche_eliminato(): void
    {
        $corso = Corso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Tennis', 'tipo' => Corso::TIPO_CORSO,
            'stato' => Corso::STATO_ATTIVO, 'certificato_richiesto' => 'nessuno', 'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
        ]);
        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'nome' => 'Carnet 10',
            'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 10, 'validita_giorni' => 90, 'prezzo' => 80, 'attivo' => true,
        ]);
        $corso->delete();

        $this->actingAs($this->admin);
        $carnet = app(CarnetService::class)->acquista($this->socio(), $piano->fresh());

        $this->assertSame(AsdFiscoSettings::NATURA_COMMERCIALE, Quota::query()->withoutGlobalScopes()->findOrFail($carnet->quota_id)->natura);
    }

    public function test_in_prima_nota_la_quota_senza_natura_e_istituzionale_come_sulla_ricevuta(): void
    {
        CategoriaMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'nome' => PrimaNotaService::CATEGORIA_CORSI,
            'tipo' => CategoriaMovimento::TIPO_ENTRATA, 'natura' => AsdFiscoSettings::NATURA_COMMERCIALE,
        ]);
        $quota = $this->quota($this->socio(), ['data_pagamento' => '2026-11-09', 'metodo_pagamento' => 'bonifico']);

        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
        $this->assertSame(AsdFiscoSettings::NATURA_ISTITUZIONALE, $movimento->natura);
        $this->assertSame(AsdFiscoSettings::NATURA_ISTITUZIONALE, $movimento->naturaEffettiva());

        // Natura esplicita della quota: resta
        $commerciale = $this->quota($this->socio(), ['data_pagamento' => '2026-11-09', 'natura' => AsdFiscoSettings::NATURA_COMMERCIALE]);
        $this->assertSame(AsdFiscoSettings::NATURA_COMMERCIALE, app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($commerciale->id)->natura);

        // Modalità spenta: vuota, segue la categoria come prima
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $spenta = $this->quota($this->socio(), ['data_pagamento' => '2026-11-09']);
        $this->assertNull(app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($spenta->id)->natura);
        $this->assertSame(3, Movimento::query()->withoutGlobalScopes()->count());
    }

    public function test_l_aliquota_si_controlla_dopo_l_arrotondamento(): void
    {
        $fisco = $this->associazione->asdFisco();
        foreach (['0.001', '99.999', 0.004] as $valore) {
            // Il valore confermato dal salvataggio è quello che si rilegge
            $this->assertSame(AsdFiscoSettings::ALIQUOTA_DEFAULT, $fisco->aggiorna(['aliquota_iva_default' => $valore])->aliquota_iva_default, (string) $valore);
            $this->assertSame(AsdFiscoSettings::ALIQUOTA_DEFAULT, $this->associazione->fresh()->asdFisco()->aliquota_iva_default, (string) $valore);
        }
        $fisco->aggiorna(['aliquota_iva_default' => '0.01']);
        $this->assertSame(0.01, $this->associazione->fresh()->asdFisco()->aliquota_iva_default);

        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => '99.999',
        ])->assertSessionHasErrors('aliquota_iva_default');
        $this->come()->post(route('configurazioni.asd.fisco'), [
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => '10.5',
        ])->assertSessionHasNoErrors();
    }

    public function test_dopo_un_errore_gli_elenchi_deselezionati_restano_vuoti(): void
    {
        $this->associazione->asdFisco()->aggiorna(['detrazione_metodi_esclusi' => ['contanti'], 'detrazione_categorie' => ['corso']]);

        $this->come()->from(route('configurazioni.index', ['section' => 'asd']))->post(route('configurazioni.asd.fisco'), [
            '_form' => 'asd-fisco', 'detrazione_attiva' => '1', 'detrazione_testo' => str_repeat('x', 2001),
            'detrazione_eta_min' => 5, 'detrazione_eta_max' => 18, 'aliquota_iva_default' => 22,
        ])->assertSessionHasErrors('detrazione_testo');

        $html = $this->come()->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="fisco_metodo_contanti"[^>]*value="contanti"\s*>/', $html, 'contanti non più spuntato');

        // Senza errori il form mostra i valori salvati
        $html = $this->come()->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="fisco_metodo_contanti"[^>]*value="contanti"\s*checked/', $html);
    }

    public function test_filtro_categoria_rimasto_attivo_a_modalita_spenta_resta_visibile(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $this->come()->get(route('quote.index', ['categoria' => Quota::CATEGORIA_CORSO]))->assertOk()
            ->assertSee('id="filterCategoria"', false);
        $this->come()->get(route('quote.index'))->assertOk()
            ->assertDontSee('id="filterCategoria"', false);
    }

    public function test_campi_del_pagante_solo_per_i_pagamenti_offline(): void
    {
        $this->quota($this->socio());

        $this->come()->get(route('quote.index'))->assertOk()
            ->assertSee('Solo per i pagamenti registrati qui, non per i link online.')
            ->assertSee("pagante.querySelectorAll('input').forEach((campo) => { campo.disabled = online; });", false);
    }

    public function test_il_codice_fiscale_del_tutore_tiene_visibile_la_scheda(): void
    {
        $adulto = $this->socio(['tutore_nome' => null, 'tutore_telefono' => null, 'tutore_email' => null, 'tutore_codice_fiscale' => 'BNCNNA80A41H501R']);

        $html = $this->come()->get(route('soci.edit', $adulto))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<div class="card mb-3 "\s+id="cardTutore">/', $html);
        $this->assertStringContainsString('campi.concat([cfTutore])', $html);

        $senza = $this->socio(['tutore_nome' => null, 'tutore_codice_fiscale' => null]);
        $this->assertStringContainsString('d-none" id="cardTutore"', $this->come()->get(route('soci.edit', $senza))->getContent());
    }
}
