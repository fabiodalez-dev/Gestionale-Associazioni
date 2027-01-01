<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\Chiusura;
use App\Models\PrestitoAttrezzatura;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class PrestitoAttrezzaturaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Attrezzatura $attrezzatura;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
        $this->attrezzatura = Attrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'quantita' => 5,
        ]);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
    }

    public function test_ospite_viene_rediretto_al_login(): void
    {
        $this->get('/prestiti')->assertRedirect('/login');
    }

    public function test_index_filtra_per_stato(): void
    {
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
        ]);
        PrestitoAttrezzatura::factory()->restituito()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
        ]);

        $attivi = $this->actingAs($this->admin)->get('/prestiti?filtro=attivi');
        $attivi->assertOk();
        $this->assertCount(1, $attivi->viewData('prestiti'));

        $restituiti = $this->actingAs($this->admin)->get('/prestiti?filtro=restituiti');
        $this->assertCount(1, $restituiti->viewData('prestiti'));
    }

    public function test_creazione_prestito(): void
    {
        $response = $this->actingAs($this->admin)->post('/prestiti', [
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
            'quantita' => 2,
            'dal' => OraItaliana::oggi()->toDateString(),
            'restituzione_prevista' => OraItaliana::giorno()->addWeek()->toDateString(),
        ]);

        $response->assertRedirect(route('prestiti.index'));
        $response->assertSessionHas('success');
        $this->assertDatabaseHas('prestiti_attrezzature', [
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
            'quantita' => 2,
            'restituito_at' => null,
        ]);
    }

    public function test_prestito_bloccato_se_disponibilita_insufficiente(): void
    {
        // 4 dei 5 pezzi già in prestito → disponibili 1
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
            'quantita' => 4,
        ]);

        $response = $this->actingAs($this->admin)
            ->from('/prestiti')
            ->post('/prestiti', [
                'attrezzatura_id' => $this->attrezzatura->id,
                'socio_id' => $this->socio->id,
                'quantita' => 2, // richiesti 2 ma 1 disponibile
                'dal' => OraItaliana::oggi()->toDateString(),
                'restituzione_prevista' => OraItaliana::giorno()->addWeek()->toDateString(),
            ]);

        $response->assertSessionHasErrors('quantita');
        // Solo il prestito originale esiste
        $this->assertDatabaseCount('prestiti_attrezzature', 1);
    }

    public function test_attrezzatura_persa_fuori_circolazione(): void
    {
        $this->attrezzatura->update(['stato' => Attrezzatura::STATO_PERSO]);

        $this->assertSame(0, $this->attrezzatura->fresh()->quantitaDisponibile());

        $index = $this->actingAs($this->admin)->get('/prestiti');
        $index->assertOk();
        $this->assertFalse($index->viewData('attrezzature')->contains('id', $this->attrezzatura->id));

        $this->actingAs($this->admin)->post('/prestiti', [
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
            'quantita' => 1,
            'dal' => OraItaliana::oggi()->toDateString(),
            'restituzione_prevista' => OraItaliana::giorno()->addWeek()->toDateString(),
        ])->assertSessionHasErrors('attrezzatura_id');

        $this->assertDatabaseMissing('prestiti_attrezzature', ['attrezzatura_id' => $this->attrezzatura->id]);
    }

    public function test_restituzione_riapre_la_disponibilita(): void
    {
        $prestito = PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
            'quantita' => 5,
        ]);

        $this->assertSame(0, $this->attrezzatura->fresh()->quantitaDisponibile());

        $response = $this->actingAs($this->admin)->post("/prestiti/{$prestito->id}/restituisci");

        $response->assertRedirect();
        $response->assertSessionHas('success');
        $this->assertNotNull($prestito->fresh()->restituito_at);
        $this->assertSame(5, $this->attrezzatura->fresh()->quantitaDisponibile());
    }

    public function test_restituzione_di_altro_tenant_restituisce_404(): void
    {
        $altrui = PrestitoAttrezzatura::factory()->create();

        $this->actingAs($this->admin)->post("/prestiti/{$altrui->id}/restituisci")->assertNotFound();

        $this->assertNull($altrui->fresh()->restituito_at);
    }

    public function test_socio_di_altro_tenant_rifiutato(): void
    {
        $altra = Associazione::factory()->create();
        $socioAltrui = Socio::factory()->create(['associazione_id' => $altra->id]);

        $response = $this->actingAs($this->admin)
            ->from('/prestiti')
            ->post('/prestiti', [
                'attrezzatura_id' => $this->attrezzatura->id,
                'socio_id' => $socioAltrui->id,
                'quantita' => 1,
                'dal' => OraItaliana::oggi()->toDateString(),
                'restituzione_prevista' => OraItaliana::giorno()->addWeek()->toDateString(),
            ]);

        $response->assertSessionHasErrors('socio_id');
        $this->assertDatabaseCount('prestiti_attrezzature', 0);
    }

    public function test_eliminazione_prestito(): void
    {
        $prestito = PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
        ]);

        $this->actingAs($this->admin)->delete("/prestiti/{$prestito->id}")
            ->assertRedirect(route('prestiti.index'));

        $this->assertDatabaseMissing('prestiti_attrezzature', ['id' => $prestito->id]);
    }

    /**
     * Regressione race TOCTOU (review round 3 #3): la validazione della
     * disponibilità nel Form Request è non atomica.
     *
     * Iniettiamo un prestito concorrente che consuma i pezzi residui DOPO la
     * validazione del Form Request ma PRIMA del persist del controller (hook
     * one-shot sulla rilettura dell'attrezzatura). Il hook è indipendente dal
     * fix: senza il ricontrollo in transazione il controller creerebbe comunque
     * i 4 pezzi richiesti (overbooking, 7/5 in prestito); col fix la disponibilità
     * viene ricalcolata e il secondo prestito è bloccato.
     */
    public function test_disponibilita_concorrente_bloccata_dal_ricontrollo_in_transazione(): void
    {
        // 5 pezzi totali, nessuno in prestito → la validazione iniziale vede 5 liberi
        $attrezzaturaId = $this->attrezzatura->id;
        $associazioneId = $this->associazione->id;
        $socioId = $this->socio->id;

        // La PRIMA rilettura è la validazione disponibilità del Form Request
        // (vede 5 liberi → passa). Il competitor viene iniettato alla SECONDA
        // rilettura, cioè quando il controller rilegge l'attrezzatura sotto lock
        // dentro la transazione: senza il fix questa seconda lettura non esiste
        // e il prestito da 4 verrebbe creato (overbooking 7/5).
        $letture = 0;
        Event::listen(
            'eloquent.retrieved: '.Attrezzatura::class,
            function (Attrezzatura $att) use ($attrezzaturaId, $associazioneId, $socioId, &$letture): void {
                if ($att->id !== $attrezzaturaId) {
                    return;
                }
                $letture++;
                if ($letture !== 2) {
                    return;
                }

                // Prestito parallelo: prende 3 dei 5 pezzi.
                PrestitoAttrezzatura::factory()->create([
                    'associazione_id' => $associazioneId,
                    'attrezzatura_id' => $attrezzaturaId,
                    'socio_id' => $socioId,
                    'quantita' => 3,
                ]);
            }
        );

        // Richiesti 4: validazione iniziale ok (5 liberi), ma il competitor ne
        // prende 3 → disponibili 2 < 4 al ricontrollo in transazione.
        $response = $this->actingAs($this->admin)
            ->from('/prestiti')
            ->post('/prestiti', [
                'attrezzatura_id' => $attrezzaturaId,
                'socio_id' => $socioId,
                'quantita' => 4,
                'dal' => OraItaliana::oggi()->toDateString(),
                'restituzione_prevista' => OraItaliana::giorno()->addWeek()->toDateString(),
            ]);

        $response->assertSessionHasErrors('quantita');

        // Il prestito da 4 pezzi NON è stato creato: il ricontrollo sotto lock
        // ha intercettato la disponibilità ridotta dal competitor, abortendo la
        // transazione (su sqlite, connessione singola, anche il competitor
        // inserito nella stessa transazione viene rimosso dal rollback). Senza il
        // fix il prestito da 4 verrebbe creato → overbooking 7/5.
        $this->assertDatabaseMissing('prestiti_attrezzature', ['quantita' => 4]);
        $this->assertLessThanOrEqual(
            (int) $this->attrezzatura->fresh()->quantita,
            $this->attrezzatura->fresh()->quantitaInPrestito(),
            'I pezzi in prestito non devono mai superare la quantità totale.'
        );
    }

    public function test_storico_prestiti_nella_scheda_socio(): void
    {
        PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $this->attrezzatura->id,
            'socio_id' => $this->socio->id,
        ]);

        $response = $this->actingAs($this->admin)->get("/soci/{$this->socio->id}?tab=prestiti");

        $response->assertOk();
        $response->assertSee('Prestiti attrezzature');
        $response->assertSee($this->attrezzatura->nome);
    }

    // ------------------------------------------------------------------
    // #37: restituzioni e proroghe nei giorni di chiusura
    // ------------------------------------------------------------------

    /** Attrezzatura in uno spazio della sede Centro, chiusa il 16/08/2026. */
    private function attrezzaturaInSedeChiusaIl16Agosto(): Attrezzatura
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'descrizione' => 'Chiusura estiva', 'dal' => '2026-08-16', 'al' => '2026-08-16']);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id]);

        return Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'spazio_id' => $spazio->id, 'quantita' => 3]);
    }

    private function prestito(Attrezzatura $attrezzatura, string $restituzione): PrestitoAttrezzatura
    {
        return PrestitoAttrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'attrezzatura_id' => $attrezzatura->id,
            'socio_id' => $this->socio->id,
            'dal' => '2026-08-01',
            'restituzione_prevista' => $restituzione,
        ]);
    }

    public function test_sede_del_prestito_segue_lo_spazio_dell_attrezzatura(): void
    {
        $attrezzatura = $this->attrezzaturaInSedeChiusaIl16Agosto();

        $this->assertSame($attrezzatura->spazio->sede_id, $this->prestito($attrezzatura, '2026-08-10')->sedeId());
        $this->assertNull($this->prestito($this->attrezzatura, '2026-08-10')->sedeId(), 'Senza spazio vale il calendario dell\'associazione');
    }

    public function test_utente_limitato_a_un_altra_sede_usa_il_calendario_della_sede_dello_spazio(): void
    {
        $this->travelTo('2026-08-05 10:00:00');
        $attrezzatura = $this->attrezzaturaInSedeChiusaIl16Agosto();
        $prestito = $this->prestito($attrezzatura, '2026-08-10');
        $centro = $attrezzatura->spazio->sede_id;

        // Operatore della sede Periferia: lo spazio della sede Centro non è nel suo perimetro
        $periferia = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Periferia']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $operatore->sedi()->attach($periferia->id);
        $this->socio->update(['sede_id' => $periferia->id]);
        $this->actingAs($operatore);

        $this->assertNull(Spazio::query()->find($attrezzatura->spazio_id), 'Lo spazio è fuori dal perimetro');
        $this->assertSame($centro, PrestitoAttrezzatura::query()->findOrFail($prestito->id)->sedeId());
        $this->assertSame($centro, (new PrestitoAttrezzatura(['attrezzatura_id' => $attrezzatura->id]))->sedeId());

        $this->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-08-16'])->assertSessionHasNoErrors();
        $this->assertSame('2026-08-17', $prestito->fresh()->restituzione_prevista->toDateString());
    }

    public function test_restituzione_proposta_a_ferragosto_slitta(): void
    {
        $this->travelTo('2026-08-08 10:00:00'); // tra una settimana è Ferragosto

        $this->actingAs($this->admin)->get('/prestiti')
            ->assertOk()
            ->assertViewHas('restituzioneProposta', '2026-08-16')
            ->assertSee('value="2026-08-16"', false);
    }

    public function test_proroga_a_ferragosto_slitta_al_17_agosto(): void
    {
        $this->travelTo('2026-08-05 10:00:00');
        $prestito = $this->prestito($this->attrezzaturaInSedeChiusaIl16Agosto(), '2026-08-10');

        $this->actingAs($this->admin)->from('/prestiti')
            ->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-08-15'])
            ->assertRedirect('/prestiti')
            ->assertSessionHas('success', 'Il 15/08/2026 è chiuso: prestito prorogato al primo giorno aperto, 17/08/2026.');

        $this->assertSame('2026-08-17', $prestito->fresh()->restituzione_prevista->toDateString());
        $this->assertDatabaseHas('activity_log', ['subject_id' => $prestito->id, 'event' => 'proroga', 'description' => 'Proroga del prestito']);

        // Il 16 il prestito non è in ritardo: il promemoria non lo include
        $this->travelTo('2026-08-16 09:00:00');
        $this->artisan('prestiti:promemoria')->expectsOutput('Prestiti in ritardo: 0 (soci coinvolti: 0)')->assertSuccessful();
    }

    public function test_proroga_su_una_chiusura_annuale_della_sede(): void
    {
        $this->travelTo('2026-11-02 10:00:00');
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Lago']);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'descrizione' => 'Patrono', 'dal' => '2025-11-11', 'al' => '2025-11-11', 'annuale' => true]);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id]);
        $attrezzatura = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'spazio_id' => $spazio->id]);
        $prestito = $this->prestito($attrezzatura, '2026-11-09');

        $this->actingAs($this->admin)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-11-11'])->assertSessionHasNoErrors();

        $this->assertSame('2026-11-12', $prestito->fresh()->restituzione_prevista->toDateString());
    }

    public function test_proroga_non_anticipa_e_rispetta_tenant_e_restituzione(): void
    {
        $this->travelTo('2026-08-05 10:00:00');
        $prestito = $this->prestito($this->attrezzatura, '2026-08-20');

        $this->actingAs($this->admin)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-08-18'])
            ->assertSessionHasErrors(['nuova_data' => 'La proroga non può anticipare la restituzione prevista.']);
        $this->assertSame('2026-08-20', $prestito->fresh()->restituzione_prevista->toDateString());

        $altro = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->actingAs($altro)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-08-25'])->assertNotFound();

        $prestito->update(['restituito_at' => now()]);
        $this->actingAs($this->admin)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-08-25'])->assertSessionHas('warning');
        $this->assertSame('2026-08-20', $prestito->fresh()->restituzione_prevista->toDateString());
    }

    public function test_proroga_di_un_prestito_in_ritardo_arriva_almeno_a_oggi(): void
    {
        $this->travelTo('2026-12-02 10:00:00');
        $prestito = $this->prestito($this->attrezzatura, '2026-11-01');

        $this->actingAs($this->admin)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-11-02'])
            ->assertSessionHasErrors(['nuova_data' => 'La proroga non può fissare la restituzione in una data già passata.']);
        $this->assertSame('2026-11-01', $prestito->fresh()->restituzione_prevista->toDateString());
        $this->assertDatabaseMissing('activity_log', ['subject_id' => $prestito->id, 'event' => 'proroga']);

        // Il form propone e accetta da oggi in poi
        $this->actingAs($this->admin)->get('/prestiti')->assertSee('min="2026-12-02"', false);
        $this->actingAs($this->admin)->post(route('prestiti.proroga', $prestito), ['nuova_data' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->assertSame('2026-12-02', $prestito->fresh()->restituzione_prevista->toDateString());
        $this->assertFalse($prestito->fresh()->isInRitardo());
    }

    public function test_data_scelta_a_mano_in_un_giorno_chiuso_resta_con_l_avviso(): void
    {
        $this->travelTo('2026-08-05 10:00:00');
        $attrezzatura = $this->attrezzaturaInSedeChiusaIl16Agosto();

        $this->actingAs($this->admin)->post('/prestiti', [
            'attrezzatura_id' => $attrezzatura->id, 'socio_id' => $this->socio->id, 'quantita' => 1,
            'dal' => '2026-08-05', 'restituzione_prevista' => '2026-08-16',
        ])->assertSessionHas('success')
            ->assertSessionHas('warning', fn (string $avviso) => str_contains($avviso, 'Chiusura estiva') && str_contains($avviso, 'lunedì 17 agosto 2026'));

        $this->assertSame('2026-08-16', PrestitoAttrezzatura::query()->where('attrezzatura_id', $attrezzatura->id)->sole()->restituzione_prevista->toDateString());
    }
}
