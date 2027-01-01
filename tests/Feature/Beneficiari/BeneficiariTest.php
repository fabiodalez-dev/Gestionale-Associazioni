<?php

namespace Tests\Feature\Beneficiari;

use App\Models\Associazione;
use App\Models\Bando;
use App\Models\Beneficiario;
use App\Models\Intervento;
use App\Models\Progetto;
use App\Models\Sede;
use App\Models\TipoServizio;
use App\Models\Utente;
use App\Services\Beneficiari\ServiziErogati;
use App\Services\Privacy\Conservazione;
use App\Services\Relazioni\BilancioSocialeService;
use App\Settings\BeneficiariSettings;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Beneficiari: permessi, dati cifrati, consegna con il codice, numeri senza persone. */
class BeneficiariTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private TipoServizio $pacco;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->associazione->impostazioni(BeneficiariSettings::class)->aggiorna(['attivo' => true, 'solo_codice' => false]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->syncRoles(['admin_associazione']);
        $this->pacco = TipoServizio::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Pacco alimentare', 'unita' => 'pacchi']);
        $this->come($this->admin);
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    private function operatore(string ...$permessi): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['operatore']);
        $utente->givePermissionTo($permessi);

        return $utente;
    }

    /** @param  array<string, mixed>  $altro */
    private function scheda(array $altro = []): Beneficiario
    {
        static $n = 100;

        return Beneficiario::query()->create($altro + ['associazione_id' => $this->associazione->id, 'codice' => 'B-0'.(++$n), 'tipo' => 'persona', 'componenti' => 1]);
    }

    public function test_scheda_cifrata_con_informativa_e_traccia(): void
    {
        $dati = ['tipo' => 'nucleo', 'componenti' => 4, 'nome' => 'Rosmunda Bianchi', 'recapito' => '3331112222'];
        $this->post(route('beneficiari.store'), $dati)->assertSessionHasErrors('informativa_il');
        $this->post(route('beneficiari.store'), $dati + ['informativa_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();

        $scheda = Beneficiario::query()->sole();
        $this->assertSame(['B-0001', 4, 'Rosmunda Bianchi'], [$scheda->codice, $scheda->componenti, $scheda->dati['nome']]);
        $this->assertStringNotContainsString('Rosmunda', (string) DB::table('beneficiari')->value('dati'));

        $this->get(route('beneficiari.index', ['q' => 'bianchi']))->assertOk()->assertSee('Rosmunda Bianchi');
        $this->get(route('beneficiari.index', ['q' => 'verdi']))->assertOk()->assertDontSee('Rosmunda Bianchi');
        $this->get(route('beneficiari.edit', $scheda))->assertOk()->assertSee('3331112222');
        $this->get(route('beneficiari.edit', $scheda))->assertOk();
        // Il registro dice chi ha aperto la scheda, non cosa c'è scritto
        $this->assertSame(1, DB::table('activity_log')->where('subject_id', $scheda->id)->where('event', 'consultato')->count());
        $this->assertStringNotContainsString('Rosmunda', (string) json_encode(DB::table('activity_log')->get()));
    }

    public function test_solo_codice_non_salva_nomi_e_spento_non_esiste(): void
    {
        $regole = $this->associazione->impostazioni(BeneficiariSettings::class);
        $regole->aggiorna(['solo_codice' => true]);
        $this->get(route('beneficiari.create'))->assertOk()->assertDontSee('name="nome"', false);
        $this->post(route('beneficiari.store'), ['tipo' => 'persona', 'componenti' => 3, 'nome' => 'Rosmunda Bianchi', 'informativa_il' => OraItaliana::oggi()->toDateString()])->assertSessionHasNoErrors();
        $scheda = Beneficiario::query()->sole();
        $this->assertSame([null, 1], [$scheda->dati, $scheda->componenti]);

        $this->post(route('configurazioni.beneficiari'), ['attivo' => 0, 'solo_codice' => 1])->assertRedirect();
        $this->get(route('beneficiari.index'))->assertNotFound();
        $this->get(route('beneficiari.consegna'))->assertNotFound();
    }

    public function test_permessi_e_isolamento(): void
    {
        $scheda = $this->scheda(['dati' => ['nome' => 'Rosmunda Bianchi'], 'informativa_il' => OraItaliana::giorno()]);

        $this->come($this->operatore());
        $this->get(route('beneficiari.index'))->assertForbidden();
        $this->get(route('beneficiari.consegna'))->assertForbidden();

        // Chi consegna vede il codice, mai il nome
        $sportello = $this->operatore();
        $sportello->syncRoles(['addetto_servizi']);
        $this->come($sportello);
        $this->get(route('beneficiari.index'))->assertForbidden();
        $this->get(route('beneficiari.edit', $scheda))->assertForbidden();
        $this->get(route('beneficiari.numeri'))->assertForbidden();
        $this->post(route('beneficiari.tessera', $scheda))->assertForbidden();
        $this->get(route('beneficiari.consegna', ['codice' => strtolower($scheda->codice)]))->assertOk()->assertSee($scheda->codice)->assertDontSee('Rosmunda');

        $referente = $this->operatore();
        $referente->syncRoles(['referente_beneficiari']);
        $this->come($referente);
        $this->get(route('beneficiari.edit', $scheda))->assertOk()->assertSee('Rosmunda');
        $this->get(route('beneficiari.consegna'))->assertOk();

        // Chi vede solo alcune sedi non entra
        $limitato = $this->operatore('beneficiari.gestire');
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $limitato->sedi()->attach(Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord'])->id);
        $this->come($limitato);
        $this->get(route('beneficiari.index'))->assertForbidden();

        $altra = Associazione::factory()->create();
        $altra->impostazioni(BeneficiariSettings::class)->aggiorna(['attivo' => true]);
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $scheda->nuovaTessera();
        $this->come($estraneo);
        $this->get(route('beneficiari.edit', $scheda))->assertNotFound();
        $this->get(route('beneficiari.ritiro', $scheda->token))->assertRedirect(route('beneficiari.consegna'));
        $this->post(route('beneficiari.interventi.store', $scheda), ['tipo_servizio_id' => $this->pacco->id, 'data' => OraItaliana::oggi()->toDateString(), 'quantita' => 1])->assertNotFound();
        $this->assertSame(0, Intervento::query()->withoutGlobalScopes()->count());
    }

    public function test_ritiro_con_la_tessera_e_doppio_nello_stesso_giorno(): void
    {
        $scheda = $this->scheda();
        $pdf = $this->post(route('beneficiari.tessera', $scheda))->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $vecchia = $scheda->refresh()->token;
        $this->post(route('beneficiari.tessera', $scheda))->assertOk();

        $this->come($this->operatore('beneficiari.consegnare'));
        $this->get(route('beneficiari.ritiro', $vecchia))->assertRedirect(route('beneficiari.consegna'));
        $this->get(route('beneficiari.ritiro', $scheda->refresh()->token))->assertOk()->assertSee($scheda->codice);

        $dati = ['tipo_servizio_id' => $this->pacco->id, 'data' => now('Europe/Rome')->toDateString(), 'quantita' => 2];
        $this->post(route('beneficiari.interventi.store', $scheda), $dati)->assertSessionHasNoErrors();
        $this->post(route('beneficiari.interventi.store', $scheda), $dati)->assertSessionHasErrors('ripeti');
        $this->assertSame(1, $scheda->interventi()->count());
        $this->post(route('beneficiari.interventi.store', $scheda), $dati + ['ripeti' => 1])->assertSessionHasNoErrors();
        $this->assertSame(2, $scheda->interventi()->count());
        $this->delete(route('beneficiari.interventi.destroy', $scheda->interventi()->firstOrFail()))->assertForbidden();

        $scheda->update(['chiuso_il' => OraItaliana::giorno()]);
        $this->get(route('beneficiari.ritiro', $scheda->token))->assertRedirect(route('beneficiari.consegna'));
        $this->post(route('beneficiari.interventi.store', $scheda), ['ripeti' => 1] + $dati)->assertSessionHasErrors('data');
    }

    public function test_numeri_per_progetto_e_bando_senza_persone(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Dispensa']);
        $bando = Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bando aiuti', 'ente' => 'Comune', 'progetto_id' => $progetto->id, 'spese_dal' => OraItaliana::giorno()->subYears(3), 'spese_al' => OraItaliana::giorno()->subYear()]);
        $trasporto = TipoServizio::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Trasporto', 'unita' => 'viaggi']);
        foreach ([4, 2, 1] as $i => $componenti) {
            $scheda = $this->scheda(['tipo' => 'nucleo', 'componenti' => $componenti, 'dati' => ['nome' => 'Famiglia '.$i], 'informativa_il' => OraItaliana::giorno()]);
            foreach ([$progetto->id, null] as $p) {
                Intervento::query()->create(['associazione_id' => $this->associazione->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $this->pacco->id, 'progetto_id' => $p, 'data' => OraItaliana::giorno(), 'quantita' => 1.5]);
            }
        }
        Intervento::query()->create(['associazione_id' => $this->associazione->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $trasporto->id, 'data' => OraItaliana::giorno(), 'quantita' => 1]);
        Intervento::query()->create(['associazione_id' => $this->associazione->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $trasporto->id, 'data' => OraItaliana::giorno()->subYears(2), 'quantita' => 1]);

        $servizi = app(ServiziErogati::class);
        $oggi = OraItaliana::oggi()->toDateString();
        $tutto = $servizi->riepilogo($oggi, $oggi);
        $this->assertSame([7, 3, 7], [$tutto['interventi'], $tutto['beneficiari'], $tutto['persone']]);
        $this->assertSame(['nome' => 'Pacco alimentare', 'unita' => 'pacchi', 'interventi' => 6, 'quantita' => 9.0, 'beneficiari' => 3, 'persone' => 7], $tutto['servizi'][0]);
        $this->get(route('beneficiari.numeri', ['progetto' => $progetto->id]))->assertOk()->assertSee('3 interventi per 3 beneficiari')->assertDontSee('Famiglia');
        // Il modulo manda sempre le date: scelto un bando valgono le sue, poi si possono cambiare
        Intervento::query()->create(['associazione_id' => $this->associazione->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $trasporto->id, 'progetto_id' => $progetto->id, 'data' => OraItaliana::giorno()->subYears(2), 'quantita' => 1]);
        $modulo = ['dal' => $oggi, 'al' => $oggi, 'progetto' => '', 'bando' => $bando->id];
        $this->get(route('beneficiari.numeri', $modulo + ['bando_prima' => '']))->assertOk()->assertSee('1 interventi per 1 beneficiari')->assertSee('value="'.OraItaliana::giorno()->subYears(3)->toDateString().'"', false);
        $this->get(route('beneficiari.numeri', $modulo + ['bando_prima' => $bando->id]))->assertOk()->assertSee('3 interventi per 3 beneficiari');
        $this->assertStringContainsString('Trasporto', $this->get(route('beneficiari.export', ['bando' => $bando->id]))->assertOk()->streamedContent());

        $csv = $this->get(route('beneficiari.export', ['dal' => $oggi, 'al' => $oggi]))->assertOk()->streamedContent();
        $this->assertStringContainsString('meno di 3', $csv);
        $this->assertStringNotContainsString('Famiglia', $csv);

        // Nel bilancio sociale il servizio con una sola persona non compare
        $dati = app(BilancioSocialeService::class)->calcola($this->associazione, OraItaliana::giorno()->year);
        $this->assertSame(['Pacco alimentare'], array_column($dati['attivita']['servizi']['servizi'], 'nome'));
        // né si ricava per differenza dai totali
        $this->assertSame(6, $dati['attivita']['servizi']['interventi']);
    }

    public function test_cancellare_i_dati_lascia_i_conteggi(): void
    {
        $vecchia = $this->scheda(['dati' => ['nome' => 'Rosmunda Bianchi'], 'informativa_il' => OraItaliana::giorno()]);
        $recente = $this->scheda(['dati' => ['nome' => 'Lia Neri'], 'informativa_il' => OraItaliana::giorno()]);
        Beneficiario::query()->toBase()->update(['created_at' => now()->subYears(5)]);
        foreach ([[$vecchia, OraItaliana::giorno()->subYears(3)], [$recente, OraItaliana::giorno()]] as [$scheda, $giorno]) {
            Intervento::query()->create(['associazione_id' => $this->associazione->id, 'beneficiario_id' => $scheda->id, 'tipo_servizio_id' => $this->pacco->id, 'data' => $giorno]);
        }
        DB::table('regole_conservazione')->insert(['id' => (string) str()->uuid(), 'associazione_id' => $this->associazione->id, 'categoria' => 'beneficiari', 'mesi' => 24]);

        $servizio = app(Conservazione::class);
        $anteprima = $servizio->anteprima($this->associazione->id);
        $this->assertSame([$vecchia->codice], array_column($anteprima['beneficiari']['righe'], 'nome'));
        $this->assertSame(['beneficiari' => 1], $servizio->applica($this->associazione->id, $anteprima));
        $this->assertNull($vecchia->refresh()->dati);
        $this->assertNotNull($vecchia->ridotto_il);
        $this->assertSame(1, $vecchia->interventi()->count());
        $this->assertSame('Lia Neri', $recente->refresh()->dati['nome']);

        // La stessa cosa su richiesta della persona
        $this->delete(route('beneficiari.destroy', $recente))->assertRedirect();
        $this->assertNull($recente->refresh()->dati);
        $this->put(route('beneficiari.update', $recente), ['tipo' => 'persona', 'componenti' => 1])->assertStatus(409);
        // Il codice di una scheda cancellata non torna libero
        $mai = $this->scheda(['codice' => 'B-0900', 'dati' => ['nome' => 'Ada Verdi'], 'informativa_il' => OraItaliana::giorno()]);
        $this->delete(route('beneficiari.destroy', $mai))->assertRedirect();
        $this->assertNull($mai->refresh()->dati);
        $this->assertSame('B-0901', Beneficiario::prossimoCodice($this->associazione->id));
        // Chi toglie un servizio resta scritto
        $this->delete(route('beneficiari.interventi.destroy', $vecchia->interventi()->firstOrFail()))->assertRedirect();
        $this->assertStringContainsString('Pacco alimentare', (string) DB::table('activity_log')->where('description', 'Servizio tolto da una scheda')->value('properties'));
    }
}
