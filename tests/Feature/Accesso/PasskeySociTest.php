<?php

namespace Tests\Feature\Accesso;

use App\Mail\PasskeyAggiuntaMail;
use App\Models\Associazione;
use App\Models\PasskeySocio;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Esportazione\MappaDati;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Settings\AccessoSettings;
use App\Settings\ModuliSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\AutenticatoreFinto;
use Tests\TestCase;

/** Passkey dei soci: dalla registrazione sul telefono all'ingresso (#420). */
class PasskeySociTest extends TestCase
{
    use RefreshDatabase;

    private const SITO = 'https://soci.example.test';

    private Associazione $associazione;

    private Socio $socio;

    private AutenticatoreFinto $telefono;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        // L'indirizzo con una cartella: conta solo il dominio
        config(['passkeys.relying_party_id' => 'soci.example.test', 'passkeys.allowed_origins' => [self::SITO.'/gestionale']]);
        Mail::fake();
        $this->associazione = Associazione::factory()->create();
        AccessoSettings::per($this->associazione)->aggiorna(['passkey' => true]);
        $this->socio = $this->nuovoSocio($this->associazione);
        $this->telefono = new AutenticatoreFinto(self::SITO);
    }

    private function nuovoSocio(Associazione $associazione): Socio
    {
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $socio->forceFill(['password_hash' => Hash::make('segreta-123')])->save();

        return $socio->fresh();
    }

    private function registra(?Socio $socio = null, ?AutenticatoreFinto $telefono = null): TestResponse
    {
        $this->actingAs($socio ?? $this->socio, 'socio');
        $opzioni = $this->postJson(route('area-soci.passkey.registra.opzioni'), ['password' => 'segreta-123'])->assertOk()->json();

        return $this->postJson(route('area-soci.passkey.registra'), ['nome' => 'Telefono', 'credenziale' => ($telefono ?? $this->telefono)->crea($opzioni)]);
    }

    private function esci(): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
    }

    /** @return array<string, mixed> */
    private function opzioni(): array
    {
        return $this->postJson(route('area-soci.passkey.entra.opzioni'))->assertOk()->json();
    }

    /** @param  array<string, mixed>  $credenziale */
    private function entra(array $credenziale): TestResponse
    {
        return $this->postJson(route('area-soci.passkey.entra'), ['credenziale' => $credenziale]);
    }

    public function test_dal_profilo_all_ingresso_senza_password(): void
    {
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))->assertOk()->assertSee('id="passkey-aggiungi"', false)->assertSee('data-origine="'.self::SITO.'"', false);
        $this->registra()->assertCreated();
        $passkey = PasskeySocio::query()->sole();
        $this->assertSame([$this->associazione->id, $this->socio->id, 'Telefono', null], [$passkey->associazione_id, $passkey->socio_id, $passkey->name, $passkey->last_used_at]);
        Mail::assertSent(PasskeyAggiuntaMail::class, fn (PasskeyAggiuntaMail $m): bool => $m->hasTo($this->socio->email) && str_contains($m->render(), 'Telefono'));
        $this->get(route('area-soci.profilo'))->assertSee('mai usata');

        $this->esci();
        $this->get(route('area-soci.login'))->assertOk()->assertSee('Accedi con passkey');
        $this->entra($this->telefono->firma($this->opzioni()))->assertOk()->assertJsonPath('url', route('area-soci.dashboard'));
        $this->assertSame($this->socio->id, auth('socio')->id());
        $this->assertNotNull($passkey->fresh()->last_used_at);
        $this->assertDatabaseHas('accessi', ['guard' => 'socio', 'autenticabile_id' => $this->socio->id, 'esito' => 'login']);
        $this->get(route('area-soci.dashboard'))->assertOk();
    }

    public function test_le_opzioni_dicono_al_telefono_chi_e_e_dove(): void
    {
        $this->actingAs($this->socio, 'socio');
        $opzioni = $this->postJson(route('area-soci.passkey.registra.opzioni'), ['password' => 'segreta-123'])->json();
        $this->assertSame('soci.example.test', $opzioni['rp']['id']);
        $this->assertSame(config('app.name'), $opzioni['rp']['name']);
        // Chi è in più associazioni deve riconoscerla, qualunque dei due nomi mostri il telefono
        $this->assertStringContainsString($this->associazione->nome, $opzioni['user']['name']);
        $this->assertStringContainsString($this->associazione->nome, $opzioni['user']['displayName']);
        $this->assertStringNotContainsString($this->socio->id, base64_decode(strtr($opzioni['user']['id'], '-_', '+/')));
        $this->assertSame(['required', 'required'], [$opzioni['authenticatorSelection']['residentKey'], $opzioni['authenticatorSelection']['userVerification']]);
    }

    public function test_per_aggiungerla_serve_la_password_o_un_link_appena_usato(): void
    {
        $this->actingAs($this->socio, 'socio');
        foreach ([[], ['password' => 'sbagliata'], ['password' => ['segreta-123']]] as $corpo) {
            $this->postJson(route('area-soci.passkey.registra.opzioni'), $corpo)->assertUnprocessable()->assertJsonValidationErrors(['passkey', 'passkey_password']);
        }
        // Senza aver chiesto le opzioni non si salva niente
        $this->postJson(route('area-soci.passkey.registra'), ['credenziale' => $this->telefono->crea(['user' => ['id' => 'x'], 'rp' => ['id' => 'soci.example.test'], 'challenge' => 'x'])])->assertUnprocessable();
        $this->assertSame(0, PasskeySocio::query()->count());

        $this->withSession(['passkey_soci.conferma' => ['socio' => $this->socio->id, 'quando' => now()->subMinutes(11)->getTimestamp()]])->postJson(route('area-soci.passkey.registra.opzioni'))->assertUnprocessable();
        $this->withSession(['passkey_soci.conferma' => ['socio' => 'un-altro', 'quando' => now()->getTimestamp()]])->postJson(route('area-soci.passkey.registra.opzioni'))->assertUnprocessable();
        $this->withSession(['passkey_soci.conferma' => ['socio' => $this->socio->id, 'quando' => now()->getTimestamp()]])->postJson(route('area-soci.passkey.registra.opzioni'))->assertOk();
        // Il campo resta nella pagina, nascosto: se la conferma scade mentre è aperta, lo script lo mostra
        $campo = fn (): string => (string) preg_replace('/\s+/', ' ', Str::betweenFirst((string) $this->get(route('area-soci.profilo'))->assertOk()->getContent(), '<div data-password', 'autocomplete'));
        $this->assertStringStartsWith(' hidden', $campo());
        $this->assertStringNotContainsString('required', $campo());
        $this->travel(11)->minutes();
        $this->assertStringNotContainsString('hidden', $campo());
        $this->assertStringContainsString('name="password" required', $campo());
    }

    public function test_l_avviso_arriva_nella_lingua_del_socio(): void
    {
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => ['en']]);
        $this->socio->forceFill(['lingua' => 'en'])->save();
        $this->registra($this->socio->fresh())->assertCreated();
        Mail::assertSent(PasskeyAggiuntaMail::class, fn (PasskeyAggiuntaMail $m): bool => $m->locale === 'en' && $m->hasTo($this->socio->email) && str_contains($m->render(), 'Hello '));
    }

    public function test_risposte_vecchie_ripetute_o_di_un_altro_sito_non_entrano(): void
    {
        $this->registra()->assertCreated();
        $this->esci();
        $buona = $this->telefono->firma($this->opzioni());
        $this->entra($buona)->assertOk();
        $this->esci();

        $this->entra($buona)->assertUnprocessable();
        $this->opzioni();
        $this->entra($buona)->assertUnprocessable();
        $this->entra($this->telefono->firma($this->opzioni(), origine: 'https://soci.example.test.truffa.example'))->assertUnprocessable();
        $this->entra($this->telefono->firma($this->opzioni(), verificato: false))->assertUnprocessable();
        // Il contatore che torna indietro dice che la chiave è stata copiata
        $this->entra($this->telefono->firma($this->opzioni(), contatore: 1))->assertUnprocessable();
        $this->entra((new AutenticatoreFinto(self::SITO))->firma($this->opzioni()))->assertUnprocessable();
        $falsa = new AutenticatoreFinto(self::SITO);
        $falsa->id = $this->telefono->id;
        $this->entra($falsa->firma($this->opzioni(), contatore: 50))->assertUnprocessable();
        $this->entra(['id' => 'x', 'rawId' => 'x', 'type' => 'public-key', 'response' => ['a' => 'b']])->assertUnprocessable();
        $vecchia = $this->telefono->firma($this->opzioni(), contatore: 60);
        $this->travel(121)->seconds();
        $this->entra($vecchia)->assertUnprocessable();
        $this->assertFalse(auth('socio')->check());
        $this->assertDatabaseHas('accessi', ['guard' => 'socio', 'esito' => 'fallito']);

        $this->entra($this->telefono->firma($this->opzioni(), contatore: 61))->assertOk();
    }

    public function test_conta_se_il_socio_puo_ancora_entrare(): void
    {
        $this->registra()->assertCreated();
        $this->esci();
        $prova = fn (): TestResponse => $this->entra($this->telefono->firma($this->opzioni()));

        $this->socio->forceFill(['stato' => Socio::STATO_RADIATO])->saveQuietly();
        $prova()->assertUnprocessable();
        $this->assertDatabaseHas('accessi', ['guard' => 'socio', 'autenticabile_id' => $this->socio->id, 'esito' => 'fallito']);
        $this->socio->forceFill(['stato' => Socio::STATO_ATTIVO])->saveQuietly();
        $this->socio->delete();
        $prova()->assertUnprocessable();
        $this->socio->restore();

        // Un'altra associazione le usa, la sua le ha spente
        AccessoSettings::per(Associazione::factory()->create())->aggiorna(['passkey' => true]);
        AccessoSettings::per($this->associazione->fresh())->aggiorna(['passkey' => false]);
        $prova()->assertUnprocessable();
        // Spente, si possono ancora togliere
        $this->actingAs($this->socio->fresh(), 'socio')->get(route('area-soci.profilo'))->assertOk()->assertSee('Rimuovi Telefono')->assertDontSee('id="passkey-aggiungi"', false);
        $this->postJson(route('area-soci.passkey.registra.opzioni'), ['password' => 'segreta-123'])->assertNotFound();
    }

    public function test_spente_in_partenza_e_solo_dove_i_browser_le_permettono(): void
    {
        AccessoSettings::per($this->associazione)->aggiorna(['passkey' => false]);
        $this->get(route('area-soci.login'))->assertOk()->assertDontSee('Accedi con passkey');
        $this->postJson(route('area-soci.passkey.entra.opzioni'))->assertNotFound();

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.accesso'), ['passkey' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue(AccessoSettings::per($this->associazione->fresh())->passkey);
        $this->assertFalse(AccessoSettings::per($this->associazione->fresh())->link_email);
        foreach (['https://soci.example.test' => true, 'http://localhost:8000' => true, 'http://soci.example.test' => false, 'https://192.0.2.10' => false, 'https://[2001:db8::1]' => false, '' => false] as $url => $si) {
            config(['passkeys.allowed_origins' => [$url]]);
            $pagina = $this->get(route('area-soci.login'))->assertOk();
            $si ? $pagina->assertSee('Accedi con passkey') : $pagina->assertDontSee('Accedi con passkey');
        }
    }

    /** Nello stesso browser può essere aperto il pannello di un'altra associazione. */
    public function test_ogni_scheda_ha_la_sua_anche_con_il_pannello_di_un_altra_aperto(): void
    {
        $altra = Associazione::factory()->create();
        AccessoSettings::per($altra)->aggiorna(['passkey' => true]);
        $altroSocio = $this->nuovoSocio($altra);
        $altroTelefono = new AutenticatoreFinto(self::SITO);
        $this->registra()->assertCreated();
        $this->esci();
        $this->registra($altroSocio, $altroTelefono)->assertCreated();
        // Lo stesso identificativo non si registra due volte
        $stesso = new AutenticatoreFinto(self::SITO);
        $stesso->id = $this->telefono->id;
        $this->registra($altroSocio, $stesso)->assertUnprocessable();
        // E non si toglie quella di un altro
        $this->delete(route('area-soci.passkey.togli', $this->socio->passkeys()->sole()->getKey()), ['password' => 'segreta-123'])->assertNotFound();
        $this->esci();

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $this->actingAs($admin, 'web')->withSession(['associazione_id' => $altra->id]);
        $this->entra($this->telefono->firma($this->opzioni()))->assertOk();
        $this->assertSame([$this->socio->id, $admin->id], [auth('socio')->id(), auth('web')->id()]);
    }

    public function test_si_toglie_confermando_e_ce_n_e_un_massimo(): void
    {
        $this->registra()->assertCreated();
        $this->esci();
        $passkey = $this->socio->passkeys()->sole();
        $this->actingAs($this->socio, 'socio')->delete(route('area-soci.passkey.togli', $passkey->getKey()))->assertSessionHasErrors('passkey');
        $this->delete(route('area-soci.passkey.togli', $passkey->getKey()), ['password' => 'segreta-123'])->assertSessionHas('success');
        $this->assertSame(0, $this->socio->passkeys()->count());

        foreach (range(1, 10) as $n) {
            $this->socio->passkeys()->create(['name' => 'N'.$n, 'credential_id' => 'id-'.$n, 'credential' => []]);
        }
        $this->postJson(route('area-soci.passkey.registra.opzioni'), ['password' => 'segreta-123'])->assertUnprocessable()->assertJsonValidationErrors(['passkey' => 'Hai già 10 passkey']);
    }

    public function test_si_tolgono_con_la_password_la_cessazione_la_riduzione_e_l_unione(): void
    {
        $dai = fn (Socio $s) => $s->passkeys()->create(['name' => 'Telefono', 'credential_id' => 'id-'.uniqid(), 'credential' => []]);
        $dai($this->socio);
        $this->socio->update(['telefono' => '333 1234567']);
        $this->socio->update(['stato' => Socio::STATO_SOSPESO]);
        $this->assertSame(1, $this->socio->passkeys()->count(), 'Un sospeso può ancora entrare');
        $this->socio->forceFill(['password_hash' => Hash::make('nuova-123')])->save();
        $this->assertSame(0, $this->socio->passkeys()->count());

        $dai($this->socio);
        $this->socio->update(['stato' => Socio::STATO_RADIATO]);
        $this->assertSame(0, $this->socio->passkeys()->count());

        $ridotto = $this->nuovoSocio($this->associazione);
        $dai($ridotto);
        $dati = app(DatiPersonali::class)->socio($ridotto);
        $this->assertSame(['name', 'created_at', 'last_used_at'], array_keys($dati['passkey'][0]));
        app(AnonimizzaSocio::class)->riduci($ridotto);
        $this->assertSame(0, PasskeySocio::query()->where('socio_id', $ridotto->id)->count());

        [$principale, $doppia] = [$this->nuovoSocio($this->associazione), $this->nuovoSocio($this->associazione)];
        $dai($doppia);
        $esito = app(MergeSociService::class)->merge($principale, $doppia);
        $this->assertSame(0, PasskeySocio::query()->count());
        $this->assertStringContainsString('passkey', implode(' ', $esito['avvisi']));
        $this->assertArrayHasKey('passkey_soci', MappaDati::ESCLUSE);
    }
}
