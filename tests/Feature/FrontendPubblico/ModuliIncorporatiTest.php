<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\PaginaIncorporata;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Moduli online mostrati nel sito dell'associazione (#323). */
class ModuliIncorporatiTest extends TestCase
{
    use RefreshDatabase;

    private const SITO = 'https://www.circolo.example';

    private const DENTRO = ['Sec-Fetch-Site' => 'same-site'];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        config(['honeypot.enabled' => false]);
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => self::SITO]);
    }

    protected function tearDown(): void
    {
        $this->app->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dati */
    private function modulo(array $dati = []): ModuloOnline
    {
        return ModuloOnline::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $this->associazione->id, 'titolo' => 'Segnala un albero', 'accesso' => ModuloOnline::PUBBLICO, 'pubblicato' => true,
            'informativa' => 'Serve per la mappa.', 'giorni_conservazione' => 30,
            'campi' => [['id' => 'c0000000a', 'tipo' => 'text', 'etichetta' => 'Dove', 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null]],
        ]);
    }

    /** @return array<string, mixed> */
    private function dati(ModuloOnline $modulo, string $risposta = 'In piazza'): array
    {
        return ['consenso' => '1', 'condizioni' => $modulo->condizioni(), 'risposte' => ['c0000000a' => $risposta]];
    }

    private function url(ModuloOnline $modulo, string $query = '?incorporato=1'): string
    {
        return "/a/circolo/moduli/{$modulo->id}{$query}";
    }

    private function antenati(TestResponse $risposta): string
    {
        preg_match('/frame-ancestors ([^;]*)/', (string) $risposta->headers->get('Content-Security-Policy'), $trovato);

        return trim($trovato[1] ?? '');
    }

    public function test_un_modulo_pubblico_si_compila_dentro_il_sito(): void
    {
        $modulo = $this->modulo();
        $risposta = $this->get($this->url($modulo), self::DENTRO)->assertOk()->assertHeaderMissing('X-Frame-Options')
            ->assertSee('<form method="POST" target="_self"', false)->assertSee('gestionale-altezza')->assertDontSee('id="themeToggle"', false);
        $this->assertSame("'self' ".self::SITO, $this->antenati($risposta));

        // Errore e conferma restano nella cornice
        $this->from($this->url($modulo))->post($this->url($modulo), $this->dati($modulo, ''))->assertRedirect($this->url($modulo))->assertSessionHasErrors();
        $this->post($this->url($modulo), $this->dati($modulo))->assertSessionHasNoErrors()->assertRedirect(route('pubblico.moduli.show', ['circolo', $modulo->id, 'incorporato' => 1]));
        $dopo = $this->get($this->url($modulo), ['Sec-Fetch-Site' => 'same-origin'])->assertOk()->assertHeaderMissing('X-Frame-Options')
            ->assertSee('Risposta inviata. Grazie!')->assertDontSee('Torna al sito');
        $this->assertSame("'self' ".self::SITO, $this->antenati($dopo));
        $this->assertSame(1, RispostaModulo::query()->withoutGlobalScopes()->count());
    }

    public function test_da_un_altro_dominio_c_e_il_pulsante_per_la_pagina_intera(): void
    {
        $modulo = $this->modulo();
        foreach ([['Sec-Fetch-Site' => 'cross-site'], []] as $intestazioni) {
            $this->flushHeaders()->get($this->url($modulo, '?incorporato=1&ritorno='.urlencode(self::SITO.'/alberi')), $intestazioni)->assertOk()
                ->assertSee('Segnala un albero')->assertDontSee('<form method="POST"', false)
                ->assertSee('href="'.e(route('pubblico.moduli.show', ['circolo', $modulo->id, 'ritorno' => self::SITO.'/alberi'])).'" target="_top"', false);
        }
        // Se è chiuso si legge il motivo, senza un pulsante inutile
        $modulo->update(['aperto_al' => now()->subDay()]);
        $this->get($this->url($modulo))->assertOk()->assertSee('Questo modulo è chiuso.')->assertDontSee('Apri il modulo');
    }

    public function test_chi_e_collegato_va_alla_pagina_intera(): void
    {
        $modulo = $this->modulo();
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'password_hash' => 'Password-di-prova-1']);
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        foreach (['account' => $account, 'socio' => $socio] as $guard => $chi) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();
            $this->actingAs($chi, $guard)->get($this->url($modulo), self::DENTRO)->assertOk()->assertDontSee('<form method="POST" target', false)->assertSee('Apri il modulo');
        }

        // Anche se è entrato dopo aver aperto la cornice, la risposta non è legata a chi è
        $this->post($this->url($modulo), $this->dati($modulo))->assertSessionHasNoErrors();
        $this->assertNull(RispostaModulo::query()->withoutGlobalScopes()->sole()->socio_id);
    }

    public function test_moduli_per_i_soci_e_con_invito_restano_chiusi(): void
    {
        $soci = $this->modulo(['accesso' => ModuloOnline::SOCI]);
        $invito = $this->modulo(['accesso' => ModuloOnline::INVITO]);
        foreach ([$this->url($soci), $this->url($invito, '?incorporato=1&invito='.$invito->invito)] as $url) {
            $risposta = $this->get($url, self::DENTRO)->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN')->assertSee('id="themeToggle"', false);
            $this->assertSame("'self'", $this->antenati($risposta));
        }
        $this->get($this->url($invito))->assertNotFound();

        // Senza sito, o con la CSP spenta, nemmeno quelli pubblici
        $pubblico = $this->modulo();
        config(['csp.enabled' => false]);
        $this->get($this->url($pubblico), self::DENTRO)->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        config(['csp.enabled' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->get($this->url($pubblico), self::DENTRO)->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_dopo_l_invio_a_pagina_intera_si_torna_al_sito(): void
    {
        $modulo = $this->modulo();
        $pagina = self::SITO.'/alberi';
        $this->get($this->url($modulo, '?ritorno='.urlencode($pagina)))->assertOk()->assertDontSee('Torna al sito');
        $this->post($this->url($modulo, '?ritorno='.urlencode($pagina)), $this->dati($modulo))->assertRedirect($dopo = route('pubblico.moduli.show', ['circolo', $modulo->id, 'ritorno' => $pagina]));
        $this->get($dopo)->assertOk()->assertSee('href="'.$pagina.'"', false)->assertSee('Torna al sito');

        // Un altro sito non conta: si torna a quello delle impostazioni
        $this->post($this->url($modulo, '?ritorno='.urlencode('https://altro.example/x')), $this->dati($modulo))->assertRedirect($dopo = route('pubblico.moduli.show', ['circolo', $modulo->id]));
        $this->get($dopo)->assertOk()->assertSee('href="'.self::SITO.'"', false)->assertDontSee('altro.example');

        // L'invito resta nell'indirizzo; senza un sito non c'è il pulsante
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $invito = $this->modulo(['accesso' => ModuloOnline::INVITO]);
        $this->post($this->url($invito, '?invito='.$invito->invito), $this->dati($invito))->assertRedirect($dopo = route('pubblico.moduli.show', ['circolo', $invito->id, 'invito' => $invito->invito]));
        $this->get($dopo)->assertOk()->assertSee('Risposta inviata')->assertDontSee('Torna al sito');
    }

    public function test_il_codice_e_nella_scheda_dei_soli_moduli_pubblici(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->syncRoles(['admin_associazione']);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
        $modulo = $this->modulo();
        $pagina = fn (ModuloOnline $m): TestResponse => $this->get(route('moduli-online.show', $m))->assertOk();

        $pagina($modulo)->assertSee('gestionale-modulo-'.$modulo->id)->assertSee("/a/circolo/moduli/{$modulo->id}?incorporato=1");
        foreach ([ModuloOnline::SOCI, ModuloOnline::INVITO] as $accesso) {
            $pagina($this->modulo(['accesso' => $accesso]))->assertDontSee('incorporato=1');
        }
        $pagina($this->modulo(['pubblicato' => false]))->assertDontSee('incorporato=1');
        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $pagina($modulo)->assertDontSee('incorporato=1');

        // Due moduli nella stessa pagina hanno cornici diverse
        $codice = fn (ModuloOnline $m): string => PaginaIncorporata::codice($this->associazione, 'modulo-'.$m->id, $m->titolo, 'pubblico.moduli.show', ['modulo' => $m->id]);
        $altro = $this->modulo();
        $this->assertStringContainsString('id="gestionale-modulo-'.$modulo->id.'"', $codice($modulo));
        $this->assertStringNotContainsString($modulo->id, $codice($altro));
    }
}
