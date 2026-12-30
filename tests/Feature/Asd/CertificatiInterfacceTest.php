<?php

namespace Tests\Feature\Asd;

use App\Http\Controllers\Membri\PresenzeSedeController;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Sede;
use App\Models\Utente;
use App\Support\E2e\RotteMobileDati;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Issue #83, fase 1 — dove gli avvisi sul certificato medico arrivano a chi
 * li legge: gli scanner e i kiosk mostrano il campo avvisi della risposta
 * (esito in giallo), la guida dell'API v1 documenta rifiuto e avvisi, le
 * fixture E2E accendono la modalità perché le sue pagine non siano 404.
 */
class CertificatiInterfacceTest extends TestCase
{
    use RefreshDatabase;

    private const LEGGE_AVVISI = "var avviso = (data.avvisi || []).join(' ');";

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    public function test_scanner_delle_tessere_mostra_gli_avvisi_in_giallo(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('tessere.checkin'))
            ->assertOk()
            ->assertSee(self::LEGGE_AVVISI, false)
            ->assertSee("showOverlay(avviso ? 'result-dup' : 'result-ok'", false)
            ->assertSee("(data.message || 'Già registrato.') + (data.avvisi ? ' ' + data.avvisi.join(' ') : '')", false);
    }

    public function test_pagina_di_check_in_con_api_key_mostra_gli_avvisi(): void
    {
        $this->get(route('eventi.checkin'))
            ->assertOk()
            ->assertSee(self::LEGGE_AVVISI, false)
            ->assertSee("showResult(attenzione ? 'dup' : 'ok', nome, (esito || 'Check-in OK.') + (avviso ? ' ' + avviso : ''));", false)
            ->assertSee("(esito || 'Già registrato.') + (avviso ? ' ' + avviso : '')", false);
    }

    public function test_kiosk_degli_eventi_mostra_gli_avvisi(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('checkin-kiosk.show', $evento))
            ->assertOk()
            ->assertSee(self::LEGGE_AVVISI, false)
            ->assertSee("'Check-in registrato. ' + avviso", false)
            ->assertSee("'Già registrato per questo evento.' + (avviso ? ' ' + avviso : '')", false);
    }

    public function test_kiosk_delle_presenze_in_sede_mostra_gli_avvisi(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Palestra']);

        $this->actingAs($this->admin)
            ->withSession(['associazione_id' => $this->associazione->id, PresenzeSedeController::SESSIONE_SEDE => $sede->id])
            ->get(route('presenze-sede.kiosk'))
            ->assertOk()
            ->assertSee(self::LEGGE_AVVISI, false)
            ->assertSee("'Ingresso registrato. ' + avviso", false)
            ->assertSee("'Ingresso già registrato da pochi minuti.' + (avviso ? ' ' + avviso : '')", false);
    }

    public function test_la_guida_dell_api_documenta_rifiuto_e_avvisi_del_certificato(): void
    {
        $html = (string) $this->actingAs($this->admin)->get('/api-docs')->assertOk()->getContent();

        // Tabella dei codici di errore
        $this->assertMatchesRegularExpression('#<td>400</td><td>[^<]*(<code>[a-z_]+</code>, )*<code>certificato_non_valido</code>, <code>checkin_non_consentito</code>#', $html);
        // Check-in evento: rifiuto, avvisi e permesso soci:read
        $this->assertStringContainsString('Con la modalità ASD attiva il certificato medico scaduto o mancante può rifiutare il check-in', $html);
        $this->assertStringContainsString("l'elenco <code>avvisi</code>: motivo e avvisi", $html);
        $this->assertStringContainsString('arrivano solo a una chiave con il permesso <code>soci:read</code>, le altre ricevono <code>checkin_non_consentito</code>', $html);
    }

    public function test_le_fixture_e2e_accendono_la_modalita_asd(): void
    {
        config(['app.e2e_fixtures' => true]);
        $tenant = Associazione::factory()->create(['slug' => 'e2e', 'frontend_pubblico_attivo' => true]);
        Utente::factory()->adminAssociazione()->create(['associazione_id' => $tenant->id]);
        Account::factory()->create(['associazione_id' => $tenant->id, 'email' => RotteMobileDati::ACCOUNT_EMAIL]);
        $this->assertFalse($tenant->asd()->attiva);

        $this->assertSame(0, Artisan::call('e2e:fixture', ['azione' => 'rotte-mobile']));

        $this->assertTrue($tenant->fresh()->asd()->attiva);
    }
}
