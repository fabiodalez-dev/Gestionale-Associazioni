<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Issue #50 — check-in con ricerca del socio per nome: endpoint di ricerca
 * (check-in eventi e appello), socio_id al posto del codice, perimetro di sede.
 */
class RicercaSociCheckinTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $assoc;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assoc = Associazione::factory()->create();
        $this->admin = $this->creaAdmin($this->assoc);
    }

    private function socio(array $attributi = [], bool $conTessera = true): Socio
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->assoc->id,
            'stato' => Socio::STATO_ATTIVO,
            ...$attributi,
        ]);
        if ($conTessera) {
            Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->assoc->id]);
        }

        return $socio;
    }

    private function comeAdmin(?Utente $utente = null): self
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->assoc->id]);
    }

    /** @return list<array<string, mixed>> */
    private function cerca(string $q, ?Utente $utente = null): array
    {
        return $this->comeAdmin($utente)
            ->getJson(route('tessere.checkin.cerca', ['q' => $q]))
            ->assertOk()
            ->json('risultati');
    }

    public function test_sotto_i_tre_caratteri_nessun_risultato(): void
    {
        $this->socio(['cognome' => 'Bo']);

        $this->assertSame([], $this->cerca('Bo'));
        $this->assertSame([], $this->cerca('  b '));
    }

    public function test_trova_per_cognome_telefono_email_e_tessera_con_contatto_mascherato(): void
    {
        $socio = $this->socio([
            'cognome' => 'Quaglierini', 'nome' => 'Sesto',
            'email' => 'sesto.q@esempio.it', 'telefono' => '+39 333 9876543',
        ]);
        $this->socio(['cognome' => 'Altri', 'email' => 'altro@esempio.it', 'telefono' => '0491111111']);
        $tessera = Tessera::query()->where('socio_id', $socio->id)->firstOrFail();

        foreach (['quaglier', '9876543', 'sesto.q@', $tessera->numero_tessera, 'Sesto Quagl'] as $q) {
            $risultati = $this->cerca($q);
            $this->assertCount(1, $risultati, "Ricerca \"{$q}\"");
            $this->assertSame($socio->id, $risultati[0]['id']);
        }

        $risultato = $this->cerca('quaglier')[0];
        $this->assertSame('s•••@esempio.it', $risultato['contatto']);
        $this->assertStringNotContainsString('sesto.q', json_encode($risultato));
        $this->assertArrayNotHasKey('telefono', $risultato);
    }

    public function test_al_massimo_dieci_risultati(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->socio(['cognome' => 'Ferraresi'], false);
        }

        $this->assertCount(10, $this->cerca('ferrar'));
    }

    public function test_ricerca_negata_senza_permesso(): void
    {
        $this->seed(RolesSeeder::class);
        $senzaPermessi = Utente::factory()->operatore()->create(['associazione_id' => $this->assoc->id]);
        $senzaPermessi->syncRoles(['volontario']);

        $this->comeAdmin($senzaPermessi)
            ->getJson(route('tessere.checkin.cerca', ['q' => 'abc']))
            ->assertForbidden();
    }

    public function test_checkin_evento_con_socio_id_con_le_stesse_verifiche_della_scansione(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->assoc->id]);
        $socio = $this->socio();

        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $socio->id])
            ->assertOk()->assertJson(['success' => true, 'already_checked_in' => false]);
        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $socio->id])
            ->assertOk()->assertJson(['success' => true, 'already_checked_in' => true]);

        $sospeso = $this->socio(['stato' => Socio::STATO_SOSPESO]);
        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $sospeso->id])
            ->assertStatus(400)->assertJson(['code' => 'socio_not_active']);

        $scaduto = $this->socio([], false);
        Tessera::factory()->create([
            'socio_id' => $scaduto->id, 'associazione_id' => $this->assoc->id,
            'anno_validita' => OraItaliana::oggi()->year - 1, 'data_scadenza' => now()->subYear()->endOfYear()->toDateString(),
            'stato' => Tessera::STATO_SCADUTA,
        ]);
        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $scaduto->id])
            ->assertStatus(400)->assertJson(['code' => 'tessera_non_valida']);

        // Socio di un'altra associazione
        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $estraneo->id])
            ->assertStatus(404)->assertJson(['code' => 'socio_not_found']);

        $this->comeAdmin()->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id])
            ->assertStatus(422);
    }

    public function test_perimetro_di_sede_nella_ricerca_e_nel_checkin(): void
    {
        $this->seed(RolesSeeder::class);
        $padova = Sede::create(['associazione_id' => $this->assoc->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->assoc->id, 'nome' => 'Vicenza']);
        $socioA = $this->socio(['cognome' => 'Zorzetto', 'sede_id' => $padova->id]);
        $socioB = $this->socio(['cognome' => 'Zorzi', 'sede_id' => $vicenza->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->assoc->id, 'sede_id' => $padova->id]);

        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->assoc->id]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->assegnaSedi([$padova->id]);

        $trovati = array_column($this->cerca('zorz', $responsabile), 'id');
        $this->assertSame([$socioA->id], $trovati);
        $this->assertCount(2, $this->cerca('zorz'), 'L\'admin vede entrambe le sedi');

        $this->comeAdmin($responsabile)->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $socioB->id])
            ->assertStatus(404)->assertJson(['code' => 'socio_not_found']);
        $this->comeAdmin($responsabile)->postJson(route('tessere.checkin.store'), ['evento_id' => $evento->id, 'socio_id' => $socioA->id])
            ->assertOk()->assertJson(['success' => true]);
    }

    public function test_appello_propone_e_accetta_solo_gli_aventi_diritto(): void
    {
        $riunione = Riunione::factory()->assemblea()->create(['associazione_id' => $this->assoc->id]);
        $avente = $this->socio(['cognome' => 'Pellizzari']);
        $nonAvente = $this->socio(['cognome' => 'Pellegrini']);
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->assoc->id,
            'riunione_id' => $riunione->id,
            'socio_id' => $avente->id,
            'carica_ruolo' => null,
        ]);

        $risultati = $this->comeAdmin()->getJson(route('riunioni.appello.cerca', [$riunione, 'q' => 'pell']))
            ->assertOk()->json('risultati');
        $this->assertSame([$avente->id], array_column($risultati, 'id'));

        $this->comeAdmin()->post(route('riunioni.appello.codice', $riunione), ['socio_id' => $nonAvente->id])
            ->assertRedirect(route('riunioni.appello', $riunione))
            ->assertSessionHas('error');

        $this->comeAdmin()->post(route('riunioni.appello.codice', $riunione), ['socio_id' => $avente->id])
            ->assertSessionHas('success');
        $this->assertTrue(RiunionePartecipante::query()->where('socio_id', $avente->id)->firstOrFail()->isPresente());

        // Già presente
        $this->comeAdmin()->post(route('riunioni.appello.codice', $riunione), ['socio_id' => $avente->id])
            ->assertSessionHas('warning');

        // Né codice né socio
        $this->comeAdmin()->post(route('riunioni.appello.codice', $riunione), [])
            ->assertSessionHasErrors('codice');
    }
}
