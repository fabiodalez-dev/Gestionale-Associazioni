<?php

namespace Tests\Feature\api_v1;

use App\Http\Middleware\ApiV1\AuthenticateApiV1;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\ApiV1\ApiClientContext;
use App\Services\ApiV1\ConversionePermessiApi;
use App\Services\ApiV1\PermessiApi;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Rotta;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Permessi dell'API per singola risorsa e modifica di chiavi e token (#335). */
class PermessiApiTest extends TestCase
{
    use RefreshDatabase;

    /** Rotte senza un permesso proprio: diagnosi, verifica pubblica del QR e risposta 405. */
    private const SENZA = ['api.v1.ping', 'api.v1.health', 'api.v1.tessere.verify', 'api.v1.method-not-allowed'];

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    /** @param list<string> $permessi */
    private function chiave(array $permessi, bool $globale = false, string $segreto = 'prova'): ApiKey
    {
        return ApiKey::create(['associazione_id' => $globale ? null : $this->associazione->id, 'globale' => $globale, 'api_key' => $segreto, 'nome' => 'Prova', 'permessi' => $permessi, 'attiva' => true]);
    }

    // ---- Catalogo e rotte ----

    public function test_ogni_rotta_ha_un_permesso_del_catalogo_e_ogni_permesso_una_rotta(): void
    {
        $usati = [];
        foreach (Route::getRoutes() as $rotta) {
            /** @var Rotta $rotta */
            if (! str_starts_with($rotta->uri(), 'api/v1') || in_array($rotta->getName(), self::SENZA, true)) {
                continue;
            }
            $permessi = [];
            foreach ($rotta->gatherMiddleware() as $m) {
                if (is_string($m) && str_starts_with($m, AuthenticateApiV1::class.':')) {
                    // Dopo la virgola c'è il permesso che basta al posto del primo
                    $scelte = explode(',', substr($m, strlen(AuthenticateApiV1::class) + 1));
                    $this->assertSame([], array_diff($scelte, PermessiApi::tutti()), $rotta->uri());
                    $permessi[] = $scelte[0];
                }
            }
            $dove = implode('|', $rotta->methods()).' '.$rotta->uri();
            $this->assertCount(1, $permessi, $dove);
            $this->assertContains($permessi[0], PermessiApi::tutti(), $dove);
            $this->assertStringEndsWith(in_array('GET', $rotta->methods(), true) ? ':read' : ':write', $permessi[0], $dove);
            $usati[] = $permessi[0];
        }
        // Questo si controlla dentro il dettaglio dell'evento
        $usati[] = 'eventi.partecipanti:read';

        $this->assertSame([], array_values(array_diff(PermessiApi::tutti(), $usati)), 'Permessi senza una rotta');
    }

    public function test_catalogo_assegnabili_e_ordine(): void
    {
        $this->assertNotContains('tessere:write', PermessiApi::tutti());
        $this->assertNotContains(PermessiApi::ASSOCIAZIONI, PermessiApi::assegnabili(false));
        $this->assertContains(PermessiApi::ASSOCIAZIONI, PermessiApi::assegnabili(true));
        $this->assertContains('*', PermessiApi::assegnabili(false));
        $this->assertSame(['soci:read', 'quote:read'], PermessiApi::ordina(['quote:read', 'soci:read', 'quote:read']));
        $this->assertSame(['*'], PermessiApi::ordina(['soci:read', '*']));
    }

    public function test_permesso_del_proprietario_del_token(): void
    {
        $this->assertSame('eventi.update', PermessiApi::delProprietario('eventi.checkin:write'));
        $this->assertNull(PermessiApi::delProprietario('azioni-esterne:write'));
        foreach (['inventato:read', 'tessere:write', 'soci', ''] as $permesso) {
            $this->assertFalse(PermessiApi::delProprietario($permesso), $permesso);
        }
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->assertTrue(AuthenticateApiV1::proprietarioHaPermesso($operatore, 'azioni-esterne:write'));
        $this->assertFalse(AuthenticateApiV1::proprietarioHaPermesso($operatore, 'inventato:read'));
    }

