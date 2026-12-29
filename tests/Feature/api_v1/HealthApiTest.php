<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Utente;
use App\Settings\PartecipazioneSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GET /api/v1/health (issue #75): autenticazione facoltativa, versioni,
 * risorse e flag dell'associazione per le credenziali valide.
 */
class HealthApiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'attiva' => true,
            'nome' => 'Circolo Health',
            'frontend_pubblico_attivo' => true,
        ]);
    }

    private function chiave(?string $associazioneId, array $permessi): string
    {
        $valore = bin2hex(random_bytes(32));

        ApiKey::create([
            'associazione_id' => $associazioneId,
            'globale' => $associazioneId === null,
            'api_key' => $valore,
            'nome' => 'Health',
            'permessi' => $permessi,
            'attiva' => true,
        ]);

        return $valore;
    }

    public function test_senza_credenziali_restituisce_solo_stato_e_versioni(): void
    {
        $response = $this->getJson('/api/v1/health');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('app_version', trim((string) file_get_contents(base_path('VERSION'))))
            ->assertJsonPath('api_version', 'v1')
            ->assertJsonMissingPath('associazione')
            ->assertJsonMissingPath('moduli');

        $this->assertSame(['success', 'status', 'app_version', 'api_version'], array_keys($response->json()));
    }

    public function test_database_che_non_risponde_da_503(): void
    {
        DB::shouldReceive('select')->once()->with('select 1')->andThrow(new \RuntimeException('DB giù'));

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('success', false)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('api_version', 'v1');
    }

    public function test_chiave_dell_associazione_riporta_risorse_e_flag(): void
    {
        PartecipazioneSettings::per($this->associazione)->aggiorna(['rubrica_attiva' => true]);
        $chiave = $this->chiave($this->associazione->id, ['soci:*', 'tessere:read']);

        $this->getJson('/api/v1/health', ['X-API-Key' => $chiave])
            ->assertOk()
            ->assertJsonPath('associazione.id', $this->associazione->id)
            ->assertJsonPath('associazione.nome', 'Circolo Health')
            ->assertJsonPath('moduli.risorse.soci', ['read' => true, 'write' => true])
            ->assertJsonPath('moduli.risorse.tessere', ['read' => true, 'write' => false])
            ->assertJsonPath('moduli.risorse.quote', ['read' => false, 'write' => false])
            ->assertJsonPath('moduli.risorse.eventi', ['read' => false, 'write' => false])
            ->assertJsonPath('moduli.flag.frontend_pubblico', true)
            ->assertJsonPath('moduli.flag.rubrica', true)
            ->assertJsonPath('moduli.flag.google_calendar', false);
    }

    public function test_token_sanctum_riporta_le_abilities_del_token(): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $token = $utente->createToken('health', ['quote:read', 'eventi:read', 'eventi.checkin:write'])->plainTextToken;

        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonPath('associazione.id', $this->associazione->id)
            ->assertJsonPath('moduli.risorse.quote', ['read' => true, 'write' => false])
            ->assertJsonPath('moduli.risorse.eventi', ['read' => true, 'write' => true])
            ->assertJsonPath('moduli.risorse.soci', ['read' => false, 'write' => false])
            ->assertJsonPath('moduli.flag.frontend_pubblico', true);
    }

    public function test_token_sanctum_di_un_operatore_non_supera_i_permessi_del_proprietario(): void
    {
        // Senza permessi seedati l'operatore ricade sui soci (come SocioPolicy)
        // ma non su quote e tessere: /health deve dire quello che l'API concede
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $token = $operatore->createToken('health', ['soci:*', 'quote:*', 'tessere:read'])->plainTextToken;
        $header = ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/health', $header)
            ->assertOk()
            ->assertJsonPath('moduli.risorse.soci', ['read' => true, 'write' => true])
            ->assertJsonPath('moduli.risorse.quote', ['read' => false, 'write' => false])
            ->assertJsonPath('moduli.risorse.tessere', ['read' => false, 'write' => false]);

        // Coerenza con gli endpoint veri
        $this->getJson('/api/v1/soci', $header)->assertOk();
        $this->getJson('/api/v1/quote', $header)->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_chiave_senza_permessi_di_lettura_non_vede_associazione_ne_flag(): void
    {
        // Una chiave di sola scrittura (o senza permessi) non legge nulla
        // del tenant: /health non deve esporne nome e interruttori
        foreach ([[], ['soci:write', 'eventi:write']] as $permessi) {
            $chiave = $this->chiave($this->associazione->id, $permessi);

            $response = $this->getJson('/api/v1/health', ['X-API-Key' => $chiave]);

            $response->assertOk()
                ->assertJsonMissingPath('associazione')
                ->assertJsonMissingPath('moduli.flag')
                ->assertJsonPath('moduli.risorse.soci.read', false)
                ->assertJsonPath('moduli.risorse.tessere.read', false);

            $this->assertStringNotContainsString('Circolo Health', $response->getContent());
        }
    }

    public function test_token_sanctum_senza_letture_concesse_dal_proprietario_non_vede_associazione(): void
    {
        // Abilities di lettura sulle quote, ma l'operatore senza permessi
        // seedati non le legge: nessuna lettura effettiva, niente tenant
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $token = $operatore->createToken('health', ['quote:*', 'tessere:read'])->plainTextToken;

        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer '.$token])
            ->assertOk()
            ->assertJsonMissingPath('associazione')
            ->assertJsonMissingPath('moduli.flag')
            ->assertJsonPath('moduli.risorse.quote', ['read' => false, 'write' => false]);
    }

    public function test_chiave_globale_senza_associazione_ne_flag(): void
    {
        $chiave = $this->chiave(null, ['*']);

        $response = $this->getJson('/api/v1/health', ['Authorization' => 'Bearer '.$chiave]);

        $response->assertOk()
            ->assertJsonPath('associazione', null)
            ->assertJsonPath('moduli.risorse.soci', ['read' => true, 'write' => true])
            ->assertJsonMissingPath('moduli.flag');

        $this->assertArrayHasKey('associazione', $response->json());
    }

    public function test_credenziale_non_valida_risponde_401(): void
    {
        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer '.str_repeat('ff', 32)])
            ->assertStatus(401)
            ->assertJsonPath('code', 'auth_invalid');

        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer 999|tokeninesistente'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'auth_invalid');
    }

    public function test_chiave_disattivata_risponde_403_invece_della_risposta_pubblica(): void
    {
        $chiave = $this->chiave($this->associazione->id, ['*']);
        ApiKey::query()->perChiave($chiave)->update(['attiva' => false]);

        $this->getJson('/api/v1/health', ['X-API-Key' => $chiave])
            ->assertStatus(403)
            ->assertJsonPath('code', 'key_disabled');
    }

    public function test_gli_altri_endpoint_restano_protetti(): void
    {
        // La modalità facoltativa vale solo per /health
        $this->getJson('/api/v1/soci')
            ->assertStatus(401)
            ->assertJsonPath('code', 'auth_missing');
    }

    public function test_il_path_compare_nella_documentazione_openapi(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $spec = $this->actingAs($admin)->getJson('/docs/api.json')->assertOk()->json();

        $this->assertArrayHasKey('/health', $spec['paths']);
        $schema = $spec['paths']['/health']['get']['responses']['200']['content']['application/json']['schema'];
        $this->assertArrayHasKey('moduli', $schema['properties']);
        $this->assertSame(['success', 'status', 'app_version', 'api_version'], $schema['required']);
    }

    public function test_la_guida_statica_descrive_l_endpoint(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($admin)->get(route('api-docs.index'))
            ->assertOk()
            ->assertSee('GET /health')
            ->assertSee('moduli.flag')
            // Modalità ASD, fase 3: rifiuto e campo del carnet al check-in
            ->assertSee('carnet_senza_ingressi');
    }

    public function test_dice_alla_credenziale_il_suo_identificativo(): void
    {
        $chiave = $this->chiave($this->associazione->id, []);
        $token = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id])->createToken('n8n', ['soci:read']);

        $this->getJson('/api/v1/health', ['X-API-Key' => $chiave])->assertOk()
            ->assertJsonPath('credenziale', ['tipo' => 'chiave', 'id' => (string) ApiKey::query()->perChiave($chiave)->sole()->id]);
        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer '.$token->plainTextToken])->assertOk()
            ->assertJsonPath('credenziale', ['tipo' => 'token', 'id' => (string) $token->accessToken->getKey()]);
        $this->getJson('/api/v1/health')->assertOk()->assertJsonMissingPath('credenziale');
    }
}
