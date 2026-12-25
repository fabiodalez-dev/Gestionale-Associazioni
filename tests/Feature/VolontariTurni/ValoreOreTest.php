<?php

namespace Tests\Feature\VolontariTurni;

use App\Models\Associazione;
use App\Models\Bando;
use App\Models\CategoriaMovimento;
use App\Models\Mansione;
use App\Models\Movimento;
use App\Models\Progetto;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\VolontariTurni\RegistroOreService;
use App\Services\VolontariTurni\ValoreVolontariato;
use App\Settings\EnteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Valore delle ore di volontariato: solo iscritti nel registro, tariffa
 * fissata alla registrazione, uso in soglie, rendiconto, bilancio e bandi.
 */
class ValoreOreTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param array<string, mixed> $registro */
    private function volontario(array $registro = [], array $socio = []): Socio
    {
        $socio = $this->creaSocio(['volontario_attivo' => true] + $socio);
        VolontarioRegistro::query()->create($registro + ['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'numero' => 1 + (int) VolontarioRegistro::query()->max('numero'), 'nome' => $socio->nome, 'cognome' => $socio->cognome, 'residenza' => 'Via Roma 1', 'iniziato_il' => '2026-01-01']);

        return $socio;
    }

    private function mansione(string $nome, ?string $tariffa = null): Mansione
    {
        return Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'valore_orario' => $tariffa]);
    }

    private function ore(Socio $socio, string $ore, string $data, ?Mansione $mansione = null): void
    {
        $this->post(route('registro-ore.manuali'), ['socio_id' => $socio->id, 'ore' => $ore, 'data' => $data, 'mansione_id' => $mansione?->id])->assertSessionHasNoErrors();
    }

    /** @return array{ore: float, valore: float, senza_tariffa: float, fuori_registro: float} */
    private function totali(): array
    {
        return app(ValoreVolontariato::class)->totali('2026-01-01', '2026-12-31');
    }

    public function test_contano_solo_gli_iscritti_nel_registro_quel_giorno(): void
    {
        $cucina = $this->mansione('Cucina', '12.50');
        $this->ore($this->volontario(), '4', '2026-03-01', $cucina);
        $this->ore($this->creaSocio(), '3', '2026-03-01', $cucina);
        $this->assertSame(['ore' => 4.0, 'valore' => 50.0, 'senza_tariffa' => 0.0, 'fuori_registro' => 3.0], $this->totali());

        // Il primo e l'ultimo giorno contano, prima e dopo no
        $occasionale = $this->volontario(['sezione' => 'occasionale', 'iniziato_il' => '2026-05-10', 'cessato_il' => '2026-05-12']);
        foreach (['2026-05-09', '2026-05-10', '2026-05-12', '2026-05-13'] as $giorno) {
            $this->ore($occasionale, '1', $giorno, $cucina);
        }
        $this->assertSame(['ore' => 6.0, 'valore' => 75.0, 'senza_tariffa' => 0.0, 'fuori_registro' => 5.0], $this->totali());

        // Scritto nel registro senza numero socio: vale il codice fiscale
        $this->ore($this->volontario(['socio_id' => null, 'codice_fiscale' => 'RSSMRA80A01H501U'], ['codice_fiscale' => 'RSSMRA80A01H501U']), '2', '2026-06-01', $cucina);
        $this->assertSame(8.0, $this->totali()['ore']);
    }

    public function test_la_tariffa_nuova_vale_solo_per_le_ore_nuove(): void
    {
        $cucina = $this->mansione('Cucina');
        $socio = $this->volontario();
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '10', 'mansioni' => [$cucina->id => '12']])->assertSessionHasNoErrors();
        $this->ore($socio, '2', '2026-03-01', $cucina);
        $this->ore($socio, '2', '2026-03-02');
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '11', 'mansioni' => [$cucina->id => '20']])->assertSessionHasNoErrors();
        $this->assertSame(44.0, $this->totali()['valore']);
        $this->ore($socio, '1', '2026-03-03', $cucina);
        $this->assertSame(64.0, $this->totali()['valore']);

        // Correggere le presenze di un turno tiene la tariffa del giorno in cui si sono registrate
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-04-01', 'mansione_id' => $cucina->id]);
        $presenza = TurnoAssegnazione::factory()->confermata()->create(['turno_id' => $turno->id, 'socio_id' => $socio->id]);
        $registro = app(RegistroOreService::class);
        $registro->registraPresenze($turno, [$presenza->id => 3.0]);
        $cucina->update(['valore_orario' => '30']);
        $registro->registraPresenze($turno->fresh(), [$presenza->id => 4.0]);
        $this->assertSame('20.00', $presenza->fresh()->valore_orario);
        // Tolte e registrate di nuovo: sono ore nuove
        $registro->registraPresenze($turno->fresh(), [$presenza->id => null]);
        $this->assertNull($presenza->fresh()->valore_orario);
        $registro->registraPresenze($turno->fresh(), [$presenza->id => 4.0]);
        $this->assertSame('30.00', $presenza->fresh()->valore_orario);
    }

    public function test_le_ore_senza_tariffa_si_completano_una_volta_sola(): void
    {
        $cucina = $this->mansione('Cucina');
        $socio = $this->volontario();
        $this->ore($socio, '2', '2026-03-01', $cucina);
        $this->ore($socio, '3', '2026-03-02');
        $this->ore($socio, '5', '2025-03-02');
        $this->assertSame(['ore' => 5.0, 'valore' => 0.0, 'senza_tariffa' => 5.0, 'fuori_registro' => 0.0], $this->totali());
        $this->get(route('valore-ore.index'))->assertOk()->assertSee('data-senza-tariffa', false)->assertDontSee(route('valore-ore.completa'));

        $this->put(route('valore-ore.tariffe'), ['predefinita' => '10', 'mansioni' => [$cucina->id => '12']]);
        $periodo = ['dal' => '2026-01-01', 'al' => '2026-12-31'];
        $this->post(route('valore-ore.completa'), $periodo)->assertSessionHas('success', 'Tariffa assegnata a 2 registrazioni.');
        $this->assertSame(54.0, $this->totali()['valore']);
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '99', 'mansioni' => [$cucina->id => '99']]);
        $this->post(route('valore-ore.completa'), $periodo)->assertSessionHas('success', 'Tariffa assegnata a 0 registrazioni.');
        $this->assertSame(54.0, $this->totali()['valore']);
        // Fuori dal periodo non cambia nulla
        $this->assertSame(1, TurnoAssegnazione::query()->whereNull('valore_orario')->count());
    }

    public function test_pagina_ed_export_per_mansione_progetto_e_sede(): void
    {
        $sede = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Nord']);
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Orto']);
        $cucina = $this->mansione('Cucina', '10');
        $socio = $this->volontario([], ['sede_id' => $sede->id, 'cognome' => 'Riservatissimo']);
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => '2026-04-01', 'mansione_id' => $cucina->id, 'progetto_id' => $progetto->id]);
        $presenza = TurnoAssegnazione::factory()->confermata()->create(['turno_id' => $turno->id, 'socio_id' => $socio->id]);
        app(RegistroOreService::class)->registraPresenze($turno, [$presenza->id => 2.5]);

        $this->get(route('valore-ore.index'))->assertOk()->assertSee('Cucina')->assertSee('Orto')->assertSee('Sede Nord')->assertSee('25,00 €')->assertDontSee('Riservatissimo');
        $csv = $this->get(route('valore-ore.export', ['dal' => '2026-01-01', 'al' => '2026-12-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Progetto;Orto;2,50;25,00;0,00', $csv);
        $this->assertStringNotContainsString('Riservatissimo', $csv);
        $this->get(route('valore-ore.index', ['dal' => '2026-05-01', 'al' => '2026-12-31']))->assertOk()->assertDontSee('Orto');
    }

    public function test_soglia_delle_attivita_diverse_con_e_senza_volontari(): void
    {
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['tipo' => 'ets']);
        foreach ([['entrata', 'A.4', 6000], ['entrata', 'B.3', 4000], ['uscita', 'A.2', 6000]] as [$tipo, $voce, $importo]) {
            $categoria = CategoriaMovimento::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $voce, 'tipo' => $tipo, 'voce_rendiconto' => $voce]);
            Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => '2026-06-15', 'categoria_id' => $categoria->id, 'descrizione' => 'Prova']);
        }
        $diverse = fn (): array => collect(app(ControlloSoglie::class)->calcola($this->associazione->fresh(), 2026))->firstWhere('codice', 'diverse');
        $socio = $this->volontario();
        $this->ore($socio, '10', '2026-03-01');
        $this->ore($this->creaSocio(), '20', '2026-03-01');

        $this->assertSame('superata', $diverse()['stato']);
        $this->assertStringContainsString('che qui non c\'è: 10 ore non hanno una tariffa', $diverse()['testo']);

        // 10 ore a 6 € portano i costi a 6.060: 66,007%, ancora sopra
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '6']);
        $this->post(route('valore-ore.completa'), ['dal' => '2026-01-01', 'al' => '2026-12-31']);
        $this->assertSame('superata', $diverse()['stato']);
        // Un'altra ora a 6 € e si scende sotto; le 20 di chi non è nel registro non aiutano
        $this->ore($socio, '1', '2026-03-02');
        $this->assertSame('vicina', $diverse()['stato']);
        $this->assertStringContainsString('66 €', $diverse()['testo']);
        $this->get(route('soglie.index'))->assertOk()->assertSee('lavoro dei volontari iscritti nel registro');
    }

    public function test_frase_nel_rendiconto_bilancio_sociale_e_bandi(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $bando = Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bando', 'ente' => 'Comune', 'stato' => 'vinto', 'progetto_id' => $progetto->id, 'spese_dal' => '2026-03-01', 'spese_al' => '2026-04-30']);
        $socio = $this->volontario();
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertDontSee('data-costi-figurativi', false);
        $this->get(route('bandi.show', $bando))->assertOk()->assertDontSee('data-volontari', false);

        $this->put(route('valore-ore.tariffe'), ['predefinita' => '15.50']);
        $registro = app(RegistroOreService::class);
        foreach (['2026-04-01' => $progetto->id, '2026-05-01' => $progetto->id, '2026-04-02' => null] as $data => $progettoId) {
            $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => $data, 'progetto_id' => $progettoId]);
            $presenza = TurnoAssegnazione::factory()->confermata()->create(['turno_id' => $turno->id, 'socio_id' => $socio->id]);
            $registro->registraPresenze($turno, [$presenza->id => 2.0]);
        }
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('6 ore effettivamente prestate, per un valore di € 93,00');
        // Nel bando solo il suo progetto e il suo periodo
        $this->get(route('bandi.show', $bando))->assertOk()->assertSee('2 ore di iscritti nel registro, per un valore di € 31,00');
        $this->get(route('bandi.pdf', $bando))->assertOk();
        $this->assertSame(93.0, app(BilancioSocialeService::class)->calcola($this->associazione->fresh(), 2026)['persone']['valore_volontariato']);
    }

    public function test_bandi_e_bilancio_sociale_dicono_quante_ore_non_hanno_tariffa(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $bando = Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bando', 'ente' => 'Comune', 'stato' => 'vinto', 'progetto_id' => $progetto->id, 'spese_dal' => '2026-03-01', 'spese_al' => '2026-04-30']);
        $socio = $this->volontario();
        $ore = function (string $data) use ($progetto, $socio): void {
            $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => $data, 'progetto_id' => $progetto->id]);
            $presenza = TurnoAssegnazione::factory()->confermata()->create(['turno_id' => $turno->id, 'socio_id' => $socio->id]);
            app(RegistroOreService::class)->registraPresenze($turno, [$presenza->id => 2.5]);
        };
        $avviso = '2,5 ore di iscritti nel registro non hanno una tariffa';

        // Nessun valore: solo l'avviso, senza la frase con zero euro
        $ore('2026-03-10');
        $this->get(route('bandi.show', $bando))->assertOk()->assertSee($avviso)->assertDontSee('data-volontari', false);
        // Con la tariffa scritta dopo: la frase conta le ore nuove, l'avviso le vecchie
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '10']);
        $ore('2026-03-11');
        $this->get(route('bandi.show', $bando))->assertOk()->assertSee($avviso)->assertSee('2,5 ore di iscritti nel registro, per un valore di € 25,00');

        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione->fresh(), 2026);
        $this->get(route('bilancio-sociale.show', $bilancio))->assertOk()->assertSee($avviso)
            ->assertSee(route('valore-ore.index', ['dal' => $bilancio->anno.'-01-01', 'al' => $bilancio->anno.'-12-31']));

        $this->post(route('valore-ore.completa'), ['dal' => '2026-01-01', 'al' => '2026-12-31']);
        $this->get(route('bandi.show', $bando))->assertOk()->assertDontSee('non hanno una tariffa')->assertSee('€ 50,00');
    }

    public function test_permessi_altra_associazione_e_sede(): void
    {
        $altra = Associazione::factory()->create();
        $altrui = Mansione::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Altrui']);
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '10', 'mansioni' => [$altrui->id => '50']])->assertSessionHasNoErrors();
        $this->assertNull(Mansione::allTenants()->find($altrui->id)->valore_orario);
        $this->assertNull($altra->impostazioni(EnteSettings::class)->valore_ora_volontario);
        $this->post(route('registro-ore.manuali'), ['socio_id' => $this->volontario()->id, 'ore' => '1', 'data' => '2026-03-01', 'mansione_id' => $altrui->id])->assertSessionHasErrors('mansione_id');
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '-1'])->assertSessionHasErrors('predefinita');

        // Chi è limitato a una sede vede le ore dei suoi soci
        [$nord, $sud] = array_map(fn (string $nome) => Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome]), ['Nord', 'Sud']);
        $this->ore($this->volontario([], ['sede_id' => $nord->id]), '2', '2026-03-01');
        $this->ore($this->volontario([], ['sede_id' => $sud->id]), '5', '2026-03-01');
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $responsabile->assignRole('operatore');
        $responsabile->sedi()->attach($nord);
        $this->actingAs($responsabile->fresh())->get(route('valore-ore.index'))->assertOk()->assertSee('2 ore')->assertDontSee('5 ore')->assertDontSee('7 ore')->assertSee('Nord')->assertDontSee('Sud')
            ->assertDontSee(route('valore-ore.tariffe'))->assertDontSee(route('valore-ore.completa'))->assertSee('Mansioni senza una tariffa loro: 10,00 €');
        $csv = $this->get(route('valore-ore.export', ['dal' => '2026-01-01', 'al' => '2026-12-31']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Sede;Nord;2,00;', $csv);
        $this->assertStringContainsString('Totale;;2,00;', $csv);
        $this->assertStringNotContainsString('Sud', $csv);

        // Le tariffe valgono per tutte le sedi: non bastano i permessi sulle mansioni, con o senza limite di sede
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');
        foreach ([$responsabile, $operatore] as $utente) {
            $this->actingAs($utente->fresh());
            $this->assertTrue($utente->fresh()->can('create', Mansione::class));
            $this->get(route('valore-ore.index'))->assertOk()->assertDontSee(route('valore-ore.tariffe'));
            $this->put(route('valore-ore.tariffe'), ['predefinita' => '99'])->assertForbidden();
            $this->post(route('valore-ore.completa'), ['dal' => '2026-01-01', 'al' => '2026-12-31'])->assertForbidden();
        }
        $this->assertSame('10', rtrim(rtrim((string) $this->associazione->fresh()->impostazioni(EnteSettings::class)->valore_ora_volontario, '0'), '.'));

        // Senza tariffe chi non può scriverle sa a chi chiederle
        $this->associazione->fresh()->impostazioni(EnteSettings::class)->aggiorna(['valore_ora_volontario' => null]);
        TurnoAssegnazione::allTenants()->update(['valore_orario' => null]);
        $this->get(route('valore-ore.index'))->assertOk()->assertSee("Le tariffe le scrive l'amministratore.")->assertDontSee(route('valore-ore.completa'));

        $semplice = $this->creaUtenteSenzaPermessi();
        $this->actingAs($semplice)->get(route('valore-ore.index'))->assertForbidden();
        $this->get(route('valore-ore.export'))->assertForbidden();
        $this->put(route('valore-ore.tariffe'), ['predefinita' => '1'])->assertForbidden();
        $this->post(route('valore-ore.completa'), ['dal' => '2026-01-01', 'al' => '2026-12-31'])->assertForbidden();
    }
}