    public function test_il_jolly_di_una_risorsa_non_apre_quelle_con_il_punto(): void
    {
        $client = new ApiClientContext(associazioneId: 'x', permessi: ['eventi:*']);

        $this->assertTrue($client->hasPermesso('eventi:read'));
        $this->assertFalse($client->hasPermesso('eventi.partecipanti:read'));
        $this->assertFalse($client->hasPermesso('eventi.checkin:write'));
    }

    public function test_nomi_dei_partecipanti_solo_con_il_loro_permesso(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Verdi']);
        EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
        $chiave = $this->chiave(['eventi:read']);

        $this->getJson('/api/v1/eventi/'.$evento->id, ['X-API-Key' => 'prova'])->assertOk()
            ->assertJsonPath('totale_partecipanti', 1)->assertJsonMissingPath('partecipanti')->assertDontSee('Verdi');

        $chiave->update(['permessi' => ['eventi:read', 'eventi.partecipanti:read']]);
        $this->getJson('/api/v1/eventi/'.$evento->id, ['X-API-Key' => 'prova'])->assertOk()->assertJsonPath('partecipanti.0.cognome', 'Verdi');
    }

    public function test_check_in_e_azioni_esterne_vogliono_il_loro_permesso(): void
    {
        $chiave = $this->chiave(['eventi:read', 'soci:read']);
        $chiama = fn () => [
            $this->postJson('/api/v1/eventi/'.fake()->uuid().'/checkin', [], ['X-API-Key' => 'prova'])->json('code'),
            $this->postJson('/api/v1/azioni-esterne/verifica', [], ['X-API-Key' => 'prova'])->json('code'),
        ];

        $this->assertSame(['permission_denied', 'permission_denied'], $chiama());
        $chiave->update(['permessi' => ['eventi.checkin:write', 'azioni-esterne:write']]);
        $this->assertSame(['not_found', 'missing_gettone'], $chiama());
    }

    public function test_elenco_delle_associazioni_solo_globale(): void
    {
        // Rimasto a una chiave non globale: il controller lo rifiuta comunque
        $this->chiave(['associazioni:read']);
        $this->chiave(['associazioni:read'], true, 'globale');
        $this->chiave(['soci:read'], true, 'globale-senza');

        $this->getJson('/api/v1/associazioni', ['X-API-Key' => 'prova'])->assertForbidden()->assertJsonPath('code', 'global_only');
        $this->getJson('/api/v1/associazioni', ['X-API-Key' => 'globale'])->assertOk();
        $this->getJson('/api/v1/associazioni', ['X-API-Key' => 'globale-senza'])->assertForbidden()->assertJsonPath('code', 'permission_denied');
        $this->assertFalse($this->getJson('/api/v1/health', ['X-API-Key' => 'prova'])->json('moduli.risorse')['associazioni']['read']);
    }

    public function test_health_elenca_tutto_il_catalogo(): void
    {
        $this->chiave(['eventi.checkin:write']);

        $risorse = $this->getJson('/api/v1/health', ['X-API-Key' => 'prova'])->assertOk()->json('moduli.risorse');

        $this->assertSame(array_keys(PermessiApi::RISORSE), array_keys($risorse));
        $this->assertSame(['read' => false, 'write' => true], $risorse['eventi.checkin']);
        // Come prima dei permessi separati
        $this->assertSame(['read' => false, 'write' => true], $risorse['eventi']);
    }

    public function test_con_accesso_totale_health_non_promette_cio_che_non_esiste(): void
    {
        $this->chiave(['*']);

        $risorse = $this->getJson('/api/v1/health', ['X-API-Key' => 'prova'])->json('moduli.risorse');

        $this->assertSame(['read' => true, 'write' => false], $risorse['tessere']);
        $this->assertSame(['read' => false, 'write' => false], $risorse['associazioni']);
    }

