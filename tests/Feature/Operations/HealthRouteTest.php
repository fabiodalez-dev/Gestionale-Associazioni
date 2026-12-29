<?php

namespace Tests\Feature\Operations;

use App\Models\Associazione;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Rotta /health (miglioramento 20): pagina riservata al super_admin.
 */
class HealthRouteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
    }

    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get('/health')->assertRedirect('/login');
    }

    public function test_admin_associazione_non_puo_accedere(): void
    {
        $associazione = Associazione::factory()->create();
        $admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $associazione->id,
        ]);
        $admin->assignRole('admin_associazione');

        $this->actingAs($admin)->get('/health')->assertForbidden();
    }

    public function test_super_admin_vede_la_pagina_health(): void
    {
        $superAdmin = Utente::factory()->superAdmin()->create();
        $superAdmin->assignRole('super_admin');

        $this->actingAs($superAdmin)->get('/health')->assertOk();
    }

    public function test_health_json_senza_token_configurato_non_esiste(): void
    {
        foreach ([null, ''] as $vuoto) {
            config(['health.secret_token' => $vuoto]);

            $this->get('/health/json')->assertNotFound();
            $this->get('/health/json', ['X-Secret-Token' => ''])->assertNotFound();
        }
    }

    public function test_health_json_vuole_il_token_giusto(): void
    {
        config(['health.secret_token' => 'token-di-prova']);

        $this->get('/health/json')->assertForbidden();
        $this->get('/health/json', ['X-Secret-Token' => 'token-di-prov'])->assertForbidden();
        $this->get('/health/json?secret_token=token-di-prova')->assertForbidden();
        $this->actingAs(Utente::factory()->superAdmin()->create())->get('/health/json')->assertForbidden();
        $this->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertOk();
    }

    public function test_health_json_non_apre_sessioni_e_ha_gli_header_di_sicurezza(): void
    {
        config(['health.secret_token' => 'token-di-prova']);

        $risposta = $this->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertOk();

        $this->assertSame([], $risposta->headers->getCookies());
        $risposta->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Content-Type', 'application/json');
        $this->assertNotContains('web', Route::getRoutes()->getByName('health.json')?->gatherMiddleware() ?? ['web']);
    }

    public function test_health_json_conta_anche_i_token_sbagliati(): void
    {
        config(['health.secret_token' => 'token-di-prova']);
        foreach (range(1, 30) as $_) {
            $this->get('/health/json', ['X-Secret-Token' => 'sbagliato'])->assertForbidden();
        }

        $this->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertOk();
    }

    public function test_health_json_prima_dell_installazione(): void
    {
        config(['health.secret_token' => 'token-di-prova', 'installer.enabled' => true, 'installer.enforce_in_tests' => true, 'installer.lock_file' => sys_get_temp_dir().'/non-esiste-'.uniqid()]);

        $this->get('/health/json', ['X-Secret-Token' => 'token-di-prova'])->assertStatus(503)->assertJsonPath('code', 'not_installed');
    }

    public function test_un_token_sbagliato_finisce_nel_log_di_sicurezza(): void
    {
        config(['health.secret_token' => 'token-di-prova', 'sicurezza.log' => ['attivo' => true, 'canale' => 'file']]);
        Log::shouldReceive('channel')->once()->with('sicurezza')->andReturnSelf();
        Log::shouldReceive('warning')->once()->with('evento=api_auth_fallita guard=api motivo=health_invalid ip=127.0.0.1');

        $this->get('/health/json', ['X-Secret-Token' => 'sbagliato'])->assertForbidden();
    }
}
