<?php

namespace Tests\Feature\Membri;

use App\Http\Controllers\Membri\PresenzeSedeController;
use App\Models\Associazione;
use App\Models\PresenzaSede;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Membri\RegistroPresenzeService;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Issue #49 — registro presenze in sede: kiosk (tessera, nome, ospite),
 * finestra anti-duplicati, sedi, permessi e riepilogo.
 */
class PresenzeSedeTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Sede $padova;

    private Sede $vicenza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $this->vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
    }

    private function socioConTessera(array $attributiTessera = [], array $attributiSocio = []): array
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            ...$attributiSocio,
        ]);
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            ...$attributiTessera,
        ]);

        return [$socio, $tessera];
    }

    private function nelKiosk(?Sede $sede = null, ?Utente $utente = null): self
    {
        return $this->actingAs($utente ?? $this->admin)->withSession([
            'associazione_id' => $this->associazione->id,
            PresenzeSedeController::SESSIONE_SEDE => ($sede ?? $this->padova)->id,
        ]);
    }

    public function test_il_kiosk_chiede_la_sede_quando_ce_ne_sono_piu_di_una(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('presenze-sede.kiosk'))
            ->assertOk()
            ->assertSee('In quale sede si trova questo kiosk?')
            ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=(self)');

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('presenze-sede.sede'), ['sede_id' => $this->vicenza->id])
            ->assertRedirect(route('presenze-sede.kiosk'))
            ->assertSessionHas(PresenzeSedeController::SESSIONE_SEDE, $this->vicenza->id);

        $this->nelKiosk($this->vicenza)->get(route('presenze-sede.kiosk'))
            ->assertOk()->assertSee('Vicenza')->assertSee('Cerca per nome')->assertSee('Ospite');
    }

    public function test_senza_sede_scelta_il_kiosk_non_registra(): void
    {
        [, $tessera] = $this->socioConTessera();

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id])
            ->assertStatus(409)->assertJson(['code' => 'sede_mancante']);
    }

    public function test_ingresso_con_la_tessera(): void
    {
        [$socio, $tessera] = $this->socioConTessera();

        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id])
            ->assertOk()
            ->assertJson(['success' => true, 'duplicata' => false, 'oggi' => 1, 'socio' => ['cognome' => $socio->cognome]]);

        $this->assertDatabaseHas('presenze_sede', [
            'socio_id' => $socio->id,
            'sede_id' => $this->padova->id,
            'metodo' => 'tessera',
            'registrata_da' => $this->admin->id,
            'associazione_id' => $this->associazione->id,
        ]);

        // Anche con il numero di tessera digitato
        [$altro, $altraTessera] = $this->socioConTessera();
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'numero_tessera' => $altraTessera->numero_tessera])
            ->assertOk()->assertJson(['success' => true, 'oggi' => 2]);
        $this->assertDatabaseHas('presenze_sede', ['socio_id' => $altro->id]);
    }

    public function test_tessera_scaduta_o_socio_non_attivo_vengono_rifiutati(): void
    {
        [, $scaduta] = $this->socioConTessera([
            'anno_validita' => OraItaliana::oggi()->year - 1,
            'data_scadenza' => now()->subYear()->endOfYear()->toDateString(),
            'stato' => Tessera::STATO_SCADUTA,
        ]);
        [, $tesseraSospeso] = $this->socioConTessera([], ['stato' => Socio::STATO_SOSPESO]);

        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $scaduta->id])
            ->assertStatus(400)->assertJson(['success' => false, 'code' => 'tessera_non_valida']);
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tesseraSospeso->id])
            ->assertStatus(400)->assertJson(['success' => false, 'code' => 'socio_not_active']);
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'numero_tessera' => 'inesistente'])
            ->assertStatus(404)->assertJson(['code' => 'socio_not_found']);

        $this->assertDatabaseCount('presenze_sede', 0);
    }

    public function test_ingresso_cercando_il_socio_per_nome(): void
    {
        [$socio] = $this->socioConTessera([], ['cognome' => 'Zanardelli', 'nome' => 'Ottavia']);

        $risultati = $this->nelKiosk()->getJson(route('presenze-sede.cerca', ['q' => 'zanar']))
            ->assertOk()->json('risultati');
        $this->assertCount(1, $risultati);
        $this->assertSame($socio->id, $risultati[0]['id']);
        $this->assertSame([], $this->nelKiosk()->getJson(route('presenze-sede.cerca', ['q' => 'za']))->json('risultati'));

        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'nome', 'socio_id' => $socio->id])
            ->assertOk()->assertJson(['success' => true, 'duplicata' => false]);
        $this->assertDatabaseHas('presenze_sede', ['socio_id' => $socio->id, 'metodo' => 'nome']);

        // socio_id di un'altra associazione: non trovato
        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'nome', 'socio_id' => $estraneo->id])
            ->assertStatus(404)->assertJson(['code' => 'socio_not_found']);
    }

    public function test_ingresso_di_un_ospite(): void
    {
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'ospite', 'nome_ospite' => 'Mario  Rossi', 'motivo' => 'Riunione'])
            ->assertOk()->assertJson(['success' => true, 'duplicata' => false, 'nome' => 'Mario Rossi']);

        $this->assertDatabaseHas('presenze_sede', [
            'metodo' => 'ospite', 'nome_ospite' => 'Mario Rossi', 'motivo' => 'Riunione', 'socio_id' => null,
        ]);

        // Stesso nome normalizzato entro la finestra: nessuna riga in più
        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'ospite', 'nome_ospite' => ' mario rossi '])
            ->assertOk()->assertJson(['duplicata' => true]);
        $this->assertDatabaseCount('presenze_sede', 1);

        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'ospite'])
            ->assertStatus(422);
    }

    public function test_secondo_passaggio_entro_la_finestra_non_aggiunge_righe(): void
    {
        [$socio, $tessera] = $this->socioConTessera();
        $dati = ['metodo' => 'tessera', 'tessera_id' => $tessera->id];

        $this->nelKiosk()->postJson(route('presenze-sede.store'), $dati)->assertJson(['duplicata' => false]);
        $this->travel(2)->minutes();
        $this->nelKiosk()->postJson(route('presenze-sede.store'), $dati)->assertJson(['duplicata' => true]);
        $this->assertSame(1, PresenzaSede::query()->where('socio_id', $socio->id)->count());

        $this->travel(PresenzaSede::FINESTRA_DUPLICATI_MINUTI + 1)->minutes();
        $this->nelKiosk()->postJson(route('presenze-sede.store'), $dati)->assertJson(['duplicata' => false]);
        $this->assertSame(2, PresenzaSede::query()->where('socio_id', $socio->id)->count());
    }

    public function test_conteggi_separati_per_sede(): void
    {
        [$socio, $tessera] = $this->socioConTessera();
        $dati = ['metodo' => 'tessera', 'tessera_id' => $tessera->id];

        $this->nelKiosk($this->padova)->postJson(route('presenze-sede.store'), $dati)->assertJson(['oggi' => 1]);
        // Nella sede di Vicenza lo stesso socio entra comunque (sede diversa)
        $this->nelKiosk($this->vicenza)->postJson(route('presenze-sede.store'), $dati)
            ->assertJson(['duplicata' => false, 'oggi' => 1]);

        $this->assertSame(1, PresenzaSede::query()->where('sede_id', $this->padova->id)->count());
        $this->assertSame(1, PresenzaSede::query()->where('sede_id', $this->vicenza->id)->count());
        $this->assertSame(2, PresenzaSede::query()->where('socio_id', $socio->id)->count());
    }

    public function test_ruolo_senza_permesso_riceve_403(): void
    {
        [, $tessera] = $this->socioConTessera();
        $tesoriere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $tesoriere->syncRoles(['tesoriere']);

        $this->nelKiosk(null, $tesoriere)->get(route('presenze-sede.kiosk'))->assertForbidden();
        $this->nelKiosk(null, $tesoriere)->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id])->assertForbidden();
        $this->nelKiosk(null, $tesoriere)->get(route('presenze-sede.index'))->assertForbidden();
        $this->nelKiosk(null, $tesoriere)->getJson(route('presenze-sede.cerca', ['q' => 'abc']))->assertForbidden();

        // Il volontario usa il kiosk ma non vede il riepilogo
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);
        $this->nelKiosk(null, $volontario)->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id])->assertOk();
        $this->nelKiosk(null, $volontario)->get(route('presenze-sede.index'))->assertForbidden();
    }

    public function test_operatore_limitato_vede_solo_la_sua_sede(): void
    {
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->assegnaSedi([$this->padova->id]);

        // Una sola sede nel perimetro: il kiosk la usa senza chiedere
        $this->actingAs($responsabile)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('presenze-sede.kiosk'))
            ->assertOk()->assertDontSee('In quale sede si trova questo kiosk?')->assertSee('Padova');

        // Non può scegliere una sede fuori dal perimetro
        $this->actingAs($responsabile)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('presenze-sede.sede'), ['sede_id' => $this->vicenza->id])
            ->assertSessionHasErrors('sede_id');
    }

    public function test_il_riepilogo_ha_totali_corretti(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-10 09:30:00'));
        [$a, $tesseraA] = $this->socioConTessera([], ['cognome' => 'Alfa']);
        [$b, $tesseraB] = $this->socioConTessera([], ['cognome' => 'Beta']);
        $registro = app(RegistroPresenzeService::class);

        $registro->registraSocio($a, $this->padova, 'tessera');
        $registro->registraSocio($b, $this->padova, 'tessera');
        $registro->registraOspite($this->associazione->id, 'Ospite Uno', null, $this->padova);
        Carbon::setTestNow(Carbon::parse('2026-11-11 18:10:00'));
        $registro->registraSocio($a, $this->padova, 'nome');
        $registro->registraSocio($a, $this->vicenza, 'tessera');

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $riepilogo = $registro->riepilogo(null, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));

        $this->assertSame(5, $riepilogo['totale']);
        $this->assertSame(4, $riepilogo['soci']);
        $this->assertSame(1, $riepilogo['ospiti']);
        $this->assertSame(2, $riepilogo['oggi']); // oggi è l'11/11
        $this->assertSame(3, $riepilogo['per_giorno']['2026-11-10']);
        $this->assertSame(2, $riepilogo['per_giorno']['2026-11-11']);
        $this->assertSame(0, $riepilogo['per_giorno']['2026-11-12']);
        // Le ore sono italiane, una avanti su quelle UTC
        $this->assertSame(3, $riepilogo['per_fascia'][10]);
        $this->assertSame(2, $riepilogo['per_fascia'][19]);
        $this->assertSame($a->id, $riepilogo['top_soci'][0]['socio_id']);
        $this->assertSame(3, $riepilogo['top_soci'][0]['presenze']);

        $soloPadova = $registro->riepilogo($this->padova, Carbon::parse('2026-11-01'), Carbon::parse('2026-11-30'));
        $this->assertSame(4, $soloPadova['totale']);

        $this->get(route('presenze-sede.index', ['da' => '2026-11-01', 'a' => '2026-11-30']))
            ->assertOk()->assertSee('Presenze in sede')->assertSee('Ospite Uno');

        Carbon::setTestNow();
    }

    public function test_eliminazione_di_un_ingresso(): void
    {
        [$socio] = $this->socioConTessera();
        $esito = app(RegistroPresenzeService::class)->registraSocio($socio, $this->padova, 'nome');

        $this->nelKiosk()->deleteJson(route('presenze-sede.destroy', $esito['presenza']))->assertOk();
        $this->assertDatabaseCount('presenze_sede', 0);
    }

    public function test_la_ricerca_del_kiosk_propone_solo_soci_attivi(): void
    {
        [$attivo] = $this->socioConTessera([], ['cognome' => 'Quarantotti', 'nome' => 'Anna']);
        $this->socioConTessera([], ['cognome' => 'Quarantotti', 'nome' => 'Bruno', 'stato' => 'Radiato']);
        $this->socioConTessera([], ['cognome' => 'Quarantotti', 'nome' => 'Carla', 'stato' => 'Deceduto']);

        $risultati = $this->nelKiosk()->getJson(route('presenze-sede.cerca', ['q' => 'quarant']))
            ->assertOk()->json('risultati');

        $this->assertSame([$attivo->id], array_column($risultati, 'id'));
    }

    public function test_il_volontario_cerca_per_nome_ma_non_per_email_o_telefono(): void
    {
        [$socio] = $this->socioConTessera([], [
            'cognome' => 'Pellizzari', 'nome' => 'Dora', 'email' => 'dora.segreta@example.org', 'telefono' => '3471234567',
        ]);
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);

        $cerca = fn (Utente $utente, string $q) => $this->nelKiosk(null, $utente)
            ->getJson(route('presenze-sede.cerca', ['q' => $q]))->assertOk()->json('risultati');

        $this->assertSame([$socio->id], array_column($cerca($volontario, 'pelliz'), 'id'));
        $this->assertSame([], $cerca($volontario, 'dora.segreta@example.org'));
        $this->assertSame([], $cerca($volontario, '3471234567'));

        // Chi vede l'anagrafica cerca anche per contatto
        $this->assertSame([$socio->id], array_column($cerca($this->admin, 'dora.segreta'), 'id'));
    }

    public function test_super_admin_senza_associazione_scelta_non_registra(): void
    {
        [, $tessera] = $this->socioConTessera();
        $superAdmin = Utente::factory()->superAdmin()->create();

        // Il middleware tenant blocca la vista globale prima del controller:
        // niente ospite senza associazione né sede di un altro tenant
        foreach ([['metodo' => 'ospite', 'nome_ospite' => 'Mario Rossi'], ['metodo' => 'tessera', 'tessera_id' => $tessera->id]] as $dati) {
            $this->actingAs($superAdmin)
                ->withSession([PresenzeSedeController::SESSIONE_SEDE => $this->padova->id])
                ->postJson(route('presenze-sede.store'), $dati)
                ->assertForbidden()
                ->assertJson(['success' => false, 'code' => 'TENANT_NOT_SELECTED']);
        }
        $this->assertSame(0, PresenzaSede::withoutGlobalScopes()->count());

        // Con l'associazione scelta registra normalmente
        $this->actingAs($superAdmin)
            ->withSession(['associazione_id' => $this->associazione->id, PresenzeSedeController::SESSIONE_SEDE => $this->padova->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'ospite', 'nome_ospite' => 'Mario Rossi'])
            ->assertOk();
        $this->assertDatabaseHas('presenze_sede', ['associazione_id' => $this->associazione->id, 'sede_id' => $this->padova->id]);
    }

    public function test_lock_occupato_risponde_json_e_non_500(): void
    {
        $this->mock(RegistroPresenzeService::class, function ($mock): void {
            $mock->shouldReceive('registraOspite')->andThrow(new LockTimeoutException);
        });

        $this->nelKiosk()->postJson(route('presenze-sede.store'), ['metodo' => 'ospite', 'nome_ospite' => 'Mario Rossi'])
            ->assertStatus(409)
            ->assertJson(['success' => false, 'code' => 'occupato']);
    }

    public function test_gli_ultimi_ingressi_rispettano_il_periodo_scelto(): void
    {
        $registro = app(RegistroPresenzeService::class);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        Carbon::setTestNow(Carbon::parse('2026-10-05 10:00:00'));
        $registro->registraOspite($this->associazione->id, 'Ospite Di Ottobre', null, $this->padova);
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00'));
        $registro->registraOspite($this->associazione->id, 'Ospite Di Novembre', null, $this->padova);

        $this->get(route('presenze-sede.index', ['da' => '2026-11-01', 'a' => '2026-11-30']))
            ->assertOk()->assertSee('Ospite Di Novembre')->assertDontSee('Ospite Di Ottobre');

        Carbon::setTestNow();
    }
}
