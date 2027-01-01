<?php

namespace Tests\Feature\quote_pagamenti;

use App\Models\Associazione;
use App\Models\PagamentoCumulativo;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Pagamenti\CodicePagamento;
use App\Services\Pagamenti\PagamentiCumulativi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Un codice per la causale del bonifico non si dà due volte nella stessa associazione (#479). */
class CodicePagamentoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO]);
    }

    /** Da qui in poi i codici estratti sono questi, in ordine. */
    private function estrazioni(string ...$codici): CodicePagamento
    {
        $finto = new class($codici) extends CodicePagamento
        {
            /** @param list<string> $codici */
            public function __construct(public array $codici) {}

            protected function estrai(): string
            {
                return array_shift($this->codici) ?? throw new \LogicException('Estrazioni finite');
            }
        };
        $this->app->instance(CodicePagamento::class, $finto);

        return $finto;
    }

    private function conCodice(string $codice, ?Socio $socio = null, array $dati = []): Quota
    {
        $quota = $this->creaQuota($socio ?? $this->socio, $dati);
        Quota::query()->withoutGlobalScopes()->whereKey($quota->id)->toBase()->update(['codice_pagamento' => $codice]);

        return $quota;
    }

    public function test_il_codice_ha_otto_caratteri_che_non_si_confondono(): void
    {
        $codici = array_map(fn (): string => app(CodicePagamento::class)->libero($this->associazione->id), range(1, 50));

        foreach ($codici as $codice) {
            $this->assertMatchesRegularExpression('/^['.Prenotazione::ALFABETO_CODICE.']{8}$/', $codice);
        }
        $this->assertCount(50, array_unique($codici));
    }

    public function test_si_scarta_ogni_codice_gia_usato_anche_se_chi_lavora_non_lo_vede(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $cestinato = $this->creaSocio();
        $this->conCodice('AAAAAAAA');
        $this->conCodice('BBBBBBBB', null, ['annullata_at' => now()]);
        $this->conCodice('CCCCCCCC', $this->creaSocio(['sede_id' => $vicenza->id]));
        $this->conCodice('DDDDDDDD', $cestinato);
        $cestinato->delete();
        PagamentoCumulativo::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'codice' => 'EEEEEEEE', 'importo' => 20]);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assegnaSedi([$padova->id]);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id]);

        $finto = $this->estrazioni('AAAAAAAA', 'BBBBBBBB', 'CCCCCCCC', 'DDDDDDDD', 'EEEEEEEE', 'FFFFFFFF', 'GGGGGGGG');
        $this->assertSame('FFFFFFFF', $finto->libero($this->associazione->id));
        $this->assertSame(['GGGGGGGG'], $finto->codici);
    }

    public function test_un_altra_associazione_puo_avere_lo_stesso_codice(): void
    {
        $altra = Associazione::factory()->create();
        $this->conCodice('AAAAAAAA');

        $this->assertSame('AAAAAAAA', $this->estrazioni('AAAAAAAA')->libero($altra->id));
    }

    public function test_una_quota_nuova_e_una_senza_codice_evitano_quello_di_un_pagamento_unico(): void
    {
        PagamentoCumulativo::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'codice' => 'EEEEEEEE', 'importo' => 20]);

        $this->estrazioni('EEEEEEEE', 'FFFFFFFF');
        $nuova = $this->creaQuota($this->socio);
        $this->assertSame('FFFFFFFF', $nuova->fresh()->codice_pagamento);

        // Le quote nate prima dei codici lo ricevono alla prima richiesta, e poi resta quello
        Quota::query()->whereKey($nuova->id)->toBase()->update(['codice_pagamento' => null]);
        $this->estrazioni('EEEEEEEE', 'GGGGGGGG', 'HHHHHHHH');
        $this->assertSame('GGGGGGGG', $nuova->fresh()->codicePagamento());
        $this->assertSame('GGGGGGGG', $nuova->fresh()->codicePagamento());
    }

    public function test_un_codice_indicato_non_si_cambia(): void
    {
        $this->estrazioni();
        $quota = Quota::factory()->make(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $quota->codice_pagamento = 'ZZZZZZZZ';
        $quota->save();

        $this->assertSame('ZZZZZZZZ', $quota->fresh()->codice_pagamento);
    }

    public function test_un_pagamento_unico_non_prende_il_codice_di_una_quota_annullata(): void
    {
        $pagabile = ['importo' => 10, 'data_pagamento' => null, 'payment_token' => fn () => bin2hex(random_bytes(32)), 'payment_token_expires' => now()->addDay()];
        $quote = [$this->creaQuota($this->socio, $pagabile), $this->creaQuota($this->socio, $pagabile)];
        $this->conCodice('BBBBBBBB', null, ['annullata_at' => now()]);

        $this->estrazioni('BBBBBBBB', 'FFFFFFFF');
        $pagamento = app(PagamentiCumulativi::class)->prepara($this->socio, array_map(fn (Quota $q): string => $q->id, $quote));

        $this->assertSame('FFFFFFFF', $pagamento->codice);
    }
}
