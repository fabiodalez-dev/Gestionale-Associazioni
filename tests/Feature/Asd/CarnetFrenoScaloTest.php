<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\EsitoScalo;
use Database\Seeders\RolesSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\LockVisibili;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — freno nel database contro il doppio scalo di un carnet:
 * chiave_scalo unica per socio e lezione (o presenza), liberata dallo
 * storno; una violazione diventa l'esito "già scalato", senza errore e
 * senza toccare il saldo.
 */
class CarnetFrenoScaloTest extends TestCase
{
    use LockVisibili;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private Evento $lezione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 17:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
        ]);
        $corso = Corso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Nuoto adulti',
            'stato' => Corso::STATO_ATTIVO,
        ]);
        $this->lezione = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $corso->id,
            'data_evento' => '2026-11-10 18:00:00',
            'solo_soci' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function carnet(string $scadenza = '2027-01-29'): Carnet
    {
        return Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'nome' => '10 ingressi',
            'ingressi_totali' => 10,
            'ingressi_residui' => 10,
            'data_acquisto' => '2026-11-01',
            'data_scadenza' => $scadenza,
        ]);
    }

    private function chiave(): string
    {
        return CarnetService::chiaveScalo($this->socio->id, 'e', $this->lezione->id);
    }

    public function test_lo_scalo_porta_la_chiave_e_il_database_rifiuta_un_doppione(): void
    {
        $carnet = $this->carnet();
        $esito = app(CarnetService::class)->scalaPerLezione($this->socio, $this->lezione);
        $this->assertSame(EsitoScalo::SCALATO, $esito->esito);

        $scalo = CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->firstOrFail();
        $this->assertSame($this->chiave(), $scalo->chiave_scalo);

        $this->expectException(UniqueConstraintViolationException::class);
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $carnet->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
            'evento_id' => $this->lezione->id,
            'chiave_scalo' => $this->chiave(),
        ]);
    }

    public function test_lo_storno_libera_la_chiave_e_la_lezione_si_scala_di_nuovo(): void
    {
        $carnet = $this->carnet();
        $servizio = app(CarnetService::class);
        $servizio->scalaPerLezione($this->socio, $this->lezione);
        $scalo = CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->firstOrFail();

        $storno = $servizio->storna($scalo);
        $this->assertNull($storno->chiave_scalo);
        $this->assertNull($scalo->fresh()->chiave_scalo);

        $this->assertSame(EsitoScalo::SCALATO, $servizio->scalaPerLezione($this->socio, $this->lezione)->esito);
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('chiave_scalo', $this->chiave())->count());
    }

    public function test_una_violazione_della_chiave_diventa_gia_scalato_senza_toccare_il_saldo(): void
    {
        // Uno scalo che il controllo sotto lock non vede (qui: senza
        // evento_id) ma con la chiave della lezione: solo il database lo ferma
        $altro = $this->carnet('2027-06-30');
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $altro->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
            'chiave_scalo' => $this->chiave(),
        ]);
        $scelto = $this->carnet();

        $esito = app(CarnetService::class)->scalaPerLezione($this->socio, $this->lezione);

        $this->assertSame(EsitoScalo::GIA_SCALATO, $esito->esito);
        $this->assertSame($altro->id, $esito->carnet?->id);
        $this->assertSame(10, $scelto->fresh()->ingressi_residui);
        $this->assertSame(0, CarnetMovimento::query()->withoutGlobalScopes()->where('carnet_id', $scelto->id)->count());
    }

    public function test_dopo_una_violazione_lo_scalo_esistente_si_rilegge_sotto_lock(): void
    {
        $altro = $this->carnet('2027-06-30');
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $altro->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
            'chiave_scalo' => $this->chiave(),
        ]);
        $this->carnet();
        $this->mostraLock();

        $esito = null;
        $query = $this->queryDi(function () use (&$esito): void {
            $esito = app(CarnetService::class)->scalaPerLezione($this->socio, $this->lezione);
        });

        $this->assertSame(EsitoScalo::GIA_SCALATO, $esito?->esito);
        // La rilettura dopo la violazione è una lettura con lock: dentro una
        // transazione più vecchia vede la riga appena confermata
        $rilettura = array_filter($query, fn (string $q) => str_starts_with($q, 'select') && str_contains($q, '"chiave_scalo" = ?'));
        $this->assertNotEmpty($rilettura);
        $this->assertTrue(collect($rilettura)->every(fn (string $q) => str_contains($q, 'for update')));
    }

    public function test_dal_check_in_con_la_tessera_la_violazione_non_rompe_la_registrazione(): void
    {
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $altro = $this->carnet('2027-06-30');
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $altro->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
            'chiave_scalo' => $this->chiave(),
        ]);
        $scelto = $this->carnet();

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => $this->lezione->id, 'numero_tessera' => $tessera->numero_tessera])
            ->assertOk();

        $this->assertSame(10, $scelto->fresh()->ingressi_residui);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->count());
    }
}
