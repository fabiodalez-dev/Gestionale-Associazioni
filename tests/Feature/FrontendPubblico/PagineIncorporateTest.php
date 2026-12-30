<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Account;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use App\Support\PaginaIncorporata;
use App\Support\RitornoSito;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Honeypot\ProtectAgainstSpam;
use Tests\TestCase;

/** Pagine pubbliche in un iframe del sito dell'associazione (#289). */
class PagineIncorporateTest extends TestCase
{
    use RefreshDatabase;

    private const SITO = 'https://www.circolo.example';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => self::SITO.'/home']);
        $this->associazione->iscrizioni()->aggiorna(['iscrizioni_socio_aperte' => true]);
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        Notification::fake();
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function antenati(TestResponse $risposta): string
    {
        preg_match('/frame-ancestors ([^;]*)/', (string) $risposta->headers->get('Content-Security-Policy'), $trovato);

        return trim($trovato[1] ?? '');
    }

    private function chiusa(TestResponse $risposta): void
    {
        $this->assertSame("'self'", $this->antenati($risposta));
        $risposta->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    /** @return array<string, array{string}> */
    public static function pagine(): array
    {
        return ['eventi' => ['eventi'], 'comunicazioni' => ['novita'], 'trasparenza' => ['trasparenza'], 'iscrizione' => ['iscriviti']];
    }

    #[DataProvider('pagine')]
    public function test_solo_il_sito_dell_associazione_la_puo_mostrare(string $pagina): void
    {
        $risposta = $this->get("/a/circolo/{$pagina}?incorporato=1")->assertOk()->assertHeaderMissing('X-Frame-Options');
        $this->assertSame("'self' ".self::SITO, $this->antenati($risposta));
        $risposta->assertSee('<base target="_top">', false)->assertSee('gestionale-altezza')->assertSee('Informativa sulla privacy')
            ->assertDontSee('pubblico-navbar"', false)->assertDontSee('id="themeToggle"', false)->assertDontSee('aria-label="breadcrumb"', false)->assertDontSee('min-vh-100"', false);

        // Senza il parametro, o senza un sito, resta la pagina di sempre
        $intera = $this->get("/a/circolo/{$pagina}")->assertOk()->assertSee('id="themeToggle"', false)->assertDontSee('<base', false)->assertDontSee('gestionale-altezza');
        $this->chiusa($intera);
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->chiusa($this->get("/a/circolo/{$pagina}?incorporato=1")->assertOk()->assertSee('id="themeToggle"', false));
    }

    public function test_le_altre_pagine_restano_chiuse(): void
    {
        $evento = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek()]);
        foreach (['', '/login', '/registrati', '/dona', "/eventi/{$evento->id}"] as $pagina) {
            $this->chiusa($this->get("/a/circolo{$pagina}?incorporato=1")->assertOk());
        }
        $this->chiusa($this->get('/login?incorporato=1'));
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->chiusa($this->actingAs($account, 'account')->get('/a/circolo/account?incorporato=1')->assertOk());
    }

    public function test_un_indirizzo_strano_non_entra_nelle_intestazioni(): void
    {
        foreach (["https://a.example;script-src'unsafe-inline'", 'https://a.example,b', 'https://*.example', 'ftp://a.example', 'https://-a.example'] as $sito) {
            $this->associazione->moduli()->aggiorna(['sito_web' => $sito]);
            $this->assertNull(RitornoSito::origine($this->associazione), $sito);
            $this->chiusa($this->get('/a/circolo/eventi?incorporato=1')->assertOk());
        }
        $this->associazione->moduli()->aggiorna(['sito_web' => 'http://Sito.example:8080/x?y=1']);
        $this->assertSame('http://sito.example:8080', RitornoSito::origine($this->associazione));
    }

    public function test_dagli_eventi_si_esce_con_il_ritorno_e_i_filtri_restano_dentro(): void
    {
        Evento::factory()->count(13)->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek(), 'titolo' => 'Gita']);
        $evento = Evento::query()->withoutGlobalScopes()->orderBy('data_evento')->first();
        $pagina = self::SITO.'/calendario';
        $risposta = $this->get('/a/circolo/eventi?incorporato=1&ritorno='.urlencode($pagina))->assertOk()
            ->assertSee('<input type="hidden" name="incorporato" value="1">', false)->assertSee('<input type="hidden" name="ritorno" value="'.$pagina.'">', false);
        $this->assertMatchesRegularExpression('#/a/circolo/eventi/[0-9a-f-]{36}\?ritorno='.preg_quote(urlencode($pagina), '#').'"#', (string) $risposta->getContent());
        $this->assertMatchesRegularExpression('/href="[^"]*incorporato=1[^"]*page=2"/', (string) $risposta->getContent());
        $this->get('/a/circolo/eventi?incorporato=1&q=niente')->assertOk()->assertSee(route('pubblico.eventi.index', ['circolo', 'incorporato' => 1]), false);
        // La pagina intera non cambia
        $this->get('/a/circolo/eventi')->assertOk()->assertDontSee('name="incorporato"', false)->assertSee(route('pubblico.eventi.show', ['circolo', $evento->id]).'"', false);
    }

    public function test_la_lingua_e_il_ritorno_passano_da_un_link_all_altro(): void
    {
        $this->associazione->moduli()->aggiorna(['lingue' => ['en']]);
        Evento::factory()->count(13)->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => now()->addWeek()]);
        $risposta = $this->get('/a/circolo/eventi?incorporato=1&lang=en&ritorno='.urlencode($pagina = self::SITO.'/calendario'))->assertOk()->assertSee('Upcoming events')
            ->assertSee('<input type="hidden" name="lang" value="en">', false)
            ->assertSee('href="'.e(route('pubblico.calendario', ['associazione' => 'circolo', 'ritorno' => $pagina, 'lang' => 'en'])).'"', false);
        $contenuto = html_entity_decode((string) $risposta->getContent());
        $this->assertMatchesRegularExpression('/href="[^"]*eventi\/[0-9a-f-]{36}\?ritorno=[^"]*&lang=en"/', $contenuto);
        $this->assertMatchesRegularExpression('/href="[^"]*lang=en[^"]*page=2"/', $contenuto);
        // In italiano non si aggiunge niente
        $this->flushSession();
        $this->get('/a/circolo/eventi?incorporato=1')->assertOk()->assertDontSee('name="lang"', false);
    }

    public function test_con_la_csp_spenta_nessuna_pagina_si_apre_in_una_cornice(): void
    {
        config(['csp.enabled' => false]);
        $this->assertFalse(PaginaIncorporata::protetta());
        $this->get('/a/circolo/eventi?incorporato=1')->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertSee('id="themeToggle"', false);
    }

    public function test_il_codice_segue_l_altezza_solo_dal_gestionale(): void
    {
        $codice = PaginaIncorporata::codice($this->associazione, 'eventi', 'Eventi & "gite"', 'pubblico.eventi.index');
        $this->assertStringContainsString('src="'.route('pubblico.eventi.index', ['circolo', 'incorporato' => 1]).'" title="Eventi &amp; &quot;gite&quot;"', $codice);
        $this->assertStringContainsString('e.origin==="'.rtrim(url('/'), '/').'"', $codice);
        // Il sito può essere in https anche se nelle impostazioni c'è http: l'altezza va a chi mostra la pagina
        $this->get('/a/circolo/eventi?incorporato=1')->assertSee("altezza: altezza }, '*')", false);
    }

    public function test_le_pagine_delle_comunicazioni_restano_dentro(): void
    {
        Annuncio::factory()->count(11)->create(['associazione_id' => $this->associazione->id, 'solo_soci' => false, 'pubblicato_dal' => now()->subDay()]);
        $this->assertMatchesRegularExpression('/href="[^"]*novita\?incorporato=1[^"]*page=2"/', (string) $this->get('/a/circolo/novita?incorporato=1')->assertOk()->getContent());
        $this->get('/a/circolo/novita')->assertOk()->assertDontSee('incorporato=1');
    }

    public function test_il_modulo_di_iscrizione_e_dentro_solo_con_lo_stesso_dominio(): void
    {
        $url = '/a/circolo/iscriviti?incorporato=1';
        $this->get($url, ['Sec-Fetch-Site' => 'same-site'])->assertOk()->assertSee('id="campo-nome"', false)
            ->assertSee('target="_self" action="'.route('pubblico.iscriviti.store', ['circolo', 'incorporato' => 1]).'"', false);
        foreach ([['Sec-Fetch-Site' => 'cross-site'], []] as $intestazioni) {
            $this->flushHeaders()->get($url.'&ritorno='.urlencode(self::SITO.'/soci'), $intestazioni)->assertOk()->assertDontSee('id="campo-nome"', false)
                ->assertSee('Apri il modulo di iscrizione')->assertSee('href="'.route('pubblico.iscriviti', ['circolo', 'ritorno' => self::SITO.'/soci']).'"', false);
        }
        // Chi è collegato agisce solo dalla pagina intera
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($account, 'account')->get($url, ['Sec-Fetch-Site' => 'same-site'])->assertOk()->assertDontSee('id="campo-nome"', false)->assertSee('Apri il modulo di iscrizione');
    }

    public function test_dopo_l_invio_l_esito_resta_dentro(): void
    {
        $dati = ['nome' => 'Rita', 'cognome' => 'Neri', 'email' => 'rita@example.com', 'telefono' => '3331234567', 'data_nascita' => '1990-05-10', 'privacy' => '1'];
        $this->from('/a/circolo/iscriviti?incorporato=1')->post('/a/circolo/iscriviti?incorporato=1', ['nome' => ''] + $dati)->assertRedirect('/a/circolo/iscriviti?incorporato=1')->assertSessionHasErrors('nome');
        $this->post('/a/circolo/iscriviti?incorporato=1', $dati)->assertSessionHasNoErrors()->assertRedirect($esito = route('pubblico.iscriviti.esito', ['circolo', 'inviata', 'incorporato' => 1]));
        $risposta = $this->get($esito)->assertOk()->assertHeaderMissing('X-Frame-Options')->assertDontSee('id="themeToggle"', false)->assertSee('target="_top"', false);
        $this->assertSame("'self' ".self::SITO, $this->antenati($risposta));
    }

    public function test_il_codice_da_incollare_e_nelle_impostazioni(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
        $pagina = $this->get('/configurazioni?section=moduli')->assertOk()->assertSee('Mostra le pagine nel tuo sito')->assertSee('gestionale-altezza');
        foreach (['eventi', 'novita', 'trasparenza', 'iscriviti', 'corsi', 'convenzioni', 'volontariato'] as $rotta) {
            $pagina->assertSee("/a/circolo/{$rotta}?incorporato=1");
        }
        config(['csp.enabled' => false]);
        $this->get('/configurazioni?section=moduli')->assertOk()->assertSee('ora spenta nelle impostazioni di sistema')->assertDontSee('gestionale-altezza');
        config(['csp.enabled' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->get('/configurazioni?section=moduli')->assertOk()->assertSee('Mostra le pagine nel tuo sito')->assertDontSee('gestionale-altezza');
    }
}
