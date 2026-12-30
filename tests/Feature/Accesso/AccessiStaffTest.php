<?php

namespace Tests\Feature\Accesso;

use App\Models\Accesso;
use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\SessioneStaff;
use App\Models\Utente;
use App\Notifications\Auth\DoppioFattoreRichiestoNotification;
use App\Notifications\Auth\NuovoDispositivoNotification;
use App\Notifications\Struttura\CaricaCambiataNotification;
use App\Services\Accesso\ObbligoDoppioFattore;
use App\Services\Accesso\SessioniStaff;
use App\Services\Privacy\DatiPersonali;
use App\Settings\SicurezzaStaffSettings;
use App\Support\Dispositivo;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Accessi dello staff: doppio fattore chiesto dall'associazione, avviso per i
 * dispositivi mai visti, «Dove sei connesso» e avviso al presidente.
 */
class AccessiStaffTest extends TestCase
{
    use RefreshDatabase;

    private const CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/19.0 Mobile/15E148 Safari/604.1';

    private const PASSWORD = 'Password-di-prova-2026';

    /** @var array<string, array<string, string>> cookie di ogni browser, come li ha ricevuti */
    private array $browser = [];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        // Sessioni vere: due browser hanno due cookie e due righe
        config(['session.driver' => 'database']);
        Notification::fake();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
    }

    private function operatore(string ...$cariche): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'password_hash' => self::PASSWORD]);
        $utente->syncRoles(array_map(fn (string $r) => Role::findOrCreate($r, 'web'), [Utente::RUOLO_OPERATORE, ...$cariche]));

        return $utente;
    }

    private function amministratore(): Utente
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'password_hash' => self::PASSWORD]);
        $utente->assignRole(Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web'));

        return $utente;
    }

    /** @param  list<string>  $ruoli */
    private function chiediDoppioFattore(array $ruoli): void
    {
        $this->associazione->impostazioni(SicurezzaStaffSettings::class)->aggiorna(['doppio_fattore_ruoli' => $ruoli]);
        app(ObbligoDoppioFattore::class)->allineaTutti($this->associazione);
    }

    private function attivaDoppioFattore(Utente $utente): void
    {
        $utente->forceFill(['two_factor_secret' => encrypt('SEGRETO2FA'), 'two_factor_confirmed_at' => now()])->save();
    }

    /** @param  array<string, mixed>  $dati */
    private function da(string $browser, string $metodo, string $url, array $dati = [], string $ip = '203.0.113.7'): TestResponse
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();
        Cookie::flushQueuedCookies();

        $risposta = $this->call($metodo, $url, $dati, $this->browser[$browser] ?? [], [], [
            'REMOTE_ADDR' => $ip,
            'HTTP_USER_AGENT' => str_starts_with($browser, 'iphone') ? self::IPHONE : self::CHROME,
        ]);
        foreach ($risposta->headers->getCookies() as $cookie) {
            $this->browser[$browser][$cookie->getName()] = (string) $cookie->getValue();
        }

        return $risposta;
    }

    private function entra(string $browser, Utente $utente, bool $ricordami = false): TestResponse
    {
        return $this->da($browser, 'POST', '/login', ['email' => $utente->email, 'password' => self::PASSWORD] + ($ricordami ? ['remember' => '1'] : []))
            ->assertRedirect();
    }

    // ---- Doppio fattore ----

    public function test_in_partenza_non_chiede_niente_a_nessuno(): void
    {
        $utente = $this->amministratore();

        $this->actingAs($utente)->get('/dashboard')->assertOk()->assertDontSee('data-avviso-doppio-fattore', false);
        $this->assertNull($utente->fresh()->obbligo_2fa_dal);
        $this->actingAs($utente)->get(route('ruoli.index'))->assertOk()->assertSee('Doppio fattore obbligatorio')
            ->assertSee('id="fattore-presidente" checked', false)
            ->assertSee('id="fattore-tesoriere" checked', false)
            ->assertDontSee('name="doppio_fattore" value="1" checked', false);
        Notification::assertNothingSent();
    }

    public function test_dal_salvataggio_alla_pagina_di_attivazione(): void
    {
        $this->travelTo('2027-01-10 09:00:00');
        $admin = $this->amministratore();
        $tesoriere = $this->operatore('tesoriere');
        $segretario = $this->operatore('segretario');

        $this->actingAs($admin)->put(route('ruoli.sicurezza'), ['doppio_fattore' => '1', 'doppio_fattore_ruoli' => ['presidente', 'tesoriere']])
            ->assertRedirect(route('ruoli.index'))->assertSessionHasNoErrors();
        Notification::assertSentTo($tesoriere, DoppioFattoreRichiestoNotification::class, fn ($n): bool => $n->entro === '24/01/2027'
            && str_contains((string) $n->toMail($tesoriere)->render(), '24/01/2027'));
        Notification::assertNotSentTo([$admin, $segretario], DoppioFattoreRichiestoNotification::class);
        $this->actingAs($admin)->get(route('ruoli.index'))->assertSee('entro il 24/01/2027');

        // Nei giorni di tolleranza lavora, con la data davanti
        $this->actingAs($tesoriere->fresh())->get('/dashboard')->assertOk()->assertSee('24/01/2027');
        $this->travelTo('2027-01-24 22:30:00'); // le 23:30 dell'ultimo giorno in Italia
        $this->actingAs($tesoriere->fresh())->get('/dashboard')->assertOk();

        $this->travelTo('2027-01-24 23:30:00');
        $this->actingAs($tesoriere->fresh())->get('/dashboard')->assertRedirect(route('profile.show'));
        $this->getJson('/dashboard')->assertForbidden();
        $this->delete(route('profile.dispositivi.chiudi-tutti'))->assertRedirect(route('profile.show'));
        $this->get(route('profile.dati'))->assertRedirect(route('profile.show'));
        $this->get(route('profile.show'))->assertOk()->assertSee('il tempo per attivarlo è finito')->assertSee(route('two-factor.enable'))
            ->assertDontSee('Dove sei connesso')->assertDontSee('name="current_password"', false);
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        // Il sito e le pagine da link restano aperti: chi ha una carica è anche socio
        $this->get(route('pubblico.eventi.index', $this->associazione->slug))->assertOk();
        $this->get(route('verifica-documento.show'))->assertOk();
        $this->assertStringNotContainsString('/profilo', (string) $this->get('/area-soci/quote')->headers->get('Location'));
        $this->get(route('password.confirm'))->assertOk();
        $this->post(route('two-factor.enable'))->assertRedirect(route('password.confirm'));
        $this->post(route('logout'))->assertRedirect();
        $this->assertGuest('web');

        // Gli altri non se ne accorgono
        $this->actingAs($segretario->fresh())->get('/dashboard')->assertOk();

        // Attivato: torna tutto
        $this->attivaDoppioFattore($tesoriere);
        $this->actingAs($tesoriere->fresh())->get('/dashboard')->assertOk()->assertDontSee('24/01/2027');
        Notification::assertSentToTimes($tesoriere, DoppioFattoreRichiestoNotification::class, 1);
    }

    public function test_i_giorni_si_contano_per_persona(): void
    {
        $this->travelTo('2027-01-10 09:00:00');
        $this->chiediDoppioFattore(['tesoriere']);
        $admin = $this->amministratore();
        $utente = $this->operatore();

        $this->travelTo('2027-03-01 09:00:00');
        $this->actingAs($admin)->put(route('ruoli.update', $utente), ['ruoli' => ['tesoriere']])->assertRedirect(route('ruoli.index'));
        $this->assertSame('15/03/2027', app(ObbligoDoppioFattore::class)->scadenza($utente->fresh())?->format('d/m/Y'));

        // Perde la carica: libero. La riprende: il conto riparte
        $this->actingAs($admin)->put(route('ruoli.update', $utente), ['ruoli' => ['segretario']])->assertRedirect(route('ruoli.index'));
        $this->assertNull($utente->fresh()->obbligo_2fa_dal);
        $this->travelTo('2027-04-01 09:00:00');
        $this->actingAs($admin)->put(route('ruoli.update', $utente), ['ruoli' => ['tesoriere']])->assertRedirect(route('ruoli.index'));
        $this->assertSame('15/04/2027', app(ObbligoDoppioFattore::class)->scadenza($utente->fresh())?->format('d/m/Y'));
    }

    public function test_api_e_calendario_non_aggirano_l_obbligo(): void
    {
        $tesoriere = $this->operatore('tesoriere');
        $token = $tesoriere->createToken('prova', ['soci:read'])->plainTextToken;
        $feed = CalendarioFeedToken::genera($tesoriere, $this->associazione->id);
        $this->chiediDoppioFattore(['tesoriere']);

        $chiama = function () use ($token): TestResponse {
            Auth::forgetGuards();

            return $this->withToken($token)->getJson('/api/v1/soci');
        };
        $prima = $chiama();
        $this->assertNotSame('two_factor_required', $prima->json('code'));
        $this->get(route('calendario-personale.feed', $feed))->assertOk();

        $this->travel(16)->days();
        $chiama()->assertForbidden()->assertJsonPath('code', 'two_factor_required');
        $this->get(route('calendario-personale.feed', $feed))->assertNotFound();
    }

    public function test_recupero_da_riga_di_comando(): void
    {
        $tesoriere = $this->operatore('tesoriere');
        $this->attivaDoppioFattore($tesoriere);
        $this->chiediDoppioFattore(['tesoriere']);
        Notification::assertNothingSentTo($tesoriere);
        $this->travel(30)->days();

        $this->artisan('admin:recupera-accesso', ['email' => $tesoriere->email, '--azzera-2fa' => true, '--no-interaction' => true])
            ->expectsOutputToContain('dovrà riattivarla')->assertSuccessful();

        // Entra con la sola password e arriva dove può riattivarlo
        $this->entra('chrome', $tesoriere);
        $this->da('chrome', 'GET', '/dashboard')->assertRedirect(route('profile.show'));
        $this->da('chrome', 'GET', '/profilo')->assertOk()->assertSee(route('two-factor.enable'));
    }

    public function test_solo_chi_gestisce_i_ruoli_cambia_la_sicurezza(): void
    {
        $dati = ['doppio_fattore' => '1', 'doppio_fattore_ruoli' => ['tesoriere']];
        $this->actingAs($this->operatore('presidente'))->put(route('ruoli.sicurezza'), $dati)->assertForbidden();

        $admin = $this->amministratore();
        $this->actingAs($admin)->put(route('ruoli.sicurezza'), ['doppio_fattore' => '1'])->assertSessionHasErrors('doppio_fattore_ruoli');
        $this->actingAs($admin)->put(route('ruoli.sicurezza'), ['doppio_fattore' => '1', 'doppio_fattore_ruoli' => ['super_admin']])->assertSessionHasErrors('doppio_fattore_ruoli.0');
        $this->assertSame([], SicurezzaStaffSettings::per($this->associazione)->doppio_fattore_ruoli);

        // Vale per la propria associazione e basta
        $altra = Associazione::factory()->create();
        $this->actingAs($admin)->put(route('ruoli.sicurezza'), $dati + ['associazione_id' => $altra->id])->assertSessionHasNoErrors();
        $this->assertSame(['tesoriere'], SicurezzaStaffSettings::per($this->associazione)->doppio_fattore_ruoli);
        $this->assertSame([], SicurezzaStaffSettings::per($altra)->doppio_fattore_ruoli);
    }

    // ---- Dispositivi ----

    public function test_un_email_sola_per_un_dispositivo_mai_visto(): void
    {
        $utente = $this->amministratore();

        $this->entra('chrome', $utente);
        Notification::assertNothingSentTo($utente); // primo accesso in assoluto

        $this->da('chrome', 'POST', '/logout');
        $this->entra('chrome', $utente);
        Notification::assertNothingSentTo($utente);

        $this->entra('iphone', $utente);
        $this->da('iphone', 'POST', '/logout');
        $this->entra('iphone', $utente);
        Notification::assertSentToTimes($utente, NuovoDispositivoNotification::class, 1);
        Notification::assertSentTo($utente, NuovoDispositivoNotification::class, function (NuovoDispositivoNotification $n) use ($utente): bool {
            $testo = (string) $n->toMail($utente)->render();

            return str_contains($testo, 'Safari su iPhone') && str_contains($testo, '203.0.113.7');
        });
    }

    public function test_dopo_l_aggiornamento_i_dispositivi_gia_usati_non_mandano_email(): void
    {
        $utente = $this->amministratore();
        foreach ([self::CHROME, self::IPHONE] as $agente) {
            DB::table('accessi')->insert(['id' => (string) Str::uuid(), 'associazione_id' => $this->associazione->id, 'autenticabile_type' => $utente->getMorphClass(),
                'autenticabile_id' => $utente->id, 'guard' => 'web', 'esito' => 'login', 'user_agent' => $agente, 'created_at' => now()->subMonth()]);
        }

        $this->entra('chrome', $utente);
        $this->travel(2)->days();
        $this->entra('iphone', $utente);
        Notification::assertNothingSentTo($utente);

        // Chiuso a distanza: chi rientra da lì fa partire l'email anche nei primi giorni
        $iphone = SessioneStaff::query()->di($utente)->where('descrizione', 'Safari su iPhone')->firstOrFail();
        $this->entra('chrome', $utente);
        $this->da('chrome', 'DELETE', '/profilo/dispositivi/'.$iphone->id)->assertRedirect(route('profile.show').'#dispositivi');
        $this->da('iphone', 'GET', '/dashboard')->assertRedirect(route('login'));
        $this->entra('iphone', $utente);
        Notification::assertSentToTimes($utente, NuovoDispositivoNotification::class, 1);

        // Finito il passaggio un altro iPhone è un dispositivo nuovo
        $this->travel(60)->days();
        $this->entra('iphone-2', $utente);
        Notification::assertSentToTimes($utente, NuovoDispositivoNotification::class, 2);
    }

    public function test_dopo_dodici_mesi_senza_accessi_il_dispositivo_torna_mai_visto(): void
    {
        $utente = $this->amministratore();
        $this->entra('chrome', $utente);
        $this->travel(13)->months();
        $this->artisan('log:pulisci')->assertSuccessful();
        $this->assertSame(0, SessioneStaff::query()->di($utente)->count());
        // Anche il registro degli accessi si è svuotato: che era già entrato lo dice last_login
        $this->assertSame(0, Accesso::allTenants()->where('autenticabile_id', $utente->id)->count());

        $this->entra('chrome', $utente);
        Notification::assertSentToTimes($utente, NuovoDispositivoNotification::class, 1);
    }

    /** @return array<string, array{bool}> */
    public static function ricordami(): array
    {
        return ['sessione normale' => [false], 'con «Ricordami»' => [true]];
    }

    #[DataProvider('ricordami')]
    public function test_chiudere_un_dispositivo_lo_fa_uscire_davvero(bool $ricordami): void
    {
        $utente = $this->amministratore();
        $this->entra('chrome', $utente);
        $this->entra('iphone', $utente, $ricordami);
        $this->da('iphone', 'GET', '/dashboard')->assertOk();
        $copia = $this->browser['iphone'];

        $this->da('chrome', 'GET', '/profilo')->assertOk()->assertSee('Safari su iPhone')->assertSee('Questo dispositivo')->assertSee('203.0.113.7');
        $iphone = SessioneStaff::query()->di($utente)->where('descrizione', 'Safari su iPhone')->firstOrFail();
        $this->da('chrome', 'DELETE', '/profilo/dispositivi/'.$iphone->id)->assertRedirect(route('profile.show').'#dispositivi');

        $this->da('iphone', 'GET', '/dashboard')->assertRedirect(route('login'));
        $this->da('iphone', 'GET', '/dashboard')->assertRedirect(route('login'));
        // Neanche rimettendo i cookie di prima, né con il solo «Ricordami»
        $this->browser['copia'] = $copia;
        $this->da('copia', 'GET', '/dashboard')->assertRedirect(route('login'));
        $this->browser['copia'] = array_filter($copia, fn (string $nome): bool => str_starts_with($nome, 'remember_'), ARRAY_FILTER_USE_KEY);
        $this->assertCount($ricordami ? 1 : 0, $this->browser['copia']);
        $this->da('copia', 'GET', '/dashboard')->assertRedirect(route('login'));

        $this->da('chrome', 'GET', '/dashboard')->assertOk();
        $this->da('chrome', 'GET', '/profilo')->assertDontSee('Safari su iPhone');

        // Chi rientra da lì scrive la password, e la sessione di prima resta morta
        $this->entra('iphone', $utente);
        $this->da('iphone', 'GET', '/dashboard')->assertOk();
        $this->browser['copia'] = $copia;
        $this->da('copia', 'GET', '/dashboard')->assertRedirect(route('login'));
    }

    public function test_chiude_tutti_gli_altri_ma_non_se_stesso_ne_quelli_di_altri(): void
    {
        $utente = $this->amministratore();
        $collega = $this->amministratore();
        $this->entra('chrome', $utente);
        $this->entra('iphone', $utente);
        $this->entra('iphone-2', $utente);
        $this->entra('chrome-collega', $collega);

        $sua = SessioneStaff::query()->di($collega)->firstOrFail();
        $questa = SessioneStaff::query()->di($utente)->where('descrizione', 'Chrome su Windows')->firstOrFail();
        $this->da('chrome', 'DELETE', '/profilo/dispositivi/'.$sua->id)->assertNotFound();
        $this->da('chrome', 'DELETE', '/profilo/dispositivi/'.$questa->id)->assertNotFound();

        $this->da('chrome', 'DELETE', '/profilo/dispositivi')->assertRedirect(route('profile.show').'#dispositivi');
        $this->da('iphone', 'GET', '/dashboard')->assertRedirect(route('login'));
        $this->da('iphone-2', 'GET', '/dashboard')->assertRedirect(route('login'));
        $this->da('chrome', 'GET', '/dashboard')->assertOk();
        $this->da('chrome-collega', 'GET', '/dashboard')->assertOk();
    }

    public function test_le_sessioni_aperte_prima_dell_aggiornamento_restano_aperte(): void
    {
        $utente = $this->amministratore();
        $this->entra('chrome', $utente);
        SessioneStaff::query()->delete();
        $sessione = DB::table('sessions')->first();
        $dati = json_decode((string) base64_decode((string) $sessione->payload), true);
        $this->assertArrayHasKey(SessioniStaff::SESSIONE, $dati);
        unset($dati[SessioniStaff::SESSIONE]);
        DB::table('sessions')->where('id', $sessione->id)->update(['payload' => base64_encode((string) json_encode($dati))]);

        $this->da('chrome', 'GET', '/dashboard')->assertOk();
        $this->da('chrome', 'GET', '/dashboard')->assertOk();
        $this->assertSame(1, SessioneStaff::query()->di($utente)->aperte()->count());
        Notification::assertNothingSentTo($utente);
    }

    public function test_uscita_e_cambio_password_chiudono_le_righe(): void
    {
        $utente = $this->amministratore();
        $this->entra('chrome', $utente);
        $this->entra('iphone', $utente);
        $this->da('chrome', 'POST', '/logout');
        $this->assertSame(['Safari su iPhone'], SessioneStaff::query()->di($utente)->aperte()->pluck('descrizione')->all());

        $utente->fresh()->update(['password_hash' => 'Un-altra-password-2026']);
        $this->assertSame(0, SessioneStaff::query()->di($utente)->aperte()->count());
    }

    public function test_i_miei_dati_e_la_conservazione(): void
    {
        $utente = $this->amministratore();
        $collega = $this->amministratore();
        $this->entra('iphone-collega', $collega);
        $this->entra('chrome', $utente);

        $dati = $this->da('chrome', 'GET', '/profilo/dati-personali')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="i-miei-dati.json"')->json();
        $this->assertSame($utente->email, $dati['profilo']['email']);
        $this->assertSame(['Chrome su Windows'], array_column($dati['dispositivi'], 'descrizione'));
        $this->assertCount(1, $dati['accessi']);
        $this->assertStringNotContainsString(SessioneStaff::query()->di($utente)->firstOrFail()->dispositivo, (string) json_encode(app(DatiPersonali::class)->utente($utente)));

        SessioneStaff::query()->di($collega)->update(['ultimo_uso_at' => now()->subMonths(13)]);
        $this->artisan('log:pulisci')->assertSuccessful();
        $this->assertSame([$utente->id], SessioneStaff::query()->pluck('utente_id')->all());
    }

    #[DataProvider('agenti')]
    public function test_descrive_il_dispositivo(?string $agente, string $atteso): void
    {
        $this->assertSame($atteso, Dispositivo::descrizione($agente));
    }

    /** @return array<string, array{?string, string}> */
    public static function agenti(): array
    {
        return [
            'chrome' => [self::CHROME, 'Chrome su Windows'],
            'edge' => [self::CHROME.' Edg/143.0.0.0', 'Edge su Windows'],
            'iphone' => [self::IPHONE, 'Safari su iPhone'],
            'firefox' => ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Firefox su Linux'],
            'niente' => [null, 'Browser sconosciuto su sistema sconosciuto'],
            'testo ostile' => ['<script>alert(1)</script>', 'Browser sconosciuto su sistema sconosciuto'],
        ];
    }

    // ---- Avviso al presidente ----

    public function test_il_presidente_sa_dei_cambi_di_carica_solo_se_lo_chiede(): void
    {
        $admin = $this->amministratore();
        $presidente = $this->operatore('presidente');
        $utente = $this->operatore();
        $utente->update(['nome' => '[Clicca](https://male.example)', 'cognome' => 'Rossi']);

        $this->actingAs($admin)->put(route('ruoli.update', $utente), ['ruoli' => ['tesoriere']])->assertRedirect(route('ruoli.index'));
        Notification::assertNothingSent();

        $this->put(route('ruoli.sicurezza'), ['avvisa_cariche' => '1'])->assertSessionHasNoErrors();
        $this->put(route('ruoli.update', $utente), ['ruoli' => ['tesoriere']])->assertRedirect(route('ruoli.index')); // uguale: niente
        Notification::assertNothingSent();

        $this->put(route('ruoli.update', $utente), ['ruoli' => ['segretario']])->assertRedirect(route('ruoli.index'));
        Notification::assertSentToTimes($presidente, CaricaCambiataNotification::class, 1);
        Notification::assertNotSentTo([$admin, $utente], CaricaCambiataNotification::class);
        Notification::assertSentTo($presidente, CaricaCambiataNotification::class, function (CaricaCambiataNotification $n) use ($presidente): bool {
            $testo = (string) $n->toMail($presidente)->render();

            return str_contains($testo, 'Tesoriere') && str_contains($testo, 'Segretario') && ! str_contains($testo, 'href="https://male.example"');
        });

        // Chi perde la presidenza lo viene a sapere
        $this->put(route('ruoli.update', $presidente), ['ruoli' => ['segretario']])->assertRedirect(route('ruoli.index'));
        Notification::assertSentToTimes($presidente, CaricaCambiataNotification::class, 2);
    }

    public function test_nuovo_amministratore_avvisa_il_presidente(): void
    {
        $presidente = $this->operatore('presidente');
        $this->associazione->impostazioni(SicurezzaStaffSettings::class)->aggiorna(['avvisa_cariche' => true, 'doppio_fattore_ruoli' => ['admin_associazione']]);

        $this->actingAs(Utente::factory()->superAdmin()->create())->post(route('amministratori.store'), [
            'nome' => 'Nuovo', 'cognome' => 'Amministratore', 'email' => 'nuovo-admin@example.com', 'ruolo' => 'admin_associazione',
            'associazione_id' => $this->associazione->id, 'password' => 'Una-Password-Lunga-2026!',
        ])->assertSessionHasNoErrors()->assertRedirect();

        Notification::assertSentTo($presidente, CaricaCambiataNotification::class, fn (CaricaCambiataNotification $n): bool => $n->prima === '' && $n->persona === 'Nuovo Amministratore');
        $nuovo = Utente::query()->where('email', 'nuovo-admin@example.com')->firstOrFail();
        $this->assertNotNull($nuovo->obbligo_2fa_dal);
        Notification::assertSentTo($nuovo, DoppioFattoreRichiestoNotification::class);
    }
}
