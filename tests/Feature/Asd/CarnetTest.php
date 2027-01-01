<?php

namespace Tests\Feature\Asd;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\PianoAbbonamento;
use App\Models\PresenzaSede;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\EsitoScalo;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 3 — carnet di ingressi: acquisto, scalo al check-in delle
 * lezioni (scanner, API, kiosk delle presenze se attivo), una volta per
 * lezione anche con letture ripetute o doppio invio, storno, rettifica,
 * scadenza, carnet esaurito (avviso o blocco), isolamento tra associazioni.
 */
class CarnetTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private const CHIAVE = 'sk_test_asd_carnet_00000000000000000000000000000000000001';

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    private Tessera $tessera;

    private Corso $corso;

    private Evento $lezione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 17:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Marco',
            'cognome' => 'Nuotatore',
            'stato' => Socio::STATO_ATTIVO,
        ]);
        $this->tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        $this->corso = Corso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Nuoto adulti',
            'stato' => Corso::STATO_ATTIVO,
        ]);
        $this->lezione = $this->lezione();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function lezione(?Corso $corso = null, string $quando = '2026-11-10 18:00:00'): Evento
    {
        return Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => ($corso ?? $this->corso)->id,
            'data_evento' => $quando,
            'solo_soci' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => '10 ingressi',
            'tipo' => PianoAbbonamento::TIPO_CARNET,
            'ingressi' => 10,
            'validita_giorni' => 90,
            'prezzo' => 80,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function carnet(array $attributi = [], ?Socio $socio = null): Carnet
    {
        $socio ??= $this->socio;

        return Carnet::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'nome' => '10 ingressi',
            'ingressi_totali' => 10,
            'ingressi_residui' => 10,
            'data_acquisto' => '2026-11-01',
            'data_scadenza' => '2027-01-29',
        ]);
    }

    private function checkin(?Evento $evento = null, ?Utente $utente = null): TestResponse
    {
        return $this->actingAs($utente ?? $this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => ($evento ?? $this->lezione)->id, 'numero_tessera' => $this->tessera->numero_tessera]);
    }

    private function scali(?Carnet $carnet = null): int
    {
        return CarnetMovimento::query()->withoutGlobalScopes()
            ->when($carnet !== null, fn ($q) => $q->where('carnet_id', $carnet?->id))
            ->where('tipo', CarnetMovimento::TIPO_SCALO)
            ->count();
    }

    public function test_acquisto_crea_carnet_movimento_e_quota_di_categoria_carnet(): void
    {
        $piano = $this->piano(['corso_id' => $this->corso->id]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('soci.carnet.store', $this->socio), ['piano_id' => $piano->id, 'data_acquisto' => '2026-11-10', 'genera_quota' => '1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']));

        $carnet = Carnet::query()->withoutGlobalScopes()->sole();
        $this->assertSame(10, $carnet->ingressi_residui);
        $this->assertSame($this->corso->id, $carnet->corso_id);
        $this->assertSame('2027-02-07', $carnet->data_scadenza?->toDateString());
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_RICARICA)->where('quantita', 10)->count());

        $quota = Quota::allTenants()->findOrFail($carnet->quota_id);
        $this->assertSame(Quota::CATEGORIA_CARNET, $quota->categoria);
        $this->assertSame('80.00', $quota->importo);
        $this->assertSame($carnet->getMorphClass(), $quota->riferimento_type);
        $this->assertSame($carnet->id, $quota->riferimento_id);
        $this->assertNull($quota->data_pagamento);
    }

    public function test_acquisto_senza_quota_e_piano_non_carnet_rifiutato(): void
    {
        $carnet = app(CarnetService::class)->acquista($this->socio, $this->piano(), generaQuota: false);
        $this->assertNull($carnet->quota_id);
        $this->assertSame(0, Quota::allTenants()->count());

        $periodo = $this->piano(['tipo' => PianoAbbonamento::TIPO_PERIODO, 'ingressi' => null, 'durata_mesi' => 3]);
        $this->expectException(ValidationException::class);
        app(CarnetService::class)->acquista($this->socio, $periodo);
    }

    public function test_chi_non_e_stato_ammesso_non_compra_carnet_e_non_si_iscrive_ai_corsi(): void
    {
        $piano = $this->piano();
        $altroCorso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Vela', 'stato' => Corso::STATO_ATTIVO]);
        $comandi = ['data-bs-target="#nuovo-carnet"', 'data-bs-target="#nuova-iscrizione-corso"'];
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        foreach ($comandi as $comando) {
            $this->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']))->assertOk()->assertSee($comando, false);
        }

        $quote = Quota::allTenants()->count();
        $iscrizioni = IscrizioneCorso::query()->withoutGlobalScopes()->count();
        $this->socio->forceFill(['stato' => Socio::STATO_NON_AMMESSO])->save();
        foreach ($comandi as $comando) {
            $this->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']))->assertOk()->assertSee('Corsi e carnet')->assertDontSee($comando, false);
        }
        $this->post(route('soci.carnet.store', $this->socio), ['piano_id' => $piano->id, 'genera_quota' => '1'])->assertSessionHasErrors('socio_id');
        $this->post(route('soci.iscrizioni-corso.store', $this->socio), ['corso_id' => $altroCorso->id])->assertSessionHasErrors('socio_id');

        $this->assertSame([0, $quote, $iscrizioni], [Carnet::query()->withoutGlobalScopes()->count(), Quota::allTenants()->count(), IscrizioneCorso::query()->withoutGlobalScopes()->count()]);
    }

    public function test_acquisto_rifiuta_un_piano_di_un_altra_associazione(): void
    {
        $altra = Associazione::factory()->create();
        $pianoAltrui = PianoAbbonamento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $altra->id, 'nome' => 'Altrui', 'tipo' => 'carnet', 'ingressi' => 5, 'prezzo' => 10,
        ]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('soci.carnet.store', $this->socio), ['piano_id' => $pianoAltrui->id])
            ->assertSessionHasErrors('piano_id');
        $this->assertSame(0, Carnet::query()->withoutGlobalScopes()->count());
    }

    public function test_check_in_alla_lezione_scala_un_ingresso(): void
    {
        $carnet = $this->carnet();

        $this->checkin()
            ->assertOk()
            ->assertJson(['success' => true, 'already_checked_in' => false])
            ->assertJsonPath('carnet.ingressi_residui', 9)
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'ne restano 9'))
            ->assertJsonMissingPath('avvisi');

        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        $movimento = CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->sole();
        $this->assertSame(-1, $movimento->quantita);
        $this->assertSame($this->lezione->id, $movimento->evento_id);
        $this->assertSame($this->admin->id, $movimento->registrato_da);
    }

    public function test_lettura_ripetuta_e_doppio_invio_scalano_una_volta_sola(): void
    {
        $carnet = $this->carnet();

        $this->checkin()->assertOk()->assertJsonPath('already_checked_in', false);
        // Stessa tessera letta di nuovo (o modulo inviato due volte)
        $this->checkin()->assertOk()->assertJsonPath('already_checked_in', true)->assertJsonMissingPath('carnet');
        $this->checkin()->assertOk()->assertJsonPath('already_checked_in', true);

        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        $this->assertSame(1, $this->scali());

        // Partecipante rimosso e ri-registrato: la lezione è già stata scalata
        EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $this->lezione->id)->delete();
        $this->checkin()->assertOk()->assertJsonPath('already_checked_in', false)->assertJsonMissingPath('carnet');
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);

        // Chiamata diretta ripetuta del servizio: già scalato
        $esito = app(CarnetService::class)->scalaPerLezione($this->socio, $this->lezione);
        $this->assertSame(EsitoScalo::GIA_SCALATO, $esito->esito);
        $this->assertSame(1, $this->scali());
    }

    public function test_storno_restituisce_l_ingresso_una_volta_sola(): void
    {
        $carnet = $this->carnet(['ingressi_residui' => 1]);
        $this->checkin()->assertOk();
        $carnet->refresh();
        $this->assertSame(0, $carnet->ingressi_residui);
        $this->assertSame(Carnet::STATO_ESAURITO, $carnet->stato);

        $scalo = CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->sole();
        $sessione = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $sessione->post(route('carnet.storno', [$carnet, $scalo]))->assertRedirect(route('carnet.show', $carnet))->assertSessionHas('success', 'Ingresso restituito al carnet.');
        // Doppio invio dello storno
        $sessione->post(route('carnet.storno', [$carnet, $scalo]))->assertSessionHas('success', 'Ingresso già restituito.');

        $carnet->refresh();
        $this->assertSame(1, $carnet->ingressi_residui);
        $this->assertSame(Carnet::STATO_ATTIVO, $carnet->stato);
        $this->assertSame(1, CarnetMovimento::query()->withoutGlobalScopes()->where('storno_di_id', $scalo->id)->count());

        // Dopo lo storno la stessa lezione si può scalare di nuovo
        EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $this->lezione->id)->delete();
        $this->checkin()->assertOk()->assertJsonPath('carnet.ingressi_residui', 0);
        $this->assertSame(2, $this->scali());

        // Solo gli ingressi si stornano
        $ricarica = CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'carnet_id' => $carnet->id, 'tipo' => 'ricarica', 'quantita' => 1,
        ]);
        $this->expectException(ValidationException::class);
        app(CarnetService::class)->storna($ricarica);
    }

    public function test_usa_il_carnet_che_scade_prima_e_solo_quelli_validi_per_il_corso(): void
    {
        $altroCorso = Corso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Yoga', 'stato' => 'attivo']);
        $diAltroCorso = $this->carnet(['corso_id' => $altroCorso->id, 'data_scadenza' => '2026-11-15']);
        $scaduto = $this->carnet(['data_scadenza' => '2026-11-09']);
        $annullato = $this->carnet(['stato' => Carnet::STATO_ANNULLATO, 'data_scadenza' => '2026-11-11']);
        $senzaScadenza = $this->carnet(['data_scadenza' => null]);
        $scadePrima = $this->carnet(['corso_id' => $this->corso->id, 'data_scadenza' => '2026-12-01']);
        $scadeDopo = $this->carnet(['data_scadenza' => '2027-03-01']);

        $this->checkin()->assertOk();

        $this->assertSame(9, $scadePrima->fresh()->ingressi_residui);
        foreach ([$diAltroCorso, $scaduto, $annullato, $senzaScadenza, $scadeDopo] as $intatto) {
            $this->assertSame(10, $intatto->fresh()->ingressi_residui);
        }

        // Un altro giorno, un'altra lezione: ancora quello che scade prima
        $this->checkin($this->lezione(quando: '2026-11-12 18:00:00'))->assertOk();
        $this->assertSame(8, $scadePrima->fresh()->ingressi_residui);
    }

    public function test_senza_ingressi_avviso_registra_e_blocco_rifiuta(): void
    {
        $this->carnet(['ingressi_residui' => 0, 'stato' => Carnet::STATO_ESAURITO]);

        // Default: avviso, check-in registrato (anche per l'addetto: non è un dato sanitario)
        $addetto = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $addetto->syncRoles(['addetto_checkin']);
        $this->checkin(utente: $addetto)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('avvisi', [EsitoScalo::avvisoSenzaIngressi()]);
        $this->assertSame(1, EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $this->lezione->id)->count());

        // Blocco: rifiutato e nessuna partecipazione scritta
        $this->associazione->asd()->aggiorna(['carnet_senza_ingressi' => 'blocco']);
        $seconda = $this->lezione(quando: '2026-11-12 18:00:00');
        $this->checkin($seconda)
            ->assertStatus(400)
            ->assertJson(['success' => false, 'code' => 'carnet_senza_ingressi']);
        $this->assertSame(0, EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $seconda->id)->count());
        $this->assertSame(0, $this->scali());
    }

    public function test_abbonamento_a_periodo_non_scala_il_carnet(): void
    {
        $carnet = $this->carnet();
        $trimestrale = $this->piano(['tipo' => PianoAbbonamento::TIPO_PERIODO, 'ingressi' => null, 'durata_mesi' => 3, 'nome' => 'Trimestrale']);
        IscrizioneCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'corso_id' => $this->corso->id,
            'socio_id' => $this->socio->id,
            'piano_id' => $trimestrale->id,
            'data_iscrizione' => '2026-10-01',
            'data_inizio' => '2026-10-01',
            'data_fine' => '2026-12-31',
        ]);

        $this->checkin()->assertOk()->assertJsonMissingPath('avvisi')->assertJsonMissingPath('carnet');
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);

        // Fuori dal periodo coperto il carnet torna a scalare
        $this->checkin($this->lezione(quando: '2027-01-12 18:00:00'))->assertOk()->assertJsonPath('carnet.ingressi_residui', 9);
    }

    public function test_eventi_normali_e_modalita_spenta_non_scalano(): void
    {
        $carnet = $this->carnet();
        $festa = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->checkin($festa)->assertOk()->assertJsonMissingPath('carnet')->assertJsonMissingPath('avvisi');
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);

        // Modalità spenta: la lezione è un evento come gli altri, come prima
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->checkin()->assertOk()
            ->assertJsonPath('message', 'Check-in effettuato con successo.')
            ->assertJsonMissingPath('carnet')
            ->assertJsonMissingPath('avvisi');
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);
        $this->assertSame(0, $this->scali());
    }

    public function test_api_v1_scala_e_rispetta_il_blocco(): void
    {
        ApiKey::create([
            'associazione_id' => $this->associazione->id,
            'api_key' => self::CHIAVE,
            'nome' => 'Scanner',
            'permessi' => ['eventi:read', 'eventi.checkin:write'],
            'attiva' => true,
        ]);
        $carnet = $this->carnet(['ingressi_residui' => 1]);
        $api = fn (Evento $evento) => $this->postJson("/api/v1/eventi/{$evento->id}/checkin", ['tessera_id' => $this->tessera->id], [
            'Authorization' => 'Bearer '.self::CHIAVE,
            'Accept' => 'application/json',
        ]);

        $api($this->lezione)->assertOk()->assertJsonPath('carnet.ingressi_residui', 0);
        $api($this->lezione)->assertOk()->assertJsonPath('already_checked_in', true);
        $this->assertSame(0, $carnet->fresh()->ingressi_residui);
        $this->assertSame(1, $this->scali());

        $seconda = $this->lezione(quando: '2026-11-12 18:00:00');
        $api($seconda)->assertOk()->assertJsonPath('avvisi', [EsitoScalo::avvisoSenzaIngressi()]);

        $this->associazione->asd()->aggiorna(['carnet_senza_ingressi' => 'blocco']);
        $terza = $this->lezione(quando: '2026-11-14 18:00:00');
        $api($terza)->assertStatus(400)->assertJsonPath('code', 'carnet_senza_ingressi');
        $this->assertSame(0, EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $terza->id)->count());
    }

    public function test_kiosk_delle_presenze_scala_solo_se_attivato(): void
    {
        $generico = $this->carnet();
        $delCorso = $this->carnet(['corso_id' => $this->corso->id, 'data_scadenza' => '2026-11-20']);
        $presenza = fn () => $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $this->tessera->id]);

        // Spento (default): nessuno scalo
        $presenza()->assertOk()->assertJsonPath('message', 'Ingresso registrato.');
        $this->assertSame(10, $generico->fresh()->ingressi_residui);

        // Acceso: scala dal carnet generico (non da quello del corso), una volta per presenza
        $this->associazione->asd()->aggiorna(['carnet_scala_al_kiosk' => true]);
        PresenzaSede::query()->withoutGlobalScopes()->delete();
        $presenza()->assertOk()->assertJsonPath('message', fn (string $m) => str_contains($m, 'ne restano 9'));
        $presenza()->assertOk()->assertJsonPath('duplicata', true);
        $this->assertSame(9, $generico->fresh()->ingressi_residui);
        $this->assertSame(10, $delCorso->fresh()->ingressi_residui);

        $idPresenza = PresenzaSede::query()->withoutGlobalScopes()->value('id');
        $esito = app(CarnetService::class)->scalaPerPresenza($this->socio, PresenzaSede::query()->withoutGlobalScopes()->findOrFail($idPresenza));
        $this->assertSame(EsitoScalo::GIA_SCALATO, $esito->esito);
        $this->assertSame(1, $this->scali());

        // Senza ingressi l'ingresso passa con un avviso
        $generico->forceFill(['ingressi_residui' => 0, 'stato' => Carnet::STATO_ESAURITO])->save();
        PresenzaSede::query()->withoutGlobalScopes()->delete();
        $presenza()->assertOk()->assertJsonPath('avvisi', [EsitoScalo::avvisoSenzaIngressi()]);
    }

    public function test_rettifica_annullo_e_scadenza(): void
    {
        $carnet = $this->carnet(['ingressi_residui' => 3]);
        $sessione = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => 2, 'nota' => 'Recupero lezioni'])->assertSessionHasNoErrors();
        $this->assertSame(5, $carnet->fresh()->ingressi_residui);
        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => -6, 'nota' => 'Troppi'])->assertSessionHasErrors('quantita');
        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => 0, 'nota' => 'Zero'])->assertSessionHasErrors('quantita');
        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => -5])->assertSessionHasErrors('nota');
        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => -5, 'nota' => 'Azzerato'])->assertSessionHasNoErrors();
        $this->assertSame(Carnet::STATO_ESAURITO, $carnet->fresh()->stato);

        $sessione->post(route('carnet.annulla', $carnet))->assertRedirect(route('carnet.show', $carnet));
        $this->assertSame(Carnet::STATO_ANNULLATO, $carnet->fresh()->stato);
        $sessione->post(route('carnet.rettifica', $carnet), ['quantita' => 1, 'nota' => 'No'])->assertSessionHasErrors('quantita');

        // Scadenza: il comando segna i carnet attivi con la data passata
        $scade = $this->carnet(['data_scadenza' => '2026-11-09']);
        $valido = $this->carnet(['data_scadenza' => '2026-11-10']);
        $this->artisan('carnet:aggiorna-stati')->expectsOutput('1 carnet scaduto.')->assertSuccessful();
        $this->assertSame(Carnet::STATO_SCADUTO, $scade->fresh()->stato);
        $this->assertSame(Carnet::STATO_ATTIVO, $valido->fresh()->stato);
        $this->assertSame(Carnet::STATO_ANNULLATO, $carnet->fresh()->stato);
    }

    public function test_pagine_elenco_e_scheda(): void
    {
        $carnet = $this->carnet(['nome' => 'Carnet invernale']);
        $this->checkin()->assertOk();
        $sessione = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        $sessione->get(route('carnet.index'))->assertOk()->assertSee('Carnet invernale')->assertSee('9 / 10');
        $sessione->get(route('carnet.index', ['cerca' => 'Nessuno']))->assertOk()->assertDontSee('Carnet invernale');
        $sessione->get(route('carnet.show', $carnet))->assertOk()->assertSee('tutti i corsi')->assertSee('Restituisci');
        $sessione->get(route('soci.show', ['socio' => $this->socio, 'tab' => 'sport']))->assertOk()->assertSee('Corsi e carnet')->assertSee('Carnet invernale');
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $this->attivaAsd($altra);
        $adminAltra = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $adminAltra->assignRole('admin_associazione');
        $carnet = $this->carnet(['nome' => 'Carnet riservato']);
        $sessione = $this->actingAs($adminAltra)->withSession(['associazione_id' => $altra->id]);

        $sessione->get(route('carnet.index'))->assertOk()->assertDontSee('Carnet riservato');
        $sessione->get(route('carnet.show', $carnet))->assertNotFound();
        $sessione->post(route('carnet.annulla', $carnet))->assertNotFound();
        $this->assertSame(Carnet::STATO_ATTIVO, $carnet->fresh()->stato);
    }

    /**
     * Pullfrog su #84: con il saldo già pieno (per esempio dopo una
     * rettifica +1) lo storno è rifiutato, così i movimenti restano in
     * pari con gli ingressi residui.
     */
    public function test_storno_con_carnet_pieno_rifiutato_e_movimenti_in_pari(): void
    {
        $carnet = $this->carnet();
        $this->checkin()->assertOk();
        $scalo = CarnetMovimento::query()->withoutGlobalScopes()->where('tipo', CarnetMovimento::TIPO_SCALO)->sole();
        app(CarnetService::class)->rettifica($carnet->fresh(), 1, 'Ingresso regalato');
        $this->assertSame(10, $carnet->fresh()->ingressi_residui);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('carnet.storno', [$carnet, $scalo]))
            ->assertSessionHasErrors('movimento');

        $carnet->refresh();
        $this->assertSame(10, $carnet->ingressi_residui);
        $this->assertSame(0, CarnetMovimento::query()->withoutGlobalScopes()->where('storno_di_id', $scalo->id)->count());
        $dopoAcquisto = (int) CarnetMovimento::query()->withoutGlobalScopes()->where('carnet_id', $carnet->id)
            ->whereIn('tipo', [CarnetMovimento::TIPO_SCALO, CarnetMovimento::TIPO_STORNO, CarnetMovimento::TIPO_RETTIFICA])->sum('quantita');
        $this->assertSame($carnet->ingressi_residui - $carnet->ingressi_totali, $dopoAcquisto);
    }

    /**
     * Pullfrog su #84: se la presenza è registrata ma lo scalo al kiosk non
     * è avvenuto (fallito dopo il commit), il nuovo invio, che trova la
     * presenza duplicata, scala comunque; un altro invio non scala di nuovo.
     */
    public function test_kiosk_recupera_lo_scalo_mancato_su_presenza_duplicata(): void
    {
        $generico = $this->carnet();
        $presenza = fn () => $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $this->tessera->id]);

        // Presenza registrata senza scalo (come uno scalo fallito)
        $presenza()->assertOk()->assertJsonPath('duplicata', false);
        $this->assertSame(10, $generico->fresh()->ingressi_residui);

        $this->associazione->asd()->aggiorna(['carnet_scala_al_kiosk' => true]);
        $presenza()->assertOk()
            ->assertJsonPath('duplicata', true)
            ->assertJsonPath('message', 'Ingresso già registrato da pochi minuti. Ingresso scalato dal carnet «10 ingressi»: ne restano 9.');
        $this->assertSame(9, $generico->fresh()->ingressi_residui);

        $presenza()->assertOk()->assertJsonPath('message', 'Ingresso già registrato da pochi minuti.');
        $this->assertSame(9, $generico->fresh()->ingressi_residui);
        $this->assertSame(1, $this->scali());
    }
}
