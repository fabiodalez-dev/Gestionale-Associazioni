<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\AttivitaAdmin;
use App\Models\Evento;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Attività della segreteria via API v1 (#329). */
class AttivitaApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    private Utente $rita;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        $this->rita = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rita', 'cognome' => 'Blu', 'email' => 'rita@example.com']);
        $this->rita->syncRoles(['admin_associazione']);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'n8n', 'permessi' => ['attivita:read', 'attivita:write'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    /** @param array<string, mixed> $dati */
    private function crea(array $dati, string $chiave = 'prova'): TestResponse
    {
        return $this->postJson('/api/v1/attivita', $dati, ['X-API-Key' => $chiave]);
    }

    /** @param array<string, mixed> $dati */
    private function modifica(string $id, array $dati): TestResponse
    {
        return $this->putJson('/api/v1/attivita/'.$id, $dati, ['X-API-Key' => 'prova']);
    }

    private function leggi(string $query = '', string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/attivita'.$query, ['X-API-Key' => $chiave]);
    }

    public function test_si_crea_con_assegnatario_e_socio(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Rossi']);

        $risposta = $this->crea(['titolo' => ' Richiamare ', 'descrizione' => "Riga\nDue", 'scadenza' => '2027-02-03', 'assegnatario_id' => $this->rita->id, 'socio_id' => $socio->id])->assertCreated();

        $attivita = $risposta->json('attivita');
        $this->assertSame(['Richiamare', "Riga\nDue", 'aperta', '2027-02-03', null], [$attivita['titolo'], $attivita['descrizione'], $attivita['stato'], $attivita['scadenza'], $attivita['completata_at']]);
        $this->assertSame(['id' => $this->rita->id, 'nome' => 'Rita Blu'], $attivita['assegnatario']);
        $this->assertSame(['tipo' => 'socio', 'id' => $socio->id, 'nome' => $socio->nome_completo], $attivita['collegamento']);
        $this->assertStringNotContainsString('rita@example.com', (string) $risposta->getContent());

        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Gita']);
        $this->crea(['titolo' => 'Pullman', 'evento_id' => $evento->id])->assertCreated()->assertJsonPath('attivita.collegamento', ['tipo' => 'evento', 'id' => $evento->id, 'nome' => 'Gita']);
        $this->assertSame([$this->associazione->id], AttivitaAdmin::allTenants()->distinct()->pluck('associazione_id')->all());
    }

    public function test_dati_non_validi_o_di_altri(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $revisore->syncRoles(['revisore']);
        $spento = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'attivo' => false]);
        $spento->syncRoles(['admin_associazione']);
        $sbagliati = [
            [], ['titolo' => ' '], ['titolo' => str_repeat('a', 256)], ['titolo' => 'x', 'descrizione' => str_repeat('a', 5001)], ['titolo' => 'x', 'scadenza' => '03/02/2027'], ['titolo' => 'x', 'scadenza' => 20270203],
            ['titolo' => 'x', 'socio_id' => $socio->id, 'evento_id' => $evento->id], ['titolo' => 'x', 'socio_id' => 'boh'], ['titolo' => 'x', 'non_duplicare' => 'forse'],
            ['titolo' => 'x', 'socio_id' => Socio::factory()->create(['associazione_id' => $this->altra->id])->id],
            ['titolo' => 'x', 'evento_id' => Evento::factory()->create(['associazione_id' => $this->altra->id])->id],
            ['titolo' => 'x', 'assegnatario_id' => tap(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->altra->id]))->syncRoles(['admin_associazione'])->id],
            ['titolo' => 'x', 'assegnatario_id' => $revisore->id], ['titolo' => 'x', 'assegnatario_id' => $spento->id],
        ];

        foreach ($sbagliati as $dati) {
            $this->crea($dati)->assertStatus(400);
        }
        $this->assertSame(0, AttivitaAdmin::allTenants()->count());
    }

    public function test_non_duplicare(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        AttivitaAdmin::factory()->create(['associazione_id' => $this->altra->id, 'titolo' => 'PEC', 'notabile_type' => null, 'notabile_id' => null]);
        $dati = ['titolo' => 'PEC', 'non_duplicare' => true];

        $prima = $this->crea($dati)->assertCreated()->json('attivita.id');
        $this->crea($dati + ['descrizione' => 'Altro'])->assertOk()->assertJsonPath('attivita.id', $prima)->assertJsonPath('attivita.descrizione', null);
        // Un altro collegamento, o senza chiederlo, è un'altra attività
        $this->crea($dati + ['socio_id' => $socio->id])->assertCreated();
        $this->crea($dati + ['socio_id' => $socio->id])->assertOk();
        $this->crea(['titolo' => 'PEC'])->assertCreated();

        // Chiuse quelle, ne nasce una nuova
        AttivitaAdmin::allTenants()->update(['stato' => AttivitaAdmin::STATO_COMPLETATA]);
        $this->assertNotSame($prima, $this->crea($dati)->assertCreated()->json('attivita.id'));
    }

    public function test_si_modifica_si_completa_e_si_riapre(): void
    {
        $this->travelTo('2027-01-10 09:00:00');
        $id = $this->crea(['titolo' => 'PEC', 'descrizione' => 'Testo', 'assegnatario_id' => $this->rita->id])->json('attivita.id');

        $this->modifica($id, ['scadenza' => '2027-02-01'])->assertOk()->assertJsonPath('attivita.scadenza', '2027-02-01')->assertJsonPath('attivita.descrizione', 'Testo');
        $completata = $this->modifica($id, ['stato' => 'completata'])->assertOk()->json('attivita.completata_at');
        $this->travel(1)->hours();
        $this->modifica($id, ['stato' => 'completata', 'descrizione' => ''])->assertJsonPath('attivita.completata_at', $completata)->assertJsonPath('attivita.descrizione', null);
        $this->modifica($id, ['stato' => 'aperta'])->assertJsonPath('attivita.completata_at', null)->assertJsonPath('attivita.stato', 'aperta');

        // Chi l'ha in carico resta, anche se non entra più
        $this->rita->forceFill(['attivo' => false])->save();
        $this->modifica($id, ['assegnatario_id' => $this->rita->id, 'titolo' => 'PEC nuova'])->assertOk();
        $this->modifica($id, ['assegnatario_id' => null])->assertJsonPath('attivita.assegnatario', null);
        $this->modifica($id, ['assegnatario_id' => $this->rita->id])->assertStatus(400);

        $this->modifica($id, ['stato' => 'boh'])->assertStatus(400);
        $this->modifica($id, ['titolo' => null])->assertStatus(400);
        $this->modifica($id, ['associazione_id' => $this->altra->id])->assertStatus(400)->assertJsonPath('code', 'no_valid_fields');
        $this->modifica(AttivitaAdmin::factory()->create(['associazione_id' => $this->altra->id])->id, ['titolo' => 'x'])->assertNotFound();
    }

    public function test_elenco_e_filtri(): void
    {
        $crea = fn (array $dati): AttivitaAdmin => AttivitaAdmin::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'scadenza' => null, 'assegnatario_id' => null]);
        $a = $crea(['titolo' => 'A', 'scadenza' => '2027-02-03']);
        $b = $crea(['titolo' => 'B', 'assegnatario_id' => $this->rita->id]);
        $c = $crea(['titolo' => 'C', 'stato' => AttivitaAdmin::STATO_COMPLETATA]);
        AttivitaAdmin::factory()->create(['associazione_id' => $this->altra->id]);
        $id = fn (string $query): array => $this->leggi($query)->assertOk()->json('attivita.*.id');

        $this->assertEqualsCanonicalizing([$a->id, $b->id, $c->id], $id(''));
        $this->assertSame([$c->id], $id('?stato=completata'));
        $this->assertSame([$b->id], $id('?assegnatario_id='.$this->rita->id));
        $this->assertSame([$a->id], $id('?scadenza=2027-02-03'));
        foreach (['?stato=boh', '?assegnatario_id=boh', '?scadenza=domani', '?scadenza[]=2027-02-03'] as $query) {
            $this->leggi($query)->assertStatus(400);
        }
    }

    public function test_chiave_globale(): void
    {
        $this->crea(['titolo' => 'x'], 'globale')->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->crea(['titolo' => 'x', 'associazione_id' => '00000000-0000-4000-8000-000000000000'], 'globale')->assertNotFound();
        // L'operatore dev'essere dell'associazione indicata
        $this->crea(['titolo' => 'x', 'associazione_id' => $this->altra->id, 'assegnatario_id' => $this->rita->id], 'globale')->assertStatus(400);
        $this->crea(['titolo' => 'x', 'associazione_id' => $this->altra->id], 'globale')->assertCreated()->assertJsonPath('attivita.associazione_id', $this->altra->id);
        $this->altra->update(['attiva' => false]);
        $this->crea(['titolo' => 'x', 'associazione_id' => $this->altra->id], 'globale')->assertNotFound();
        // Una chiave dell'associazione non ne sceglie un'altra
        $this->crea(['titolo' => 'x', 'associazione_id' => $this->altra->id])->assertCreated()->assertJsonPath('attivita.associazione_id', $this->associazione->id);
    }

    public function test_token_revisore_e_sede(): void
    {
        $token = function (Utente $utente): array {
            $this->app['auth']->forgetGuards();

            return ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['attivita:read', 'attivita:write'])->plainTextToken];
        };
        $revisore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $revisore->syncRoles(['revisore']);
        $this->getJson('/api/v1/attivita', $token($revisore))->assertForbidden();

        [$mia, $altra] = array_map(fn (string $n): Sede => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Mia', 'Altra']);
        $fuori = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $altra->id]);
        AttivitaAdmin::factory()->create(['associazione_id' => $this->associazione->id, 'notabile_type' => Socio::class, 'notabile_id' => $fuori->id]);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['operatore']);
        $operatore->sedi()->sync([$mia->id]);
        $operatore->forceFill(['limitato_sedi' => true])->save();
        $suo = $token($operatore);
        // L'attività è di tutti, il nome del socio di un'altra sede no
        $this->getJson('/api/v1/attivita', $suo)->assertOk()->assertJsonPath('attivita.0.collegamento', null);
        $this->postJson('/api/v1/attivita', ['titolo' => 'x', 'socio_id' => $fuori->id], $suo)->assertStatus(400);
        $this->leggi()->assertJsonPath('attivita.0.collegamento.id', $fuori->id);
    }

    public function test_assegnatari_di_un_associazione_scelta(): void
    {
        $altro = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->altra->id]);
        $altro->syncRoles(['admin_associazione']);

        $this->assertSame([$this->rita->id], AttivitaAdmin::assegnatari($this->associazione->id)->pluck('id')->all());
        $this->assertSame([$altro->id], AttivitaAdmin::assegnatari($this->altra->id)->pluck('id')->all());
    }

    public function test_la_documentazione_descrive_l_elenco(): void
    {
        $this->crea(['titolo' => 'Richiamare'])->assertCreated();

        $this->assertDocumentata('/attivita', 'attivita', (array) $this->leggi()->assertOk()->json(), ['stato', 'assegnatario_id', 'scadenza', 'associazione_id', 'page', 'limit']);
    }
}
