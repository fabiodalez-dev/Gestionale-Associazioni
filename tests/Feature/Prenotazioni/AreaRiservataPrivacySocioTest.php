<?php

namespace Tests\Feature\Prenotazioni;

use App\Models\Accesso;
use App\Models\Account;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaSegreteria;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Accounts\RichiestaSocioRicevuta;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * Privacy GDPR (export JSON + cancellazione/anonimizzazione),
 * richiesta "diventa socio" e pagina tessera+quote (solo socio_id).
 */
class AreaRiservataPrivacySocioTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'frontend_pubblico_attivo' => true,
        ]);

        $this->account = Account::factory()->create([
            'associazione_id' => $this->associazione->id,
            'password' => 'passworD1234',
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function urlTenant(string $path = ''): string
    {
        return '/a/'.$this->associazione->slug.($path !== '' ? '/'.ltrim($path, '/') : '');
    }

    // ── Export GDPR ──────────────────────────────────────────────────

    public function test_export_json_contiene_dati_account_e_prenotazioni(): void
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Torneo di scacchi',
        ]);

        $prenotazione = Prenotazione::factory()->confermata()->create([
            'evento_id' => $evento->id,
            'account_id' => $this->account->id,
            'associazione_id' => $this->associazione->id,
        ]);

        $response = $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/privacy/export'));

        $response->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="dati-account-'.$this->associazione->slug.'.json"')
            ->assertJsonPath('profilo.email', $this->account->email)
            ->assertJsonPath('profilo.nome', $this->account->nome)
            ->assertJsonPath('prenotazioni.0.codice', $prenotazione->codice)
            ->assertJsonPath('prenotazioni.0.evento', 'Torneo di scacchi');
    }

    public function test_export_ha_le_stesse_voci_dell_archivio(): void
    {
        $riga = ['associazione_id' => $this->associazione->id, 'guard' => 'account', 'autenticabile_type' => $this->account->getMorphClass(), 'esito' => Accesso::ESITO_LOGIN];
        Accesso::create($riga + ['autenticabile_id' => $this->account->id, 'ip' => '203.0.113.7']);
        Accesso::create($riga + ['autenticabile_id' => Account::factory()->create(['associazione_id' => $this->associazione->id])->id, 'ip' => '203.0.113.99']);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $dati = ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'richiedente' => 'Anna Neri', 'argomento' => 'altro', 'ultimo_messaggio_il' => now()];
        RichiestaSegreteria::create($dati + ['account_id' => $this->account->id, 'oggetto' => 'Cambio indirizzo']);
        RichiestaSegreteria::create($dati + ['account_id' => Account::factory()->create(['associazione_id' => $this->associazione->id])->id, 'oggetto' => 'Di un altro']);

        $risposta = $this->actingAs($this->account, 'account')->get($this->urlTenant('account/privacy/export'))->assertOk();
        $this->assertSame(array_keys(app(DatiPersonali::class)->account($this->account)), array_keys($risposta->json()));
        $risposta->assertJsonPath('accessi.0.ip', '203.0.113.7')->assertJsonPath('richieste_alla_segreteria.0.oggetto', 'Cambio indirizzo');

        // Solo le sue cose, e niente che serva a entrare
        foreach (['203.0.113.99', 'Di un altro', 'remember_token', 'password', $this->account->getAuthPassword()] as $fuori) {
            $this->assertStringNotContainsString($fuori, (string) $risposta->getContent());
        }
    }

    public function test_export_ha_tutele_pagamenti_fatti_per_loro_e_ore_italiane(): void
    {
        $this->travelTo('2026-07-10 10:00:00');
        $suo = ['associazione_id' => $this->associazione->id];
        $figlio = Socio::factory()->create($suo + ['nome' => 'Leo', 'cognome' => 'Bianchi', 'data_nascita' => '2015-03-01']);
        $exFiglio = Socio::factory()->create($suo + ['nome' => 'Ugo', 'cognome' => 'Nonpiuseguitissimi', 'data_nascita' => '2014-03-01']);
        $tutela = $suo + ['account_id' => $this->account->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()];
        Tutela::create($tutela + ['socio_id' => $figlio->id]);
        Tutela::create(['valida_dal' => '2026-02-01', 'socio_id' => $exFiglio->id, 'revocata_at' => now()] + $tutela);

        $quota = fn (Socio $socio, ?string $pagante, int $importo) => Quota::factory()->create($suo + ['socio_id' => $socio->id, 'importo' => $importo, 'data_pagamento' => '2026-03-04'])
            ->forceFill(['pagata_da_account_id' => $pagante])->save();
        $quota($figlio, $this->account->id, 31);
        $quota($exFiglio, $this->account->id, 32);
        $quota($figlio, Account::factory()->create($suo)->id, 77);
        Prenotazione::factory()->confermata()->create($suo + [
            'evento_id' => Evento::factory()->pubblicato()->create($suo + ['titolo' => 'Campo estivo'])->id,
            'account_id' => $this->account->id, 'importo_totale' => 45, 'pagata_at' => '2026-05-06 08:00:00',
        ])->forceFill(['socio_tutelato_id' => $figlio->id, 'pagata_da_account_id' => $this->account->id])->save();
        Appuntamento::create($suo + ['socio_id' => $figlio->id, 'account_id' => $this->account->id, 'da_tutore' => true, 'inizio' => '2026-07-14 09:30:00', 'fine' => '2026-07-14 10:00:00', 'motivo' => 'Iscrizione']);

        $dati = $this->actingAs($this->account, 'account')->get($this->urlTenant('account/privacy/export'))->assertOk()->json();
        // Di chi non segue più resta il fatto, non il nome
        $this->assertSame(['Leo Bianchi', null], array_column($dati['tutele'], 'minorenne'));
        $this->assertNotNull($dati['tutele'][1]['revocata_il']);
        $this->assertStringNotContainsString('Nonpiuseguitissimi', (string) json_encode($dati));
        // Le ricevute restano di chi ha pagato; quelle pagate da altri no
        $this->assertEqualsCanonicalizing([['quota', '31.00'], ['quota', '32.00'], ['prenotazione', '45.00']], array_map(fn (array $p): array => [$p['tipo'], $p['importo']], $dati['pagamenti_per_chi_tutela']));
        $this->assertSame(['2026-07-14T09:30:00+02:00', '2026-07-14T10:00:00+02:00'], [$dati['appuntamenti'][0]['inizio'], $dati['appuntamenti'][0]['fine']]);
    }

    public function test_export_non_include_prenotazioni_altrui(): void
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $altrui = Prenotazione::factory()->confermata()->create([
            'evento_id' => $evento->id,
            'associazione_id' => $this->associazione->id,
        ]);

        $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/privacy/export'))
            ->assertOk()
            ->assertJsonCount(0, 'prenotazioni');
    }

    // ── Cancellazione GDPR (anonimizzazione) ─────────────────────────

    public function test_cancellazione_richiede_la_password_corretta(): void
    {
        $this->actingAs($this->account, 'account')
            ->from($this->urlTenant('account/privacy'))
            ->post($this->urlTenant('account/privacy/cancella'), [
                'password' => 'password-sbagliata',
            ])
            ->assertSessionHasErrors('password');

        $this->assertFalse($this->account->fresh()->trashed());
        $this->assertAuthenticatedAs($this->account, 'account');
    }

    public function test_cancellazione_anonimizza_e_slogga(): void
    {
        $evento = Evento::factory()->pubblicato()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $prenotazione = Prenotazione::factory()->confermata()->create([
            'evento_id' => $evento->id,
            'account_id' => $this->account->id,
            'associazione_id' => $this->associazione->id,
        ]);

        $riga = ['associazione_id' => $this->associazione->id, 'guard' => 'account', 'autenticabile_type' => $this->account->getMorphClass(), 'esito' => Accesso::ESITO_LOGIN, 'ip' => '203.0.113.7'];
        Accesso::create($riga + ['autenticabile_id' => $this->account->id]);
        $altro = Accesso::create($riga + ['autenticabile_id' => Account::factory()->create(['associazione_id' => $this->associazione->id])->id]);

        $this->actingAs($this->account, 'account')
            ->post($this->urlTenant('account/privacy/cancella'), [
                'password' => 'passworD1234',
            ])
            ->assertRedirect($this->urlTenant());

        $this->assertGuest('account');
        // Né gli accessi di prima né l'uscita appena fatta
        $this->assertSame(0, Accesso::allTenants()->where('autenticabile_id', $this->account->id)->count());
        $this->assertNotNull($altro->fresh());

        /** @var Account $account */
        $account = Account::allTenants()->withTrashed()->find($this->account->id);

        $this->assertTrue($account->trashed());
        $this->assertSame('Account', $account->nome);
        $this->assertSame('Anonimizzato', $account->cognome);
        $this->assertStringContainsString('@anonimo.invalid', $account->email);
        $this->assertFalse($account->attivo);

        // Le prenotazioni restano intatte (FK restrict, contabilità)
        $this->assertSame(
            $account->id,
            $prenotazione->fresh()->account_id,
        );
    }

    public function test_la_cancellazione_toglie_il_link_per_la_password_chiesto_prima(): void
    {
        $email = $this->account->email;
        $altra = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $token = Password::broker('accounts')->createToken($this->account);
        Password::broker('accounts')->createToken($altra);

        $this->account->anonimizza();

        // Resta solo quello di un'altra persona
        $this->assertSame([$altra->email], DB::table('password_reset_tokens')->pluck('email')->all());

        // Il link già arrivato per email non riapre niente
        $this->post(route('pubblico.password.aggiorna', $this->associazione->slug), [
            'token' => $token, 'email' => $email, 'password' => 'NuovapassworD1234', 'password_confirmation' => 'NuovapassworD1234',
        ])->assertSessionHasErrors('email');
    }

    public function test_i_link_per_la_password_scaduti_si_cancellano_ogni_giorno(): void
    {
        DB::table('password_reset_tokens')->insert([
            // Chiesto e mai usato, poi l'email è cambiata
            ['email' => 'indirizzo-di-prima@circolo.example', 'token' => 'x', 'created_at' => now()->subHours(3)],
            ['email' => 'appena-chiesto@circolo.example', 'token' => 'y', 'created_at' => now()->subMinutes(50)],
        ]);
        $eventi = array_values(array_filter(app(Schedule::class)->events(), fn (Event $e): bool => str_contains((string) $e->command, 'auth:clear-resets')));
        $this->assertCount(1, $eventi);
        $this->assertSame('0 0 * * *', $eventi[0]->expression);
        $this->assertStringContainsString('utenti', (string) $eventi[0]->command);

        $this->artisan('auth:clear-resets', ['name' => 'utenti'])->assertSuccessful();
        $this->assertSame(['appena-chiesto@circolo.example'], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    public function test_cancellato_o_disattivato_esce_anche_dagli_altri_dispositivi(): void
    {
        $entra = function (Account $account): void {
            $this->post($this->urlTenant('login'), ['email' => $account->email, 'password' => 'passworD1234'])->assertSessionHasNoErrors();
            auth()->forgetGuards();
            $this->get($this->urlTenant('account/privacy'))->assertOk();
            auth()->forgetGuards();
            // Una richiesta vera riparte sempre dalla guard predefinita
            auth()->shouldUse('web');
        };

        // La sessione qui aperta è quella dell'altro dispositivo: la cancellazione arriva da fuori
        $entra($this->account);
        $this->account->fresh()->anonimizza();
        $this->get($this->urlTenant('account/privacy'))->assertRedirect($this->urlTenant('login'));
        $this->assertGuest('account');

        $disattivato = Account::factory()->create(['associazione_id' => $this->associazione->id, 'password' => 'passworD1234']);
        $entra($disattivato);
        $disattivato->fresh()->forceFill(['attivo' => false])->save();
        $this->get($this->urlTenant('account/privacy/export'))->assertRedirect($this->urlTenant('login'));
        $this->assertGuest('account');
    }

    // ── Diventa socio ────────────────────────────────────────────────

    public function test_richiesta_diventa_socio_setta_timestamp_e_notifica_gli_admin(): void
    {
        Notification::fake();

        $admin = Utente::factory()->create([
            'associazione_id' => $this->associazione->id,
            'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE,
        ]);

        $this->actingAs($this->account, 'account')
            ->post($this->urlTenant('account/diventa-socio'), [
                'motivazione' => 'Partecipo da anni alle vostre attività.',
            ])
            ->assertRedirect($this->urlTenant('account/diventa-socio'));

        $account = $this->account->fresh();

        $this->assertNotNull($account->richiesta_socio_at);
        $this->assertSame(
            'Partecipo da anni alle vostre attività.',
            $account->preferenze['richiesta_socio_motivazione'],
        );

        Notification::assertSentTo($admin, RichiestaSocioRicevuta::class);
    }

    public function test_richiesta_diventa_socio_non_si_duplica(): void
    {
        Notification::fake();

        $primaRichiesta = now()->subDays(3);

        $this->account->forceFill(['richiesta_socio_at' => $primaRichiesta])->save();

        $this->actingAs($this->account, 'account')
            ->post($this->urlTenant('account/diventa-socio'), [
                'motivazione' => 'Seconda richiesta.',
            ])
            ->assertRedirect($this->urlTenant('account/diventa-socio'));

        $this->assertSame(
            $primaRichiesta->toDateTimeString(),
            $this->account->fresh()->richiesta_socio_at->toDateTimeString(),
        );

        Notification::assertNothingSent();
    }

    public function test_la_pagina_mostra_lo_stato_della_richiesta_inviata(): void
    {
        $this->account->forceFill(['richiesta_socio_at' => now()->subDay()])->save();

        $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/diventa-socio'))
            ->assertOk()
            ->assertSee('Richiesta inviata il');
    }

    // ── Tessera + quote (solo se socio_id) ───────────────────────────

    public function test_tessera_e_404_per_account_non_collegato_a_socio(): void
    {
        $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/tessera'))
            ->assertNotFound();
    }

    public function test_tessera_mostra_qr_e_quote_con_link_pagamento(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $this->account->forceFill(['socio_id' => $socio->id])->save();

        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'stato' => Tessera::STATO_ATTIVA,
        ]);

        $token = str_repeat('ab', 32);

        $quota = Quota::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'payment_token' => $token,
            'payment_token_expires' => now()->addDay(),
        ]);

        $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/tessera'))
            ->assertOk()
            ->assertSee($tessera->numero_tessera)
            ->assertSee('Paga ora')
            ->assertSee(route('pagamento.show', ['token' => $token]));
    }

    public function test_tessera_non_mostra_link_pagamento_per_quote_pagate(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
        ]);

        $this->account->forceFill(['socio_id' => $socio->id])->save();

        Quota::factory()->pagata()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
        ]);

        $this->actingAs($this->account, 'account')
            ->get($this->urlTenant('account/tessera'))
            ->assertOk()
            ->assertSee('Pagata')
            ->assertDontSee('Paga ora');
    }
}
