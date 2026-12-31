<?php

namespace Tests\Feature\Quote;

use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\PagamentiCumulativi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** La categoria di una quota creata a mano (#404): una divisa non è una quota associativa. */
class QuotaCategoriaAManoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use ModalitaAsd;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2027-03-10 10:00:00');
        $this->configuraTenant();
        $this->socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function crea(array $dati = []): TestResponse
    {
        return $this->post(route('quote.store'), $dati + ['socio_id' => $this->socio->id, 'anno' => 2027, 'importo' => 30, 'data_scadenza' => '2027-04-30', 'tipo' => 'Divisa']);
    }

    public function test_si_sceglie_e_senza_resta_associativa(): void
    {
        $this->crea()->assertSessionHasNoErrors();
        $this->assertSame(Quota::CATEGORIA_ASSOCIATIVA, Quota::query()->sole()->categoria);
        $this->crea(['categoria' => Quota::CATEGORIA_ALTRO])->assertSessionHasNoErrors();
        $this->assertSame(1, Quota::query()->where('categoria', Quota::CATEGORIA_ALTRO)->count());
        // L'uso di uno spazio nasce da una prenotazione, e una categoria inventata non esiste
        foreach ([Quota::CATEGORIA_SPAZIO, 'inventata', ''] as $no) {
            $this->crea(['categoria' => $no])->assertSessionHasErrors('categoria');
        }
        $this->assertSame(2, Quota::query()->count());
    }

    public function test_il_modulo_mostra_i_corsi_solo_a_chi_li_usa(): void
    {
        $opzioni = fn (string $pagina): array => preg_match_all('/<option value="(\w+)">/', str($pagina)->betweenFirst('id="quotaCategoria"', '</select>')->toString(), $m) > 0 ? $m[1] : [];
        foreach ([route('quote.index'), route('soci.show', $this->socio)] as $pagina) {
            $this->assertSame([Quota::CATEGORIA_ASSOCIATIVA, Quota::CATEGORIA_ALTRO], $opzioni((string) $this->get($pagina)->assertOk()->getContent()));
        }
        $this->attivaAsd($this->associazione);
        $this->assertSame(Quota::CATEGORIE_A_MANO, $opzioni((string) $this->get(route('quote.index'))->assertOk()->getContent()));
    }

    public function test_il_filtro_per_categoria_compare_quando_serve(): void
    {
        $this->crea();
        $this->get(route('quote.index'))->assertOk()->assertDontSee('id="filterCategoria"', false);
        $this->crea(['categoria' => Quota::CATEGORIA_ALTRO]);
        $this->get(route('quote.index'))->assertOk()->assertSee('id="filterCategoria"', false)->assertSee('data-categoria-quota="altro"', false);
    }

    public function test_pagata_non_da_la_tessera_e_in_prima_nota_va_fra_le_altre_entrate(): void
    {
        $this->crea(['categoria' => Quota::CATEGORIA_ALTRO]);
        $quota = Quota::query()->sole();
        // Allo sportello si incassa insieme alle altre
        $this->assertSame([$quota->id], PagamentiCumulativi::daIncassare($this->socio)->pluck('id')->all());
        $this->post(route('quote.pagamento', $quota), ['payment_method' => 'contanti', 'payment_date' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->assertTrue($quota->fresh()->isPagata());
        $this->assertSame(0, Tessera::allTenants()->count());
        $movimento = Movimento::allTenants()->sole();
        $this->assertSame(PrimaNotaService::CATEGORIA_ALTRE_ENTRATE, CategoriaMovimento::allTenants()->find($movimento->categoria_id)?->nome);
        $this->assertStringStartsWith('Divisa', $movimento->descrizione);
    }

    public function test_la_natura_fiscale_e_quella_di_altre_entrate_in_ricevuta_e_in_prima_nota(): void
    {
        $this->attivaAsd($this->associazione);
        $this->associazione->update(['partita_iva' => '12345670017']);
        $this->associazione->asdFisco()->aggiorna(['iva_attiva' => true]);
        $altre = app(PrimaNotaService::class)->categoria($this->associazione->id, PrimaNotaService::CATEGORIA_ALTRE_ENTRATE, CategoriaMovimento::TIPO_ENTRATA);
        $this->assertNotNull($altre);
        $paga = function (array $dati = []): array {
            $this->crea($dati + ['categoria' => Quota::CATEGORIA_ALTRO, 'importo' => 122])->assertSessionHasNoErrors();
            $quota = Quota::query()->whereNull('data_pagamento')->sole();
            $this->post(route('quote.pagamento', $quota), ['payment_method' => 'contanti', 'payment_date' => '2027-03-10'])->assertSessionHasNoErrors();
            $ricevuta = Ricevuta::allTenants()->where('quota_id', $quota->id)->sole();

            return [$ricevuta->natura, $ricevuta->imposta === null ? null : (float) $ricevuta->imposta, Movimento::allTenants()->where('origine_id', $quota->id)->sole()->natura];
        };
        $this->assertSame(['istituzionale', null, 'istituzionale'], $paga());
        $altre->update(['natura' => 'commerciale', 'aliquota_iva' => 22]);
        $this->assertSame(['commerciale', 22.0, 'commerciale'], $paga());
        // Esente: commerciale, senza imposta
        $altre->update(['aliquota_iva' => 0, 'natura_iva' => 'N4']);
        $this->assertSame(['commerciale', 0.0, 'commerciale'], $paga());
        $this->assertSame([[null, '22.00'], ['N4', '0.00']], Movimento::allTenants()->whereNotNull('imponibile')->orderBy('imposta', 'desc')->get()->map(fn (Movimento $m): array => [$m->natura_iva, $m->imposta])->all());
        // Le altre categorie non la prendono da lì, e cambiando categoria se ne va
        $this->crea(['categoria' => Quota::CATEGORIA_CORSO]);
        $quota = Quota::query()->whereNull('data_pagamento')->sole();
        $modifica = fn (string $categoria): ?string => $this->put(route('quote.update', $quota), ['socio_id' => $this->socio->id, 'anno' => 2027, 'importo' => 35, 'data_scadenza' => '2027-04-30', 'tipo' => 'Divisa', 'categoria' => $categoria])->assertSessionHasNoErrors() ? $quota->fresh()?->natura : null;
        $this->assertSame([null, 'commerciale', 'commerciale', null], [$quota->natura, $modifica(Quota::CATEGORIA_ALTRO), $modifica(Quota::CATEGORIA_ALTRO), $modifica(Quota::CATEGORIA_ASSOCIATIVA)]);
    }

    public function test_altre_entrate_non_si_rinomina_e_non_si_elimina(): void
    {
        $altre = app(PrimaNotaService::class)->categoria($this->associazione->id, PrimaNotaService::CATEGORIA_ALTRE_ENTRATE, CategoriaMovimento::TIPO_ENTRATA);
        $this->assertNotNull($altre);
        $this->attivaAsd($this->associazione);
        $this->delete(route('categorie-movimento.destroy', $altre))->assertSessionHas('error');
        $this->assertSame(PrimaNotaService::CATEGORIA_ALTRE_ENTRATE, $altre->fresh()?->nome);
        $this->put(route('categorie-movimento.update', $altre), ['nome' => 'Varie', 'tipo' => CategoriaMovimento::TIPO_ENTRATA, 'natura' => 'istituzionale']);
        $this->assertSame(PrimaNotaService::CATEGORIA_ALTRE_ENTRATE, $altre->fresh()?->nome);
    }

    public function test_si_cambia_solo_se_non_e_pagata_e_non_nasce_da_un_attivita(): void
    {
        $modifica = fn (Quota $quota, string $categoria): TestResponse => $this->put(route('quote.update', $quota), ['socio_id' => $this->socio->id, 'anno' => 2027, 'importo' => 35, 'data_scadenza' => '2027-04-30', 'tipo' => 'Divisa', 'categoria' => $categoria]);
        $this->crea();
        $quota = Quota::query()->sole();
        $modifica($quota, Quota::CATEGORIA_ALTRO)->assertSessionHasNoErrors();
        $this->assertSame(Quota::CATEGORIA_ALTRO, $quota->fresh()->categoria);

        $spazio = $this->creaQuota($this->socio, ['categoria' => Quota::CATEGORIA_SPAZIO, 'riferimento_type' => 'prenotazione_spazio', 'riferimento_id' => (string) str()->uuid(), 'data_pagamento' => null]);
        $modifica($spazio, Quota::CATEGORIA_ALTRO)->assertSessionHasErrors('categoria');
        $modifica($spazio, Quota::CATEGORIA_SPAZIO)->assertSessionHasNoErrors();

        $quota->fresh()->forceFill(['data_pagamento' => '2027-03-10', 'stato' => Quota::STATO_PAGATA])->save();
        $modifica($quota, Quota::CATEGORIA_ASSOCIATIVA)->assertSessionHasErrors('categoria');
        $this->assertSame([Quota::CATEGORIA_ALTRO, Quota::CATEGORIA_SPAZIO, '35.00'], [$quota->fresh()->categoria, $spazio->fresh()->categoria, (string) $spazio->fresh()->importo]);
    }
}
