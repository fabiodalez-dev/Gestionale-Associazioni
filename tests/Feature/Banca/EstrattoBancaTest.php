<?php

namespace Tests\Feature\Banca;

use App\Models\Movimento;
use App\Models\RigaBanca;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class EstrattoBancaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function csv(string ...$righe): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('estratto.csv', "Conto;IT60X0542811101000000123456\nData contabile;Descrizione;Dare;Avere\n".implode("\n", $righe));
    }

    public function test_importa_senza_doppioni_e_abbina_da_sola_la_quota_del_socio(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $quota = $this->creaQuota($socio, ['importo' => 30]);
        $data = today()->subDay()->format('d/m/Y');
        $file = fn () => $this->csv("$data;Bonifico da BIANCHI LUCIA quota;;30,00", "$data;Canone conto;-4,50;", "$data;Canone conto;-4,50;");

        $this->post(route('banca.importa'), ['file' => $file()])->assertRedirect(route('banca.index'))->assertSessionHasNoErrors();
        // Due righe uguali nello stesso file sono due movimenti veri
        $this->assertSame(3, RigaBanca::query()->count());
        $this->post(route('banca.importa'), ['file' => $file()])->assertSessionHasNoErrors();
        $this->assertSame(3, RigaBanca::query()->count());

        $this->get(route('banca.index'))->assertOk()->assertSee('Quota '.$quota->anno);
        $this->post(route('banca.abbina-sicure'))->assertSessionHas('success', '1 righe abbinate.');
        $this->assertNotNull($quota->refresh()->data_pagamento);
        $this->assertSame('bonifico', $quota->metodo_pagamento);
        $riga = RigaBanca::query()->where('importo', 30)->firstOrFail();
        $this->assertSame(RigaBanca::STATO_ABBINATA, $riga->stato);
        $this->assertNotNull($riga->movimento_id);
        // Trattata: non si incassa due volte
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$quota->id])->assertSessionHasErrors('riga');

        $canone = RigaBanca::query()->where('importo', -4.5)->firstOrFail();
        $this->post(route('banca.movimento', $canone), ['descrizione' => 'Canone'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('movimenti', ['descrizione' => 'Canone', 'tipo' => Movimento::TIPO_USCITA, 'importo' => 4.5]);
    }

    public function test_con_due_candidate_non_decide_da_sola_e_rifiuta_un_importo_diverso(): void
    {
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $this->creaQuota($socio, ['importo' => 30, 'anno' => now()->year]);
        $altra = $this->creaQuota($socio, ['importo' => 30, 'anno' => now()->year - 1]);
        $diversa = $this->creaQuota($socio, ['importo' => 45, 'anno' => now()->year - 2]);
        $this->post(route('banca.importa'), ['file' => $this->csv(today()->format('d/m/Y').';Bianchi Lucia;;30,00')]);

        $this->post(route('banca.abbina-sicure'));
        $riga = RigaBanca::query()->firstOrFail();
        $this->assertSame(RigaBanca::STATO_NUOVA, $riga->stato);
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$diversa->id])->assertSessionHasErrors('riga');
        // Il rifiuto lascia la riga libera
        $this->post(route('banca.abbina', $riga), ['proposta' => 'quota:'.$altra->id])->assertSessionHasNoErrors();
        $this->assertNotNull($altra->refresh()->data_pagamento);
    }

    public function test_legge_camt_e_rifiuta_i_file_estranei(): void
    {
        $voce = fn (string $segno, string $importo) => "<Ntry><Amt Ccy=\"EUR\">$importo</Amt><CdtDbtInd>$segno</CdtDbtInd><BookgDt><Dt>2026-03-01</Dt></BookgDt><NtryDtls><TxDtls><RltdPties><Dbtr><Nm>Mario Rossi</Nm></Dbtr></RltdPties><RmtInf><Ustrd>Donazione</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry>";
        $xml = '<?xml version="1.0"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><Stmt>'.$voce('CRDT', '50.00').$voce('DBIT', '7.10').'</Stmt></BkToCstmrStmt></Document>';
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.xml', $xml)])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('righe_banca', ['importo' => 50, 'descrizione' => 'Mario Rossi Donazione']);
        $this->assertDatabaseHas('righe_banca', ['importo' => -7.1]);

        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.xml', '<!DOCTYPE a><a/>')])->assertSessionHasErrors('file');
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.csv', "a;b\n1;2")])->assertSessionHasErrors('file');
        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('banca.index'))->assertForbidden();
    }
}
