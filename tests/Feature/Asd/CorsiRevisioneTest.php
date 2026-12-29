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
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\CarnetService;
use App\Services\Asd\CorsiService;
use App\Services\Asd\EsitoScalo;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 3 — correzioni dalla revisione CodeRabbit di #89: perimetro
 * di sede sui corsi, validazioni, piani storici e archiviati, quote delle
 * iscrizioni (riattivazioni, lista d'attesa, scelta "senza quota"), merge
 * dei duplicati, carnet retrodatati, scalo al check-in e al kiosk.
 */
class CorsiRevisioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-11-10 17:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(Utente $utente): self
    {
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    private function socio(string $nome, string $cognome, array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => $nome,
            'cognome' => $cognome,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    private function corso(array $attributi = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Vela base',
            'stato' => Corso::STATO_ATTIVO,
        ]);
    }

    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mensile',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'durata_mesi' => 1,
            'prezzo' => 50,
        ]);
    }

    private function iscrizione(Socio $socio, Corso $corso): IscrizioneCorso
    {
        return IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->where('corso_id', $corso->id)->sole();
    }

    private function quoteDi(Socio $socio): int
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->count();
    }

    // ── Perimetro di sede ────────────────────────────────────────────────

    public function test_utente_limitato_a_una_sede(): void
    {
        $sedeA = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede A']);
        $sedeB = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede B']);
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->assegnaSedi([$sedeB->id]);

        $diTutti = $this->corso(['nome' => 'Corso di tutti', 'capienza' => 1]);
        $soloB = $this->corso(['nome' => 'Corso della sede B', 'sede_id' => $sedeB->id]);
        $socioA = $this->socio('Aldo', 'Riservato', ['sede_id' => $sedeA->id]);
        app(CorsiService::class)->iscrivi($diTutti, $socioA);

        // Il conteggio dei posti è quello del corso intero, anche se il
        // socio della sede A non è visibile
        $corsi = $this->come($responsabile)->get(route('corsi.index'))->assertOk()->viewData('corsi');
        $this->assertSame(1, $corsi->firstWhere('id', $diTutti->id)->iscritti_count);

        // Il corso di tutta l'associazione si vede ma non si modifica né si elimina
        $this->assertFalse($responsabile->can('update', $diTutti));
        $this->assertFalse($responsabile->can('delete', $diTutti));
        $this->assertTrue($responsabile->can('update', $soloB));
        $this->put(route('corsi.update', $diTutti), ['nome' => 'Cambiato', 'tipo' => 'corso', 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo', 'sede_id' => $sedeB->id])->assertForbidden();
        $this->delete(route('corsi.destroy', $diTutti))->assertForbidden();
        $this->assertNull($diTutti->fresh()->deleted_at);

        // La sede del corso resta nel suo perimetro (e non può essere vuota)
        $dati = ['nome' => 'Nuovo', 'tipo' => 'corso', 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo'];
        $this->post(route('corsi.store'), $dati + ['sede_id' => $sedeA->id])->assertSessionHasErrors('sede_id');
        $this->post(route('corsi.store'), $dati)->assertSessionHasErrors('sede_id');
        $this->post(route('corsi.store'), $dati + ['sede_id' => $sedeB->id])->assertSessionHasNoErrors();
    }

    public function test_la_promozione_non_nomina_un_socio_fuori_dal_perimetro(): void
    {
        $sedeA = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede A']);
        $sedeB = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede B']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles(['responsabile_sede']);
        $operatore->assegnaSedi([$sedeA->id]);

        $corso = $this->corso(['capienza' => 1, 'sede_id' => $sedeA->id]);
        $socioA = $this->socio('Anna', 'Visibile', ['sede_id' => $sedeA->id]);
        $socioB = $this->socio('Bruno', 'Nascosto', ['sede_id' => $sedeB->id]);
        $corsi = app(CorsiService::class);
        $corsi->iscrivi($corso, $socioA);
        $corsi->iscrivi($corso, $socioB);

        $this->come($operatore)->put(route('corsi.iscrizioni.update', [$corso, $this->iscrizione($socioA, $corso)]), ['stato' => 'ritirata'])
            ->assertSessionHas('success', "Iscrizione aggiornata. Il primo in lista passa dalla lista d'attesa al corso.");
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrizione($socioB, $corso)->stato);
    }

    // ── Validazioni ─────────────────────────────────────────────────────

    public function test_eta_solo_massima_e_piano_disattivato(): void
    {
        $this->come($this->admin)->post(route('corsi.store'), [
            'nome' => 'Minibasket', 'tipo' => 'corso', 'certificato_richiesto' => 'nessuno', 'stato' => 'attivo', 'eta_max' => 12,
        ])->assertSessionHasNoErrors();
        $this->assertSame(12, Corso::query()->withoutGlobalScopes()->where('nome', 'Minibasket')->value('eta_max'));

        $corso = $this->corso();
        $piano = $this->piano(['attivo' => false]);
        $socio = $this->socio('Carla', 'Tardiva');
        $this->post(route('soci.iscrizioni-corso.store', $socio), ['corso_id' => $corso->id, 'piano_id' => $piano->id])
            ->assertSessionHasErrors('piano_id');
        $this->assertSame(0, IscrizioneCorso::query()->withoutGlobalScopes()->count());
    }

    public function test_lezioni_dello_stesso_giorno_e_limite_di_52(): void
    {
        $corso = $this->corso();

        $this->come($this->admin)->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-14 18:00', 'ora_fine' => '19:30', 'fino_al' => '2026-12-14',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(1, Evento::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->count());

        // 60 settimane: il servizio ne genererebbe 52 in silenzio
        $this->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-21 18:00', 'ora_fine' => '19:30', 'fino_al' => '2028-02-07',
        ])->assertSessionHasErrors('fino_al');
        $this->assertSame(1, Evento::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->count());

        // 52 settimane esatte: passano
        $this->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-21 18:00', 'ora_fine' => '19:30', 'fino_al' => '2027-12-13',
        ])->assertSessionHasNoErrors();
        $this->assertSame(53, Evento::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->count());

        $this->post(route('corsi.lezioni.store', $corso), [
            'prima_lezione' => '2026-12-21 18:00', 'ora_fine' => '19:30', 'fino_al' => '2026-12-20',
        ])->assertSessionHasErrors('fino_al');
    }

    // ── Quote delle iscrizioni ──────────────────────────────────────────

    public function test_dalla_lista_d_attesa_al_ritiro_e_poi_al_corso_nasce_la_quota(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $primo = $this->socio('Primo', 'Iscritto');
        $atteso = $this->socio('Secondo', 'Atteso');
        $corsi = app(CorsiService::class);
        $corsi->iscrivi($corso, $primo, $piano);
        $corsi->iscrivi($corso, $atteso, $piano);

        $iscrizione = $this->iscrizione($atteso, $corso);
        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
        $corsi->cambiaStato($this->iscrizione($primo, $corso), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame(0, $this->quoteDi($atteso));

        $corsi->cambiaStato($this->iscrizione($atteso, $corso), IscrizioneCorso::STATO_ATTIVA);

        $this->assertSame(1, $this->quoteDi($atteso));
        $this->assertSame(50.0, (float) Quota::allTenants()->where('socio_id', $atteso->id)->value('importo'));
        $this->assertNotNull($this->iscrizione($atteso, $corso)->quota_id);
    }

    public function test_la_riattivazione_non_genera_una_seconda_quota(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $socio = $this->socio('Una', 'Quota');
        $corsi = app(CorsiService::class);
        $corsi->iscrivi($corso, $socio, $piano);
        $iscrizione = $this->iscrizione($socio, $corso);
        $quotaId = $iscrizione->quota_id;
        Quota::allTenants()->whereKey($quotaId)->update(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2026-11-10']);

        // In lista d'attesa: il posto si libera e lo riprende lui stesso
        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_LISTA_ATTESA);
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrizione($socio, $corso)->stato);
        // Ritirata e riattivata a mano
        $corsi->cambiaStato($this->iscrizione($socio, $corso), IscrizioneCorso::STATO_RITIRATA);
        $corsi->cambiaStato($this->iscrizione($socio, $corso), IscrizioneCorso::STATO_ATTIVA);

        $this->assertSame(1, $this->quoteDi($socio));
        $this->assertSame($quotaId, $this->iscrizione($socio, $corso)->quota_id);
    }

    public function test_senza_quota_resta_senza_quota_anche_dalla_lista_d_attesa(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $primo = $this->socio('Primo', 'Posto');
        $secondo = $this->socio('Senza', 'Quota');

        $this->come($this->admin)->post(route('soci.iscrizioni-corso.store', $primo), ['corso_id' => $corso->id, 'piano_id' => $piano->id]);
        $this->post(route('soci.iscrizioni-corso.store', $secondo), ['corso_id' => $corso->id, 'piano_id' => $piano->id, 'genera_quota' => '0']);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->iscrizione($secondo, $corso)->stato);

        $this->put(route('corsi.iscrizioni.update', [$corso, $this->iscrizione($primo, $corso)]), ['stato' => 'ritirata']);

        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrizione($secondo, $corso)->stato);
        $this->assertSame(0, $this->quoteDi($secondo));
    }

    public function test_la_capienza_si_legge_dalla_riga_bloccata(): void
    {
        $corso = $this->corso(['capienza' => 2]);
        $letto = Corso::query()->withoutGlobalScopes()->findOrFail($corso->id);
        app(CorsiService::class)->iscrivi($corso, $this->socio('Gia', 'Dentro'));

        // Un amministratore riduce la capienza dopo che la richiesta ha letto il corso
        Corso::query()->withoutGlobalScopes()->whereKey($corso->id)->update(['capienza' => 1]);
        $tardivo = $this->socio('Arrivato', 'Tardi');
        app(CorsiService::class)->iscrivi($letto, $tardivo);

        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->iscrizione($tardivo, $corso)->stato);
    }

    // ── Piani: storico, corsi archiviati o eliminati, tipo ──────────────

    public function test_piani_con_corso_archiviato_o_eliminato_e_tipo_bloccato(): void
    {
        $archiviato = $this->corso(['nome' => 'Corso archiviato']);
        $piano = $this->piano(['corso_id' => $archiviato->id, 'nome' => 'Trimestrale']);
        $archiviato->forceFill(['stato' => Corso::STATO_ARCHIVIATO])->save();

        $html = $this->come($this->admin)->get(route('piani-abbonamento.index'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="'.$archiviato->id.'"\s+selected>Corso archiviato \(archiviato\)/', $html);

        // Cambiato solo il prezzo: il piano resta del corso
        $dati = ['_form' => 'piano', '_piano_id' => $piano->id, 'nome' => 'Trimestrale', 'tipo' => 'periodo', 'corso_id' => $archiviato->id, 'durata_mesi' => 1, 'prezzo' => 60, 'attivo' => '1'];
        $this->put(route('piani-abbonamento.update', $piano), $dati)->assertSessionHasNoErrors();
        $this->assertSame($archiviato->id, $piano->fresh()->corso_id);

        // Corso eliminato: il piano lo mostra come eliminato, non "Tutti i corsi"
        $archiviato->delete();
        $this->get(route('piani-abbonamento.index'))->assertOk()->assertSee('Corso archiviato')->assertSee('<span class="text-muted small">(eliminato)</span>', false);
        $this->put(route('piani-abbonamento.update', $piano), ['prezzo' => 65] + $dati)->assertSessionHasNoErrors();
        $this->assertSame($archiviato->id, $piano->fresh()->corso_id);

        // Piano usato: il tipo non cambia
        $usato = $this->piano(['nome' => 'Usato']);
        $corso = $this->corso();
        app(CorsiService::class)->iscrivi($corso, $this->socio('Con', 'Piano'), $usato);
        $this->put(route('piani-abbonamento.update', $usato), ['_form' => 'piano', '_piano_id' => $usato->id, 'nome' => 'Usato', 'tipo' => 'carnet', 'ingressi' => 10, 'prezzo' => 50])
            ->assertSessionHasErrors('tipo');
        $this->assertSame(PianoAbbonamento::TIPO_PERIODO, $usato->fresh()->tipo);

        // Piano mai usato: il tipo si può cambiare
        $libero = $this->piano(['nome' => 'Libero']);
        $this->put(route('piani-abbonamento.update', $libero), ['nome' => 'Libero', 'tipo' => 'carnet', 'ingressi' => 10, 'prezzo' => 50])->assertSessionHasNoErrors();
        $this->assertSame(PianoAbbonamento::TIPO_CARNET, $libero->fresh()->tipo);
    }

    public function test_il_form_del_nuovo_piano_conserva_i_valori_dopo_un_errore(): void
    {
        $this->come($this->admin)->from(route('piani-abbonamento.index'))->post(route('piani-abbonamento.store'), [
            '_form' => 'piano', '_piano_id' => '', 'nome' => 'Piano ricordato', 'tipo' => 'periodo', 'prezzo' => 'non-un-numero',
        ])->assertSessionHasErrors('prezzo');

        $this->get(route('piani-abbonamento.index'))->assertOk()->assertSee('value="Piano ricordato"', false);
    }

    public function test_piano_e_corso_eliminati_restano_nello_storico(): void
    {
        $corso = $this->corso(['nome' => 'Nuoto storico']);
        $piano = $this->piano(['nome' => 'Piano storico']);
        $socio = $this->socio('Storia', 'Lunga');
        app(CorsiService::class)->iscrivi($corso, $socio, $piano);
        $carnetPiano = $this->piano(['nome' => '5 ingressi', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 5, 'durata_mesi' => null, 'corso_id' => $corso->id]);
        app(CarnetService::class)->acquista($socio, $carnetPiano, generaQuota: false);

        $piano->delete();
        $this->assertSame('Piano storico', $this->iscrizione($socio, $corso)->piano?->nome);
        $this->come($this->admin)->get(route('corsi.show', $corso))->assertOk()->assertSee('Piano storico');

        $corso->delete();
        $this->get(route('soci.show', [$socio, 'tab' => 'sport']))->assertOk()
            ->assertSee('Nuoto storico')
            ->assertDontSee('tutti i corsi');
    }

    // ── Merge dei duplicati ─────────────────────────────────────────────

    public function test_il_merge_unisce_le_iscrizioni_doppie_e_libera_il_posto(): void
    {
        $corso = $this->corso(['capienza' => 2]);
        $piano = $this->piano(['corso_id' => $corso->id]);
        $principale = $this->socio('Mario', 'Doppio');
        $duplicato = $this->socio('Mario', 'Doppio');
        $inAttesa = $this->socio('Terzo', 'Atteso');
        $corsi = app(CorsiService::class);
        $corsi->iscrivi($corso, $principale, $piano);
        $corsi->iscrivi($corso, $duplicato, $piano);
        $corsi->iscrivi($corso, $inAttesa, $piano);
        $quotaDuplicato = $this->iscrizione($duplicato, $corso)->quota_id;
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $this->iscrizione($inAttesa, $corso)->stato);

        $esito = app(MergeSociService::class)->merge($principale, $duplicato, $this->admin);

        // Un'iscrizione sola, del principale
        $this->assertSame(1, IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $corso->id)->whereIn('socio_id', [$principale->id, $duplicato->id])->count());
        $tenuta = $this->iscrizione($principale, $corso);
        // La quota del duplicato resta collegata a un'iscrizione che esiste
        $quota = Quota::allTenants()->findOrFail($quotaDuplicato);
        $this->assertSame($principale->id, $quota->socio_id);
        $this->assertSame($tenuta->id, $quota->riferimento_id);
        // Il posto liberato va al primo in lista d'attesa
        $this->assertSame(IscrizioneCorso::STATO_ATTIVA, $this->iscrizione($inAttesa, $corso)->stato);
        $this->assertSame(2, $corsi->postiOccupati($corso));
        $this->assertStringContainsString('iscrizioni ai corsi unite', implode(' ', $esito['avvisi']));
    }

    // ── Carnet ──────────────────────────────────────────────────────────

    public function test_carnet_retrodatato_gia_scaduto(): void
    {
        $socio = $this->socio('Carnet', 'Vecchio');
        $piano = $this->piano(['nome' => 'Settimana', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 5, 'validita_giorni' => 7, 'durata_mesi' => null]);
        $carnet = app(CarnetService::class);

        $scaduto = $carnet->acquista($socio, $piano, Carbon::parse('2026-10-31'), generaQuota: false);
        $oggi = $carnet->acquista($socio, $piano, Carbon::parse('2026-11-04'), generaQuota: false);

        $this->assertSame(Carnet::STATO_SCADUTO, $scaduto->stato);
        // Scade oggi (4 + 6 = 10 novembre): ancora attivo
        $this->assertSame('2026-11-10', $oggi->data_scadenza->toDateString());
        $this->assertSame(Carnet::STATO_ATTIVO, $oggi->stato);
    }

    // ── Scalo al check-in e al kiosk ────────────────────────────────────

    public function test_il_confermato_dall_elenco_scala_al_primo_check_in(): void
    {
        $socio = $this->socio('Gia', 'Confermato');
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
        $corso = $this->corso();
        $lezione = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'data_evento' => '2026-11-10 18:00:00', 'solo_soci' => true]);
        $carnet = Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => '10 ingressi',
            'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-11-01', 'data_scadenza' => '2027-01-29',
        ]);
        // Aggiunto alla lezione come Confermato dall'elenco partecipanti, senza check-in
        EventoPartecipante::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'evento_id' => $lezione->id, 'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO, 'data_conferma' => now(),
        ]);
        $checkin = fn (Evento $evento) => $this->come($this->admin)->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'numero_tessera' => $tessera->numero_tessera]);

        $checkin($lezione)->assertOk()->assertJsonPath('already_checked_in', true);
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
        // La lettura ripetuta non riscala
        $checkin($lezione)->assertOk();
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);

        // Senza ingressi e con il blocco, il confermato non entra
        $carnet->forceFill(['ingressi_residui' => 0, 'stato' => Carnet::STATO_ESAURITO])->save();
        $this->associazione->asd()->aggiorna(['carnet_senza_ingressi' => 'blocco']);
        $seconda = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'data_evento' => '2026-11-10 19:00:00', 'solo_soci' => true]);
        EventoPartecipante::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'evento_id' => $seconda->id, 'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO, 'data_conferma' => now(),
        ]);
        $checkin($seconda)->assertStatus(400)->assertJsonPath('code', 'carnet_senza_ingressi');
    }

    public function test_il_confermato_dall_elenco_scala_anche_dall_api(): void
    {
        $chiave = 'sk_test_asd_revisione_0000000000000000000000000000000000001';
        ApiKey::create([
            'associazione_id' => $this->associazione->id, 'api_key' => $chiave, 'nome' => 'Scanner',
            'permessi' => ['eventi:read', 'eventi.checkin:write'], 'attiva' => true,
        ]);
        $socio = $this->socio('Api', 'Confermato');
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
        $lezione = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $this->corso()->id, 'data_evento' => '2026-11-10 18:00:00', 'solo_soci' => true]);
        $carnet = Carnet::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome' => '10 ingressi',
            'ingressi_totali' => 10, 'ingressi_residui' => 10, 'data_acquisto' => '2026-11-01', 'data_scadenza' => '2027-01-29',
        ]);
        EventoPartecipante::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'evento_id' => $lezione->id, 'socio_id' => $socio->id,
            'stato_partecipazione' => EventoPartecipante::STATO_CONFERMATO, 'data_conferma' => now(),
        ]);

        $this->postJson("/api/v1/eventi/{$lezione->id}/checkin", ['tessera_id' => $tessera->id], ['Authorization' => 'Bearer '.$chiave, 'Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('already_checked_in', true)->assertJsonPath('carnet.ingressi_residui', 9);
        $this->assertSame(9, $carnet->fresh()->ingressi_residui);
    }

    public function test_al_kiosk_uno_scalo_fallito_non_lascia_la_presenza(): void
    {
        $this->associazione->asd()->aggiorna(['carnet_scala_al_kiosk' => true]);
        $socio = $this->socio('Kiosk', 'Fallito');
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
        $this->app->instance(CarnetService::class, new class extends CarnetService
        {
            public function __construct() {}

            public function scalaPerPresenza(Socio $socio, PresenzaSede $presenza, ?Utente $operatore = null): EsitoScalo
            {
                throw new RuntimeException('Scalo non riuscito');
            }
        });

        $this->come($this->admin)->postJson(route('presenze-sede.store'), ['metodo' => 'tessera', 'tessera_id' => $tessera->id])
            ->assertServerError();

        $this->assertSame(0, PresenzaSede::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, CarnetMovimento::query()->withoutGlobalScopes()->count());
    }
}
