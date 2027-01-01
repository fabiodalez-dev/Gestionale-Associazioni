<?php

namespace Tests\Feature\Comunicazione;

use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Lettera;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Lettere\LettereService;
use App\Services\Stampa\FoglioEtichette;
use App\Settings\BonificoSettings;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lettere su carta: destinatari, segnaposto, etichette, storico.
 */
class LettereTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Socio $senza;

    private Socio $con;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['nome' => 'Circolo Prova']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri']);
        $this->admin->assignRole('admin_associazione');
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $adulto = ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1950-01-01', 'indirizzo' => 'Via Roma 1', 'cap' => '35100', 'citta' => 'Padova', 'provincia' => 'PD'];
        $this->senza = Socio::factory()->create(['nome' => 'Rosa', 'cognome' => 'Bianchi', 'email' => null] + $adulto);
        $this->con = Socio::factory()->create(['nome' => 'Ugo', 'cognome' => 'Verdi', 'email' => 'ugo@example.test', 'email_opt_out' => false] + $adulto);
    }

    /** @param array<string, mixed> $dati */
    private function prepara(array $dati = []): Lettera
    {
        $this->post(route('lettere.store'), $dati + ['chi' => 'tutti', 'solo_senza_email' => '1', 'oggetto' => 'Avviso', 'testo' => "Gentile {NOME} <b>{COGNOME}</b>,\n{NOME_ASSOCIAZIONE} {IMPORTO}"])
            ->assertSessionHasNoErrors()->assertRedirect();

        return Lettera::query()->latest()->latest('id')->firstOrFail();
    }

    public function test_solo_a_chi_non_riceve_le_email_con_i_segnaposto_risolti(): void
    {
        $this->get(route('lettere.index'))->assertOk()->assertSee('Lettere ed etichette');
        $lettera = $this->prepara();
        $servizio = app(LettereService::class);
        $pagine = $servizio->pagine($lettera, $this->associazione, 1);

        $this->assertCount(1, $pagine);
        $this->assertSame(['Rosa Bianchi', 'Via Roma 1', '35100 Padova (PD)'], $pagine[0]['indirizzo']);
        $this->assertStringContainsString('Gentile Rosa &lt;b&gt;Bianchi&lt;/b&gt;,<br', $pagine[0]['testo']);
        $this->assertStringContainsString('Circolo Prova', $pagine[0]['testo']);

        $this->get(route('lettere.show', $lettera))->assertOk()->assertSee('Bianchi')->assertDontSee('Verdi');
        foreach ([route('lettere.pdf', $lettera), route('lettere.etichette', [$lettera, 'formato' => '3x8']), route('lettere.consegna', $lettera)] as $url) {
            $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        }
        $this->get(route('lettere.pdf', [$lettera, 'parte' => 2]))->assertNotFound();

        $this->con->update(['email_opt_out' => true]);
        $this->assertSame(2, $this->prepara()->destinatari()->count());
    }

    public function test_etichette_saltano_chi_non_ha_indirizzo_e_i_posti_gia_usati(): void
    {
        $this->con->update(['indirizzo' => null]);
        $lettera = $this->prepara(['solo_senza_email' => null]);
        $foglio = FoglioEtichette::formato('3x8');
        $fogli = app(LettereService::class)->etichette($lettera, $foglio, 23);

        $this->assertCount(1, $fogli);
        $this->assertCount(1, $fogli[0]);
        $this->assertSame($foglio->posizione(23)['x'], $fogli[0][0]['x']);
        $this->get(route('lettere.show', $lettera))->assertOk()->assertSee('Senza indirizzo completo');
    }

    public function test_ai_minorenni_scrive_a_chi_ne_ha_la_tutela(): void
    {
        $this->senza->update(['data_nascita' => OraItaliana::giorno()->subYears(10)->toDateString()]);
        $this->assertSame('Ai genitori di Rosa Bianchi', LettereService::indirizzo($this->senza->fresh())[0]);
        $this->senza->update(['tutore_nome' => 'Anna Bianchi']);
        $this->assertSame('Anna Bianchi', LettereService::indirizzo($this->senza->fresh())[0]);
    }

    public function test_solleciti_e_convocazione_partono_con_il_testo_pronto(): void
    {
        foreach ([$this->senza, $this->con] as $socio) {
            Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => 2026, 'importo' => 25, 'data_pagamento' => $socio->is($this->con) ? '2026-02-01' : null]);
        }
        $this->get(route('lettere.index', ['solleciti' => 2026]))->assertOk()->assertSee('Quota associativa 2026');
        $lettera = $this->prepara(['chi' => null, 'solleciti' => 2026, 'solo_senza_email' => null]);
        $this->assertStringContainsString('€ 25,00', app(LettereService::class)->pagine($lettera, $this->associazione, 1)->sole()['testo']);

        // La lettera vale come sollecito, e il codice del bonifico è quello della quota dell'anno
        $this->assertDatabaseHas('promemoria_inviati', ['socio_id' => $this->senza->id, 'tipo' => 'sollecito_quota', 'step' => 2026]);
        $this->get(route('lettere.index', ['solleciti' => 2026]))->assertDontSee('risulta ancora da versare.'."\n".'{BONIFICO}');
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456']);
        $testo = $this->get(route('lettere.index', ['solleciti' => 2026]))->assertSee('risulta ancora da versare.'."\n".'{BONIFICO}')->viewData('testo');
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->senza->id, 'anno' => 2027, 'importo' => 25, 'data_pagamento' => null]);
        $pagina = app(LettereService::class)->pagine($this->prepara(['chi' => null, 'solleciti' => 2026, 'testo' => $testo]), $this->associazione, 1)->sole()['testo'];
        $this->assertStringContainsString(Quota::query()->where('socio_id', $this->senza->id)->where('anno', 2026)->sole()->codicePagamento(), $pagina);

        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea annuale', 'odg' => [['punto' => 'Rendiconto']]]);
        RiunionePartecipante::query()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $riunione->id, 'socio_id' => $this->con->id, 'stato' => RiunionePartecipante::STATO_INVITATO]);
        $this->get(route('lettere.index', ['riunione' => $riunione->id]))->assertOk()->assertSee('1. Rendiconto');
        $this->assertSame([$this->con->id], $this->prepara(['chi' => null, 'riunione_id' => $riunione->id, 'solo_senza_email' => null])->destinatari()->pluck('socio_id')->all());
        $this->post(route('lettere.store'), ['riunione_id' => $riunione->id, 'solo_senza_email' => '1', 'oggetto' => 'x', 'testo' => 'y'])->assertSessionHasErrors('chi');
    }

    public function test_email_facoltativa_salvo_per_chi_entra_nell_area_soci(): void
    {
        $dati = fn (Socio $s) => ['nome' => $s->nome, 'cognome' => $s->cognome, 'numero_socio' => $s->numero_socio, 'email' => '', 'data_nascita' => '1950-01-01', 'data_iscrizione' => '2020-01-01', 'stato' => Socio::STATO_ATTIVO];
        $this->con->forceFill(['password_hash' => 'Una-Password-Sicura-2026!'])->save();
        $this->put(route('soci.update', $this->con), $dati($this->con))->assertSessionHasErrors('email');

        $this->con->forceFill(['password_hash' => null])->save();
        $this->put(route('soci.update', $this->con), $dati($this->con))->assertSessionHasNoErrors();
        $this->assertNull($this->con->fresh()->email);
        $this->get(route('soci.show', $this->con))->assertOk();
        $this->get(route('soci.index'))->assertOk();
    }

    public function test_isolamento_permessi_e_unione_dei_soci(): void
    {
        $lettera = $this->prepara(['solo_senza_email' => null]);
        app(MergeSociService::class)->merge($this->senza, $this->con);
        $this->assertSame([$this->senza->id], app(LettereService::class)->destinatari($lettera)->pluck('lettera_destinatari.socio_id')->all());

        $semplice = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($semplice)->get(route('lettere.index'))->assertForbidden();

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->get(route('lettere.show', $lettera))->assertNotFound();
        $this->get(route('lettere.pdf', $lettera))->assertNotFound();
    }

    public function test_dalla_campagna_scrive_a_tutti_quelli_da_rinnovare(): void
    {
        $this->associazione->update(['costo_tessera' => 30]);
        $this->get(route('campagna-rinnovi.index'))->assertOk()->assertSee(route('lettere.index', ['rinnovi' => 1]), false);
        $this->get(route('lettere.index', ['rinnovi' => 1]))->assertOk()->assertSee('Rinnovo tesseramento');

        // Attiva, senza email e senza quota: la riceve ora, chi legge le email no
        $lettera = $this->prepara(['chi' => null, 'rinnovi' => '1']);
        $this->assertSame([$this->senza->id], $lettera->destinatari()->pluck('socio_id')->all());
        $this->assertSame([$this->senza->id], Quota::query()->pluck('socio_id')->all());
        $this->assertStringContainsString('€ 30,00', app(LettereService::class)->pagine($lettera, $this->associazione, 1)->sole()['testo']);
        $this->prepara(['chi' => null, 'rinnovi' => '1']);
        $this->assertSame(1, Quota::query()->count());
    }

    public function test_convocazione_su_carta_anche_senza_elenco_gia_calcolato(): void
    {
        $assemblea = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'organo' => (string) array_key_first(Riunione::QUORUM_PREDEFINITI), 'stato' => Riunione::STATO_PIANIFICATA, 'data_ora' => now()->addMonth()]);
        $lettera = $this->prepara(['chi' => null, 'riunione_id' => $assemblea->id, 'solo_senza_email' => null]);
        $this->assertSame(2, $lettera->destinatari()->count());
        $this->assertNotNull($assemblea->fresh()->aventi_diritto_at);

        $direttivo = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'organo' => Riunione::ORGANO_DIRETTIVO, 'stato' => Riunione::STATO_PIANIFICATA]);
        Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->con->id]);
        $this->assertSame([$this->con->id], $this->prepara(['chi' => null, 'riunione_id' => $direttivo->id, 'solo_senza_email' => null])->destinatari()->pluck('socio_id')->all());
        $this->post(route('lettere.store'), ['solleciti' => 2020, 'solo_senza_email' => '1', 'oggetto' => 'x', 'testo' => 'y'])->assertSessionHasErrors(['chi' => 'Nessun socio da questa scelta.']);
    }

    public function test_etichette_ed_elenco_si_scaricano_a_parti(): void
    {
        $lettera = $this->prepara(['solo_senza_email' => null]);
        $servizio = app(LettereService::class);
        $foglio = FoglioEtichette::formato('2x4');
        $this->assertCount(1, $servizio->etichette($lettera, $foglio, 0, 1));
        $this->assertSame([], $servizio->etichette($lettera, $foglio, 0, 2));
        $this->get(route('lettere.etichette', [$lettera, 'formato' => '2x4', 'parte' => 2]))->assertSessionHas('error');
        $this->get(route('lettere.consegna', [$lettera, 'parte' => 2]))->assertNotFound();
    }
}
