<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\Sede;
use App\Models\Utente;
use App\Services\ApiV1\PermessiApi;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Protocollo della corrispondenza via API (#331). */
class ProtocolloApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-12-29 10:00:00');
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'n8n', 'permessi' => ['protocollo:read', 'protocollo:write'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    /**
     * @param  array<string, mixed>  $dati
     * @param  array<string, string>  $intestazioni
     */
    private function invia(array $dati = [], array $intestazioni = ['X-API-Key' => 'prova']): TestResponse
    {
        return $this->postJson('/api/v1/protocollo', $dati + ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-28', 'corrispondente' => 'Comune', 'oggetto' => 'Convocazione', 'identificativo_messaggio' => '<uno@pec.example.it>'], $intestazioni);
    }

    private function leggi(string $percorso = ''): TestResponse
    {
        return $this->getJson('/api/v1/protocollo'.$percorso, ['X-API-Key' => 'prova']);
    }

    /** @param array<string, string> $intestazioni */
    private function allega(string $id, ?UploadedFile $file, array $intestazioni = ['X-API-Key' => 'prova']): TestResponse
    {
        return $this->post('/api/v1/protocollo/'.$id.'/allegati', $file === null ? [] : ['file' => $file], $intestazioni + ['Accept' => 'application/json']);
    }

    private function eml(string $contenuto = "Subject: x\r\n\r\nCiao"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('busta.eml', $contenuto);
    }

    /** @return array<string, string> */
    private function token(Utente $utente): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['protocollo:read', 'protocollo:write'])->plainTextToken];
    }

    public function test_la_numerazione_e_di_ogni_associazione(): void
    {
        foreach (range(1, 3) as $n) {
            RegistrazioneProtocollo::registra($this->altra->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-01', 'corrispondente' => 'X', 'oggetto' => 'Y']);
        }

        $this->invia()->assertCreated()->assertJsonPath('registrazione.numero_completo', '0001/2026')->assertJsonPath('registrazione.associazione_id', $this->associazione->id)
            ->assertJsonPath('registrazione.identificativo_messaggio', 'uno@pec.example.it')->assertJsonPath('registrazione.allegati', []);
        $this->invia(['identificativo_messaggio' => 'due'])->assertJsonPath('registrazione.numero_completo', '0002/2026');
        $this->invia(['associazione_id' => $this->altra->id], ['X-API-Key' => 'globale'])->assertCreated()->assertJsonPath('registrazione.numero_completo', '0004/2026');
        // Le 00:30 del primo gennaio in Italia, ancora il 31 dicembre per il server
        $this->travelTo('2026-12-31 23:30:00');
        $this->invia(['identificativo_messaggio' => 'tre', 'data' => '2027-01-01'])->assertCreated()->assertJsonPath('registrazione.numero_completo', '0001/2027');
        $this->travelTo('2027-01-02 10:00:00');
        $this->invia(['identificativo_messaggio' => 'quattro'])->assertJsonPath('registrazione.numero_completo', '0002/2027');
    }

    public function test_lo_stesso_messaggio_non_prende_due_numeri(): void
    {
        $id = $this->invia()->json('registrazione.id');
        $this->allega($id, $this->eml());

        // Con o senza parentesi angolari è lo stesso; con gli allegati si riprende da dove ci si era fermati
        $doppio = $this->invia(['identificativo_messaggio' => ' uno@pec.example.it ', 'oggetto' => 'Altro'])->assertStatus(409)->assertJsonPath('code', 'duplicate_protocollo')
            ->assertJsonPath('registrazione.id', $id)->assertJsonPath('registrazione.numero_completo', '0001/2026')->assertJsonPath('registrazione.annullata_il', null)
            ->assertJsonPath('registrazione.allegati.0.nome', 'busta.eml');
        $this->assertSame(hash('sha256', "Subject: x\r\n\r\nCiao"), $doppio->json('registrazione.allegati.0.sha256'));

        // Annullata dalla segreteria: rileggere la casella non la registra di nuovo
        RegistrazioneProtocollo::allTenants()->findOrFail($id)->update(['annullata_il' => now(), 'motivo_annullo' => 'Spam']);
        $this->assertNotNull($this->invia()->assertStatus(409)->json('registrazione.annullata_il'));

        // Rifatta a mano dal gestionale, il 409 riporta quella valida
        $valida = RegistrazioneProtocollo::registra($this->associazione->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-28', 'corrispondente' => 'X', 'oggetto' => 'Y', 'identificativo_messaggio' => 'uno@pec.example.it']);
        $this->invia()->assertStatus(409)->assertJsonPath('registrazione.id', $valida->id);
        $this->assertSame(2, RegistrazioneProtocollo::allTenants()->count());
        // Un'altra associazione può ricevere lo stesso messaggio
        $this->invia(['associazione_id' => $this->altra->id], ['X-API-Key' => 'globale'])->assertCreated();
    }

    public function test_dati_non_validi_o_di_altri(): void
    {
        $altrui = RegistrazioneProtocollo::registra($this->altra->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-01', 'corrispondente' => 'X', 'oggetto' => 'Y']);
        $sbagliati = [
            ['verso' => 'dentro'], ['verso' => ['entrata']], ['mezzo' => 'piccione'], ['data' => '2026-12-30'], ['data' => '28/12/2026'], ['corrispondente' => ' '], ['corrispondente' => str_repeat('a', 201)],
            ['oggetto' => str_repeat('a', 256)], ['identificativo_messaggio' => null], ['identificativo_messaggio' => ' <> '], ['identificativo_messaggio' => str_repeat('a', 256)], ['identificativo_messaggio' => ['a']],
            ['scadenza_il' => 'domani'], ['precedente_id' => $altrui->id], ['precedente_id' => 'boh'], ['progetto_id' => Progetto::factory()->create(['associazione_id' => $this->altra->id])->id],
        ];
        foreach ($sbagliati as $dati) {
            $this->invia($dati)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        $this->invia([], ['X-API-Key' => 'globale'])->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->altra->update(['attiva' => false]);
        $this->invia(['associazione_id' => $this->altra->id], ['X-API-Key' => 'globale'])->assertNotFound();
        $this->assertSame(1, RegistrazioneProtocollo::allTenants()->count());
    }

    public function test_collegamenti_elenco_e_dettaglio(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $a = $this->invia(['scadenza_il' => '2027-01-20', 'progetto_id' => $progetto->id, 'riferimento' => 'P/77'])->json('registrazione.id');
        $b = $this->invia(['verso' => 'uscita', 'mezzo' => 'email', 'identificativo_messaggio' => 'due', 'precedente_id' => $a, 'oggetto' => 'Risposta'])->json('registrazione.id');
        RegistrazioneProtocollo::registra($this->altra->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-01', 'corrispondente' => 'X', 'oggetto' => 'Y']);

        $this->leggi('/'.$a)->assertOk()->assertJsonPath('registrazione.scadenza_il', '2027-01-20')->assertJsonPath('registrazione.progetto_id', $progetto->id)->assertJsonPath('registrazione.riferimento', 'P/77');
        $this->leggi('/'.$b)->assertJsonPath('registrazione.precedente_id', $a);
        // La risposta mandata dall'API chiude il termine
        $this->assertFalse(RegistrazioneProtocollo::allTenants()->findOrFail($a)->isDaRiscontrare());

        $id = fn (string $query): array => $this->leggi($query)->assertOk()->json('protocollo.*.id');
        $this->assertEqualsCanonicalizing([$a, $b], $id(''));
        $this->assertSame([$b], $id('?verso=uscita'));
        $this->assertSame([$b], $id('?mezzo=email'));
        $this->assertSame([$a], $id('?cerca=P/77'));
        $this->assertSame([$a], $id('?identificativo_messaggio='.urlencode('<uno@pec.example.it>')));
        $this->assertSame([], $id('?anno=2025'));
        foreach (['?anno=boh', '?verso=x', '?mezzo=x', '?cerca[]=x'] as $query) {
            $this->leggi($query)->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        }
    }

    public function test_allegati(): void
    {
        $id = $this->invia()->json('registrazione.id');

        $primo = $this->allega($id, $this->eml())->assertCreated()->json('allegato');
        $this->assertSame(['busta.eml', 18, hash('sha256', "Subject: x\r\n\r\nCiao")], [$primo['nome'], $primo['dimensione'], $primo['sha256']]);
        // Lo stesso file no, un altro sì
        $this->allega($id, $this->eml())->assertOk()->assertJsonPath('allegato.id', $primo['id']);
        $this->allega($id, $this->eml("Subject: y\r\n\r\nCiao"))->assertCreated();
        $this->leggi('/'.$id)->assertJsonCount(2, 'registrazione.allegati');

        $this->allega($id, null)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        $this->allega($id, UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'))->assertStatus(400);
        $this->allega($id, UploadedFile::fake()->create('grande.pdf', 20481, 'application/pdf'))->assertStatus(400);
        $altrui = RegistrazioneProtocollo::registra($this->altra->id, ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-12-01', 'corrispondente' => 'X', 'oggetto' => 'Y']);
        $this->allega($altrui->id, $this->eml())->assertNotFound();
        $this->leggi('/'.$altrui->id)->assertNotFound();

        RegistrazioneProtocollo::allTenants()->findOrFail($id)->update(['annullata_il' => now(), 'motivo_annullo' => 'x']);
        $this->allega($id, $this->eml('Subject: z'))->assertStatus(409)->assertJsonPath('code', 'protocollo_annullato');
    }

    public function test_un_immagine_ridotta_resta_riconoscibile(): void
    {
        $id = $this->invia()->json('registrazione.id');
        $foto = UploadedFile::fake()->image('foto.jpg', 4000, 3000);
        $contenuto = (string) file_get_contents($foto->getRealPath());

        $this->allega($id, $foto)->assertCreated()->assertJsonPath('allegato.sha256', hash('sha256', $contenuto));
        $this->allega($id, UploadedFile::fake()->createWithContent('foto.jpg', $contenuto))->assertOk();
    }

    public function test_un_token_vale_quanto_chi_lo_possiede(): void
    {
        $crea = function (string $ruolo): Utente {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $utente->syncRoles([$ruolo]);

            return $utente;
        };
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->syncRoles(['admin_associazione']);
        $id = $this->invia([], $this->token($admin))->assertCreated()->json('registrazione.id');
        $this->assertSame($admin->id, RegistrazioneProtocollo::allTenants()->findOrFail($id)->registrata_da);
        $this->allega($id, $this->eml(), $this->token($admin))->assertCreated();

        // Il revisore legge i verbali, non la posta
        $suo = $this->token($crea('revisore'));
        $this->getJson('/api/v1/protocollo', $suo)->assertForbidden();
        $this->invia(['identificativo_messaggio' => 'x'], $suo)->assertForbidden();

        // Chi crea ma non modifica non allega; chi non vede i progetti non li collega
        $parziale = $crea('operatore');
        $parziale->syncRoles([]);
        $parziale->syncPermissions(['protocollo.view', 'verbali.view', 'verbali.create']);
        $suo = $this->token($parziale);
        $this->getJson('/api/v1/protocollo', $suo)->assertOk();
        $nuova = $this->invia(['identificativo_messaggio' => 'x'], $suo)->assertCreated()->json('registrazione.id');
        $this->allega($nuova, $this->eml(), $suo)->assertForbidden();
        $this->invia(['identificativo_messaggio' => 'y', 'progetto_id' => Progetto::factory()->create(['associazione_id' => $this->associazione->id])->id], $suo)->assertStatus(400);

        // Limitato a una sede: la corrispondenza è di tutta l'associazione
        $parziale->sedi()->sync([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Mia'])->id]);
        $parziale->forceFill(['limitato_sedi' => true])->save();
        $suo = $this->token($parziale->fresh());
        $this->getJson('/api/v1/protocollo', $suo)->assertForbidden();
        $this->invia(['identificativo_messaggio' => 'z'], $suo)->assertForbidden();
    }

    public function test_permesso_che_ne_chiede_due(): void
    {
        $this->assertSame(['protocollo.view', 'verbali.view'], PermessiApi::delProprietario('protocollo:read'));
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([]);
        foreach ([['verbali.view'], ['protocollo.view']] as $permessi) {
            $utente->syncPermissions($permessi);
            $this->getJson('/api/v1/protocollo', $this->token($utente))->assertForbidden();
        }
    }

    public function test_la_documentazione_descrive_elenco_e_dettaglio(): void
    {
        $id = $this->invia()->assertCreated()->json('registrazione.id');

        $this->assertDocumentata('/protocollo', 'protocollo', (array) $this->leggi()->assertOk()->json(), ['anno', 'verso', 'mezzo', 'cerca', 'identificativo_messaggio', 'associazione_id', 'page', 'limit']);
        $this->assertDocumentata('/protocollo/{id}', 'registrazione', (array) $this->leggi('/'.$id)->assertOk()->json());
    }
}
