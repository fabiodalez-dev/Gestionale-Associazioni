<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\CorsoIstruttore;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\OraIstruttore;
use App\Models\PropostaOre;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\AreaIstruttore;
use App\Services\Asd\CarnetService;
use App\Settings\AsdSettings;
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * «I miei corsi»: chi insegna vede solo le sue lezioni, fa l'appello con le
 * regole del check-in e propone ore che contano dopo l'approvazione.
 */
class AreaIstruttoreTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $insegnante;

    private Istruttore $istruttore;

    private Corso $corso;

    private Evento $lezione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 17:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['area_istruttori' => true]);
        [$this->insegnante, $this->istruttore] = $this->insegnante($this->associazione);
        $this->corso = $this->corso('Judo', $this->istruttore);
        $this->lezione = $this->lezione($this->corso);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Socio, Istruttore} */
    private function insegnante(Associazione $associazione): array
    {
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO, 'password_hash' => 'Password-di-prova-1']);

        return [$socio, Istruttore::query()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'nome' => $socio->nome, 'cognome' => $socio->cognome, 'tariffa_oraria' => 20])];
    }

    private function corso(string $nome, Istruttore $istruttore): Corso
    {
        $corso = Corso::query()->create(['associazione_id' => $istruttore->associazione_id, 'nome' => $nome, 'stato' => Corso::STATO_ATTIVO]);
        CorsoIstruttore::query()->create(['associazione_id' => $istruttore->associazione_id, 'corso_id' => $corso->id, 'istruttore_id' => $istruttore->id]);

        return $corso;
    }

    /** @param  array<string, mixed>  $altro */
    private function lezione(Corso $corso, array $altro = []): Evento
    {
        return Evento::factory()->pubblicato()->create($altro + ['associazione_id' => $corso->associazione_id, 'corso_id' => $corso->id, 'titolo' => $corso->nome, 'data_evento' => '2026-11-10 18:00:00', 'solo_soci' => true]);
    }

    /** @param  array<string, mixed>  $altro */
    private function iscritto(string $cognome, array $altro = [], bool $iscrizione = true): Socio
    {
        $socio = Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'cognome' => $cognome, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
        if ($iscrizione) {
            IscrizioneCorso::query()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso->id, 'socio_id' => $socio->id, 'stato' => IscrizioneCorso::STATO_ATTIVA, 'data_iscrizione' => '2026-09-01']);
        }

        return $socio;
    }

    private function entra(?Socio $socio = null): self
    {
        return $this->actingAs($socio ?? $this->insegnante, 'socio');
    }

    public function test_vede_solo_le_sue_lezioni(): void
    {
        [, $collega] = $this->insegnante($this->associazione);
        $altroCorso = $this->lezione($this->corso('Nuoto', $collega));
        // Stesso corso, ma la lezione è affidata al collega
        $supplenza = $this->lezione($this->corso, ['istruttore_id' => $collega->id]);
        $vecchia = $this->lezione($this->corso, ['data_evento' => '2026-09-01 18:00:00']);

        $this->entra()->get('/area-soci/lezioni')->assertOk()->assertSee('Judo')->assertDontSee('Nuoto');
        $this->get("/area-soci/lezioni/{$this->lezione->id}")->assertOk();
        foreach ([$altroCorso, $supplenza, $vecchia] as $lezione) {
            $this->get("/area-soci/lezioni/{$lezione->id}")->assertNotFound();
            $this->post("/area-soci/lezioni/{$lezione->id}", ['presenti' => []])->assertNotFound();
        }

        $estranea = Associazione::factory()->create();
        $this->attivaAsd($estranea);
        [, $altro] = $this->insegnante($estranea);
        $this->get('/area-soci/lezioni/'.$this->lezione($this->corso('Karate', $altro))->id)->assertNotFound();
    }

    public function test_chi_non_insegna_o_con_l_area_spenta_riceve_404(): void
    {
        $semplice = $this->iscritto('Rossi');
        $this->entra($semplice)->get('/area-soci/lezioni')->assertNotFound();
        $this->get("/area-soci/lezioni/{$this->lezione->id}")->assertNotFound();
        $this->get('/area-soci')->assertDontSee('I miei corsi');

        $this->entra()->get('/area-soci/lezioni')->assertOk()->assertSee('I miei corsi');
        $this->istruttore->update(['attivo' => false]);
        $this->get('/area-soci/lezioni')->assertNotFound();
        $this->istruttore->update(['attivo' => true]);
        // Sospeso come socio: niente dati degli iscritti, anche con la sessione aperta
        $this->insegnante->update(['stato' => Socio::STATO_SOSPESO]);
        foreach (['/area-soci/lezioni', "/area-soci/lezioni/{$this->lezione->id}", "/area-soci/lezioni/{$this->lezione->id}/foto/{$semplice->id}"] as $pagina) {
            $this->assertContains($this->entra($this->insegnante->fresh())->get($pagina)->getStatusCode(), [302, 404], $pagina);
        }
        $this->assertNull(app(AreaIstruttore::class)->istruttore($this->insegnante->fresh()));
        $this->insegnante->update(['stato' => Socio::STATO_ATTIVO]);
        $this->associazione->fresh()->impostazioni(CorsiSettings::class)->aggiorna(['area_istruttori' => false]);
        $this->entra($this->insegnante->fresh())->get('/area-soci/lezioni')->assertNotFound();
    }

    public function test_elenco_mostra_stato_del_certificato_e_tutore_e_lascia_traccia(): void
    {
        $this->iscritto('Verdi', ['data_nascita' => '2016-05-05', 'tutore_nome' => 'Anna Verdi', 'tutore_telefono' => '333 1112223', 'email' => 'privata@example.com']);
        $this->iscritto('Neri', ['telefono' => '339 9998887']);
        $this->iscritto('Estraneo', [], false);

        foreach ([1, 2] as $volta) {
            $this->entra()->get("/area-soci/lezioni/{$this->lezione->id}")->assertOk()
                ->assertSee('Verdi')->assertSee('Certificato mancante')->assertSee('Anna Verdi')->assertSee('tel:3331112223', false)
                ->assertDontSee('privata@example.com')->assertDontSee('339 9998887')->assertDontSee('Estraneo');
        }
        $accesso = Activity::query()->where('log_name', 'accessi')->sole();
        $this->assertSame([$this->insegnante->id, $this->lezione->id], [$accesso->causer_id, $accesso->subject_id]);
    }

    public function test_appello_scala_il_carnet_una_volta_e_ignora_gli_estranei(): void
    {
        $conCarnet = $this->iscritto('Verdi', [], false);
        $carnet = Carnet::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $conCarnet->id, 'corso_id' => $this->corso->id, 'nome' => '10 ingressi', 'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-11-01']);
        $abbonato = $this->iscritto('Neri');
        $estraneo = $this->iscritto('Estraneo', [], false);

        foreach ([1, 2] as $volta) {
            $this->entra()->post("/area-soci/lezioni/{$this->lezione->id}", ['presenti' => [$conCarnet->id, $abbonato->id, $estraneo->id]])->assertSessionHasNoErrors();
        }
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        $this->assertEqualsCanonicalizing([$conCarnet->id, $abbonato->id], EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $this->lezione->id)->pluck('socio_id')->all());
    }

    public function test_un_ingresso_restituito_non_si_toglie_di_nuovo(): void
    {
        $socio = $this->iscritto('Restituito', [], false);
        $carnet = Carnet::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'corso_id' => $this->corso->id, 'nome' => '10 ingressi', 'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-11-01']);
        $pagina = "/area-soci/lezioni/{$this->lezione->id}";
        $this->entra()->post($pagina, ['presenti' => [$socio->id]])->assertSessionHas('success', 'Segnata 1 presenza.');
        app(CarnetService::class)->storna(CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->sole());

        $this->get($pagina)->assertOk()->assertSee('Restituito')->assertDontSee('ingresso da scalare');
        $this->post($pagina, ['presenti' => [$socio->id]])->assertSessionHas('success', 'Nessuna nuova presenza.');
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);
    }

    public function test_carnet_finito_scaduto_o_non_ancora_scalato(): void
    {
        $socio = $this->iscritto('Tuttingressi', [], false);
        $carnet = Carnet::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'corso_id' => $this->corso->id, 'nome' => '2 ingressi', 'ingressi_totali' => 2, 'ingressi_residui' => 2, 'data_acquisto' => '2026-10-01', 'data_scadenza' => '2026-11-10']);
        // Confermato dall'elenco partecipanti: l'ingresso si scala con l'appello
        EventoPartecipante::query()->create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->lezione->id, 'socio_id' => $socio->id, 'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO]);
        $pagina = "/area-soci/lezioni/{$this->lezione->id}";
        $this->entra()->get($pagina)->assertOk()->assertSee('ingresso da scalare')->assertDontSee('Nessun ingresso');
        $this->post($pagina, ['presenti' => [$socio->id]])->assertSessionHas('success', 'Segnata 1 presenza.');
        $this->assertSame(1, $carnet->fresh()->ingressi_residui);
        $this->get($pagina)->assertDontSee('ingresso da scalare');

        // Appello del giorno dopo: il carnet valeva il giorno della lezione, ed era l'ultimo ingresso
        $sera = $this->lezione($this->corso, ['data_evento' => '2026-11-10 21:00:00']);
        $dopo = $this->lezione($this->corso, ['data_evento' => '2026-11-11 18:00:00']);
        Carbon::setTestNow('2026-11-11 17:00:00');
        app(CarnetService::class)->aggiornaStati();
        $this->post("/area-soci/lezioni/{$sera->id}", ['presenti' => [$socio->id]])->assertSessionHasNoErrors();
        $this->assertSame([0, Carnet::STATO_ESAURITO], [$carnet->fresh()->ingressi_residui, $carnet->fresh()->stato]);
        $this->get("/area-soci/lezioni/{$sera->id}")->assertSee('Tuttingressi')->assertDontSee('Nessun ingresso');

        // Alla lezione dopo resta in elenco, con l'avviso; dopo un mese no
        $this->get("/area-soci/lezioni/{$dopo->id}")->assertSee('Tuttingressi')->assertSee('Nessun ingresso');
        Carbon::setTestNow('2026-12-20 17:00:00');
        $this->get('/area-soci/lezioni/'.$this->lezione($this->corso, ['data_evento' => '2026-12-20 18:00:00'])->id)->assertOk()->assertDontSee('Tuttingressi');
    }

    public function test_appello_segue_i_blocchi_del_check_in(): void
    {
        $this->associazione->asd()->aggiorna(['certificato_blocco_checkin' => AsdSettings::CHECKIN_BLOCCO]);
        $socio = $this->iscritto('Verdi');
        $this->entra()->post("/area-soci/lezioni/{$this->lezione->id}", ['presenti' => [$socio->id]])
            ->assertSessionHas('rifiuti', [$socio->nome_completo.': certificato medico non valido.']);
        $this->assertSame(0, EventoPartecipante::query()->withoutGlobalScopes()->count());

        // Troppo tardi e troppo presto
        foreach (['2026-11-01 18:00:00', '2026-11-12 18:00:00'] as $quando) {
            $this->post('/area-soci/lezioni/'.$this->lezione($this->corso, ['data_evento' => $quando])->id, ['presenti' => [$socio->id]])->assertSessionHasErrors('presenti');
        }
    }

    public function test_ore_proposte_contano_solo_dopo_l_approvazione(): void
    {
        $dati = ['data' => '2026-11-09', 'ore' => 2, 'corso_id' => $this->corso->id, 'note' => 'Gara regionale'];
        $this->entra()->post('/area-soci/ore', $dati)->assertSessionHasNoErrors();
        $this->post('/area-soci/ore', ['ore' => 3, 'corso_id' => null] + $dati)->assertSessionHasNoErrors();
        $this->post('/area-soci/ore', ['corso_id' => $this->corso('Altro', $this->insegnante($this->associazione)[1])->id] + $dati)->assertSessionHasErrors('corso_id');
        $this->assertSame(0, OraIstruttore::query()->withoutGlobalScopes()->count());
        [$prima, $seconda] = PropostaOre::query()->withoutGlobalScopes()->orderBy('ore')->get()->all();

        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get('/istruttori')->assertOk()->assertSee('2 proposte');
        $this->get("/istruttori/{$this->istruttore->id}")->assertOk()->assertSee('Gara regionale');

        $url = fn (PropostaOre $p) => "/istruttori/{$this->istruttore->id}/proposte/{$p->id}";
        $this->post($url($prima), ['esito' => 'approva'])->assertSessionHasNoErrors();
        $this->post($url($prima), ['esito' => 'approva'])->assertSessionHasErrors('proposta');
        $this->post($url($seconda), ['esito' => 'rifiuta'])->assertSessionHasErrors('motivo');
        $this->post($url($seconda), ['esito' => 'rifiuta', 'motivo' => 'Già registrate'])->assertSessionHasNoErrors();
        $ora = OraIstruttore::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['2.00', '40.00', null], [$ora->ore, $ora->importo, $ora->compenso_id]);
        $this->assertSame([PropostaOre::STATO_APPROVATA, PropostaOre::STATO_RIFIUTATA], [$prima->fresh()->stato, $seconda->fresh()->stato]);
    }
}
