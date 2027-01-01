<?php

namespace Tests\Feature\Adempimenti;

use App\Jobs\ConsegnaWebhook;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\Sede;
use App\Models\Utente;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Notifications\Adempimenti\TerminiProtocolloNotification;
use App\Services\Adempimenti\PromemoriaProtocollo;
use App\Services\ApiV1\EsempiWebhook;
use App\Services\ApiV1\PermessiApi;
use App\Settings\ProtocolloSettings;
use App\Support\Media\CaricaAllegato;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Protocollo: webhook, scarico dei documenti, modifica dall'API e promemoria dei termini (#375). */
class ProtocolloAvvisiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RolesSeeder::class);
        $this->travelTo('2026-12-01 10:00:00');
        Storage::fake('media_private');
        Notification::fake();
        Queue::fake([ConsegnaWebhook::class]);
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        $this->admin = $this->staff('admin_associazione');
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'n8n', 'permessi' => ['protocollo:read', 'protocollo:write'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'file', 'nome' => 'Archivio', 'permessi' => ['protocollo.allegati:read'], 'attiva' => true]);
    }

    private function staff(string $ruolo, ?Associazione $associazione = null): Utente
    {
        $fabbrica = $ruolo === 'admin_associazione' ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    /** @param  array<string, mixed>  $dati */
    private function registra(array $dati = [], ?Associazione $associazione = null): RegistrazioneProtocollo
    {
        return RegistrazioneProtocollo::registra(($associazione ?? $this->associazione)->id, $dati + ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-11-30', 'corrispondente' => 'Comune riservato', 'oggetto' => 'Oggetto riservato']);
    }

    /** @param  array<string, mixed>  $corpo */
    private function modifica(string $id, array $corpo, string $chiave = 'prova'): TestResponse
    {
        return $this->putJson('/api/v1/protocollo/'.$id, $corpo, ['X-API-Key' => $chiave]);
    }

    /**
     * @param  list<string>  $permessi
     * @return array<string, string>
     */
    private function token(Utente $utente, array $permessi): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$utente->createToken('Mio', $permessi)->plainTextToken];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function usciti(): array
    {
        $consegne = WebhookConsegna::query()->orderBy('created_at')->orderBy('id')->get()->map(function (WebhookConsegna $c): array {
            $this->assertStringNotContainsString('riservato', $c->contenuto);

            return [$c->evento, json_decode($c->contenuto, true)['dati']];
        })->all();
        WebhookConsegna::query()->delete();

        return $consegne;
    }

    public function test_webhook_di_numero_documento_e_annullo(): void
    {
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://n8n.example.com/x', 'segreto' => 'x', 'eventi' => ['protocollo.registrato', 'protocollo.allegato_aggiunto', 'protocollo.annullato']]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        // Dal modulo, con il documento insieme: prima il numero, poi il file
        $this->post(route('protocollo.store'), ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-11-30', 'corrispondente' => 'Comune riservato', 'oggetto' => 'Oggetto riservato',
            'documento' => UploadedFile::fake()->createWithContent('nome riservato.eml', "Subject: x\r\n\r\nCiao")])->assertSessionHasNoErrors();
        $registrazione = RegistrazioneProtocollo::query()->sole();
        $file = $registrazione->getFirstMedia('allegati');
        $dati = ['id' => $registrazione->id, 'numero_completo' => '0001/2026', 'anno' => 2026, 'numero' => 1, 'verso' => 'entrata', 'mezzo' => 'pec', 'data' => '2026-11-30'];
        $this->assertEqualsCanonicalizing([
            ['protocollo.registrato', $dati],
            ['protocollo.allegato_aggiunto', ['id' => $registrazione->id, 'numero_completo' => '0001/2026', 'allegato' => ['id' => $file?->id, 'dimensione' => $file?->size, 'sha256' => hash('sha256', "Subject: x\r\n\r\nCiao")]]],
        ], $this->usciti());

        // Un documento aggiunto dopo, dalla sua pagina
        $this->post(route('allegati.store', ['protocollo', $registrazione]), ['file' => UploadedFile::fake()->createWithContent('b.pdf', '%PDF-1.4')])->assertSessionHasNoErrors();
        $this->assertSame(['protocollo.allegato_aggiunto'], array_column($this->usciti(), 0));

        // Un termine cambiato non è un evento; l'annullo sì, una volta sola
        $registrazione->update(['scadenza_il' => '2026-12-20']);
        $this->assertSame([], $this->usciti());
        $this->post(route('protocollo.annulla', $registrazione), ['motivo_annullo' => 'riservato'])->assertSessionHasNoErrors();
        $this->assertSame([['protocollo.annullato', $dati]], $this->usciti());
        $registrazione->fresh()->update(['motivo_annullo' => 'Altro']);
        $this->assertSame([], $this->usciti());

        // I file degli altri moduli non riguardano il protocollo
        CaricaAllegato::su(Progetto::factory()->create(['associazione_id' => $this->associazione->id]), UploadedFile::fake()->createWithContent('c.pdf', '%PDF-1.4'));
        $this->assertSame([], $this->usciti());
    }

    public function test_esempi_dei_webhook(): void
    {
        foreach (['protocollo.registrato', 'protocollo.annullato'] as $evento) {
            $this->assertSame('0012/'.OraItaliana::oggi()->year, EsempiWebhook::modello($evento)->getAttribute('numero_completo'));
        }
        $this->assertSame(1, EsempiWebhook::modello('protocollo.allegato_aggiunto')->getKey());
    }

    public function test_scarico_dei_documenti_con_il_suo_permesso(): void
    {
        $registrazione = $this->registra();
        CaricaAllegato::su($registrazione, UploadedFile::fake()->createWithContent('busta.eml', "Subject: x\r\n\r\nCiao"));
        $id = $registrazione->fresh()->getFirstMedia('allegati')?->id;
        $url = "/api/v1/protocollo/{$registrazione->id}/allegati/{$id}";

        $file = $this->getJson($url, ['X-API-Key' => 'file'])->assertOk();
        $this->assertSame("Subject: x\r\n\r\nCiao", $file->streamedContent());
        $this->assertStringContainsString('busta.eml', (string) $file->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('activity_log', ['event' => 'scaricato', 'subject_id' => $registrazione->id]);

        // Le chiavi di prima leggono i nomi, non i documenti
        $this->getJson($url, ['X-API-Key' => 'prova'])->assertForbidden();
        $this->getJson('/api/v1/protocollo', ['X-API-Key' => 'file'])->assertForbidden();
        // Il file va chiesto dalla sua registrazione; quelle altrui non esistono
        $this->getJson("/api/v1/protocollo/{$this->registra()->id}/allegati/{$id}", ['X-API-Key' => 'file'])->assertNotFound();
        $altrui = $this->registra([], $this->altra);
        CaricaAllegato::su($altrui, UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4'));
        $this->getJson("/api/v1/protocollo/{$altrui->id}/allegati/{$altrui->fresh()->getFirstMedia('allegati')?->id}", ['X-API-Key' => 'file'])->assertNotFound();

        // Chi segue solo alcune sedi non vede il protocollo nemmeno dal web
        $this->assertTrue(PermessiApi::diTutteLeSedi('protocollo.allegati:read'));
        $segretario = $this->staff('segretario');
        $this->getJson($url, $this->token($segretario, ['protocollo.allegati:read']))->assertOk();
        $segretario->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro'])->id]);
        $this->getJson($url, $this->token($segretario->fresh(), ['protocollo.allegati:read']))->assertForbidden();
    }

    public function test_modifica_parziale_dall_api(): void
    {
        $prima = $this->registra();
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $registrazione = $this->registra(['verso' => 'uscita', 'scadenza_il' => '2026-12-20', 'progetto_id' => $progetto->id]);

        // Ciò che manca resta com'era, null svuota
        $this->modifica($registrazione->id, ['precedente_id' => $prima->id])->assertOk()->assertJsonPath('registrazione.precedente_id', $prima->id)
            ->assertJsonPath('registrazione.scadenza_il', '2026-12-20')->assertJsonPath('registrazione.progetto_id', $progetto->id)->assertJsonPath('registrazione.evasa_il', null);
        $this->modifica($registrazione->id, ['progetto_id' => null, 'scadenza_il' => '2026-12-22'])->assertOk()->assertJsonPath('registrazione.progetto_id', null)->assertJsonPath('registrazione.precedente_id', $prima->id);

        // Evasa due volte: resta la data della prima
        $evasa = $this->modifica($registrazione->id, ['evasa' => true])->assertOk()->json('registrazione.evasa_il');
        $this->travel(2)->days();
        $this->modifica($registrazione->id, ['evasa' => true])->assertOk()->assertJsonPath('registrazione.evasa_il', $evasa);
        $this->modifica($registrazione->id, ['evasa' => false])->assertOk()->assertJsonPath('registrazione.evasa_il', null);

        // Il resto di una registrazione numerata non si tocca
        $this->modifica($registrazione->id, ['oggetto' => 'Altro'])->assertStatus(400)->assertJsonPath('code', 'no_valid_fields');
        $this->assertEqualsCanonicalizing(['id', 'numero_completo', 'scadenza_il', 'evasa_il', 'precedente_id', 'progetto_id'],
            array_keys($this->modifica($registrazione->id, ['oggetto' => 'Altro', 'evasa' => false])->assertOk()->json('registrazione')));
        $this->assertSame('Oggetto riservato', $registrazione->fresh()->oggetto);

        $altrui = $this->registra([], $this->altra);
        // Né sé stessa, né una dopo, né una di altri
        foreach ([$registrazione->id, $this->registra()->id, $altrui->id] as $sbagliata) {
            $this->modifica($registrazione->id, ['precedente_id' => $sbagliata])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        foreach ([['scadenza_il' => '20/12/2026'], ['precedente_id' => 'boh'], ['precedente_id' => ['x']], ['evasa' => null], ['progetto_id' => Progetto::factory()->create(['associazione_id' => $this->altra->id])->id]] as $corpo) {
            $this->modifica($registrazione->id, $corpo)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        $this->modifica($altrui->id, ['evasa' => true])->assertNotFound();
        $this->modifica($registrazione->id, ['evasa' => true], 'file')->assertForbidden();

        $registrazione->update(['annullata_il' => now(), 'motivo_annullo' => 'Errore']);
        $this->modifica($registrazione->id, ['evasa' => true])->assertStatus(409)->assertJsonPath('code', 'protocollo_annullato');
    }

    public function test_modifica_con_token_di_chi_non_puo_modificare(): void
    {
        $registrazione = $this->registra();
        $utente = $this->staff('operatore');
        $utente->syncRoles([]);
        $utente->givePermissionTo(['protocollo.view', 'verbali.view', 'verbali.create']);
        $this->putJson('/api/v1/protocollo/'.$registrazione->id, ['evasa' => true], $this->token($utente, ['protocollo:write']))->assertForbidden();

        $utente->givePermissionTo('verbali.update');
        $token = $this->token($utente->fresh(), ['protocollo:write']);
        $this->putJson('/api/v1/protocollo/'.$registrazione->id, ['evasa' => true], $token)->assertOk();
        // Chi non vede i progetti non li cambia
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $registrazione->update(['progetto_id' => $progetto->id]);
        foreach ([Progetto::factory()->create(['associazione_id' => $this->associazione->id])->id, null, ''] as $valore) {
            $this->putJson('/api/v1/protocollo/'.$registrazione->id, ['progetto_id' => $valore], $token)->assertStatus(400);
        }
        $this->assertSame($progetto->id, $registrazione->fresh()->progetto_id);
    }

    public function test_promemoria_solo_se_acceso_e_una_volta_per_termine(): void
    {
        $vicina = $this->registra(['scadenza_il' => '2026-12-08']);
        $domani = $this->registra(['scadenza_il' => '2026-12-02']);
        $lontana = $this->registra(['scadenza_il' => '2026-12-09']);
        // Passata, evasa, annullata e già con una risposta: niente da ricordare
        $this->registra(['scadenza_il' => '2026-11-30']);
        $this->registra(['scadenza_il' => '2026-12-05', 'evasa_il' => now()]);
        $this->registra(['scadenza_il' => '2026-12-05', 'annullata_il' => now()]);
        $risposta = $this->registra(['scadenza_il' => '2026-12-05']);
        $this->registra(['verso' => 'uscita', 'precedente_id' => $risposta->id]);
        $promemoria = app(PromemoriaProtocollo::class);

        // Nasce spento
        $this->assertSame(0, $promemoria->manda());
        Notification::assertNothingSent();

        $this->associazione->impostazioni(ProtocolloSettings::class)->aggiorna(['promemoria' => true]);
        [$consigliere, $limitato, $estraneo, $sospeso] = [$this->staff('consigliere'), $this->staff('segretario'), $this->staff('admin_associazione', $this->altra), $this->staff('admin_associazione')];
        $limitato->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro'])->id]);
        $sospeso->update(['attivo' => false]);
        $this->artisan('scadenze:invia-promemoria')->expectsOutputToContain('Promemoria inviati: 2')->assertSuccessful();

        Notification::assertSentToTimes($this->admin, TerminiProtocolloNotification::class, 1);
        Notification::assertSentTo($this->admin, TerminiProtocolloNotification::class, function (TerminiProtocolloNotification $n) use ($domani, $vicina): bool {
            $email = $n->toMail($this->admin);
            $testo = implode(' ', $email->introLines);
            $this->assertSame('Protocollo: 2 risposte da dare entro pochi giorni', $email->subject);
            $this->assertStringNotContainsString('riservato', $email->subject.$testo);

            return $n->termini === [['numero' => $domani->numero_completo, 'data' => '02/12/2026'], ['numero' => $vicina->numero_completo, 'data' => '08/12/2026']];
        });
        // Chi vede e basta, chi segue solo una sede, altre associazioni, account spenti
        foreach ([$consigliere, $limitato, $estraneo, $sospeso] as $altro) {
            Notification::assertNotSentTo($altro, TerminiProtocolloNotification::class);
        }
        $this->assertSame(0, $promemoria->manda());

        // Prorogato: il promemoria riparte per il termine nuovo. Un'altra modifica no
        $vicina->fresh()->update(['progetto_id' => null, 'riferimento' => 'X']);
        $this->assertSame(0, $promemoria->manda());
        $vicina->fresh()->update(['scadenza_il' => '2026-12-07']);
        $this->assertNull($vicina->fresh()->promemoria_inviato_at);
        $this->assertSame(1, $promemoria->manda());
        $this->assertNull($lontana->fresh()->promemoria_inviato_at);

        $this->associazione->update(['attiva' => false]);
        $lontana->update(['scadenza_il' => '2026-12-06']);
        $this->assertSame(0, $promemoria->manda());
    }

    public function test_il_testo_dell_avviso_per_un_solo_termine(): void
    {
        $email = (new TerminiProtocolloNotification($this->associazione, [['numero' => '0012/2026', 'data' => '08/12/2026']]))->toMail($this->admin);

        $this->assertSame('Protocollo 0012/2026: rispondere entro il 08/12/2026', $email->subject);
        $this->assertSame(route('protocollo.index', ['termini' => 1]), $email->actionUrl);
    }

    public function test_il_promemoria_si_accende_dalla_pagina(): void
    {
        $acceso = fn (): bool => Associazione::query()->findOrFail($this->associazione->id)->impostazioni(ProtocolloSettings::class)->promemoria;
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('protocollo.index'))->assertOk()->assertSee('name="promemoria"', false);
        $this->put(route('protocollo.impostazioni'), ['promemoria' => '1'])->assertRedirect(route('protocollo.index'))->assertSessionHas('success');
        $this->assertTrue($acceso());
        $this->put(route('protocollo.impostazioni'), ['promemoria' => 'forse'])->assertSessionHasErrors('promemoria');
        $this->assertTrue($acceso());
        $this->put(route('protocollo.impostazioni'))->assertSessionHasNoErrors();
        $this->assertFalse($acceso());

        // Chi vede e basta non trova l'interruttore
        $this->actingAs($this->staff('consigliere'));
        $this->get(route('protocollo.index'))->assertOk()->assertDontSee('name="promemoria"', false);
        $this->put(route('protocollo.impostazioni'), ['promemoria' => '1'])->assertForbidden();
        $this->assertFalse($acceso());
    }
}
