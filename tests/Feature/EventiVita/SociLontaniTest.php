<?php

namespace Tests\Feature\EventiVita;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\ComunicazioneProgrammata;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\MovimentoIngresso;
use App\Models\Prenotazione;
use App\Models\PrenotazioneSpazio;
use App\Models\PresenzaSede;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Squadra;
use App\Models\Tessera;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Services\Email\RecipientSelector;
use App\Services\EventiVita\SociLontani;
use App\Services\Privacy\AnonimizzaSocio;
use App\Settings\VitaSocialeSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Soci che non si vedono: ogni modo di partecipare, il periodo, chi è nuovo, chi è già stato sentito. */
class SociLontaniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        $this->travelTo('2027-03-01 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->staff(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        session(['associazione_id' => $this->associazione->id]);
        $this->associazione->impostazioni(VitaSocialeSettings::class)->aggiorna(['soci_lontani' => true]);
        $this->actingAs($this->admin);
    }

    /** @param  array<string, mixed>  $dati */
    private function staff(string $ruolo, array $dati = []): Utente
    {
        $fabbrica = $ruolo === Utente::RUOLO_ADMIN_ASSOCIAZIONE ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Capo']);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $cognome, array $dati = []): Socio
    {
        return Socio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'nome' => 'Socio', 'cognome' => $cognome, 'stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2020-01-01', 'email' => mb_strtolower($cognome).'@example.com', 'email_opt_out' => false]);
    }

    /** @return array<string, string|null> cognome => ultima data, di chi non si vede da quei mesi */
    private function lontani(int $mesi = 6): array
    {
        return SociLontani::filtra(Socio::query(), $this->associazione->id, $mesi)->select('soci.cognome', 'viste.ultima')->orderBy('soci.cognome')->get()
            ->mapWithKeys(fn (Socio $s): array => [$s->cognome => $s->ultima === null ? null : Carbon::parse($s->ultima)->toDateString()])->all();
    }

    /** @return array<string, mixed> */
    private function base(array $dati = []): array
    {
        return $dati + ['associazione_id' => $this->associazione->id];
    }

    private function evento(string $quando, array $dati = []): Evento
    {
        return Evento::factory()->pubblicato()->create($this->base($dati + ['data_evento' => $quando.' 18:00:00', 'data_fine' => null]));
    }

    private function prenota(Evento $evento, ?Socio $socio, array $dati = []): Prenotazione
    {
        $account = Account::factory()->verificato()->create($this->base(['socio_id' => $socio?->id]));

        return Prenotazione::factory()->create($this->base($dati + ['evento_id' => $evento->id, 'account_id' => $account->id, 'stato' => Prenotazione::STATO_CONFERMATA]));
    }

    public function test_eventi_segnati_dalla_segreteria(): void
    {
        $segna = fn (Socio $s, Evento $e, string $stato = EventoPartecipante::STATO_CONFERMATO) => EventoPartecipante::create($this->base(['evento_id' => $e->id, 'socio_id' => $s->id, 'stato_partecipazione' => $stato]));
        $segna($this->socio('Recente'), $this->evento('2027-01-10'));
        $vecchio = $this->socio('Vecchio');
        $segna($vecchio, $this->evento('2026-05-10'));
        $segna($vecchio, $this->evento('2026-02-10'));
        $segna($this->socio('Rifiuta'), $this->evento('2027-01-10'), EventoPartecipante::STATO_NON_PARTECIPA);
        $segna($this->socio('Annullato'), $this->evento('2027-01-10', ['annullato_at' => '2027-01-09 10:00:00']));
        $segna($this->socio('Futuro'), $this->evento('2027-04-10'));

        $this->assertSame(['Annullato' => null, 'Futuro' => null, 'Rifiuta' => null, 'Vecchio' => '2026-05-10'], $this->lontani());
    }

    public function test_prenotazioni_dal_sito_e_check_in(): void
    {
        $conCheckin = $this->evento('2027-01-10');
        $this->prenota($conCheckin, $this->socio('Entrato'), ['checkin_at' => '2027-01-10 17:55:00']);
        $this->prenota($conCheckin, $this->socio('Assente'));
        $this->prenota($conCheckin, null);
        // Dove nessuno ha fatto il check-in la prenotazione confermata basta
        $senza = $this->evento('2027-01-20');
        $this->prenota($senza, $this->socio('Prenotato'));
        $this->prenota($senza, $this->socio('Disdetto'), ['stato' => Prenotazione::STATO_ANNULLATA]);
        // Il genitore ha prenotato per la figlia: si è vista lei
        $figlia = $this->socio('Figlia');
        $this->prenota($senza, $this->socio('Genitore'), ['socio_tutelato_id' => $figlia->id]);

        $this->assertSame(['Assente', 'Disdetto', 'Genitore'], array_keys($this->lontani()));
    }

    public function test_corsi_vale_l_iscrizione_fino_alla_fine(): void
    {
        $corso = Corso::create($this->base(['nome' => 'Yoga', 'stato' => Corso::STATO_ATTIVO]));
        $finito = Corso::create($this->base(['nome' => 'Teatro', 'stato' => Corso::STATO_ATTIVO, 'data_inizio' => '2025-10-01', 'data_fine' => '2026-06-15']));
        $iscrivi = fn (Socio $s, Corso $c, array $dati = []) => IscrizioneCorso::create($this->base($dati + ['corso_id' => $c->id, 'socio_id' => $s->id, 'stato' => IscrizioneCorso::STATO_ATTIVA, 'data_iscrizione' => '2025-09-10']));
        $iscrivi($this->socio('Yoga'), $corso);
        $iscrivi($this->socio('Teatro'), $finito);
        $iscrivi($this->socio('Ritirata'), $corso, ['stato' => IscrizioneCorso::STATO_RITIRATA]);
        $iscrivi($this->socio('Uscita'), $corso, ['data_fine' => '2026-12-20']);
        $iscrivi($this->socio('Prossima'), $corso, ['data_inizio' => '2027-04-01']);

        $this->assertSame(['Prossima' => null, 'Ritirata' => null, 'Teatro' => '2026-06-15'], $this->lontani());
    }

    public function test_carnet_turni_ingressi_e_spazi(): void
    {
        $scala = function (Socio $s): CarnetMovimento {
            $carnet = Carnet::create($this->base(['socio_id' => $s->id, 'nome' => 'Dieci ingressi', 'ingressi_totali' => 10, 'ingressi_residui' => 9, 'data_acquisto' => '2026-01-01', 'stato' => 'attivo']));

            return CarnetMovimento::create($this->base(['carnet_id' => $carnet->id, 'tipo' => CarnetMovimento::TIPO_SCALO, 'quantita' => -1]));
        };
        $scala($this->socio('Carnet'));
        $stornato = $scala($this->socio('Stornato'));
        CarnetMovimento::create($this->base(['carnet_id' => $stornato->carnet_id, 'tipo' => CarnetMovimento::TIPO_STORNO, 'quantita' => 1, 'storno_di_id' => $stornato->id]));

        $turno = Turno::factory()->create($this->base(['data' => '2027-02-01']));
        TurnoAssegnazione::create($this->base(['turno_id' => $turno->id, 'socio_id' => $this->socio('Turno')->id, 'stato' => TurnoAssegnazione::STATO_CONFERMATO]));
        TurnoAssegnazione::create($this->base(['turno_id' => $turno->id, 'socio_id' => $this->socio('Rinuncia')->id, 'stato' => TurnoAssegnazione::STATO_RINUNCIATO]));

        PresenzaSede::create($this->base(['socio_id' => $this->socio('Sede')->id, 'metodo' => 'tessera', 'entrata_at' => '2027-02-10 17:00:00']));
        PresenzaSede::create($this->base(['nome_ospite' => 'Ospite', 'metodo' => 'ospite', 'entrata_at' => '2027-02-10 17:00:00']));
        MovimentoIngresso::create($this->base(['socio_id' => $this->socio('Bambino')->id, 'tipo' => MovimentoIngresso::ENTRATA, 'registrato_il' => '2027-02-10 08:00:00', 'operatore' => 'Leo']));

        $spazio = Spazio::factory()->create($this->base());
        PrenotazioneSpazio::create($this->base(['spazio_id' => $spazio->id, 'titolo' => 'Prove', 'dal' => '2027-02-01 18:00:00', 'al' => '2027-02-01 20:00:00', 'socio_id' => $this->socio('Sala')->id]));
        PrenotazioneSpazio::create($this->base(['spazio_id' => $spazio->id, 'titolo' => 'Prove', 'dal' => '2027-02-02 18:00:00', 'al' => '2027-02-02 20:00:00', 'socio_id' => $this->socio('Rimandata')->id, 'stato' => PrenotazioneSpazio::STATO_ANNULLATA]));

        $this->assertSame(['Rimandata', 'Rinuncia', 'Stornato'], array_keys($this->lontani()));
    }

    public function test_riunioni_e_convocazioni(): void
    {
        $riunione = Riunione::factory()->create($this->base(['data_ora' => '2027-01-15 18:00:00']));
        $annullata = Riunione::factory()->create($this->base(['data_ora' => '2027-01-16 18:00:00', 'stato' => Riunione::STATO_ANNULLATA]));
        $aRiunione = fn (Riunione $r, string $cognome, string $stato) => RiunionePartecipante::create($this->base(['riunione_id' => $r->id, 'socio_id' => $this->socio($cognome)->id, 'stato' => $stato]));
        $aRiunione($riunione, 'Presente', RiunionePartecipante::STATO_CONFERMATO);
        $aRiunione($riunione, 'Invitato', RiunionePartecipante::STATO_INVITATO);
        $aRiunione($annullata, 'Saltata', RiunionePartecipante::STATO_CONFERMATO);

        $squadra = Squadra::create($this->base(['nome' => 'Under 14']));
        $gara = fn (array $dati = []) => Convocazione::create($this->base($dati + ['squadra_id' => $squadra->id, 'titolo' => 'Contro il Borgo', 'inizio' => '2027-02-20 15:00:00', 'rispondi_entro' => '2027-02-18', 'creata_da' => 'Segreteria']));
        $convoca = fn (Convocazione $g, string $cognome, string $stato) => Convocato::create($this->base(['convocazione_id' => $g->id, 'socio_id' => $this->socio($cognome)->id, 'stato' => $stato]));
        $giocata = $gara();
        $convoca($giocata, 'Atleta', Convocato::PRESENTE);
        $convoca($giocata, 'Infortunato', Convocato::ASSENTE);
        $convoca($gara(['annullata' => true]), 'Rinviata', Convocato::PRESENTE);

        $this->assertSame(['Infortunato', 'Invitato', 'Rinviata', 'Saltata'], array_keys($this->lontani()));
    }

    public function test_periodo_nuovi_soci_e_solo_chi_e_attivo(): void
    {
        $quattro = $this->socio('Quattromesi');
        PresenzaSede::create($this->base(['socio_id' => $quattro->id, 'metodo' => 'tessera', 'entrata_at' => '2026-11-01 17:00:00']));
        $this->socio('Nuovo', ['data_iscrizione' => '2027-01-20']);
        $this->socio('Sospeso', ['stato' => Socio::STATO_SOSPESO]);
        $this->socio('Cestinato')->delete();
        // Un anno preciso fa: il giorno del limite conta come visto
        $limite = $this->socio('Limite');
        PresenzaSede::create($this->base(['socio_id' => $limite->id, 'metodo' => 'tessera', 'entrata_at' => '2026-03-01 08:00:00']));

        $this->assertSame(['Limite' => '2026-03-01', 'Quattromesi' => '2026-11-01'], $this->lontani(3));
        $this->assertSame(['Limite' => '2026-03-01'], $this->lontani(6));
        $this->assertSame([], $this->lontani(12));

        $this->travelTo('2027-10-01 09:00:00');
        $this->assertArrayHasKey('Nuovo', $this->lontani(6));
        $this->assertSame([null, null, 6], [SociLontani::mesi('24'), SociLontani::mesi(['6']), SociLontani::mesi('6')]);
    }

    public function test_pagina_con_la_tessera_da_rinnovare_in_evidenza(): void
    {
        $aPosto = $this->socio('Aposto');
        $scade = $this->socio('Scade');
        Tessera::factory()->create($this->base(['socio_id' => $aPosto->id, 'anno_validita' => 2027, 'data_scadenza' => '2027-12-31']));
        Tessera::factory()->create($this->base(['socio_id' => $scade->id, 'anno_validita' => 2026, 'data_scadenza' => '2027-03-10']));
        PresenzaSede::create($this->base(['socio_id' => $scade->id, 'metodo' => 'tessera', 'entrata_at' => '2026-07-04 17:00:00']));

        $this->get(route('soci-lontani.index'))->assertOk()
            ->assertSeeInOrder(['2 soci', 'Scade Socio', '04/07/2026', 'Da rinnovare', 'Aposto Socio', 'Mai registrata', 'A posto'])
            ->assertSee('a=lontani&amp;id=6', false);
        $this->get(route('soci-lontani.index', ['mesi' => 9]))->assertOk()->assertSee('Aposto')->assertDontSee('Scade Socio');

        // Chi vede i soci ma non le tessere non trova quella colonna
        $soloSoci = $this->staff('operatore');
        $soloSoci->syncRoles([]);
        $soloSoci->syncPermissions(['soci.view']);
        $this->actingAs($soloSoci->fresh())->get(route('soci-lontani.index'))->assertOk()->assertSee('Scade Socio')->assertDontSee('Da rinnovare')->assertDontSee('Segna contattati')->assertDontSee('Scrivi a tutti');
    }

    public function test_segnare_chi_e_gia_stato_sentito(): void
    {
        $uno = $this->socio('Uno');
        $due = $this->socio('Due');
        $this->post(route('soci-lontani.contattati'))->assertSessionHasErrors('soci');
        $this->post(route('soci-lontani.contattati'), ['soci' => [$uno->id], 'mesi' => 6])->assertRedirect(route('soci-lontani.index', ['mesi' => 6]))->assertSessionHas('success', 'Un socio segnato come contattato.');
        $this->assertSame(['2027-03-01', 'Ada Capo'], [$uno->fresh()->contattato_il->toDateString(), $uno->fresh()->contattato_da]);

        $this->get(route('soci-lontani.index'))->assertSee('Due Socio')->assertDontSee('Uno Socio');
        $this->get(route('soci-lontani.index', ['mostra' => 'contattati']))->assertSee('Uno Socio')->assertSee('01/03/2027, Ada Capo')->assertDontSee('Due Socio')->assertDontSee('Scrivi a tutti');

        $this->post(route('soci-lontani.contattati'), ['soci' => [$uno->id], 'togli' => 1])->assertSessionHas('success');
        $this->assertNull($uno->fresh()->contattato_il);

        // Passato il periodo, chi ancora non si vede torna da contattare
        $this->post(route('soci-lontani.contattati'), ['soci' => [$due->id]]);
        $this->travelTo('2027-09-02 09:00:00');
        $this->get(route('soci-lontani.index'))->assertSee('Due Socio');

        // Le date spariscono con la scheda ridotta
        app(AnonimizzaSocio::class)->riduci($due->fresh());
        $this->assertSame([null, null], [$due->fresh()->contattato_il, $due->fresh()->contattato_da]);
    }

    public function test_scrivere_a_tutti_rispetta_il_consenso_e_salta_i_contattati(): void
    {
        $this->socio('Anna');
        $this->socio('Bea', ['email_opt_out' => true]);
        $this->socio('Senza', ['email' => null]);
        $this->socio('Sentita')->forceFill(['contattato_il' => now()])->save();
        PresenzaSede::create($this->base(['socio_id' => $this->socio('Vista')->id, 'metodo' => 'tessera', 'entrata_at' => '2027-02-10 17:00:00']));

        $selettore = app(RecipientSelector::class);
        $this->assertSame(['anna@example.com'], array_column($selettore->destinatari($this->associazione->id, 'lontani', '6'), 'email'));
        $this->assertSame(1, $selettore->count($this->associazione->id, 'lontani', '6'));
        $this->assertSame(0, $selettore->count($this->associazione->id, 'lontani', '7'));

        // Non è un avviso di servizio: la pagina non lo presenta così
        $this->get(route('comunicazioni.index', ['a' => 'lontani', 'id' => '6']))->assertOk()->assertSee('Soci che non si vedono')->assertDontSee('id="avvisoServizio"', false);
        $this->getJson(route('comunicazioni.count', ['recipient_type' => 'lontani', 'recipient_filter_id' => '6']))->assertJsonPath('count', 1);
        $this->post(route('comunicazioni.store'), ['subject' => 'Ci manchi', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'lontani', 'recipient_filter_id' => '5'])->assertSessionHasErrors('recipient_filter_id');
        $this->post(route('comunicazioni.store'), ['subject' => 'Ci manchi', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'lontani', 'recipient_filter_id' => '6'])->assertSessionHasNoErrors();

        $programmata = new ComunicazioneProgrammata($this->base(['recipient_type' => 'lontani', 'recipient_filter_id' => '6']));
        $this->assertSame('Soci che non si vedono da 6 mesi', $programmata->destinazione());
        // Spento l'elenco, un invio già programmato non parte
        $this->associazione->impostazioni(VitaSocialeSettings::class)->aggiorna(['soci_lontani' => false]);
        $this->assertNull($programmata->destinazione());
        $this->getJson(route('comunicazioni.count', ['recipient_type' => 'lontani', 'recipient_filter_id' => '6']))->assertJsonPath('count', 0);
        $this->post(route('comunicazioni.store'), ['subject' => 'Ci manchi', 'corpo_html' => '<p>Ciao</p>', 'recipient_type' => 'lontani', 'recipient_filter_id' => '6'])->assertSessionHasErrors('recipient_filter_id');
    }

    public function test_spento_di_base_e_l_informativa_lo_dice(): void
    {
        $altra = Associazione::factory()->create();
        $this->assertFalse(SociLontani::attivo($altra));
        $this->assertFalse(SociLontani::attivo(null));
        $this->assertStringContainsString('non partecipano da qualche mese', view('privacy.informativa-predefinita', ['associazione' => $this->associazione->fresh()])->render());

        $socio = $this->socio('Lontana');
        $this->put(route('soci-lontani.impostazioni'), ['soci_lontani' => 0])->assertSessionHas('success', 'Elenco spento.');
        $this->assertStringNotContainsString('non partecipano da qualche mese', view('privacy.informativa-predefinita', ['associazione' => $this->associazione->fresh()])->render());
        $this->get(route('soci-lontani.index'))->assertOk()->assertDontSee('Lontana')->assertSee('si aggiorna da sola');
        $this->post(route('soci-lontani.contattati'), ['soci' => [$socio->id]])->assertNotFound();

        $this->associazione->forceFill(['privacy_policy_html' => '<p>Nostra</p>'])->save();
        $this->get(route('soci-lontani.index'))->assertSee('Aggiungi questa frase');
        $this->put(route('soci-lontani.impostazioni'), ['soci_lontani' => 1])->assertSessionHas('success', 'Elenco acceso.');
        $this->get(route('soci-lontani.index'))->assertSee('Lontana Socio');
    }

    public function test_permessi_sedi_e_altre_associazioni(): void
    {
        $nord = Sede::create($this->base(['nome' => 'Nord']));
        $sud = Sede::create($this->base(['nome' => 'Sud']));
        $delNord = $this->socio('Nordico', ['sede_id' => $nord->id]);
        $delSud = $this->socio('Sudista', ['sede_id' => $sud->id]);
        // Una presenza in un'altra sede vale lo stesso
        $viaggia = $this->socio('Viaggia', ['sede_id' => $nord->id]);
        PresenzaSede::create($this->base(['socio_id' => $viaggia->id, 'sede_id' => $sud->id, 'metodo' => 'tessera', 'entrata_at' => '2027-02-10 17:00:00']));
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id, 'cognome' => 'Estraneo', 'stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2020-01-01']);

        $limitato = $this->staff('responsabile_sede');
        $limitato->sedi()->sync([$nord->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $this->actingAs($limitato->fresh())->get(route('soci-lontani.index'))->assertOk()
            ->assertSee('Nordico')->assertDontSee('Sudista')->assertDontSee('Viaggia')->assertDontSee('Estraneo')->assertDontSee('Spegni questo elenco');
        $this->post(route('soci-lontani.contattati'), ['soci' => [$delNord->id, $delSud->id, $estraneo->id]])->assertSessionHas('success', 'Un socio segnato come contattato.');
        $this->assertNull(Socio::query()->withoutGlobalScopes()->find($delSud->id)->contattato_il);
        $this->assertNull(Socio::query()->withoutGlobalScopes()->find($estraneo->id)->contattato_il);
        $this->put(route('soci-lontani.impostazioni'), ['soci_lontani' => 0])->assertForbidden();

        $this->actingAs($this->staff('consigliere'))->get(route('soci-lontani.index'))->assertOk();
        $this->post(route('soci-lontani.contattati'), ['soci' => [$delNord->id]])->assertForbidden();
        $this->actingAs($this->staff('revisore'))->get(route('soci-lontani.index'))->assertForbidden();
    }
}