    // ---- Conversione ----

    /** @return array<string, array{list<string>, bool, list<string>}> */
    public static function conversioni(): array
    {
        return [
            'lettura soci' => [['soci:read'], false, ['soci:read', 'azioni-esterne:write']],
            'jolly di categoria' => [['soci:*', 'tessere:*', 'quote:*'], false, ['soci:read', 'soci:write', 'tessere:read', 'quote:read', 'azioni-esterne:write']],
            'eventi' => [['eventi:read', 'eventi:write'], false, ['eventi:read', 'eventi.partecipanti:read', 'eventi.checkin:write', 'azioni-esterne:write']],
            'tutti gli eventi' => [['eventi:*'], false, ['eventi:read', 'eventi.partecipanti:read', 'eventi.checkin:write', 'azioni-esterne:write']],
            'permesso senza effetto' => [['tessere:write'], false, ['azioni-esterne:write']],
            'globale' => [['soci:read'], true, ['soci:read', 'azioni-esterne:write', 'associazioni:read']],
            'accesso totale' => [['soci:read', '*'], true, ['*']],
            'vuota o sconosciuta' => [['altro:read'], false, ['azioni-esterne:write']],
        ];
    }

    /**
     * @param  list<string>  $prima
     * @param  list<string>  $dopo
     */
    #[DataProvider('conversioni')]
    public function test_conversione(array $prima, bool $globale, array $dopo): void
    {
        $this->assertSame($dopo, ConversionePermessiApi::converti($prima, $globale));
        $this->assertSame($dopo, ConversionePermessiApi::converti($dopo, $globale), 'La seconda volta non cambia niente');
        $this->assertSame([], array_diff($dopo, PermessiApi::assegnabili(true)));
    }

    public function test_la_migrazione_converte_chiavi_e_token(): void
    {
        $chiave = $this->chiave(['eventi:write']);
        $globale = $this->chiave(['soci:*'], true, 'globale');
        $totale = $this->chiave(['*'], false, 'totale');
        $orfana = ApiKey::create(['associazione_id' => null, 'api_key' => 'orfana', 'nome' => 'Orfana', 'permessi' => ['soci:read'], 'attiva' => true]);
        $token = $this->admin->createToken('Mio', ['tessere:write', 'quote:read'])->accessToken;
        $super = Utente::factory()->superAdmin()->create(['associazione_id' => null])->createToken('Super', ['soci:read'])->accessToken;
        $rotto = $this->admin->createToken('Rotto', ['soci:read'])->accessToken;
        DB::table('personal_access_tokens')->where('id', $rotto->id)->update(['abilities' => null]);

        (require database_path('migrations/2026_12_31_010001_converti_permessi_api.php'))->up();

        $this->assertSame(['eventi.checkin:write', 'azioni-esterne:write'], $chiave->fresh()->permessi);
        $this->assertSame(['soci:read', 'soci:write', 'azioni-esterne:write', 'associazioni:read'], $globale->fresh()->permessi);
        $this->assertSame(['*'], $totale->fresh()->permessi);
        $this->assertSame(['soci:read', 'azioni-esterne:write'], $orfana->fresh()->permessi);
        $this->assertSame(['quote:read', 'azioni-esterne:write'], $token->fresh()->abilities);
        $this->assertSame(['soci:read', 'azioni-esterne:write', 'associazioni:read'], $super->fresh()->abilities);
        $this->assertSame(['azioni-esterne:write'], $rotto->fresh()->abilities);
    }

    // ---- Pagine ----

