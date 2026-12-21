<?php

namespace Tests\Feature\PresenzeSede;

use App\Models\Associazione;
use App\Models\PresenzaSede;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Membri\RegistroPresenzeService;
use App\Services\PresenzeSede\AnonimizzaPresenzeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Issue #52 — anonimizzazione del registro presenze in sede: dopo 365
 * giorni, alla cancellazione e alla cessazione del socio; le statistiche
 * aggregate non cambiano.
 */
class AnonimizzaPresenzeTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Sede $sede;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(?Associazione $associazione = null): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    private function presenza(array $attributi): PresenzaSede
    {
        return PresenzaSede::withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'sede_id' => $this->sede->id,
            'metodo' => PresenzaSede::METODO_TESSERA,
            'entrata_at' => now(),
            ...$attributi,
        ]);
    }

    public function test_anonimizza_solo_le_presenze_oltre_i_365_giorni(): void
    {
        $socio = $this->socio();
        $vecchia = $this->presenza(['socio_id' => $socio->id, 'entrata_at' => now()->subDays(366)]);
        $recente = $this->presenza(['socio_id' => $socio->id, 'entrata_at' => now()->subDays(364)]);
        $ospite = $this->presenza([
            'metodo' => PresenzaSede::METODO_OSPITE, 'nome_ospite' => 'Ada Ospite', 'motivo' => 'Visita',
            'entrata_at' => now()->subDays(400),
        ]);

        $this->artisan('presenze:anonimizza')->expectsOutput('Presenze anonimizzate: 2')->assertSuccessful();

        $vecchia->refresh();
        $this->assertNull($vecchia->socio_id);
        $this->assertNotNull($vecchia->anonimizzata_at);
        $this->assertSame($this->sede->id, $vecchia->sede_id);
        $this->assertSame(PresenzaSede::METODO_TESSERA, $vecchia->metodo);

        $ospite->refresh();
        $this->assertNull($ospite->nome_ospite);
        $this->assertNull($ospite->motivo);
        $this->assertSame(PresenzaSede::METODO_OSPITE, $ospite->metodo);

        $recente->refresh();
        $this->assertSame($socio->id, $recente->socio_id);
        $this->assertNull($recente->anonimizzata_at);
    }

    public function test_e_idempotente(): void
    {
        $this->presenza(['socio_id' => $this->socio()->id, 'entrata_at' => now()->subDays(500)]);
        $servizio = app(AnonimizzaPresenzeService::class);

        $this->assertSame(1, $servizio->anonimizzaScadute());
        $prima = PresenzaSede::withoutGlobalScopes()->firstOrFail()->anonimizzata_at;

        $this->travel(1)->days();
        $this->assertSame(0, $servizio->anonimizzaScadute());
        $this->assertEquals($prima, PresenzaSede::withoutGlobalScopes()->firstOrFail()->anonimizzata_at);
    }

    public function test_vale_per_tutte_le_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $this->presenza(['socio_id' => $this->socio()->id, 'entrata_at' => now()->subDays(370)]);
        PresenzaSede::withoutGlobalScopes()->create([
            'associazione_id' => $altra->id,
            'socio_id' => $this->socio($altra)->id,
            'metodo' => PresenzaSede::METODO_NOME,
            'entrata_at' => now()->subDays(370),
        ]);

        $this->artisan('presenze:anonimizza')->assertSuccessful();

        $this->assertSame(0, PresenzaSede::withoutGlobalScopes()->whereNotNull('socio_id')->count());
        $this->assertSame(2, PresenzaSede::withoutGlobalScopes()->whereNotNull('anonimizzata_at')->count());
    }

    public function test_le_statistiche_aggregate_non_cambiano(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
        $a = $this->socio();
        $b = $this->socio();
        foreach (['2025-10-03 09:15', '2025-10-03 18:40', '2025-10-04 09:05'] as $quando) {
            $this->presenza(['socio_id' => $a->id, 'entrata_at' => Carbon::parse($quando)]);
        }
        $this->presenza(['socio_id' => $b->id, 'entrata_at' => Carbon::parse('2025-10-04 18:10')]);
        $this->presenza(['metodo' => PresenzaSede::METODO_OSPITE, 'nome_ospite' => 'Ospite', 'entrata_at' => Carbon::parse('2025-10-04 18:20')]);

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin);
        $registro = app(RegistroPresenzeService::class);
        $da = Carbon::parse('2025-10-01');
        $a2 = Carbon::parse('2025-10-31');
        $prima = $registro->riepilogo($this->sede, $da, $a2);

        $this->assertSame(5, app(AnonimizzaPresenzeService::class)->anonimizzaScadute());
        $dopo = $registro->riepilogo($this->sede, $da, $a2);

        foreach (['totale', 'soci', 'ospiti', 'per_giorno', 'per_fascia'] as $chiave) {
            $this->assertSame($prima[$chiave], $dopo[$chiave], "Statistica {$chiave} cambiata");
        }
        $this->assertSame(4, $dopo['soci']);
        $this->assertSame(1, $dopo['ospiti']);
        // I soci più presenti non sono più attribuibili
        $this->assertNotEmpty($prima['top_soci']);
        $this->assertSame([], $dopo['top_soci']);
    }

    public function test_anonimizzazione_immediata_alla_cancellazione_del_socio(): void
    {
        $socio = $this->socio();
        $altro = $this->socio();
        $sua = $this->presenza(['socio_id' => $socio->id]);
        $altrui = $this->presenza(['socio_id' => $altro->id]);

        $socio->delete(); // nel cestino (soft delete)

        $this->assertNull($sua->fresh()->socio_id);
        $this->assertNotNull($sua->fresh()->anonimizzata_at);
        $this->assertSame($altro->id, $altrui->fresh()->socio_id);
    }

    public function test_anonimizzazione_alla_radiazione_e_non_per_altri_cambi(): void
    {
        $socio = $this->socio();
        $presenza = $this->presenza(['socio_id' => $socio->id]);

        $socio->update(['telefono' => '0499999999']);
        $socio->update(['stato' => Socio::STATO_SOSPESO]);
        $this->assertSame($socio->id, $presenza->fresh()->socio_id);

        $socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->assertNull($presenza->fresh()->socio_id);
    }

    public function test_dentro_una_transazione_annullata_non_anonimizza(): void
    {
        $socio = $this->socio();
        $presenza = $this->presenza(['socio_id' => $socio->id]);

        try {
            DB::transaction(function () use ($socio): void {
                $socio->update(['stato' => Socio::STATO_RADIATO]);
                throw new \RuntimeException('annullata');
            });
        } catch (\RuntimeException) {
            // atteso
        }

        $this->assertSame($socio->id, $presenza->fresh()->socio_id);
        $this->assertNull($presenza->fresh()->anonimizzata_at);
    }

    public function test_cestino_svuota_con_presenze_del_socio(): void
    {
        $socio = $this->socio();
        $presenza = $this->presenza(['socio_id' => $socio->id, 'entrata_at' => now()->subDays(200)]);
        $socio->delete();
        Socio::withTrashed()->withoutGlobalScopes()->whereKey($socio->id)->update(['deleted_at' => now()->subDays(120)]);

        $this->artisan('cestino:svuota', ['--giorni' => 90])->assertSuccessful();

        $this->assertNull(Socio::withTrashed()->withoutGlobalScopes()->find($socio->id));
        $this->assertNotNull($presenza->fresh());
        $this->assertNull($presenza->fresh()->socio_id);
    }
}
