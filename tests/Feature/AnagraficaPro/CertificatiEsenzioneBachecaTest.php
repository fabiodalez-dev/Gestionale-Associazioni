<?php

namespace Tests\Feature\AnagraficaPro;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Tessere\TessereTestCase;

/**
 * Certificati medici, seconda parte (issue #101): esenzione dei bambini
 * sotto i 6 anni e riquadro in bacheca con i certificati scaduti e in
 * scadenza.
 */
class CertificatiEsenzioneBachecaTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->associazione = Associazione::factory()->asd()->create();
    }

    private function socio(?string $dataNascita, array $override = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id,
            'data_nascita' => $dataNascita,
            'email' => 'socio'.fake()->unique()->numberBetween(1, 99999).'@example.test',
            'email_opt_out' => false,
        ], $override));
    }

    private function certificato(Socio $socio, int $giorniAllaScadenza, string $tipo = 'certificato_medico'): DocumentoSocio
    {
        return DocumentoSocio::create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $socio->id,
            'nome_file' => 'certificato.pdf',
            'percorso_file' => 'documenti-soci/test/certificato.pdf',
            'tipo_documento' => $tipo,
            'data_scadenza' => now()->addDays($giorniAllaScadenza)->toDateString(),
        ]);
    }

    private function checkin(Utente $admin, Socio $socio): TestResponse
    {
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id]);
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        return $this->actingAs($admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'tessera_id' => $tessera->id]);
    }

    // ---------------------------------------------------------------- esenzione

    public function test_l_esenzione_e_attiva_di_default(): void
    {
        $impostazioni = $this->associazione->certificatiMedici();
        $this->assertTrue($impostazioni->esenzione_sotto_6_anni);

        // Anche per chi ha già salvato le impostazioni prima della #101
        $impostazioni->aggiorna(['obbligatorio_checkin' => true]);
        $this->assertTrue($this->associazione->fresh()->certificatiMedici()->esenzione_sotto_6_anni);
    }

    public function test_esente_fino_al_giorno_prima_dei_6_anni(): void
    {
        $impostazioni = $this->associazione->certificatiMedici();

        $this->assertTrue($impostazioni->esente($this->socio(now()->subYears(6)->addDay()->toDateString())));
        $this->assertFalse($impostazioni->esente($this->socio(now()->subYears(6)->toDateString())));
        $this->assertFalse($impostazioni->esente($this->socio(null)), 'Senza data di nascita il socio non è esente');

        $impostazioni->aggiorna(['esenzione_sotto_6_anni' => false]);
        $this->assertFalse($impostazioni->esente($this->socio(now()->subYears(3)->toDateString())));
    }

    public function test_il_check_in_fa_entrare_il_bambino_sotto_i_6_anni_senza_certificato(): void
    {
        $admin = $this->creaAdmin($this->associazione);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);

        $this->checkin($admin, $this->socio(now()->subYears(5)->toDateString()))
            ->assertOk()->assertJson(['success' => true]);

        $this->checkin($admin, $this->socio(now()->subYears(6)->toDateString()))
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);
        $this->checkin($admin, $this->socio(null))
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);

        $this->associazione->certificatiMedici()->aggiorna(['esenzione_sotto_6_anni' => false]);
        $this->checkin($admin, $this->socio(now()->subYears(5)->toDateString()))
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);
    }

    public function test_il_biglietto_fa_entrare_il_bambino_sotto_i_6_anni(): void
    {
        $admin = $this->creaAdmin($this->associazione);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);
        $bambino = $this->socio(now()->subYears(4)->toDateString());
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $bambino->id]);
        $prenotazione = Prenotazione::factory()->create([
            'evento_id' => $evento->id,
            'associazione_id' => $this->associazione->id,
            'account_id' => $account->id,
            'posti' => 1,
        ]);

        $this->actingAs($admin)->postJson('/biglietti/checkin', ['qr_token' => $prenotazione->qr_token])
            ->assertOk()->assertJson(['success' => true, 'posti_registrati' => 1]);
    }

    public function test_niente_promemoria_per_il_certificato_di_chi_alla_scadenza_non_ha_6_anni(): void
    {
        $esente = $this->socio(now()->subYears(4)->toDateString());
        $this->certificato($esente, 5);
        // Compie 6 anni prima della scadenza: il certificato gli servirà
        $quasiSei = $this->socio(now()->subYears(6)->addDays(3)->toDateString());
        $this->certificato($quasiSei, 5);
        // Altri documenti: nessuna esenzione
        $this->certificato($esente, 5, 'documento_identita');

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $inviati = PromemoriaInviato::allTenants()->pluck('socio_id')->all();
        $this->assertContains($quasiSei->id, $inviati);
        $this->assertSame(1, PromemoriaInviato::allTenants()->where('socio_id', $esente->id)->count(), 'Solo il documento di identità');
    }

    public function test_niente_promemoria_per_il_solo_certificato_del_bambino_esente(): void
    {
        $esente = $this->socio(now()->subYears(4)->toDateString());
        $this->certificato($esente, 0);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $this->assertSame(0, PromemoriaInviato::allTenants()->count());
        Notification::assertNothingSent();
    }

    public function test_l_esenzione_non_vale_per_l_attivita_agonistica(): void
    {
        $admin = $this->creaAdmin($this->associazione);
        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);

        // Certificato agonistico scaduto: il bambino fa attività agonistica, niente esenzione
        $agonista = $this->socio(now()->subYears(5)->toDateString());
        $this->certificato($agonista, -3, 'certificato_medico_agonistico');
        $this->checkin($admin, $agonista)
            ->assertStatus(400)->assertJson(['code' => 'certificato_non_valido']);

        // Un certificato non agonistico scaduto non toglie l'esenzione
        $nonAgonista = $this->socio(now()->subYears(5)->toDateString());
        $this->certificato($nonAgonista, -3);
        $this->checkin($admin, $nonAgonista)->assertOk()->assertJson(['success' => true]);
    }

    public function test_promemoria_e_bacheca_per_il_certificato_agonistico_del_bambino(): void
    {
        $agonista = $this->socio(now()->subYears(4)->toDateString(), ['nome' => 'Piccolo', 'cognome' => 'Agonista']);
        $this->certificato($agonista, 5, 'certificato_medico_agonistico');
        $nonAgonista = $this->socio(now()->subYears(4)->toDateString(), ['nome' => 'Piccolo', 'cognome' => 'Amatore']);
        $this->certificato($nonAgonista, 5);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        $inviati = PromemoriaInviato::allTenants()->pluck('socio_id')->all();
        $this->assertContains($agonista->id, $inviati);
        $this->assertNotContains($nonAgonista->id, $inviati);

        $riquadro = $this->riquadro($this->bacheca($this->creaAdmin($this->associazione)));
        $this->assertStringContainsString('Piccolo Agonista', $riquadro);
        $this->assertStringNotContainsString('Piccolo Amatore', $riquadro);
    }

    public function test_l_esenzione_si_salva_dalla_pagina_delle_impostazioni(): void
    {
        $admin = $this->creaAdmin($this->associazione);

        $this->actingAs($admin)->get('/configurazioni?section=tesseramento')
            ->assertOk()->assertSee('Esenta i bambini sotto i 6 anni');

        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '30', 'esenzione_sotto_6_anni' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($this->associazione->fresh()->certificatiMedici()->esenzione_sotto_6_anni);

        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '30', 'esenzione_sotto_6_anni' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->associazione->fresh()->certificatiMedici()->esenzione_sotto_6_anni);

        // Campo assente (client che non lo conosce): resta com'è
        $this->actingAs($admin)->post('/configurazioni/certificati-medici', ['promemoria' => '30'])
            ->assertSessionHasNoErrors();
        $this->assertTrue($this->associazione->fresh()->certificatiMedici()->esenzione_sotto_6_anni);
    }

    // ---------------------------------------------------------------- bacheca

    private function bacheca(Utente $utente): TestResponse
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('dashboard'))->assertOk();
    }

    /** Solo l'HTML del riquadro: i nomi dei soci compaiono anche in altri widget. */
    private function riquadro(TestResponse $risposta): string
    {
        $html = (string) $risposta->getContent();
        $inizio = strpos($html, '<!-- widget:certificati-medici -->');
        $this->assertNotFalse($inizio, 'Riquadro dei certificati assente');

        return substr($html, $inizio, (int) strpos($html, '<!-- /widget:certificati-medici -->') - $inizio);
    }

    public function test_la_bacheca_elenca_i_certificati_scaduti_e_in_scadenza(): void
    {
        $admin = $this->creaAdmin($this->associazione);
        $adulto = now()->subYears(30)->toDateString();

        $scaduto = $this->socio($adulto, ['nome' => 'Scaduto', 'cognome' => 'Rossi']);
        $this->certificato($scaduto, -10);
        $inScadenza = $this->socio($adulto, ['nome' => 'Imminente', 'cognome' => 'Bianchi']);
        $this->certificato($inScadenza, 5, 'certificato_medico_agonistico');
        // Fuori dalla finestra del primo promemoria (30 giorni)
        $lontano = $this->socio($adulto, ['nome' => 'Lontano', 'cognome' => 'Verdi']);
        $this->certificato($lontano, 60);
        // Conta solo l'ultimo certificato: il rinnovo è già caricato
        $rinnovato = $this->socio($adulto, ['nome' => 'Rinnovato', 'cognome' => 'Neri']);
        $this->certificato($rinnovato, -100);
        $this->certificato($rinnovato, 200);
        // Bambino esente, socio non attivo, documento che non è un certificato
        $this->certificato($this->socio(now()->subYears(4)->toDateString(), ['nome' => 'Bambino', 'cognome' => 'Gialli']), -3);
        $this->certificato($this->socio($adulto, ['nome' => 'Sospeso', 'cognome' => 'Blu', 'stato' => Socio::STATO_SOSPESO]), -3);
        $this->certificato($this->socio($adulto, ['nome' => 'Identita', 'cognome' => 'Viola']), -3, 'documento_identita');

        $riquadro = $this->riquadro($this->bacheca($admin));

        $this->assertMatchesRegularExpression('/Scaduto Rossi.*scaduto da 10 gg.*Imminente Bianchi.*tra 5 gg/s', $riquadro);
        $this->assertStringContainsString('1 scaduto · 1 in scadenza', $riquadro);
        $this->assertStringContainsString('href="'.route('soci.show', $scaduto).'"', $riquadro);
        $this->assertStringContainsString('href="'.route('soci.show', $inScadenza).'"', $riquadro);
        foreach (['Lontano Verdi', 'Rinnovato Neri', 'Bambino Gialli', 'Sospeso Blu', 'Identita Viola'] as $nome) {
            $this->assertStringNotContainsString($nome, $riquadro);
        }
    }

    public function test_la_bacheca_non_mostra_i_certificati_a_chi_non_vede_i_documenti_dei_soci(): void
    {
        $this->seed(RolesSeeder::class);
        $socio = $this->socio(now()->subYears(30)->toDateString(), ['nome' => 'Riservato', 'cognome' => 'Sanitario']);
        $this->certificato($socio, -1);

        $soloSoci = Role::findOrCreate('solo_soci_test', 'web');
        $soloSoci->syncPermissions(['soci.view']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles([$soloSoci]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->bacheca($operatore)->assertDontSee('widget:certificati-medici', false)->assertDontSee('scaduto da 1 gg');
    }

    public function test_senza_certificati_da_segnalare_il_riquadro_compare_solo_col_controllo_attivo(): void
    {
        $admin = $this->creaAdmin($this->associazione);

        $this->bacheca($admin)->assertDontSee('widget:certificati-medici', false);

        $this->associazione->certificatiMedici()->aggiorna(['obbligatorio_checkin' => true]);
        $this->assertStringContainsString('Nessun certificato scaduto o in scadenza nei prossimi 30 giorni.', $this->riquadro($this->bacheca($admin)));
    }

    public function test_la_bacheca_non_fa_una_query_per_socio(): void
    {
        $admin = $this->creaAdmin($this->associazione);
        $adulto = now()->subYears(30)->subMonths(2)->toDateString();
        $this->certificato($this->socio($adulto), -1);
        $this->bacheca($admin);

        DB::enableQueryLog();
        $this->bacheca($admin);
        $conUno = count(DB::getQueryLog());

        foreach (range(1, 5) as $_) {
            $this->certificato($this->socio($adulto), -1);
        }
        DB::flushQueryLog();
        $this->bacheca($admin);
        $conSei = count(DB::getQueryLog());

        $this->assertSame($conUno, $conSei);
    }
}