    public function test_la_griglia_mostra_solo_le_caselle_che_esistono(): void
    {
        $this->actingAs($this->admin)->get(route('api-keys.index'))->assertOk()
            ->assertSee('value="soci:write"', false)->assertSee('value="eventi.checkin:write"', false)
            ->assertDontSee('value="tessere:write"', false)->assertDontSee('value="associazioni:read"', false)
            ->assertSee('Comprende anche ciò che si aggiungerà');
        $this->actingAs(Utente::factory()->superAdmin()->create())->get(route('api-keys.index'))->assertOk()->assertSee('value="associazioni:read"', false);
        $this->actingAs($this->admin)->get(route('api-docs.index'))->assertOk()->assertSee('eventi.partecipanti:read')->assertDontSee('eventi:write');
    }

    public function test_permesso_globale_solo_a_una_chiave_globale(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $dati = ['nome' => 'X', 'permessi' => ['associazioni:read']];

        $this->actingAs($this->admin)->post(route('api-keys.store'), $dati + ['globale' => 1])->assertSessionHasErrors('permessi.0');
        $this->actingAs($super)->post(route('api-keys.store'), $dati)->assertSessionHasErrors('permessi.0');
        $this->actingAs($super)->post(route('api-keys.store'), $dati + ['globale' => 1])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('api-tokens.store'), ['nome' => 'X', 'abilities' => ['associazioni:read']])->assertSessionHasErrors('abilities.0');
    }

    public function test_modifica_di_una_chiave_senza_cambiare_il_segreto(): void
    {
        $chiave = $this->chiave(['soci:read']);
        $prima = $chiave->only(['api_key_hash', 'api_key_prefix', 'associazione_id', 'attiva']);

        $this->actingAs($this->admin)->get(route('api-keys.edit', $chiave))->assertOk()->assertSee('value="soci:read"', false);
        $this->actingAs($this->admin)->put(route('api-keys.update', $chiave), ['nome' => 'n8n', 'permessi' => ['quote:read', 'soci:read'], 'scadenza' => OraItaliana::giorno()->addMonth()->toDateString(), 'globale' => 1, 'associazione_id' => 'altro', 'api_key' => 'altro'])
            ->assertRedirect(route('api-keys.index'))->assertSessionHasNoErrors();

        $chiave->refresh();
        $this->assertSame(['n8n', ['soci:read', 'quote:read'], OraItaliana::giorno()->addMonth()->toDateString()], [$chiave->nome, $chiave->permessi, $chiave->scadenza?->toDateString()]);
        $this->assertSame($prima, $chiave->only(array_keys($prima)));
        $this->assertFalse($chiave->isGlobale());
        $this->getJson('/api/v1/quote', ['X-API-Key' => 'prova'])->assertOk();
        // Il registro dice che cosa è cambiato
        $this->assertTrue(Activity::query()->where('subject_id', $chiave->id)->where('event', 'updated')->exists());

        // Scadenza tolta, e accesso totale da solo
        $this->actingAs($this->admin)->put(route('api-keys.update', $chiave), ['nome' => 'n8n', 'permessi' => ['soci:read', '*'], 'scadenza' => '']);
        $this->assertSame([['*'], null], [$chiave->refresh()->permessi, $chiave->scadenza]);
    }

    public function test_modifica_di_una_chiave_rifiutata(): void
    {
        $mia = $this->chiave(['soci:read']);
        $globale = $this->chiave(['soci:read'], true, 'globale');
        $altrui = $this->chiave(['soci:read'], false, 'altrui');
        $altrui->update(['associazione_id' => Associazione::factory()->create()->id]);
        $dati = ['nome' => 'X', 'permessi' => ['*']];
        $this->actingAs($this->admin);

        foreach ([$globale, $altrui] as $chiave) {
            $this->get(route('api-keys.edit', $chiave))->assertForbidden();
            $this->put(route('api-keys.update', $chiave), $dati)->assertForbidden();
        }
        $this->put(route('api-keys.update', $mia), ['nome' => 'X'])->assertSessionHasErrors('permessi');
        $this->put(route('api-keys.update', $mia), ['nome' => '', 'permessi' => ['tessere:write']])->assertSessionHasErrors(['nome', 'permessi.0']);
        $this->put(route('api-keys.update', $mia), ['nome' => 'X', 'permessi' => ['associazioni:read']])->assertSessionHasErrors('permessi.0');
        $this->assertSame(['soci:read'], $mia->fresh()->permessi);

        $this->actingAs(Utente::factory()->superAdmin()->create())->put(route('api-keys.update', $globale), ['nome' => 'X', 'permessi' => ['associazioni:read']])->assertSessionHasNoErrors();
        $this->assertTrue($globale->fresh()->isGlobale());
    }

    public function test_modifica_del_proprio_token(): void
    {
        $nuovo = $this->admin->createToken('Vecchio', ['soci:read'], now()->addDays(30));
        $token = $nuovo->accessToken;
        $hash = $token->token;

        $this->actingAs($this->admin)->get(route('api-tokens.edit', $token->id))->assertOk()->assertSee('Vecchio');
        $this->actingAs($this->admin)->put(route('api-tokens.update', $token->id), ['nome' => 'Nuovo', 'abilities' => ['quote:read'], 'scadenza' => OraItaliana::giorno()->addDays(60)->toDateString()])
            ->assertRedirect(route('api-keys.index'))->assertSessionHasNoErrors();

        $token->refresh();
        $this->assertSame(['Nuovo', ['quote:read'], $hash, OraItaliana::giorno()->addDays(60)->toDateString()], [$token->name, $token->abilities, $token->token, $token->expires_at?->toDateString()]);
        $voce = Activity::query()->where('log_name', 'sicurezza')->sole();
        $this->assertSame([['soci:read'], ['quote:read']], [$voce->properties['prima']['permessi'], $voce->properties['dopo']['permessi']]);
        $this->assertStringNotContainsString($hash, (string) $voce->toJson());
        // Nel registro la riga è della persona che usa il token
        $this->assertTrue($token->tokenable->is($voce->subject));

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/quote', ['Authorization' => 'Bearer '.$nuovo->plainTextToken])->assertOk();
        $this->getJson('/api/v1/soci', ['Authorization' => 'Bearer '.$nuovo->plainTextToken])->assertForbidden();
    }

    public function test_un_token_non_dura_mai_piu_di_un_anno_dalla_creazione(): void
    {
        $this->travelTo(OraItaliana::giorno()->addHours(10));
        $token = $this->admin->createToken('Lungo', ['soci:read'], now()->addDays(30))->accessToken;
        $limite = now()->addDays(365);
        $this->travel(20)->days();
        $salva = fn (?string $scadenza) => $this->actingAs($this->admin)->put(route('api-tokens.update', $token->id), ['nome' => 'Lungo', 'abilities' => ['soci:read'], 'scadenza' => $scadenza]);

        $salva($limite->copy()->addDay()->toDateString())->assertSessionHasErrors('scadenza');
        $salva(OraItaliana::oggi()->toDateString())->assertSessionHasErrors('scadenza');
        $salva($limite->toDateString())->assertSessionHasNoErrors();
        $this->assertSame($limite->toDateString(), $token->refresh()->expires_at?->toDateString());
        // Vuota: il massimo possibile, mai un anno da oggi
        $salva(null)->assertSessionHasNoErrors();
        $this->assertSame($limite->toDateString(), $token->refresh()->expires_at?->toDateString());
    }

    public function test_un_token_altrui_non_si_modifica_nemmeno_da_amministratore(): void
    {
        $token = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id])->createToken('Collega', ['soci:read'])->accessToken;

        foreach ([$this->admin, Utente::factory()->superAdmin()->create()] as $utente) {
            $this->actingAs($utente)->get(route('api-tokens.edit', $token->id))->assertNotFound();
            $this->actingAs($utente)->put(route('api-tokens.update', $token->id), ['nome' => 'X', 'abilities' => ['*']])->assertNotFound();
        }

        $this->assertSame(['soci:read'], PersonalAccessToken::query()->findOrFail($token->id)->abilities);
    }
}
