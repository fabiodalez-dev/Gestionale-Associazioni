<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convenzione;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\Mansione;
use App\Models\PaymentGatewaySetting;
use App\Models\RaccoltaFondi;
use App\Models\Socio;
use App\Models\Utente;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Corsi, convenzioni, volontariato e raccolte fondi in un iframe del sito dell'associazione (#376). */
class AltrePagineIncorporateTest extends TestCase
{
    use RefreshDatabase;

    private const SITO = 'https://www.circolo.example';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 10:00:00');
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => self::SITO.'/home']);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function corso(): Corso
    {
        return Corso::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Judo bimbi', 'stato' => Corso::STATO_ATTIVO, 'sul_sito' => true]);
    }

    /** @param  array<string, mixed>  $dati */
    private function raccolta(array $dati = []): RaccoltaFondi
    {
        return RaccoltaFondi::create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Un pulmino nuovo', 'dal' => '2027-03-01', 'al' => '2027-03-31', 'pubblica' => true, 'testo' => 'Per le gare.', 'obiettivo' => 1000]);
    }

    private function incorporabile(TestResponse $risposta): TestResponse
    {
        $this->assertStringContainsString("frame-ancestors 'self' ".self::SITO, (string) $risposta->headers->get('Content-Security-Policy'));

        return $risposta->assertOk()->assertHeaderMissing('X-Frame-Options')->assertSee('gestionale-altezza')->assertSee('<base target="_top">', false);
    }

    /** @return array<string, array{string, string}> */
    public static function elenchi(): array
    {
        return ['corsi' => ['corsi', 'Al momento non ci sono corsi aperti.'], 'convenzioni' => ['convenzioni', 'Al momento non ci sono convenzioni.'], 'volontariato' => ['volontariato', 'Al momento non ci sono posizioni aperte.']];
    }

    #[DataProvider('elenchi')]
    public function test_un_elenco_vuoto_dice_che_non_c_e_niente(string $pagina, string $frase): void
    {
        $this->incorporabile($this->get("/a/circolo/{$pagina}?incorporato=1"))->assertSee($frase);
        // La pagina intera resta com'era: senza niente da mostrare non esiste
        $this->get("/a/circolo/{$pagina}")->assertNotFound();
    }

    public function test_corsi_senza_le_iscrizioni_di_chi_ha_fatto_l_accesso(): void
    {
        $corso = $this->corso();
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Ferri', 'email' => 'ada@example.com', 'stato' => Socio::STATO_ATTIVO]);
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'ada@example.com', 'socio_id' => $socio->id]);
        IscrizioneCorso::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'socio_id' => $socio->id, 'stato' => IscrizioneCorso::STATO_ATTIVA, 'data_iscrizione' => '2027-03-01']);

        $this->actingAs($account, 'account');
        $this->get('/a/circolo/corsi')->assertOk()->assertSee('Le mie iscrizioni')->assertSee('Ada Ferri');
        $this->incorporabile($this->get('/a/circolo/corsi?incorporato=1'))->assertSee('Judo bimbi')->assertDontSee('Le mie iscrizioni')->assertDontSee('Ferri');
        // Il corso si apre a pagina intera
        $this->associazione->moduli()->aggiorna(['lingue' => ['en']]);
        $this->get('/a/circolo/corsi?incorporato=1&lang=en')->assertSee(route('pubblico.corsi.show', ['associazione' => 'circolo', 'corso' => $corso->id, 'lang' => 'en']));
    }

    public function test_convenzioni_e_posizioni_con_i_loro_link(): void
    {
        Convenzione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Libreria del Porto', 'vantaggio' => 'Sconto del 10%', 'sul_sito' => true]);
        $posizione = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Accoglienza', 'pubblica' => true]);

        $this->incorporabile($this->get('/a/circolo/convenzioni?incorporato=1'))->assertSee('Libreria del Porto')->assertDontSee('Al momento non ci sono');
        $this->incorporabile($this->get('/a/circolo/volontariato?incorporato=1&ritorno='.urlencode(self::SITO.'/aiuta')))->assertSee('Accoglienza')
            ->assertSee(route('pubblico.volontariato.show', ['associazione' => 'circolo', 'mansione' => $posizione->id, 'ritorno' => self::SITO.'/aiuta']));
        // La candidatura, con il suo modulo, resta chiusa
        $this->get("/a/circolo/volontariato/{$posizione->id}?incorporato=1")->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_dalle_pagine_intere_si_torna_al_sito_da_cui_si_e_partiti(): void
    {
        $corso = $this->corso();
        $posizione = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Accoglienza', 'pubblica' => true]);
        $pagina = self::SITO.'/aiuta';
        $link = 'href="'.$pagina.'"';
        foreach (['corsi/'.$corso->id, 'volontariato/'.$posizione->id, 'volontariato'] as $url) {
            $this->get("/a/circolo/{$url}?ritorno=".urlencode($pagina))->assertOk()->assertSee($link, false);
            // Senza chiederlo, o verso un sito che non è dell'associazione, il link non c'è
            foreach (['', '?ritorno='.urlencode('https://altrui.example.net/aiuta')] as $altro) {
                $this->get("/a/circolo/{$url}{$altro}")->assertOk()->assertDontSee('Torna al sito dell');
            }
        }
        // Dall'elenco si apre una posizione senza perdere la strada del ritorno
        $aperta = ['associazione' => 'circolo', 'mansione' => $posizione->id];
        $this->get('/a/circolo/volontariato?ritorno='.urlencode($pagina))->assertSee('href="'.e(route('pubblico.volontariato.show', $aperta + ['ritorno' => $pagina])).'"', false);
        $this->get('/a/circolo/volontariato')->assertSee('href="'.route('pubblico.volontariato.show', $aperta).'"', false);
        // Dentro il sito ci si è già
        $this->get('/a/circolo/volontariato?incorporato=1&ritorno='.urlencode($pagina))->assertOk()->assertDontSee('Torna al sito dell');

        $candidato = ['nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna@example.com', 'data_nascita' => '1990-05-04', 'privacy' => '1'];
        $this->post("/a/circolo/volontariato/{$posizione->id}", ['ritorno' => $pagina] + $candidato)
            ->assertRedirect(route('pubblico.volontariato.index', ['associazione' => 'circolo', 'ritorno' => $pagina]));
        $this->post("/a/circolo/volontariato/{$posizione->id}", ['ritorno' => 'https://altrui.example.net', 'email' => 'eva@example.com'] + $candidato)
            ->assertRedirect(route('pubblico.volontariato.index', 'circolo'));
    }

    public function test_raccolta_con_un_pulsante_al_posto_del_modulo(): void
    {
        $raccolta = $this->raccolta();
        $url = "/a/circolo/raccolte/{$raccolta->id}";
        // Senza un modo per pagare il pulsante non porterebbe da nessuna parte
        $this->incorporabile($this->get($url.'?incorporato=1'))->assertSee('Un pulmino nuovo')->assertDontSee('Dona ora');

        PaymentGatewaySetting::factory()->conStripe()->create(['associazione_id' => $this->associazione->id]);
        $intera = route('pubblico.raccolte.show', ['associazione' => 'circolo', 'raccolta' => $raccolta->id, 'ritorno' => self::SITO.'/dona']);
        $this->incorporabile($this->get($url.'?incorporato=1&ritorno='.urlencode(self::SITO.'/dona')))->assertSee('Dona ora')->assertSee($intera)
            ->assertSee('role="progressbar"', false)->assertDontSee('name="importo"', false)->assertDontSee('name="_token"', false);
        $this->get($url)->assertOk()->assertSee('name="importo"', false)->assertDontSee('Dona ora');

        // Chiusa: si vede com'è andata, senza pulsante. Tolta dal sito: non c'è
        $chiusa = $this->raccolta(['dal' => '2027-01-01', 'al' => '2027-01-31']);
        $this->incorporabile($this->get("/a/circolo/raccolte/{$chiusa->id}?incorporato=1"))->assertSee('Raccolta chiusa')->assertDontSee('Dona ora');
        $raccolta->update(['pubblica' => false]);
        $this->get($url.'?incorporato=1')->assertNotFound();
    }

    public function test_il_codice_della_raccolta_e_nella_sua_scheda(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->syncRoles(['admin_associazione']);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
        $raccolta = $this->raccolta();
        $scheda = route('raccolte.show', $raccolta);

        $this->get($scheda)->assertOk()->assertSee("/a/circolo/raccolte/{$raccolta->id}?incorporato=1")->assertSee('gestionale-raccolta-'.$raccolta->id);
        config(['csp.enabled' => false]);
        $this->get($scheda)->assertOk()->assertDontSee('incorporato=1');
        config(['csp.enabled' => true]);
        $this->associazione->moduli()->aggiorna(['sito_web' => null]);
        $this->get($scheda)->assertOk()->assertDontSee('incorporato=1');
    }
}
