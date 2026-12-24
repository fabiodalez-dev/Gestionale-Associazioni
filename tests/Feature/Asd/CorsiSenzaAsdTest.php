<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Corso;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\PianoAbbonamento;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Settings\AsdSettings;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Corsi e laboratori per chi non fa sport: pagine e carnet accesi, niente
 * certificati medici, tesseramenti sportivi e soglie dello sport.
 */
class CorsiSenzaAsdTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 17:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function accendi(string $carnet = AsdSettings::CARNET_AVVISO): void
    {
        $this->post(route('configurazioni.corsi'), ['attivi' => 1, 'carnet_senza_ingressi' => $carnet, 'carnet_soglia_avviso' => 2, 'carnet_giorni_scadenza' => 14])->assertSessionHasNoErrors();
    }

    /** @return array<string, mixed> */
    private function datiCorso(array $altro = []): array
    {
        return $altro + ['nome' => 'Inglese base', 'tipo' => array_key_first(Corso::TIPI), 'stato' => Corso::STATO_ATTIVO];
    }

    public function test_spenti_rispondono_404_accesi_aprono_i_corsi_e_non_lo_sport(): void
    {
        foreach (['/corsi', '/istruttori', '/carnet', '/piani-abbonamento', '/compensi-istruttori'] as $pagina) {
            $this->get($pagina)->assertNotFound();
        }
        $this->accendi();
        $this->assertFalse($this->associazione->fresh()->asd()->attiva);
        foreach (['/corsi', '/corsi/create', '/carnet', '/piani-abbonamento'] as $pagina) {
            $this->get($pagina)->assertOk();
        }
        foreach (['/certificati-medici', '/tesseramenti-sportivi', '/riepilogo-iva', '/rimborsi-sportivi', '/safeguarding'] as $pagina) {
            $this->get($pagina)->assertNotFound();
        }
        $this->get('/dashboard')->assertOk()->assertSee('data-gruppo="corsi"', false)->assertDontSee('data-gruppo="sport"', false)
            ->assertSee('data-widget="lezioni-oggi"', false)->assertDontSee('data-widget="certificati-medici"', false);
        $this->get('/configurazioni?section=corsi')->assertOk()->assertSee('Attivi');

        // Un'altra associazione resta senza
        $this->assertNull(Associazione::factory()->create()->corsi());
        $this->associazione->fresh()->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => false]);
        $this->get('/corsi')->assertNotFound();
    }

    public function test_le_pagine_parlano_di_docenti_e_non_di_sport(): void
    {
        $this->accendi();
        $istruttore = Istruttore::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri']);
        foreach (['/istruttori', '/istruttori/create', "/istruttori/{$istruttore->id}", '/compensi-istruttori'] as $pagina) {
            $testo = strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', '', (string) $this->get($pagina)->assertOk()->getContent()));
            $this->assertStringContainsString('ocent', $testo, $pagina);
            $this->assertDoesNotMatchRegularExpression('/istruttor/i', $testo, $pagina);
        }
        $this->get('/compensi-istruttori')->assertDontSee('Soglia contributi previdenziali')->assertDontSee('Modalità ASD/SSD');

        $this->associazione->fresh()->asd()->aggiorna(['attiva' => true]);
        $this->get('/istruttori')->assertSee('Istruttori e allenatori')->assertDontSee('Docenti');
        $this->get('/compensi-istruttori')->assertSee('Soglia contributi previdenziali');
        $this->get('/configurazioni?section=corsi')->assertSee('già accesi con la modalità ASD/SSD');
    }

    public function test_corso_e_iscrizione_senza_certificato(): void
    {
        $this->accendi();
        $this->get('/corsi/create')->assertDontSee('Certificato medico')->assertDontSee('Natura fiscale');
        $this->post('/corsi', $this->datiCorso())->assertSessionHasNoErrors();
        $corso = Corso::query()->sole();
        $this->assertSame(Corso::CERTIFICATO_NESSUNO, $corso->certificato_richiesto);

        // Un certificato chiesto quando era un'ASD non conta e non si perde
        $corso->update(['certificato_richiesto' => 'agonistico']);
        $this->put("/corsi/{$corso->id}", $this->datiCorso(['nome' => 'Inglese']))->assertSessionHasNoErrors();
        $this->assertSame(['Inglese', 'agonistico'], [$corso->fresh()->nome, $corso->fresh()->certificato_richiesto]);
        $this->get("/corsi/{$corso->id}")->assertOk()->assertDontSee('ertificato')->assertDontSee('tab Sport')->assertSee('tab Corsi');
        $this->get('/carnet')->assertOk()->assertDontSee('tab Sport')->assertSee('tab Corsi');

        // La natura fiscale di un piano non si vede e non si perde
        $piano = PianoAbbonamento::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Mensile', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 1, 'prezzo' => 10, 'natura' => 'commerciale']);
        $this->get('/piani-abbonamento')->assertOk()->assertDontSee('Natura fiscale');
        $this->put("/piani-abbonamento/{$piano->id}", ['nome' => 'Mensile', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 1, 'prezzo' => 12])->assertSessionHasNoErrors();
        $this->assertSame(['12.00', 'commerciale'], [$piano->fresh()->prezzo, $piano->fresh()->natura]);

        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->post(route('soci.iscrizioni-corso.store', $socio), ['corso_id' => $corso->id])->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->assertSame(1, IscrizioneCorso::query()->where('stato', IscrizioneCorso::STATO_ATTIVA)->count());
        $this->assertSame(0, DocumentoSocio::query()->count());
        $this->get(route('soci.show', [$socio, 'tab' => 'sport']))->assertOk()->assertSee('Inglese')->assertDontSee('Tesseramenti sportivi');
    }

    public function test_il_check_in_scala_il_carnet_e_non_guarda_il_certificato(): void
    {
        $this->accendi(AsdSettings::CARNET_BLOCCO);
        $this->associazione->fresh()->asd()->aggiorna(['certificato_blocco_checkin' => AsdSettings::CHECKIN_BLOCCO]);
        $corso = Corso::query()->create($this->datiCorso(['associazione_id' => $this->associazione->id]));
        $piano = PianoAbbonamento::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Un ingresso', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 1, 'prezzo' => 10]);
        $lezioni = collect(['2026-11-10 18:00:00', '2026-11-11 18:00:00'])->map(fn (string $quando) => Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'data_evento' => $quando, 'solo_soci' => true]));
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
        $carnet = app(CarnetService::class)->acquista($socio, $piano, operatore: $this->admin);

        $checkin = fn (Evento $lezione) => $this->postJson('/tessere/checkin', ['evento_id' => $lezione->id, 'numero_tessera' => $tessera->numero_tessera]);
        $checkin($lezioni[0])->assertOk();
        $this->assertSame(0, $carnet->fresh()->ingressi_residui);
        Carbon::setTestNow('2026-11-11 17:00:00');
        $checkin($lezioni[1])->assertStatus(400);
    }
}
