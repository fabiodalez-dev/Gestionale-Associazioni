<?php

namespace Tests\Feature\Eventi;

use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

class CheckinApiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Evento $evento;

    private string $chiaveScoped = 'sk_test_scoped_0000000000000000000000000000000000000001';

    private string $chiaveGlobale = 'sk_test_global_0000000000000000000000000000000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => $this->chiaveScoped,
            'nome' => 'Chiave check-in test',
            'permessi' => ['eventi:read', 'eventi.partecipanti:read', 'eventi.checkin:write'],
            'attiva' => true,
        ]);

        ApiKey::create([
            'associazione_id' => null, // chiave globale super_admin
            'globale' => true, // flag esplicito (audit run-2): NULL da solo non basta
            'api_key' => $this->chiaveGlobale,
            'nome' => 'Chiave globale test',
            'permessi' => ['*'],
            'attiva' => true,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $key = null): array
    {
        return [
            'Authorization' => 'Bearer '.($key ?? $this->chiaveScoped),
            'Accept' => 'application/json',
        ];
    }

    private function creaSocioAttivo(array $attributes = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
        ], $attributes));
    }

    // ---- Autenticazione ----
    // L'API eventi usa AuthenticateApiV1 come il resto della v1 (hardening
    // audit run-1): i codici errore sono quelli del modulo api-v1
    // (auth_missing / auth_invalid / key_disabled / permission_denied) e non
    // più quelli del vecchio AuthenticateApiKey.

    public function test_richiesta_senza_chiave_restituisce_401(): void
    {
        $this->getJson('/api/v1/eventi')->assertStatus(401)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'auth_missing');
    }

    public function test_chiave_non_valida_restituisce_401(): void
    {
        $this->getJson('/api/v1/eventi', $this->headers('sk_inesistente'))
            ->assertStatus(401)
            ->assertJsonPath('code', 'auth_invalid');
    }

    public function test_chiave_disattivata_restituisce_403_key_disabled(): void
    {
        ApiKey::query()->perChiave($this->chiaveScoped)->update(['attiva' => false]);

        $this->getJson('/api/v1/eventi', $this->headers())
            ->assertStatus(403)
            ->assertJsonPath('code', 'key_disabled');
    }

    public function test_la_chiave_e_salvata_come_hash_e_autentica_per_hash(): void
    {
        $this->assertDatabaseMissing('api_keys', ['api_key_hash' => $this->chiaveScoped]);
        $this->assertDatabaseHas('api_keys', [
            'api_key_hash' => hash('sha256', $this->chiaveScoped),
            'api_key_prefix' => substr($this->chiaveScoped, 0, 8),
        ]);

        $this->getJson('/api/v1/eventi', $this->headers())->assertOk();
    }

    public function test_token_sanctum_con_ability_eventi_accede_all_api_eventi(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $token = $admin->createToken('checkin', ['eventi:read'])->plainTextToken;

        $this->getJson('/api/v1/eventi?limit=100', $this->headers($token))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('eventi.0.id', $this->evento->id);

        $this->getJson('/api/v1/', $this->headers($token))
            ->assertOk()
            ->assertJsonPath('globale', false)
            ->assertJsonPath('associazione', $this->associazione->nome);

        // eventi:read non basta per il check-in
        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['numero_socio' => '1'], $this->headers($token))
            ->assertStatus(403)
            ->assertJsonPath('code', 'permission_denied');
    }

    public function test_il_throttle_limita_anche_i_tentativi_non_autenticati(): void
    {
        // throttle:api-v1 gira PRIMA di AuthenticateApiV1: la stessa credenziale
        // sbagliata presentata troppe volte viene bloccata con 429.
        for ($i = 0; $i < 120; $i++) {
            $this->getJson('/api/v1/eventi', $this->headers('sk_forza_bruta'))->assertStatus(401);
        }

        $this->getJson('/api/v1/eventi', $this->headers('sk_forza_bruta'))
            ->assertStatus(429)
            ->assertJsonPath('code', 'rate_limited');
    }

    public function test_permesso_mancante_restituisce_403(): void
    {
        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => 'sk_solo_lettura_000000000000000000000000000000000000000',
            'nome' => 'Solo lettura',
            'permessi' => ['eventi:read'],
            'attiva' => true,
        ]);

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['numero_socio' => '001'],
            $this->headers('sk_solo_lettura_000000000000000000000000000000000000000')
        )->assertStatus(403)->assertJsonPath('code', 'permission_denied');
    }

    public function test_ping_verifica_la_chiave(): void
    {
        $this->getJson('/api/v1/', $this->headers())
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    // ---- GET /eventi ----

    public function test_lista_eventi_con_chiave_scoped_vede_solo_il_proprio_tenant(): void
    {
        Evento::factory()->create(); // altro tenant

        $response = $this->getJson('/api/v1/eventi?limit=100', $this->headers());

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'eventi')
            ->assertJsonPath('eventi.0.id', $this->evento->id);
    }

    public function test_lista_eventi_con_chiave_globale_vede_tutti_i_tenant(): void
    {
        Evento::factory()->create();

        $response = $this->getJson('/api/v1/eventi?limit=100', $this->headers($this->chiaveGlobale));

        $response->assertOk()->assertJsonPath('total', 2);
        $this->assertArrayHasKey('associazione_nome', $response->json('eventi.0'));
    }

    // ---- GET /eventi/{id} ----

    public function test_dettaglio_evento_include_i_partecipanti(): void
    {
        $socio = $this->creaSocioAttivo(['nome' => 'Luca', 'cognome' => 'Verdi']);
        EventoPartecipante::create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $this->evento->id,
            'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
            'data_conferma' => '2027-07-01 22:30:00',
        ]);

        $response = $this->getJson("/api/v1/eventi/{$this->evento->id}", $this->headers());
        // Ora italiana, come data_evento nella stessa risposta
        $response->assertJsonPath('partecipanti.0.data_conferma', '2027-07-02 00:30:00');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('evento.id', $this->evento->id)
            ->assertJsonPath('totale_partecipanti', 1)
            ->assertJsonPath('partecipanti.0.cognome', 'Verdi');
    }

    // ---- POST /eventi/{id}/checkin ----

    public function test_uuid_malformato_restituisce_400(): void
    {
        $this->postJson('/api/v1/eventi/non-un-uuid/checkin', ['numero_socio' => '1'], $this->headers())
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_id');
    }

    public function test_evento_inesistente_restituisce_404(): void
    {
        $uuid = (string) Str::uuid();

        $this->postJson("/api/v1/eventi/{$uuid}/checkin", ['numero_socio' => '1'], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_evento_di_altro_tenant_con_chiave_scoped_restituisce_404(): void
    {
        $altrui = Evento::factory()->create();

        $this->postJson("/api/v1/eventi/{$altrui->id}/checkin", ['numero_socio' => '1'], $this->headers())
            ->assertStatus(404)
            ->assertJsonPath('code', 'not_found');
    }

    public function test_checkin_con_socio_id(): void
    {
        $socio = $this->creaSocioAttivo();

        $response = $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['socio_id' => $socio->id],
            $this->headers()
        );

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('already_checked_in', false)
            ->assertJsonPath('socio.nome', $socio->nome)
            ->assertJsonPath('socio.cognome', $socio->cognome)
            ->assertJsonPath('socio.numero_socio', $socio->numero_socio)
            ->assertJsonPath('evento', $this->evento->titolo);

        $this->assertDatabaseHas('eventi_partecipanti', [
            'evento_id' => $this->evento->id,
            'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
        ]);
    }

    public function test_checkin_segna_anche_la_prenotazione_dell_account_collegato(): void
    {
        $socio = $this->creaSocioAttivo();
        $account = Account::factory()->verificato()->create([
            'associazione_id' => $this->associazione->id,
            'email' => $socio->email,
            'socio_id' => $socio->id,
        ]);
        $prenotazione = Prenotazione::factory()->confermata()->create([
            'evento_id' => $this->evento->id,
            'associazione_id' => $this->associazione->id,
            'account_id' => $account->id,
        ]);
        // Prenotazione dello stesso account per un altro evento: non va toccata
        $altroEvento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $prenotazioneAltroEvento = Prenotazione::factory()->confermata()->create([
            'evento_id' => $altroEvento->id,
            'associazione_id' => $this->associazione->id,
            'account_id' => $account->id,
        ]);

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['socio_id' => $socio->id],
            $this->headers()
        )->assertOk()->assertJsonPath('already_checked_in', false);

        $this->assertNotNull($prenotazione->fresh()->checkin_at);
        $this->assertNull($prenotazioneAltroEvento->fresh()->checkin_at);
    }

    public function test_checkin_con_tessera_id(): void
    {
        $socio = $this->creaSocioAttivo();
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
        ]);

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['tessera_id' => $tessera->id],
            $this->headers()
        )->assertOk()->assertJsonPath('socio.numero_socio', $socio->numero_socio);
    }

    public function test_checkin_con_numero_tessera(): void
    {
        // Nota: nel nuovo schema numero_tessera è UNIQUE per associazione, quindi
        // il caso legacy "stesso numero su più anni" non può più verificarsi nello
        // stesso tenant; l'ORDER BY anno_validita DESC resta comunque applicato.
        $socio = $this->creaSocioAttivo();
        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'numero_tessera' => 'T-100',
            'anno_validita' => (int) OraItaliana::giorno()->subYear()->year,
        ]);

        // Una tessera con lo stesso numero in un ALTRO tenant non deve interferire
        $estraneo = Socio::factory()->create();
        Tessera::factory()->create([
            'socio_id' => $estraneo->id,
            'associazione_id' => $estraneo->associazione_id,
            'numero_tessera' => 'T-100',
            'anno_validita' => (int) OraItaliana::oggi()->year,
        ]);

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['numero_tessera' => 'T-100'],
            $this->headers()
        )->assertOk()->assertJsonPath('socio.numero_socio', $socio->numero_socio);
    }

    public function test_checkin_con_numero_socio(): void
    {
        $socio = $this->creaSocioAttivo(['numero_socio' => 'NS-042']);

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['numero_socio' => 'NS-042'],
            $this->headers()
        )->assertOk()->assertJsonPath('already_checked_in', false);
    }

    public function test_body_vuoto_o_tessera_sconosciuta_restituisce_missing_socio(): void
    {
        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", [], $this->headers())
            ->assertStatus(400)
            ->assertJsonPath('code', 'missing_socio');

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['numero_tessera' => 'INESISTENTE'],
            $this->headers()
        )->assertStatus(400)->assertJsonPath('code', 'missing_socio');
    }

    public function test_socio_id_inesistente_restituisce_socio_not_found(): void
    {
        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['socio_id' => (string) Str::uuid()],
            $this->headers()
        )->assertStatus(404)->assertJsonPath('code', 'socio_not_found');
    }

    public function test_socio_di_altro_tenant_restituisce_socio_not_found(): void
    {
        $estraneo = Socio::factory()->create();

        $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['socio_id' => $estraneo->id],
            $this->headers()
        )->assertStatus(404)->assertJsonPath('code', 'socio_not_found');
    }

    public function test_socio_non_attivo_viene_rifiutato_con_stato_nel_messaggio(): void
    {
        $sospeso = $this->creaSocioAttivo(['stato' => Socio::STATO_SOSPESO]);

        $response = $this->postJson(
            "/api/v1/eventi/{$this->evento->id}/checkin",
            ['socio_id' => $sospeso->id],
            $this->headers()
        );

        $response->assertStatus(400)->assertJsonPath('code', 'socio_not_active');
        $this->assertStringContainsString(Socio::STATO_SOSPESO, $response->json('error'));
    }

    public function test_doppio_checkin_e_idempotente_e_conserva_data_conferma(): void
    {
        $socio = $this->creaSocioAttivo();

        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['socio_id' => $socio->id], $this->headers())
            ->assertOk()
            ->assertJsonPath('already_checked_in', false);

        $primaConferma = EventoPartecipante::allTenants()
            ->where('evento_id', $this->evento->id)
            ->where('socio_id', $socio->id)
            ->value('data_conferma');

        $this->travel(10)->minutes();

        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['socio_id' => $socio->id], $this->headers())
            ->assertOk()
            ->assertJsonPath('already_checked_in', true)
            ->assertJsonPath('socio.numero_socio', $socio->numero_socio);

        $dopo = EventoPartecipante::allTenants()
            ->where('evento_id', $this->evento->id)
            ->where('socio_id', $socio->id)
            ->value('data_conferma');

        // L'orario del primo ingresso è conservato
        $this->assertEquals($primaConferma, $dopo);
        $this->assertSame(1, EventoPartecipante::allTenants()->where('evento_id', $this->evento->id)->count());
    }

    public function test_checkin_aggiorna_partecipazione_esistente_non_confermata(): void
    {
        $socio = $this->creaSocioAttivo();
        EventoPartecipante::create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $this->evento->id,
            'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_FORSE,
        ]);

        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['socio_id' => $socio->id], $this->headers())
            ->assertOk()
            ->assertJsonPath('already_checked_in', false);

        $record = EventoPartecipante::allTenants()
            ->where('evento_id', $this->evento->id)
            ->where('socio_id', $socio->id)
            ->first();

        $this->assertSame(EventoPartecipante::STATO_CONFERMATO, $record->stato_partecipazione);
        $this->assertNotNull($record->data_conferma);
        $this->assertSame(1, EventoPartecipante::allTenants()->where('evento_id', $this->evento->id)->count());
    }

    public function test_chiave_globale_fa_checkin_su_evento_di_qualsiasi_tenant(): void
    {
        // Evento e socio di un ALTRO tenant: il tenant è derivato dall'evento
        $altraAssociazione = Associazione::factory()->create();
        $altroEvento = Evento::factory()->create(['associazione_id' => $altraAssociazione->id]);
        $altroSocio = Socio::factory()->create(['associazione_id' => $altraAssociazione->id]);

        $this->postJson(
            "/api/v1/eventi/{$altroEvento->id}/checkin",
            ['socio_id' => $altroSocio->id],
            $this->headers($this->chiaveGlobale)
        )->assertOk()->assertJsonPath('already_checked_in', false);

        $this->assertDatabaseHas('eventi_partecipanti', [
            'evento_id' => $altroEvento->id,
            'socio_id' => $altroSocio->id,
            'associazione_id' => $altraAssociazione->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO,
        ]);
    }

    /** @param  array<string, mixed>  $dati */
    private function biglietto(array $dati = []): Prenotazione
    {
        return Prenotazione::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'posti' => 2]);
    }

    private function leggi(mixed $codice, ?string $chiave = null): TestResponse
    {
        return $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['codice' => $codice], $this->headers($chiave));
    }

    public function test_codice_riconosce_la_tessera_dal_qr_dal_numero_e_dal_numero_socio(): void
    {
        $socio = $this->creaSocioAttivo(['numero_socio' => '4711']);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'numero_tessera' => 'T-2026-7']);
        // Il QR vero delle tessere, con la firma: è quello che la pagina non riconosceva
        $tessera->qr_code_url = app(TesseraQrService::class)->verificationUrl($tessera);
        $this->assertStringContainsString('signature=', $tessera->qr_code_url);

        foreach ([$tessera->qr_code_url, 'https://vecchio.example/verifica-tessera.php?t='.$tessera->id, $tessera->id, ' T-2026-7 ', '4711', 4711] as $i => $codice) {
            $this->leggi($codice)->assertOk()->assertJsonPath('already_checked_in', $i > 0)->assertJsonPath('socio.numero_socio', '4711');
        }
        $this->assertSame(1, EventoPartecipante::withoutGlobalScopes()->where('evento_id', $this->evento->id)->count());
    }

    public function test_codice_registra_il_biglietto_dal_qr_e_dal_codice(): void
    {
        $prenotazione = $this->biglietto();
        $this->leggi('https://x.example/verifica-biglietto/'.$prenotazione->qr_token.'?signature=abc')->assertOk()
            ->assertJson(['success' => true, 'already_checked_in' => false, 'posti_registrati' => 2])
            ->assertJsonPath('biglietto.codice', $prenotazione->codice);
        $prenotazione->refresh();
        $this->assertSame(2, (int) $prenotazione->posti_entrati);
        $this->assertSame(Prenotazione::CHECKIN_ORIGINE_BIGLIETTO, $prenotazione->checkin_origine);
        $this->assertNull($prenotazione->checkin_utente_id);

        $this->leggi(strtolower($prenotazione->codice))->assertOk()->assertJson(['already_checked_in' => true, 'posti_registrati' => 0]);
        $this->leggi($this->biglietto(['stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO])->codice)->assertStatus(409)->assertJsonPath('code', 'stato_non_valido');
    }

    public function test_codice_con_un_token_registra_chi_ha_fatto_entrare(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        $prenotazione = $this->biglietto();
        $this->leggi($prenotazione->codice, $admin->createToken('ingresso', ['eventi.checkin:write'])->plainTextToken)->assertOk();
        $this->assertSame($admin->id, $prenotazione->refresh()->checkin_utente_id);
    }

    public function test_codice_non_esce_dall_associazione_ne_dall_evento(): void
    {
        $altra = Associazione::factory()->create();
        $altrui = Evento::factory()->create(['associazione_id' => $altra->id]);
        $mio = $this->biglietto(['codice' => 'PRN-STESSO']);
        // Lo stesso codice può esistere in un'altra associazione
        $suo = Prenotazione::factory()->create(['associazione_id' => $altra->id, 'evento_id' => $altrui->id, 'codice' => 'PRN-STESSO', 'posti' => 1]);
        $soloSuo = Prenotazione::factory()->create(['associazione_id' => $altra->id, 'evento_id' => $altrui->id, 'posti' => 1]);

        foreach ([$this->chiaveScoped, $this->chiaveGlobale] as $chiave) {
            $this->leggi('PRN-STESSO', $chiave)->assertOk()->assertJsonPath('biglietto.posti', 2);
            foreach ([$soloSuo->codice, $soloSuo->qr_token] as $codice) {
                $this->leggi($codice, $chiave)->assertNotFound()->assertJsonPath('code', 'biglietto_not_found')->assertJsonMissingPath('biglietto');
            }
        }
        $this->assertSame(2, (int) $mio->refresh()->posti_entrati);
        $this->assertSame(0, (int) $suo->refresh()->posti_entrati);
        $this->assertSame(0, (int) $soloSuo->refresh()->posti_entrati);

        // Stessa associazione, altro evento: rifiutato senza dire di chi è
        $dopo = $this->biglietto(['evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Cena riservata'])->id]);
        $this->leggi($dopo->codice)->assertStatus(409)->assertJsonPath('code', 'evento_mismatch')->assertJsonMissingPath('biglietto')->assertDontSee('Cena riservata');
        $this->assertSame(0, (int) $dopo->refresh()->posti_entrati);
    }

    public function test_codice_sconosciuto_o_illeggibile(): void
    {
        $this->leggi('https://www.example.org/pagina')->assertStatus(400)->assertJsonPath('code', 'codice_non_riconosciuto');
        $this->leggi('PRN-'.str_repeat('X', 40))->assertStatus(400)->assertJsonPath('code', 'codice_non_riconosciuto');
        $this->leggi('T-INESISTENTE')->assertNotFound()->assertJsonPath('code', 'socio_not_found');
        // Senza un testo vale quello che c'era prima
        foreach (['', '   ', ['T-1'], null] as $vuoto) {
            $this->leggi($vuoto)->assertStatus(400)->assertJsonPath('code', 'missing_socio');
        }
        $socio = $this->creaSocioAttivo(['numero_socio' => '99']);
        $this->postJson("/api/v1/eventi/{$this->evento->id}/checkin", ['codice' => 'T-INESISTENTE', 'numero_socio' => $socio->numero_socio], $this->headers())->assertNotFound();
        $this->evento->forceFill(['annullato_at' => now()])->save();
        $this->leggi($this->biglietto()->codice)->assertStatus(400)->assertJsonPath('code', 'evento_annullato');
    }

    public function test_il_motivo_sanitario_del_biglietto_solo_a_chi_legge_i_soci(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        $lettrice = 'sk_test_soci_00000000000000000000000000000000000000001';
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $lettrice, 'nome' => 'Con i soci', 'permessi' => ['eventi.checkin:write', 'soci:read'], 'attiva' => true]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $this->creaSocioAttivo(['data_nascita' => '1990-05-01'])->id])->save();

        $solo = $this->biglietto(['account_id' => $account->id, 'posti' => 1]);
        $rifiuto = $this->leggi($solo->codice)->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::NON_CONSENTITO);
        $gruppo = $this->leggi($this->biglietto(['account_id' => $account->id, 'posti' => 3])->codice)->assertOk()->assertJson(['posti_registrati' => 2, 'posti_da_verificare' => 1])->assertJsonMissingPath('socio_escluso');
        foreach ([$rifiuto, $gruppo] as $risposta) {
            $this->assertStringNotContainsString('ertificato', (string) $risposta->getContent());
        }
        $this->leggi($solo->codice, $lettrice)->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        // Un token vale quanto chi lo possiede: il motivo solo per i soci delle sue sedi
        $this->seed(RolesSeeder::class);
        [$centro, $mare] = [Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']), Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Mare'])];
        Socio::withoutGlobalScopes()->whereKey($account->socio_id)->update(['sede_id' => $mare->id]);
        foreach ([[$mare, SocioNonAmmessoException::CERTIFICATO_NON_VALIDO], [$centro, SocioNonAmmessoException::NON_CONSENTITO]] as [$sede, $atteso]) {
            $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $responsabile->syncRoles(['responsabile_sede']);
            $responsabile->assegnaSedi([$sede->id]);
            $this->app['auth']->forgetGuards();
            $this->leggi($solo->codice, $responsabile->createToken('ingresso', ['eventi.checkin:write', 'soci:read'])->plainTextToken)->assertStatus(400)->assertJsonPath('code', $atteso);
        }
        $this->app['auth']->forgetGuards();

        // In avviso si entra, e l'avviso segue la stessa regola
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'avviso']);
        $this->leggi($this->biglietto(['account_id' => $account->id, 'posti' => 1])->codice)->assertOk()->assertJsonMissingPath('avvisi');
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $altro = $this->biglietto(['account_id' => $account->id, 'posti' => 1, 'evento_id' => $evento->id]);
        $this->postJson("/api/v1/eventi/{$evento->id}/checkin", ['codice' => $altro->codice], $this->headers($lettrice))->assertOk()->assertJsonCount(1, 'avvisi');
    }

    private function mandaDopo(string $codice, mixed $lettoIl, ?Evento $evento = null): TestResponse
    {
        return $this->postJson('/api/v1/eventi/'.($evento ?? $this->evento)->id.'/checkin', ['codice' => $codice, 'letto_il' => $lettoIl], $this->headers());
    }

    public function test_una_lettura_mandata_dopo_porta_l_ora_in_cui_e_avvenuta(): void
    {
        $this->travelTo('2027-05-10 18:00:00');
        $socio = $this->creaSocioAttivo(['numero_socio' => '77']);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $account->forceFill(['socio_id' => $socio->id])->save();
        $sua = $this->biglietto(['account_id' => $account->id]);
        $altra = $this->biglietto();

        // Le 9 in Italia, scritte con il fuso o in UTC con i millesimi
        $this->mandaDopo('77', '2027-05-10T09:00:00+02:00')->assertOk();
        $this->mandaDopo($altra->codice, '2027-05-10T07:05:00.123Z')->assertOk();
        $this->assertSame('2027-05-10 07:00:00', EventoPartecipante::withoutGlobalScopes()->where('socio_id', $socio->id)->sole()->data_conferma->toDateTimeString());
        $this->assertSame('2027-05-10 07:00:00', $sua->refresh()->checkin_at->toDateTimeString());
        $this->assertSame('2027-05-10 07:05:00', $altra->refresh()->checkin_at->toDateTimeString());

        // Mandata due volte non cambia l'ora del primo ingresso
        $this->mandaDopo('77', '2027-05-10T10:00:00Z')->assertOk()->assertJsonPath('already_checked_in', true);
        $this->assertSame('2027-05-10 07:00:00', EventoPartecipante::withoutGlobalScopes()->where('socio_id', $socio->id)->sole()->data_conferma->toDateTimeString());

        // Con il biglietto entra anche il socio che l'ha preso, alla stessa ora
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->mandaDopo($this->biglietto(['account_id' => $account->id, 'evento_id' => $evento->id])->codice, '2027-05-10T07:10:00Z', $evento)->assertOk();
        $this->assertSame('2027-05-10 07:10:00', EventoPartecipante::withoutGlobalScopes()->where('evento_id', $evento->id)->sole()->data_conferma->toDateTimeString());
    }

    public function test_ora_della_lettura_futura_vecchia_o_scritta_male(): void
    {
        $this->travelTo('2027-05-10 18:00:00');
        $this->creaSocioAttivo(['numero_socio' => '77']);
        foreach (['ieri', '2027-05-10', '10/05/2027 09:00', '2027-05-10T09:00:00', '2027-13-45T09:00:00Z', '2027-04-10T17:59:59Z', 1778400000, ['2027-05-10T09:00:00Z']] as $valore) {
            $this->mandaDopo('77', $valore)->assertStatus(400)->assertJsonPath('code', 'letto_il_non_valido');
        }
        $this->assertSame(0, EventoPartecipante::withoutGlobalScopes()->count());

        // Orologio del telefono avanti: vale l'ora di adesso
        $this->mandaDopo('77', '2027-05-10T18:30:00Z')->assertOk();
        $this->assertSame('2027-05-10 18:00:00', EventoPartecipante::withoutGlobalScopes()->sole()->data_conferma->toDateTimeString());
    }

    public function test_con_la_tessera_scaduta_non_si_entra_e_il_motivo_lo_legge_chi_vede_i_soci(): void
    {
        $this->travelTo('2027-01-02 10:00:00');
        $lettrice = 'sk_test_soci_00000000000000000000000000000000000000002';
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $lettrice, 'nome' => 'Con i soci', 'permessi' => ['eventi.checkin:write', 'soci:read'], 'attiva' => true]);
        $socio = $this->creaSocioAttivo(['numero_socio' => '77']);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31', 'stato' => Tessera::STATO_SCADUTA]);

        $this->leggi(app(TesseraQrService::class)->verificationUrl($tessera))->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::NON_CONSENTITO)->assertDontSee('scaduta');
        $this->leggi('77', $lettrice)->assertStatus(400)->assertJsonPath('code', SocioNonAmmessoException::TESSERA_NON_VALIDA);
        $this->assertSame(0, EventoPartecipante::withoutGlobalScopes()->count());

        // Un evento di domani non riapre una tessera scaduta con un'ora vecchia
        $this->evento->forceFill(['data_evento' => '2027-01-03 09:00:00'])->save();
        $this->mandaDopo('77', '2026-12-31T21:00:00Z')->assertStatus(400);

        // L'evento è di oggi: dire di averla letta l'anno prima non basta
        $this->evento->forceFill(['data_evento' => '2027-01-02 09:00:00'])->save();
        $this->mandaDopo('77', '2026-12-31T21:00:00Z')->assertStatus(400);

        // Letta la notte di Capodanno, quando valeva ancora, e mandata due giorni dopo
        $this->evento->forceFill(['data_evento' => '2026-12-31 20:00:00'])->save();
        $this->mandaDopo('77', '2026-12-31T21:00:00Z')->assertOk()->assertJsonPath('already_checked_in', false);

        // Annullata non vale neanche per il passato; con una tessera nuova si entra
        $altro = $this->creaSocioAttivo(['numero_socio' => '78']);
        Tessera::factory()->create(['socio_id' => $altro->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => 2026, 'data_scadenza' => '2026-12-31', 'stato' => 'Annullata']);
        $this->mandaDopo('78', '2026-12-31T21:00:00Z')->assertStatus(400);
        Tessera::factory()->create(['socio_id' => $altro->id, 'associazione_id' => $this->associazione->id, 'anno_validita' => 2027, 'data_scadenza' => '2027-12-31', 'stato' => Tessera::STATO_ATTIVA]);
        $this->leggi('78')->assertOk();
    }

    public function test_le_pagine_con_la_fotocamera_si_possono_ingrandire(): void
    {
        $this->get('/checkin')->assertOk()->assertSee('invia(evento, { codice: codice })', false)->assertDontSee('user-scalable', false);
        foreach (glob(resource_path('views').'/{*,*/*,*/*/*}.blade.php', GLOB_BRACE) ?: [] as $vista) {
            $this->assertDoesNotMatchRegularExpression('/user-scalable\s*=\s*no|maximum-scale/', (string) file_get_contents($vista), $vista);
        }
    }

    public function test_le_pagine_con_lo_scanner_mostrano_dove_si_e_con_la_tastiera(): void
    {
        // Bootstrap toglie il contorno a pulsanti e campi: chi non carica il nostro foglio di stile lo rimette
        $pagine = array_filter(glob(resource_path('views').'/{*,*/*,*/*/*}.blade.php', GLOB_BRACE) ?: [], function (string $vista): bool {
            $testo = (string) file_get_contents($vista);

            return str_contains($testo, 'html5-qrcode.min.js') && str_contains($testo, 'bootstrap.min.css');
        });
        $this->assertCount(5, $pagine);
        foreach ($pagine as $vista) {
            $this->assertStringContainsString("@include('partials.contorno-tastiera')", (string) file_get_contents($vista), $vista);
        }
        // Gli eventi sono pulsanti veri
        $this->get('/checkin')->assertOk()->assertSee("var card = document.createElement('button')", false)->assertSee(':focus-visible:not(.result-ok,', false);
    }

    public function test_pagina_checkin_pubblica_con_header_di_sicurezza(): void
    {
        $response = $this->get('/checkin');

        $response->assertOk();
        $response->assertHeader('Permissions-Policy', 'camera=(self)');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString("default-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        $response->assertSee('Check-in Evento');
        // @json escapa gli slash: nell'HTML l'URL base API compare come "api\/v1"
        $response->assertSee('api\/v1', false);
    }

    public function test_pagina_checkin_conserva_la_chiave_solo_in_session_storage(): void
    {
        // La chiave API non deve sopravvivere alla chiusura della scheda
        // (dispositivi condivisi): sessionStorage, mai localStorage.
        $response = $this->get('/checkin')->assertOk();

        $response->assertSee("sessionStorage.getItem('checkin_api_key')", false);
        $response->assertSee("sessionStorage.setItem('checkin_api_key', key)", false);
        $response->assertDontSee('localStorage', false);
        // La coda delle letture sta su disco, la chiave no (#417)
        $coda = (string) file_get_contents(public_path('assets/js/coda-checkin.js'));
        $this->assertStringContainsString('localStorage', $coda);
        $this->assertStringNotContainsString('api_key', $coda);
    }

    /**
     * L'API è Bearer-only e non ammette origini cross-site: nessun header
     * Access-Control-Allow-* né sul preflight né sulla risposta reale.
     */
    public function test_l_api_non_emette_header_cors(): void
    {
        $preflight = $this->call('OPTIONS', '/api/v1/eventi', [], [], [], [
            'HTTP_ORIGIN' => 'https://evil.test',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $preflight->assertHeaderMissing('Access-Control-Allow-Origin');
        $preflight->assertHeaderMissing('Access-Control-Allow-Methods');

        $reale = $this->getJson('/api/v1/eventi', $this->headers() + ['Origin' => 'https://evil.test']);
        $reale->assertOk();
        $reale->assertHeaderMissing('Access-Control-Allow-Origin');
        $reale->assertHeaderMissing('Access-Control-Allow-Credentials');
    }

    /**
     * upgrade-insecure-requests dipende solo da Request::isSecure(): un
     * X-Forwarded-Proto arbitrario (nessun proxy fidato) non lo attiva.
     */
    public function test_la_pagina_checkin_decide_la_csp_con_is_secure_e_non_con_x_forwarded_proto(): void
    {
        $spoof = $this->get('/checkin', ['X-Forwarded-Proto' => 'https']);
        $spoof->assertOk();
        $this->assertStringNotContainsString('upgrade-insecure-requests', (string) $spoof->headers->get('Content-Security-Policy'));

        $https = $this->get('https://localhost/checkin');
        $https->assertOk();
        $this->assertStringStartsWith('upgrade-insecure-requests; ', (string) $https->headers->get('Content-Security-Policy'));
    }

    // ---- API eventi nel gruppo api (niente sessione né cookie) ----

    public function test_api_eventi_senza_sessione_ne_cookie(): void
    {
        $risposte = [
            $this->getJson('/api/v1', $this->headers()),
            $this->getJson('/api/v1/eventi', $this->headers())->assertOk(),
            $this->getJson('/api/v1/eventi/'.$this->evento->id, $this->headers()),
            $this->postJson('/api/v1/eventi/'.$this->evento->id.'/checkin', ['codice' => 'inesistente'], $this->headers()),
            $this->getJson('/api/v1/eventi'),
        ];

        foreach ($risposte as $risposta) {
            $this->assertSame([], $risposta->headers->getCookies(), 'Le risposte /api/v1 degli eventi non devono impostare cookie.');
            $this->assertFalse($risposta->baseRequest->hasSession());
            $this->assertContains('api', $risposta->baseRequest->route()?->gatherMiddleware() ?? []);
        }

        $this->assertSame(url('/api/v1/eventi'), route('api.v1.eventi.index'));
        $this->assertSame(url('/api/v1'), route('api.v1.ping'));
        $this->assertSame(url('/api/v1/eventi/x/checkin'), route('api.v1.eventi.checkin', 'x'));
    }

    public function test_pagina_checkin_resta_nel_gruppo_web(): void
    {
        $this->assertContains('web', app('router')->getRoutes()->getByName('eventi.checkin')->gatherMiddleware());
    }
}
