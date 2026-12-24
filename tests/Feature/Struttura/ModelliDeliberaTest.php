<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\ModelloDelibera;
use App\Models\Movimento;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VotazioneRiunione;
use App\Services\Struttura\ModelliDelibera;
use App\Support\VociRendiconto;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ModelliDeliberaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-03-20 10:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->entra($this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entra(Associazione $associazione): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->withSession(['associazione_id' => $associazione->id]);
    }

    /** @param  list<array<string, mixed>>  $odg */
    private function riunione(array $odg): Riunione
    {
        $this->post('/riunioni', ['titolo' => 'Direttivo', 'data_ora' => '2027-03-18T21:00', 'luogo' => 'Sede', 'stato' => 'svolta', 'odg' => $odg])->assertSessionHasNoErrors();

        return Riunione::query()->latest('created_at')->firstOrFail();
    }

    public function test_il_verbale_nasce_con_il_testo_compilato(): void
    {
        RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'dati_form' => ['nome' => 'Ada', 'cognome' => 'Belli'], 'created_at' => '2027-03-10 10:00:00']);
        RichiestaIscrizione::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'dati_form' => ['nome' => 'Dopo', 'cognome' => 'Riunione'], 'created_at' => '2027-03-19 10:00:00']);
        $riunione = $this->riunione([
            ['punto' => 'Nuovi soci', 'modello' => 'ammissione_soci'],
            ['punto' => 'Varie', 'modello' => 'sparito'],
            ['punto' => 'Quote 2028', 'modello' => 'quote'],
        ]);
        $this->assertSame('ammissione_soci', $riunione->odg[0]['modello']);
        $this->assertArrayNotHasKey('modello', $riunione->odg[1]);
        VotazioneRiunione::query()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $riunione->id, 'punto_indice' => 0, 'esito' => 'approvato', 'favorevoli' => 5, 'contrari' => 1, 'astenuti' => 0]);

        $this->get("/riunioni/{$riunione->id}")->assertOk()->assertSee('Testo per il verbale')->assertSee('Ada Belli');
        $this->post("/riunioni/{$riunione->id}/genera-verbale")->assertSessionHas('success');
        $testo = (string) Verbale::query()->sole()->deliberazioni;
        $this->assertStringContainsString('Il consiglio direttivo, con 5 voti favorevoli, 1 contrari e 0 astenuti, approva l\'ammissione di: Ada Belli.', $testo);
        $this->assertStringNotContainsString('Dopo Riunione', $testo);
        $this->assertStringContainsString('annotata nel libro degli associati', $testo);
        $this->assertStringNotContainsString('fine_se', $testo);
        // Senza votazione i numeri restano da scrivere
        $this->assertStringContainsString('Punto 3 — Quote 2028.', $testo);
        $this->assertStringContainsString('con ________ voti favorevoli', $testo);
        $this->assertStringNotContainsString('{{', $testo);
        $this->get('/verbali?edit='.Verbale::query()->sole()->id)->assertOk()->assertSee('inserisciModello');
    }

    public function test_ammessi_senza_data_di_delibera_esito_negativo_e_ordine_dei_punti(): void
    {
        $domanda = fn (string $nome, array $dati): RichiestaIscrizione => RichiestaIscrizione::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'dati_form' => ['nome' => $nome, 'cognome' => 'Belli'], 'created_at' => '2027-03-10 10:00:00']);
        $domanda('Attesa', ['stato' => RichiestaIscrizione::STATO_IN_ATTESA]);
        $domanda('Approvata', ['stato' => RichiestaIscrizione::STATO_APPROVATA, 'gestita_at' => '2027-03-19 09:00:00']);
        $domanda('Prima', ['stato' => RichiestaIscrizione::STATO_APPROVATA, 'gestita_at' => '2027-03-12 09:00:00']);
        // Le 21 della riunione sono le 20 del server
        $domanda('Tardi', ['stato' => RichiestaIscrizione::STATO_IN_ATTESA, 'created_at' => '2027-03-18 20:30:00']);
        $riunione = $this->riunione([['punto' => 'Quote', 'modello' => 'quote'], ['punto' => 'Nuovi soci', 'modello' => 'ammissione_soci'], ['punto' => 'Altro', 'modello' => 'preventivo']]);
        VotazioneRiunione::query()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $riunione->id, 'punto_indice' => 1, 'esito' => 'respinto', 'favorevoli' => 1, 'contrari' => 5, 'astenuti' => 0]);

        $this->post("/riunioni/{$riunione->id}/genera-verbale")->assertSessionHas('success');
        $testo = (string) Verbale::query()->sole()->deliberazioni;
        $this->assertMatchesRegularExpression('/respinge l\'ammissione di: (Attesa Belli, Approvata Belli|Approvata Belli, Attesa Belli)\.\n/u', $testo);
        $this->assertStringNotContainsString('annotata nel libro', $testo);
        $this->assertMatchesRegularExpression('/^Punto 1 .*\nPunto 2 .*\nPunto 3 /su', $testo);
    }

    public function test_totali_del_rendiconto_solo_a_chi_vede_l_economia(): void
    {
        $voce = fn (string $tipo, string $codice): string => CategoriaMovimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'voce_rendiconto' => $codice])->id;
        $movimento = Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_ENTRATA, 'data' => '2026-05-01', 'importo' => 1250]);
        $riunione = $this->riunione([['punto' => 'Rendiconto', 'modello' => 'rendiconto']]);
        $modelli = app(ModelliDelibera::class);
        // Finché c'è un movimento senza voce i totali non si scrivono
        $this->assertStringContainsString('esercizio 2026: entrate ________, uscite ________, risultato ________', (string) $modelli->perPunto($riunione, 0));
        $movimento->update(['categoria_id' => $voce('entrata', collect(VociRendiconto::codici('entrata'))->first(fn (string $c): bool => str_starts_with($c, 'A')))]);
        $this->assertStringContainsString('entrate 1.250,00 euro, uscite 0,00 euro, risultato 1.250,00 euro.', (string) $modelli->perPunto($riunione, 0));
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_USCITA, 'data' => '2026-06-01', 'importo' => 50, 'categoria_id' => $voce('uscita', VociRendiconto::IMPOSTE)]);
        $this->assertStringContainsString('risultato 1.200,00 euro (dopo imposte e investimenti)', (string) $modelli->perPunto($riunione, 0));

        $segretario = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'operatore']);
        $segretario->givePermissionTo(['riunioni.view', 'riunioni.create', 'riunioni.update']);
        $this->actingAs($segretario);
        $this->assertStringContainsString('entrate ________, uscite ________', (string) $modelli->perPunto($riunione, 0));
    }

    public function test_si_cambia_si_ripristina_e_resta_dell_associazione(): void
    {
        $this->get('/modelli-delibera')->assertOk()->assertSee('Ammissione di nuovi soci')->assertDontSee('Rimetti il testo predefinito');
        $this->put('/modelli-delibera/quote', ['nome' => 'Quote', 'testo' => '<script>alert(1)</script>Redditi <10.000 euro {{organo}} {{boh}}'])->assertSessionHasNoErrors();
        $this->get('/modelli-delibera')->assertDontSee('<script>alert(1)</script>', false);
        $this->post('/modelli-delibera', ['nome' => 'Convenzione', 'testo' => 'Si approva la convenzione.'])->assertSessionHasNoErrors();
        $elenco = app(ModelliDelibera::class)->elenco();
        $this->assertSame('<script>alert(1)</script>Redditi <10.000 euro {{organo}} {{boh}}', $elenco['quote']['testo']);
        $this->assertCount(7, $elenco);
        $riunione = $this->riunione([['punto' => 'Quote', 'modello' => 'quote']]);
        $this->assertSame('<script>alert(1)</script>Redditi <10.000 euro Il consiglio direttivo ________', app(ModelliDelibera::class)->perPunto($riunione, 0));

        // Quello che non passa torna nella sua scheda, non nel modulo nuovo
        $pagina = $this->from('/modelli-delibera')->followingRedirects()->put('/modelli-delibera/quote', ['chiave' => 'quote', 'nome' => 'Nome da correggere', 'testo' => ''])->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="nome-quote"[^>]*value="Nome da correggere"/', (string) $pagina);
        $this->assertMatchesRegularExpression('/id="nome-nuovo"[^>]*value=""/', (string) $pagina);

        $proprio = ModelloDelibera::query()->whereNull('codice')->sole();
        $this->entra(Associazione::factory()->create());
        $this->get('/modelli-delibera')->assertOk()->assertDontSee('Convenzione')->assertDontSee('alert(1)');
        $this->put("/modelli-delibera/{$proprio->id}", ['nome' => 'x', 'testo' => 'x'])->assertNotFound();
        $this->delete("/modelli-delibera/{$proprio->id}")->assertNotFound();

        $this->entra($this->associazione);
        $this->delete('/modelli-delibera/quote')->assertSessionHas('success');
        $this->assertStringContainsString('fissare la quota', app(ModelliDelibera::class)->elenco()['quote']['testo']);
        $this->delete("/modelli-delibera/{$proprio->id}")->assertSessionHas('success');
        $this->assertSame(0, ModelloDelibera::query()->withoutGlobalScopes()->count());

        // Chi crea non per questo modifica o elimina
        $scrive = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'operatore']);
        $scrive->givePermissionTo(['riunioni.view', 'riunioni.create']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($scrive)->withSession(['associazione_id' => $this->associazione->id]);
        $this->post('/modelli-delibera', ['nome' => 'Suo', 'testo' => 'Testo'])->assertSessionHasNoErrors();
        $this->put('/modelli-delibera/quote', ['nome' => 'x', 'testo' => 'x'])->assertForbidden();
        $this->delete('/modelli-delibera/'.ModelloDelibera::query()->withoutGlobalScopes()->sole()->id)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs(Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'operatore']))->withSession(['associazione_id' => $this->associazione->id]);
        $this->get('/modelli-delibera')->assertForbidden();
    }
}
