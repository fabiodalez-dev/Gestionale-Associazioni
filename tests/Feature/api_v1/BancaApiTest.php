<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Conto;
use App\Models\Movimento;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\NellAssociazione;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Concerns\DocumentazioneApi;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Estratto conto importato e abbinato da un'automazione (#408). */
class BancaApiTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use DocumentazioneApi;
    use RefreshDatabase;

    private const IBAN = 'IT60X0542811101000000123456';

    private Conto $conto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo('2026-05-10 10:00:00');
        Notification::fake();
        $this->configuraTenant();
        $this->conto = $this->nuovoConto($this->associazione, 'Banca');
        foreach (['leggi' => ['banca:read'], 'importa' => ['banca:write'], 'tutto' => ['banca:write', 'banca.abbinamenti:write']] as $chiave => $permessi) {
            ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $chiave, 'nome' => $chiave, 'permessi' => $permessi, 'attiva' => true]);
        }
    }

    private function nuovoConto(Associazione $associazione, string $nome, ?string $iban = self::IBAN): Conto
    {
        return Conto::query()->create(['associazione_id' => $associazione->id, 'nome' => $nome, 'tipo' => 'banca', 'iban' => $iban, 'attivo' => true, 'saldo_dal' => '2026-01-01']);
    }

    /** @return array{data: string, importo: float, descrizione: string, iban_conto: string} */
    private function riga(string $descrizione, float $importo = 30.0): array
    {
        return ['data' => '2026-05-08', 'importo' => $importo, 'descrizione' => $descrizione, 'iban_conto' => 'it60 x054 2811 1010 0000 0123 456'];
    }

    /** @param  array<string, mixed>  $corpo */
    private function manda(array $corpo, string $chiave = 'importa', string $dove = 'importa'): TestResponse
    {
        return $this->postJson('/api/v1/banca/'.$dove, $corpo, ['X-API-Key' => $chiave]);
    }

    public function test_importa_righe_in_json_senza_doppioni_e_sul_conto_giusto(): void
    {
        $righe = [$this->riga('Canone', -4.5), $this->riga('Canone', -4.5), $this->riga('Bonifico di Ada')];
        $this->manda(['righe' => $righe])->assertOk()->assertExactJson(['success' => true, 'nuove' => 3, 'doppie' => 0, 'spostati' => 0, 'abbinate' => 0, 'da_verificare' => 3]);
        $this->manda(['righe' => $righe])->assertOk()->assertJsonPath('nuove', 0)->assertJsonPath('doppie', 3);
        $this->assertSame([$this->conto->id], RigaBanca::allTenants()->distinct()->pluck('conto_id')->all());
        $this->assertSame([$this->associazione->id], RigaBanca::allTenants()->distinct()->pluck('associazione_id')->all());
        $this->assertSame(0, Movimento::allTenants()->count());

        $lettura = $this->getJson('/api/v1/banca', ['X-API-Key' => 'leggi'])->assertOk()->assertJsonPath('banca.da_verificare', 3)->assertJsonPath('banca.conti.0.da_verificare', 3)->assertDontSee('Ada');
        $this->assertDocumentata('/banca', 'banca', (array) $lettura->json(), ['associazione_id']);
    }

    public function test_importa_un_file_come_dal_gestionale(): void
    {
        $file = fn (string $testo): UploadedFile => UploadedFile::fake()->createWithContent('estratto.csv', $testo);
        $manda = fn (array $dati, string $chiave = 'importa'): TestResponse => $this->post('/api/v1/banca/importa', $dati, ['X-API-Key' => $chiave, 'Accept' => 'application/json']);
        $testo = "Data contabile;Descrizione;Dare;Avere\n08/05/2026;Bonifico di Ada;;30,00";

        $manda(['file' => $file($testo), 'conto_id' => $this->conto->id, 'abbina_sicure' => 'true'], 'tutto')->assertOk()->assertJsonPath('nuove', 1)->assertJsonPath('da_verificare', 1);
        $this->assertSame(['estratto.csv', $this->conto->id], [RigaBanca::allTenants()->sole()->nome_file, RigaBanca::allTenants()->sole()->conto_id]);
        $manda(['file' => $file('niente di utile')])->assertStatus(400)->assertJsonPath('code', 'invalid_statement');
        // Con due conti una riga che non dice il suo si confonderebbe
        $this->nuovoConto($this->associazione, 'Posta', null);
        $manda(['file' => $file($testo)])->assertStatus(400)->assertJsonPath('code', 'invalid_statement');
    }

    public function test_dati_non_validi(): void
    {
        $altrui = $this->nuovoConto(Associazione::factory()->create(), 'Altrui', null);
        $cassa = Conto::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cassa', 'tipo' => Conto::CASSA, 'attivo' => true, 'saldo_dal' => '2026-01-01']);
        $buona = $this->riga('Bonifico');
        foreach ([
            ['righe' => []], ['righe' => 'x'], ['righe' => ['a' => $buona]], ['righe' => [['data' => '08/05/2026'] + $buona]], ['righe' => [['data' => '2026-06-01'] + $buona]], ['righe' => [['importo' => 0] + $buona]],
            ['righe' => [['importo' => '1.234'] + $buona]], ['righe' => [['descrizione' => ''] + $buona]], ['righe' => [['iban_conto' => 'non un iban'] + $buona]],
            ['righe' => [$buona], 'conto_id' => $altrui->id], ['righe' => [$buona], 'conto_id' => $cassa->id], ['righe' => [$buona], 'abbina_sicure' => 'forse'],
        ] as $corpo) {
            $this->manda($corpo + ['nome_file' => 'n8n'])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        $this->assertSame(0, RigaBanca::allTenants()->count());
    }

    /** Una chiave non ha un utente: le quote si devono vedere lo stesso, ma solo quelle della sua associazione. */
    public function test_abbina_le_quote_della_sua_associazione_e_attiva_chi_aspettava_di_pagare(): void
    {
        PaymentGatewaySetting::query()->updateOrCreate(['associazione_id' => $this->associazione->id], ['auto_attivazione_pagamento' => true]);
        $socio = $this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi', 'stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $quota = $this->creaQuota($socio, ['importo' => 30, 'anno' => 2026, 'tipo' => 'Quota Associativa']);
        $altra = Associazione::factory()->create();
        $altroSocio = Socio::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Lucia', 'cognome' => 'Bianchi']);
        $altraQuota = Quota::factory()->create(['associazione_id' => $altra->id, 'socio_id' => $altroSocio->id, 'importo' => 30, 'data_pagamento' => null]);
        $altraRiga = RigaBanca::query()->create(['associazione_id' => $altra->id, 'data' => '2026-05-08', 'importo' => 30, 'descrizione' => 'BIANCHI LUCIA', 'impronta' => 'x']);

        $this->manda(['righe' => [$this->riga('Bonifico BIANCHI LUCIA'), $this->riga('Sconosciuto', 77)], 'abbina_sicure' => true], 'tutto')
            ->assertOk()->assertJsonPath('abbinate', 1)->assertJsonPath('da_verificare', 1);

        $this->assertSame(['bonifico', '2026-05-08'], [$quota->refresh()->metodo_pagamento, $quota->data_pagamento->toDateString()]);
        $this->assertSame(Socio::STATO_ATTIVO, $socio->fresh()->stato);
        $movimento = Movimento::allTenants()->sole();
        $this->assertSame([$this->associazione->id, $this->conto->id], [$movimento->associazione_id, $movimento->conto_id]);
        $this->assertNull($altraQuota->fresh()->data_pagamento);
        $this->assertSame(RigaBanca::STATO_NUOVA, $altraRiga->fresh()->stato);
        // Dopo non resta aperto niente
        $this->assertNull(session('associazione_id'));
        $this->assertNull(auth()->user());
    }

    public function test_abbinare_chiede_un_permesso_suo(): void
    {
        $quota = $this->creaQuota($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['importo' => 30]);
        $righe = ['righe' => [$this->riga('BIANCHI LUCIA')]];
        $this->manda($righe + ['abbina_sicure' => true])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->assertSame(0, RigaBanca::allTenants()->count(), 'Rifiutato prima di importare');
        $this->manda($righe)->assertOk()->assertJsonPath('abbinate', 0);
        $this->manda([], 'importa', 'abbina')->assertForbidden();
        $this->manda($righe, 'leggi')->assertForbidden();
        $this->getJson('/api/v1/banca', ['X-API-Key' => 'importa'])->assertForbidden();
        $this->assertNull($quota->fresh()->data_pagamento);

        $this->manda([], 'tutto', 'abbina')->assertOk()->assertExactJson(['success' => true, 'abbinate' => 1, 'da_verificare' => 0]);
        $this->assertNotNull($quota->fresh()->data_pagamento);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
        $this->manda([], 'globale', 'abbina')->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->manda(['associazione_id' => $this->associazione->id], 'globale', 'abbina')->assertOk()->assertJsonPath('abbinate', 0);
    }

    public function test_chi_puo_solo_importare_non_sposta_i_movimenti_gia_registrati(): void
    {
        $this->creaQuota($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['importo' => 30]);
        $senzaConto = array_diff_key($this->riga('BIANCHI LUCIA'), ['iban_conto' => true]);
        $this->manda(['righe' => [$senzaConto], 'abbina_sicure' => true], 'tutto')->assertOk()->assertJsonPath('abbinate', 1);
        $movimento = Movimento::allTenants()->sole();
        $this->assertNull($movimento->conto_id);

        $conConto = ['righe' => [$senzaConto], 'conto_id' => $this->conto->id];
        $this->manda($conConto)->assertOk()->assertJsonPath('nuove', 0)->assertJsonPath('doppie', 1)->assertJsonPath('spostati', 0);
        $this->assertSame([null, null], [$movimento->fresh()->conto_id, RigaBanca::allTenants()->sole()->conto_id], 'Riga e movimento restano d\'accordo');

        $this->manda($conConto, 'tutto')->assertOk()->assertJsonPath('nuove', 0)->assertJsonPath('spostati', 1);
        $this->assertSame([$this->conto->id, $this->conto->id], [$movimento->fresh()->conto_id, RigaBanca::allTenants()->sole()->conto_id]);
    }

    public function test_una_riga_ancora_da_abbinare_prende_il_conto_anche_con_il_solo_permesso_di_importare(): void
    {
        $senzaConto = array_diff_key($this->riga('Bonifico di Ada'), ['iban_conto' => true]);
        $this->manda(['righe' => [$senzaConto]])->assertOk()->assertJsonPath('nuove', 1);
        $this->manda(['righe' => [$senzaConto], 'conto_id' => $this->conto->id])->assertOk()->assertJsonPath('nuove', 0);
        $this->assertSame($this->conto->id, RigaBanca::allTenants()->sole()->conto_id);
    }

    public function test_un_caricamento_senza_file_dice_che_manca_il_file(): void
    {
        $manda = fn (array $dati): TestResponse => $this->post('/api/v1/banca/importa', $dati, ['X-API-Key' => 'importa', 'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=x']);
        $csv = UploadedFile::fake()->createWithContent('estratto.csv', "Data contabile;Descrizione;Dare;Avere\n08/05/2026;Bonifico;;30,00");
        $this->assertArrayHasKey('file', $manda(['documento' => $csv])->assertStatus(400)->assertJsonPath('code', 'invalid_field')->json('campi'));
        // Oltre il limite di PHP il file arriva vuoto, con il suo errore
        $troppo = new UploadedFile($csv->getRealPath(), 'estratto.csv', 'text/csv', UPLOAD_ERR_INI_SIZE, true);
        $this->assertArrayHasKey('file', $manda(['file' => $troppo])->assertStatus(400)->assertJsonPath('code', 'invalid_field')->json('campi'));
    }

    /** Con un token valgono i permessi di chi lo possiede, come nella pagina. */
    public function test_un_token_non_incassa_le_quote_se_chi_lo_possiede_non_puo(): void
    {
        $quota = $this->creaQuota($this->creaSocio(['nome' => 'Lucia', 'cognome' => 'Bianchi']), ['importo' => 30]);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->givePermissionTo('economia.view', 'economia.create', 'economia.update');
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['banca:write', 'banca.abbinamenti:write'])->plainTextToken];
        $corpo = ['righe' => [$this->riga('BIANCHI LUCIA')], 'abbina_sicure' => true];

        $this->postJson('/api/v1/banca/importa', $corpo, $token)->assertOk()->assertJsonPath('nuove', 1)->assertJsonPath('abbinate', 0);
        $this->assertNull($quota->fresh()->data_pagamento);
        $utente->givePermissionTo('quote.view', 'quote.update');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/banca/importa', $corpo, $token)->assertOk()->assertJsonPath('abbinate', 1);
        $this->assertNotNull($quota->fresh()->data_pagamento);
    }

    public function test_il_contesto_torna_com_era_anche_dopo_un_errore(): void
    {
        $this->actingAs($this->admin);
        session()->put('associazione_id', 'prima');
        $dentro = NellAssociazione::esegui($this->associazione->id, null, fn (): array => [auth()->user(), session('associazione_id')]);
        $this->assertSame([null, $this->associazione->id], $dentro);
        try {
            NellAssociazione::esegui($this->associazione->id, null, fn () => throw new RuntimeException('x'));
        } catch (RuntimeException) {
        }
        $this->assertSame([$this->admin->id, 'prima'], [auth()->id(), session('associazione_id')]);
    }
}
