<?php

namespace Tests\Feature\Sicurezza;

use App\Models\Associazione;
use App\Models\Utente;
use App\Services\Accesso\AccessoGoogle;
use App\Services\Accesso\AccessoOidc;
use App\Services\Accesso\ClienteOidc;
use App\Services\Accesso\SenzaPassword;
use App\Services\Plugin\GestionePlugin;
use App\Services\Plugin\Manifesto;
use App\Services\Sistema\EnvEditor;
use App\Services\Update\UpdateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\CodiceDiVerificaFinto;
use Tests\Feature\Auth\EnvDiProva;
use Tests\Feature\Auth\ProviderOidcFinto;
use Tests\TestCase;

/** Azioni del super admin che cambiano il server: una sessione lasciata aperta non basta (#386). */
class ConfermaPrivilegiTest extends TestCase
{
    use CodiceDiVerificaFinto, EnvDiProva, ProviderOidcFinto, RefreshDatabase;

    private const EMAIL = [
        'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => '1', 'MAIL_SCHEME' => '', 'MAIL_USERNAME' => 'posta',
        'MAIL_FROM_ADDRESS' => 'noreply@example.com', 'MAIL_FROM_NAME' => 'Prova',
    ];

    private Utente $super;

    /** Quante volte il pacchetto è stato applicato davvero; null finché il servizio è quello vero. */
    private ?int $applicati = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparaEnv();
        $this->super = Utente::factory()->superAdmin()->create();
        $this->actingAs($this->super);
    }

    /** @return array<string, array{string}> */
    public static function azioni(): array
    {
        return ['impostazioni' => ['impostazioni'], 'pacchetto' => ['pacchetto'], 'plugin' => ['plugin']];
    }

    #[DataProvider('azioni')]
    public function test_chi_ha_la_verifica_in_due_passaggi_scrive_password_e_codice(string $azione): void
    {
        $this->conCodice($this->super);
        $this->actingAs($this->super->fresh());

        $this->esegui($azione, [], 0)->assertSessionHasErrors('password');
        $this->esegui($azione, ['password' => 'password'], 0)->assertSessionHasErrors('codice');
        $this->esegui($azione, ['password' => 'sbagliata', 'codice' => '123456'], 0)->assertSessionHasErrors('codice');
        $this->esegui($azione, ['password' => 'password', 'codice' => '000000'], 0)->assertSessionHasErrors('codice');
        $this->esegui($azione, ['password' => 'password', 'codice' => '123 456'], 1)->assertSessionHasNoErrors();
    }

    #[DataProvider('azioni')]
    public function test_dove_non_e_obbligatoria_chi_non_l_ha_attiva_conferma_con_la_password(string $azione): void
    {
        $this->esegui($azione, [], 0)->assertSessionHasErrors('password');
        $this->esegui($azione, ['password' => 'sbagliata'], 0)->assertSessionHasErrors(['password' => 'Password non corretta.']);
        $this->esegui($azione, ['password' => 'password'], 1)->assertSessionHasNoErrors();
    }

    public function test_dopo_cinque_password_sbagliate_si_aspetta(): void
    {
        foreach (range(1, 5) as $i) {
            $this->esegui('plugin', ['password' => 'sbagliata'], 0)->assertSessionHasErrors('password');
        }

        $this->esegui('plugin', ['password' => 'password'], 0)->assertSessionHasErrors(['codice' => 'Troppi tentativi: riprova tra qualche minuto.']);
    }

    public function test_il_codice_si_salta_solo_per_il_super_admin_e_solo_se_non_e_obbligatorio(): void
    {
        $basta = fn (Utente $u): bool => app(SenzaPassword::class)->bastaSenzaCodice($u->fresh());

        $this->assertTrue($basta($this->super));
        config(['sicurezza.super_admin_2fa_obbligatoria' => true]);
        $this->assertFalse($basta($this->super));
        config(['sicurezza.super_admin_2fa_obbligatoria' => false]);
        $this->assertFalse($basta(Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id])));
        $this->conCodice($this->super);
        $this->assertFalse($basta($this->super));
    }

    public function test_chi_entra_solo_con_l_sso_rifa_l_accesso(): void
    {
        $this->accendiOidc();
        app(AccessoOidc::class)->collega($this->super, self::SUB, '');
        $this->super->forceFill(['senza_password' => true])->save();
        $this->actingAs($this->super->fresh());

        $this->get('/impostazioni-sistema/generale')->assertOk()->assertSee('Conferma con Faro ID')->assertDontSee('name="codice"', false)->assertDontSee('name="password"', false);
        $this->esegui('impostazioni', [], 0)->assertSessionHasErrors(['codice' => 'Prima conferma la tua identità con Faro ID.']);

        $this->withSession([SenzaPassword::SESSIONE => ['utente' => $this->super->id, 'quando' => now()->getTimestamp()]]);
        $this->get('/impostazioni-sistema/generale')->assertOk()->assertSee('Hai appena rifatto l\'accesso', false)->assertDontSee('name="codice"', false);
        $this->esegui('impostazioni', [], 1)->assertSessionHasNoErrors();
    }

    /** Google non sa chiedere di nuovo l'accesso: senza il codice non resterebbe nessuna prova. */
    public function test_chi_entra_solo_con_google_deve_attivare_il_codice(): void
    {
        config(['services.oidc.client_id' => null, 'services.google' => ['client_id' => 'prova.apps', 'client_secret' => Crypt::encryptString('segreto'), 'domini' => 'faro.it']]);
        app(AccessoGoogle::class)->collega($this->super, '123', '');
        $this->super->forceFill(['senza_password' => true])->save();
        $this->actingAs($this->super->fresh());

        $this->esegui('impostazioni', [], 0)->assertSessionHasErrors(['codice' => 'Attiva prima la verifica in due passaggi dal tuo profilo.']);

        $this->conCodice($this->super);
        $this->actingAs($this->super->fresh());
        $this->esegui('impostazioni', ['codice' => '123456'], 1)->assertSessionHasNoErrors();
    }

    /** Un codice vale una volta sola: non si consuma su un campo compilato male. */
    public function test_un_errore_di_compilazione_non_consuma_il_codice(): void
    {
        $this->conCodice($this->super);
        $this->actingAs($this->super->fresh());

        $this->put('/impostazioni-sistema/generale', ['APP_URL' => 'ftp://no', 'password' => 'password', 'codice' => '000000'])
            ->assertSessionHasErrors('APP_URL')->assertSessionDoesntHaveErrors('codice');
        $this->post('/aggiornamenti/carica', ['pacchetto' => UploadedFile::fake()->create('x.txt', 10), 'password' => 'password', 'codice' => '000000'])
            ->assertSessionHasErrors('pacchetto')->assertSessionDoesntHaveErrors('codice');
    }

    public function test_password_e_codice_non_restano_nella_sessione(): void
    {
        $this->put('/impostazioni-sistema/database', ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => 'x', 'DB_USERNAME' => 'root', 'DB_PASSWORD' => 'segreto-db', 'password' => 'password', 'codice' => '654321'])
            ->assertSessionHas('error')->assertSessionHasInput('DB_HOST', '127.0.0.1');

        $this->assertSame([], array_intersect_key((array) session('_old_input'), array_flip(['password', 'codice', 'DB_PASSWORD'])));
    }

    public function test_i_segreti_scritti_non_restano_nella_sessione_se_la_conferma_non_riesce(): void
    {
        $this->put('/impostazioni-sistema/email', ['MAIL_PASSWORD' => 'segretissima', 'password' => 'sbagliata'] + self::EMAIL)
            ->assertSessionHasErrors('password')->assertSessionHasInput('MAIL_HOST', '127.0.0.1');

        $this->assertStringNotContainsString('segretissima', (string) json_encode(session()->all()));
        $this->assertStringNotContainsString('sbagliata', (string) json_encode(session('_old_input')));
    }

    /** Da una sessione aperta basterebbe un secondo super admin per aggirare tutte le altre conferme. */
    public function test_creare_o_cambiare_un_super_admin_chiede_la_conferma(): void
    {
        $associazione = Associazione::factory()->create();
        $staff = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $altro = Utente::factory()->superAdmin()->create();
        $dati = ['nome' => 'Eva', 'cognome' => 'Nova', 'email' => 'eva@example.com', 'password' => 'Lampione-Viola-Treno-42', 'ruolo' => Utente::RUOLO_SUPER_ADMIN];
        $conferma = ['conferma_password' => 'password'];

        // La password del modulo è quella della persona nuova, non la conferma
        $this->post('/amministratori', $dati)->assertSessionHasErrors('conferma_password');
        $this->post('/amministratori', $dati + ['conferma_password' => 'sbagliata'])->assertSessionHasErrors('conferma_password');
        $this->assertDatabaseMissing('utenti', ['email' => 'eva@example.com']);
        $this->put('/amministratori/'.$staff->id, $dati)->assertSessionHasErrors('conferma_password');
        $this->put('/amministratori/'.$altro->id, $dati)->assertSessionHasErrors('conferma_password');
        $this->put('/amministratori/'.$altro->id, ['ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'associazione_id' => $associazione->id] + $dati)->assertSessionHasErrors('conferma_password');
        $this->assertTrue($altro->fresh()->isSuperAdmin());
        $this->assertFalse($staff->fresh()->isSuperAdmin());

        $this->put('/amministratori/'.$altro->id, $dati + $conferma)->assertSessionHasNoErrors();
        $this->post('/amministratori', ['email' => 'ivo@example.com'] + $dati + $conferma)->assertSessionHasNoErrors();
        $this->assertTrue(Utente::query()->where('email', 'ivo@example.com')->sole()->isSuperAdmin());

        // Per chi lavora in un'associazione non cambia niente
        $this->post('/amministratori', ['email' => 'leo@example.com', 'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'associazione_id' => $associazione->id] + $dati)->assertSessionHasNoErrors();
        $this->get('/amministratori')->assertOk()->assertSee('name="conferma_password"', false)->assertDontSee('name="conferma_password" required', false);
    }

    public function test_la_prova_dell_email_non_manda_la_password_salvata_a_un_altro_server(): void
    {
        $this->withoutMiddleware(ThrottleRequests::class);
        app(EnvEditor::class)->write(self::EMAIL + ['MAIL_PASSWORD' => 'salvata']);
        $prova = fn (array $dati) => $this->put('/impostazioni-sistema/email/test', $dati + self::EMAIL + ['test_destinatario' => 'a@example.com']);

        foreach ([['MAIL_HOST' => 'altrui.example.com'], ['MAIL_PORT' => '2'], ['MAIL_USERNAME' => 'altro']] as $cambio) {
            $prova($cambio)->assertSessionHasErrors('MAIL_PASSWORD');
        }

        // Stesso server, password scritta adesso o tolta: la prova parte (qui il server non risponde)
        $prova([])->assertSessionHasNoErrors()->assertSessionHas('error');
        $prova(['MAIL_PORT' => '2', 'MAIL_PASSWORD' => 'nuova'])->assertSessionHasNoErrors()->assertSessionHas('error');
        $prova(['MAIL_PORT' => '2', 'MAIL_PASSWORD_rimuovi' => '1'])->assertSessionHasNoErrors()->assertSessionHas('error');

        // «null» è come .env.example scrive «nessuna password»
        app(EnvEditor::class)->write(['MAIL_PASSWORD' => 'null']);
        $prova(['MAIL_PORT' => '2'])->assertSessionHasNoErrors()->assertSessionHas('error');
    }

    public function test_la_prova_del_database_non_manda_la_password_salvata_a_un_altro_server(): void
    {
        $dati = ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1', 'DB_DATABASE' => 'x', 'DB_USERNAME' => 'root'];
        app(EnvEditor::class)->write($dati + ['DB_PASSWORD' => 'salvata']);
        $prova = fn (array $altri) => $this->put('/impostazioni-sistema/database/test', $altri + $dati);

        foreach ([['DB_HOST' => 'altrui.example.com'], ['DB_PORT' => '3306'], ['DB_USERNAME' => 'altro']] as $cambio) {
            $prova($cambio)->assertSessionHasErrors('DB_PASSWORD');
        }

        $prova([])->assertSessionHasNoErrors()->assertSessionHas('error');
        // Senza una password salvata non c'è niente da proteggere
        app(EnvEditor::class)->write(['DB_PASSWORD' => '']);
        $prova(['DB_PORT' => '2'])->assertSessionHasNoErrors()->assertSessionHas('error');
    }

    public function test_nel_registro_restano_sezione_e_chiavi_cambiate_mai_i_valori(): void
    {
        app(EnvEditor::class)->write(self::EMAIL + ['MAIL_PASSWORD' => 'salvata']);
        $salva = fn (array $dati) => $this->put('/impostazioni-sistema/email', $dati + self::EMAIL + ['password' => 'password'])->assertSessionHas('success');
        $righe = fn () => Activity::query()->where('log_name', 'sicurezza')->where('description', 'Impostazioni di sistema modificate')->get();

        $salva([]);
        $this->assertCount(0, $righe());

        $salva(['MAIL_HOST' => 'smtp.example.com', 'MAIL_PASSWORD' => 'nuovissima']);
        $riga = $righe()->sole();
        $this->assertSame($this->super->id, $riga->causer_id);
        $this->assertSame('email', $riga->properties['sezione']);
        $this->assertEqualsCanonicalizing(['MAIL_HOST', 'MAIL_PASSWORD'], $riga->properties['chiavi']);
        $this->assertStringNotContainsString('nuovissima', $riga->toJson());
        $this->assertStringNotContainsString('smtp.example.com', $riga->toJson());
    }

    public function test_il_pacchetto_caricato_a_mano_resta_nel_registro_con_la_sua_impronta(): void
    {
        $this->esegui('pacchetto', ['password' => 'password'], 1);

        $riga = Activity::query()->where('description', 'Pacchetto di aggiornamento caricato a mano')->sole();
        $this->assertSame([$this->super->id, hash('sha256', "PK\x03\x04finto")], [$riga->causer_id, $riga->properties['sha256']]);
    }

    public function test_hsts_parte_solo_se_scelto_in_produzione_e_in_https(): void
    {
        $intestazione = fn (string $url): ?string => $this->get($url)->headers->get('Strict-Transport-Security');

        // Fuori dalle prove l'installer scriverebbe il suo lock nella cartella vera, e le prove dopo troverebbero il gestionale «installato»
        $lock = sys_get_temp_dir().'/hsts-'.uniqid().'.lock';
        config(['installer.enabled' => false, 'installer.lock_file' => $lock]);
        $this->app['env'] = 'production';
        $this->assertNull($intestazione('https://localhost/login'));

        config(['sicurezza.hsts_max_age' => 86400]);
        $this->assertSame('max-age=86400', $intestazione('https://localhost/login'));
        $this->assertNull($intestazione('http://localhost/login'));

        // Zero la fa dimenticare: è diverso da non mandarla
        config(['sicurezza.hsts_max_age' => 0]);
        $this->assertSame('max-age=0', $intestazione('https://localhost/login'));

        $this->app['env'] = 'testing';
        $this->assertNull($intestazione('https://localhost/login'));
        $this->assertFileDoesNotExist($lock);
    }

    public function test_un_provider_interno_non_passa_dal_proxy_del_server(): void
    {
        config(['services.oidc.host_privati' => 'sso.lan']);
        $opzioni = new ReflectionMethod(ClienteOidc::class, 'opzioni');

        $this->assertSame(['proxy' => ''], $opzioni->invoke(null, 'https://sso.lan/realms/x'));
        $this->assertNull($opzioni->invoke(null, 'https://10.0.0.5/realms/x'));
    }

    /**
     * Fa l'azione e controlla quante volte è successa davvero.
     *
     * @param  array<string, string>  $conferma
     */
    private function esegui(string $azione, array $conferma, int $volte): TestResponse
    {
        if ($azione === 'impostazioni') {
            $prima = $this->envScritto()['APP_NAME'] ?? null;
            $risposta = $this->put('/impostazioni-sistema/generale', $conferma + ['APP_NAME' => 'Nome nuovo', 'APP_URL' => 'https://g.example.com', 'APP_ENV' => 'production', 'APP_LOCALE' => 'it', 'LOG_LEVEL' => 'warning']);
            $this->assertSame($volte === 1 ? 'Nome nuovo' : $prima, $this->envScritto()['APP_NAME'] ?? null);

            return $risposta;
        }

        if ($azione === 'pacchetto') {
            // La rotta tiene il controller, e quindi il servizio, della prima richiesta: un solo doppio per test
            if ($this->applicati === null) {
                $this->applicati = 0;
                $this->mock(UpdateService::class, function (MockInterface $m): void {
                    $m->shouldReceive('selfUpdateAbilitato')->andReturnTrue();
                    $m->shouldReceive('applicaAggiornamento')->andReturnUsing(function (): array {
                        $this->applicati++;

                        return ['success' => true, 'error' => null, 'log_id' => null, 'versione' => '9.9.9'];
                    });
                });
            }
            $prima = $this->applicati;
            $risposta = $this->post('/aggiornamenti/carica', $conferma + ['pacchetto' => UploadedFile::fake()->createWithContent('g.zip', "PK\x03\x04finto")]);
            $this->assertSame($volte, $this->applicati - $prima);

            return $risposta;
        }

        $this->mock(GestionePlugin::class, function (MockInterface $m) use ($volte): void {
            $m->shouldReceive('accendi')->times($volte)->andReturn($this->manifesto());
        });

        return $this->post(route('gestione-plugin.accendi', 'prova'), $conferma);
    }

    private function manifesto(): Manifesto
    {
        return Manifesto::leggi(base_path('docs/esempi/plugin/registro-visite'));
    }
}
