<?php

namespace Tests\Feature\EventiVita;

use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Models\Abilitazione;
use App\Models\Account;
use App\Models\Adempimento;
use App\Models\AdempimentoAnno;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\Bando;
use App\Models\CalendarioFeedToken;
use App\Models\Carica;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RegistrazioneProtocollo;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Scadenza;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Issue #38 — feed iCalendar personale /calendario/{token}.ics: socio e
 * staff, token salvato come hash, revoca e rigenerazione, isolamento dei
 * tenant, perimetro di sede e sezioni dello staff legate ai permessi.
 */
class CalendarioPersonaleTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create(['nome' => 'Circolo Aurora', 'attiva' => true]);
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function feed(string $token): TestResponse
    {
        app()->forgetInstance('tenant.pubblico');

        return $this->get('/calendario/'.$token.'.ics');
    }

    /**
     * Righe "logiche" del VCALENDAR (continuazioni riunite).
     *
     * @return list<string>
     */
    private function righe(string $ics): array
    {
        return explode("\r\n", rtrim(str_replace("\r\n ", '', $ics), "\r\n"));
    }

    private function assertIcsValido(string $ics): void
    {
        $this->assertStringEndsWith("\r\n", $ics);
        $this->assertDoesNotMatchRegularExpression("/(?<!\r)\n/", $ics, 'Solo CRLF come fine riga');

        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $riga) {
            $this->assertLessThanOrEqual(75, strlen($riga), 'Riga oltre 75 ottetti: '.$riga);
        }

        $righe = $this->righe($ics);
        $this->assertSame('BEGIN:VCALENDAR', $righe[0]);
        $this->assertSame('END:VCALENDAR', end($righe));
        $this->assertSame(substr_count($ics, "BEGIN:VEVENT\r\n"), substr_count($ics, "END:VEVENT\r\n"));

        $uid = array_values(array_filter($righe, fn ($r) => str_starts_with($r, 'UID:')));
        $this->assertSame(count($uid), count(array_unique($uid)), 'UID duplicati');
        $this->assertCount(substr_count($ics, "BEGIN:VEVENT\r\n"), $uid);
    }

    private function staff(string $ruolo, ?Associazione $associazione = null): Utente
    {
        $this->seed(RolesSeeder::class);
        $utente = Utente::factory()->operatore()->create([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
        ]);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    // ------------------------------------------------------------------
    // Token
    // ------------------------------------------------------------------

    public function test_il_token_e_salvato_solo_come_hash(): void
    {
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertDatabaseMissing('calendario_feed_tokens', ['token_hash' => $token]);
        $this->assertDatabaseHas('calendario_feed_tokens', [
            'token_hash' => hash('sha256', $token),
            'associazione_id' => $this->associazione->id,
            'proprietario_id' => $this->socio->id,
        ]);
    }

    public function test_token_inesistente_revocato_o_rigenerato_da_404(): void
    {
        $this->feed(str_repeat('a', 64))->assertNotFound();
        $this->get('/calendario/non-esadecimale.ics')->assertNotFound();

        $vecchio = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $this->feed($vecchio)->assertOk();

        $nuovo = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $this->feed($vecchio)->assertNotFound();
        $this->feed($nuovo)->assertOk();

        CalendarioFeedToken::revoca($this->socio, $this->associazione->id);
        $this->feed($nuovo)->assertNotFound();
    }

    public function test_feed_di_associazione_sospesa_o_socio_eliminato_da_404(): void
    {
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);

        $this->socio->delete();
        $this->feed($token)->assertNotFound();

        $this->socio->restore();
        $this->feed($token)->assertOk();

        $this->associazione->update(['attiva' => false]);
        $this->feed($token)->assertNotFound();
    }

    public function test_feed_del_socio_senza_accesso_all_area_soci_da_404(): void
    {
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $this->feed($token)->assertOk();

        // Senza eventi del modello: conta il controllo nel feed, non la revoca
        foreach ([Socio::STATO_RADIATO, Socio::STATO_DECEDUTO, Socio::STATO_TRASFERITO, Socio::STATO_IN_ATTESA] as $stato) {
            Socio::query()->withoutGlobalScopes()->whereKey($this->socio->id)->update(['stato' => $stato]);
            $this->feed($token)->assertNotFound();
        }

        Socio::query()->withoutGlobalScopes()->whereKey($this->socio->id)->update(['stato' => Socio::STATO_ATTIVO, 'password_hash' => null]);
        $this->feed($token)->assertNotFound();

        Socio::query()->withoutGlobalScopes()->whereKey($this->socio->id)->update(['password_hash' => bcrypt('password')]);
        $this->feed($token)->assertOk();
    }

    public function test_feed_registra_l_ultimo_uso(): void
    {
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);

        $this->feed($token)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8');

        $this->assertNotNull(CalendarioFeedToken::allTenants()->first()->last_used_at);
    }

    // ------------------------------------------------------------------
    // Socio
    // ------------------------------------------------------------------

    public function test_feed_del_socio_contiene_i_suoi_impegni_e_rispetta_rfc_5545(): void
    {
        $partecipa = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato_pubblicazione' => Evento::STATO_PUBBLICATO,
            'titolo' => 'Cena sociale con un titolo molto lungo che supera sicuramente i settantacinque ottetti, àèìòù',
            'data_evento' => now()->addWeek()->setTime(20, 0),
        ]);
        $nonPartecipa = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato_pubblicazione' => Evento::STATO_PUBBLICATO,
            'titolo' => 'Gita rifiutata',
            'data_evento' => now()->addWeeks(2),
        ]);
        foreach ([[$partecipa, EventoPartecipante::STATO_CONFERMATO], [$nonPartecipa, EventoPartecipante::STATO_NON_PARTECIPA]] as [$evento, $stato]) {
            EventoPartecipante::create([
                'associazione_id' => $this->associazione->id,
                'evento_id' => $evento->id,
                'socio_id' => $this->socio->id,
                'stato_partecipazione' => $stato,
            ]);
        }

        // Prenotazione attiva da un account collegato al socio
        $prenotato = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato_pubblicazione' => Evento::STATO_PUBBLICATO,
            'titolo' => 'Concerto prenotato',
            'data_evento' => now()->addDays(10),
        ]);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id]);
        Prenotazione::factory()->create([
            'associazione_id' => $this->associazione->id,
            'evento_id' => $prenotato->id,
            'account_id' => $account->id,
            'stato' => Prenotazione::STATO_CONFERMATA,
        ]);

        // Turni: proposto e confermato sì, rinunciato no
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Turno bar']);
        TurnoAssegnazione::factory()->confermata()->create(['turno_id' => $turno->id, 'socio_id' => $this->socio->id]);
        $turnoRinunciato = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Turno cassa']);
        TurnoAssegnazione::factory()->rinunciata()->create(['turno_id' => $turnoRinunciato->id, 'socio_id' => $this->socio->id]);

        // Riunioni: convocato a una pianificata e a una annullata
        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea di primavera']);
        $annullata = Riunione::factory()->annullata()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Riunione saltata']);
        foreach ([$riunione, $annullata] as $r) {
            RiunionePartecipante::factory()->create(['riunione_id' => $r->id, 'socio_id' => $this->socio->id]);
        }

        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();

        $this->assertIcsValido($ics);
        $testo = implode("\n", $this->righe($ics));
        $this->assertStringContainsString('Cena sociale', $testo);
        $this->assertStringContainsString('Concerto prenotato', $testo);
        $this->assertStringContainsString('Turno: Turno bar', $testo);
        $this->assertStringContainsString('Assemblea di primavera', $testo);
        $this->assertStringNotContainsString('Gita rifiutata', $testo);
        $this->assertStringNotContainsString('Turno cassa', $testo);
        $this->assertStringNotContainsString('Riunione saltata', $testo);
        $this->assertSame(4, substr_count($ics, "BEGIN:VEVENT\r\n"));
    }

    public function test_feed_del_socio_non_mostra_dati_di_altri_tenant(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id]);
        $riunioneAltrui = Riunione::factory()->create(['associazione_id' => $altra->id, 'titolo' => 'Riunione altrui segreta']);
        RiunionePartecipante::factory()->create(['riunione_id' => $riunioneAltrui->id, 'socio_id' => $estraneo->id]);

        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);

        $this->feed($token)->assertOk()->assertDontSee('Riunione altrui segreta');

        // Un token non può puntare a un socio di un altro tenant
        $tokenIncrociato = CalendarioFeedToken::genera($estraneo, $this->associazione->id);
        $this->feed($tokenIncrociato)->assertNotFound();
    }

    public function test_il_socio_genera_rigenera_e_disattiva_l_indirizzo_dal_profilo(): void
    {
        $this->actingAs($this->socio, 'socio')
            ->get(route('area-soci.profilo'))
            ->assertOk()
            ->assertSee('Calendario personale')
            ->assertSee('Genera indirizzo');

        $risposta = $this->actingAs($this->socio, 'socio')->post(route('area-soci.calendario.genera'));
        $risposta->assertRedirect(route('area-soci.profilo'));
        $token = session('calendario_token');
        $this->assertIsString($token);

        $url = route('calendario-personale.feed', ['token' => $token]);
        $this->actingAs($this->socio, 'socio')
            ->withSession(['calendario_token' => $token])
            ->get(route('area-soci.profilo'))
            ->assertSee($url)
            ->assertSee(preg_replace('#^https?://#', 'webcal://', $url));

        // Ricaricando la pagina l'URL non si vede più
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.profilo'))
            ->assertDontSee($url)
            ->assertSee('Rigenera indirizzo');

        $this->actingAs($this->socio, 'socio')->delete(route('area-soci.calendario.revoca'))
            ->assertRedirect(route('area-soci.profilo'));
        $this->feed($token)->assertNotFound();
    }

    // ------------------------------------------------------------------
    // Staff
    // ------------------------------------------------------------------

    public function test_feed_staff_con_tutte_le_sezioni_senza_importi_ne_nomi(): void
    {
        $admin = $this->staff('admin_associazione');
        $socioNominato = Socio::factory()->create([
            'associazione_id' => $this->associazione->id, 'nome' => 'Zenobia', 'cognome' => 'Quartararo',
        ]);
        $scadenzaQuote = OraItaliana::giorno()->addDays(20)->toDateString();
        Quota::factory()->count(2)->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socioNominato->id,
            'importo' => 987.65, 'data_scadenza' => $scadenzaQuote,
        ]);
        Quota::factory()->pagata()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socioNominato->id, 'data_scadenza' => OraItaliana::giorno()->addDays(30)->toDateString()]);

        Scadenza::create([
            'associazione_id' => $this->associazione->id, 'titolo' => 'Rinnovo polizza',
            'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString(), 'stato' => Scadenza::STATO_ATTIVA,
            'tipo_scadenza' => 'Altro', 'priorita' => 'Media',
        ]);
        Scadenza::create([
            'associazione_id' => $this->associazione->id, 'titolo' => 'Scadenza chiusa',
            'data_scadenza' => OraItaliana::giorno()->addDays(6)->toDateString(), 'stato' => Scadenza::STATO_COMPLETATA,
            'tipo_scadenza' => 'Altro', 'priorita' => 'Media',
        ]);

        $adempimento = Adempimento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bilancio annuale', 'mese_scadenza' => 12, 'attivo' => true]);
        AdempimentoAnno::factory()->create([
            'associazione_id' => $this->associazione->id, 'adempimento_id' => $adempimento->id,
            'anno' => OraItaliana::oggi()->year, 'completato_at' => now(),
        ]);

        Carica::factory()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socioNominato->id,
            'ruolo' => 'Tesoriere', 'inizio' => OraItaliana::giorno()->subYear()->toDateString(), 'fine' => OraItaliana::giorno()->addMonths(2)->toDateString(),
        ]);
        Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Direttivo di dicembre']);

        $token = CalendarioFeedToken::genera($admin, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();
        $this->assertIcsValido($ics);
        $righe = $this->righe($ics);
        $testo = implode("\n", $righe);

        $this->assertStringContainsString('SUMMARY:2 quote da incassare in scadenza', $testo);
        $this->assertStringContainsString('DTSTART;VALUE=DATE:'.str_replace('-', '', $scadenzaQuote), $testo);
        $this->assertStringContainsString('Scadenza: Rinnovo polizza', $testo);
        $this->assertStringNotContainsString('Scadenza chiusa', $testo);
        $this->assertStringContainsString('Fine mandato: Tesoriere', $testo);
        $this->assertStringContainsString('Direttivo di dicembre', $testo);

        // Adempimento completato quest'anno: compare solo per l'anno prossimo
        $this->assertSame(1, substr_count($testo, 'Adempimento: Bilancio annuale'));
        $this->assertStringContainsString('UID:adempimento-'.$adempimento->id.'-'.(OraItaliana::oggi()->year + 1), $testo);

        // Nessun importo né nome nelle SUMMARY
        foreach (array_filter($righe, fn ($r) => str_starts_with($r, 'SUMMARY:')) as $summary) {
            $this->assertStringNotContainsString('987', $summary);
            $this->assertStringNotContainsString('€', $summary);
            $this->assertStringNotContainsString('Zenobia', $summary);
            $this->assertStringNotContainsString('Quartararo', $summary);
        }
        $this->assertStringNotContainsString('Quartararo', $ics);
    }

    /** @param  array<string, mixed>  $dati */
    private function protocolla(Associazione $associazione, string $scadenza, array $dati = []): RegistrazioneProtocollo
    {
        return RegistrazioneProtocollo::registra($associazione->id, $dati + ['verso' => 'entrata', 'mezzo' => 'pec', 'data' => OraItaliana::oggi()->toDateString(), 'corrispondente' => 'Quartararo Zenobia', 'oggetto' => 'Richiesta riservata', 'scadenza_il' => $scadenza]);
    }

    public function test_feed_staff_conta_le_scadenze_dei_moduli_senza_dettagli(): void
    {
        $admin = $this->staff('admin_associazione');
        [$giorno, $altro] = [OraItaliana::giorno()->addDays(9)->toDateString(), OraItaliana::giorno()->addDays(10)->toDateString()];
        $this->protocolla($this->associazione, $giorno);
        $this->protocolla($this->associazione, $giorno);
        $this->protocolla($this->associazione, $altro);
        // Fuori dal periodo: oltre un anno
        $this->protocolla($this->associazione, OraItaliana::giorno()->addDays(400)->toDateString());
        Bando::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bando nominato', 'ente' => 'Ente riservato', 'stato' => 'vinto', 'importo_assegnato' => 4321, 'rendiconto_entro' => $giorno]);

        $token = CalendarioFeedToken::genera($admin, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();
        $this->assertIcsValido($ics);
        $testo = implode("\n", $this->righe($ics));

        $this->assertStringContainsString('SUMMARY:Protocollo: 2 scadenze', $testo);
        $this->assertStringContainsString('SUMMARY:Protocollo: 1 scadenza'."\n", $testo."\n");
        $this->assertStringContainsString('SUMMARY:Bando: 1 scadenza', $testo);
        $this->assertSame(2, substr_count($testo, 'SUMMARY:Protocollo:'));
        $this->assertStringContainsString('UID:fonte-protocollo-'.$this->associazione->id.'-'.str_replace('-', '', $giorno).'@', $testo);
        foreach (['Quartararo', 'riservat', 'nominato', '4321', '0001/'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $testo);
        }

        // Il collegamento apre lo scadenzario su quel modulo e quel giorno, dove i dettagli ci sono
        $url = route('scadenzario.index', ['tipo' => 'protocollo', 'dal' => $giorno, 'al' => $giorno]);
        $this->assertStringContainsString($url, $testo);
        $this->actingAs($admin)->get($url)->assertOk()->assertSee('0001/'.OraItaliana::oggi()->year)->assertSee('0002/'.OraItaliana::oggi()->year)->assertDontSee('0003/'.OraItaliana::oggi()->year);

        // L'identificativo non cambia quando cambia il numero: il calendario aggiorna la voce invece di doppiarla
        RegistrazioneProtocollo::query()->withoutGlobalScopes()->whereDate('scadenza_il', $giorno)->first()->update(['evasa_il' => OraItaliana::oggi()->toDateString()]);
        $dopo = implode("\n", $this->righe($this->feed($token)->getContent()));
        $this->assertStringNotContainsString('Protocollo: 2 scadenze', $dopo);
        $this->assertStringContainsString('UID:fonte-protocollo-'.$this->associazione->id.'-'.str_replace('-', '', $giorno).'@', $dopo);
    }

    public function test_feed_staff_le_scadenze_dei_moduli_seguono_permessi_e_associazione(): void
    {
        $altra = Associazione::factory()->create(['attiva' => true]);
        $giorno = OraItaliana::giorno()->addDays(9)->toDateString();
        $this->protocolla($this->associazione, $giorno);
        $this->protocolla($altra, $giorno);
        $this->protocolla($altra, $giorno);

        // Senza il permesso del protocollo la voce non c'è
        $volontario = $this->staff('volontario');
        $this->assertStringNotContainsString('Protocollo:', $this->feed(CalendarioFeedToken::genera($volontario, $this->associazione->id))->assertOk()->getContent());

        // Un super admin ha un indirizzo per associazione: ognuno conta solo le sue
        $superAdmin = Utente::factory()->superAdmin()->create();
        $superAdmin->syncRoles(['super_admin']);
        $token = CalendarioFeedToken::genera($superAdmin, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();
        $this->assertStringContainsString('SUMMARY:Protocollo: 1 scadenza', $ics);
        $this->assertStringNotContainsString('Protocollo: 2 scadenze', $ics);

        // Anche se nello stesso browser è aperta l'altra associazione, che resta aperta
        $this->actingAs($superAdmin)->withSession(['associazione_id' => $altra->id]);
        $this->assertStringContainsString('SUMMARY:Protocollo: 1 scadenza', $this->feed($token)->assertOk()->getContent());
        $this->assertSame($altra->id, session('associazione_id'));
    }

    public function test_feed_staff_limitato_a_una_sede_conta_solo_le_scadenze_della_sede(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $responsabile = $this->staff('responsabile_sede');
        $responsabile->assegnaSedi([$padova->id]);
        $tipo = TipoAbilitazione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Primo soccorso', 'riservata' => false]);
        foreach ([$padova, $vicenza] as $sede) {
            $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'stato' => Socio::STATO_ATTIVO]);
            Abilitazione::query()->create(['associazione_id' => $this->associazione->id, 'tipo_id' => $tipo->id, 'socio_id' => $socio->id, 'registrata_da' => 'Segreteria', 'conseguita_il' => OraItaliana::giorno()->subYear()->toDateString(), 'scade_il' => OraItaliana::giorno()->addDays(12)->toDateString()]);
        }

        $dellaSede = $this->feed(CalendarioFeedToken::genera($responsabile, $this->associazione->id))->assertOk()->getContent();
        $this->assertStringContainsString('SUMMARY:Abilitazione: 1 scadenza', $dellaSede);
        $tutte = $this->feed(CalendarioFeedToken::genera($this->staff('admin_associazione'), $this->associazione->id))->assertOk()->getContent();
        $this->assertStringContainsString('SUMMARY:Abilitazione: 2 scadenze', $tutte);
    }

    public function test_feed_staff_con_gli_appuntamenti_senza_nome_e_motivo(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $altraSede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $this->socio->update(['sede_id' => $sede->id, 'cognome' => 'Quartararo']);
        $lontano = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $altraSede->id]);
        $giorno = OraItaliana::giorno()->addDays(3)->toDateString();
        $prendi = fn (Socio $socio, string $ora, array $dati = []) => Appuntamento::query()->create($dati + ['associazione_id' => $this->associazione->id, 'sede_id' => $socio->sede_id, 'socio_id' => $socio->id, 'inizio' => "{$giorno} {$ora}:00", 'fine' => "{$giorno} {$ora}:30", 'motivo' => 'Motivo riservato']);
        $primo = $prendi($this->socio, '09');
        $prendi($this->socio, '10', ['disdetto_il' => now()]);
        $prendi($lontano, '11');
        $altra = Associazione::factory()->create();
        $prendi(Socio::factory()->create(['associazione_id' => $altra->id]), '12', ['associazione_id' => $altra->id, 'sede_id' => null]);

        $ics = $this->feed(CalendarioFeedToken::genera($this->staff('segretario'), $this->associazione->id))->assertOk()->getContent();
        $this->assertIcsValido($ics);
        $testo = implode("\n", $this->righe($ics));
        $this->assertSame(3, substr_count($testo, 'Appuntamento con un socio'));
        $this->assertSame(1, substr_count($testo, 'SUMMARY:Annullato: Appuntamento con un socio'));
        $this->assertStringContainsString('STATUS:CANCELLED', $testo);
        $this->assertStringContainsString('LOCATION:Padova', $testo);
        $this->assertStringContainsString('UID:appuntamento-staff-'.$primo->id.'@', $testo);
        $this->assertStringContainsString(route('appuntamenti.index', ['dal' => $giorno]), $testo);
        $this->assertStringNotContainsString('Quartararo', $testo);
        $this->assertStringNotContainsString('Motivo riservato', $testo);

        // Una sola sede: solo gli appuntamenti dei suoi soci
        $limitato = $this->staff('segretario');
        $limitato->assegnaSedi([$altraSede->id]);
        $this->assertSame(1, substr_count($this->feed(CalendarioFeedToken::genera($limitato, $this->associazione->id))->assertOk()->getContent(), 'Appuntamento con un socio'));

        $senza = $this->staff('segretario');
        $senza->syncRoles([]);
        $this->assertStringNotContainsString('Appuntamento con un socio', $this->feed(CalendarioFeedToken::genera($senza, $this->associazione->id))->assertOk()->getContent());
    }

    public function test_senza_permesso_sulle_quote_la_sezione_non_compare(): void
    {
        $volontario = $this->staff('volontario');
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'data_scadenza' => OraItaliana::giorno()->addDays(3)->toDateString()]);
        Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Direttivo riservato']);

        $token = CalendarioFeedToken::genera($volontario, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();

        $this->assertIcsValido($ics);
        $this->assertStringNotContainsString('quote da incassare', $ics);
        $this->assertStringNotContainsString('quota da incassare', $ics);
        $this->assertStringNotContainsString('Direttivo riservato', $ics);
    }

    public function test_staff_limitato_a_una_sede_vede_solo_le_quote_della_sede(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $responsabile = $this->staff('responsabile_sede');
        $responsabile->assegnaSedi([$padova->id]);
        $this->assertTrue((bool) $responsabile->fresh()->limitato_sedi);

        $socioPadova = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $padova->id]);
        $socioVicenza = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $vicenza->id]);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socioPadova->id, 'data_scadenza' => OraItaliana::giorno()->addDays(4)->toDateString()]);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socioVicenza->id, 'data_scadenza' => OraItaliana::giorno()->addDays(4)->toDateString()]);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socioVicenza->id, 'data_scadenza' => OraItaliana::giorno()->addDays(8)->toDateString()]);

        // Un admin loggato nello stesso browser non cambia il perimetro del feed
        $admin = $this->staff('admin_associazione');
        $this->actingAs($admin);

        $token = CalendarioFeedToken::genera($responsabile, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();

        $this->assertStringContainsString('SUMMARY:1 quota da incassare in scadenza', $ics);
        $this->assertSame(1, substr_count($ics, 'da incassare in scadenza'));
    }

    public function test_feed_staff_isolato_per_tenant(): void
    {
        $admin = $this->staff('admin_associazione');
        $altra = Associazione::factory()->create();
        Riunione::factory()->create(['associazione_id' => $altra->id, 'titolo' => 'Direttivo altrui']);
        Quota::factory()->create(['associazione_id' => $altra->id, 'data_scadenza' => OraItaliana::giorno()->addDays(2)->toDateString()]);

        $token = CalendarioFeedToken::genera($admin, $this->associazione->id);
        $ics = $this->feed($token)->assertOk()->getContent();

        $this->assertStringNotContainsString('Direttivo altrui', $ics);
        $this->assertStringNotContainsString('da incassare', $ics);

        // Un utente spostato in un'altra associazione perde il feed
        $admin->update(['associazione_id' => $altra->id]);
        $this->feed($token)->assertNotFound();
    }

    public function test_feed_staff_di_utente_disattivato_da_404(): void
    {
        $admin = $this->staff('admin_associazione');
        $token = CalendarioFeedToken::genera($admin, $this->associazione->id);

        $admin->update(['attivo' => false]);

        $this->feed($token)->assertNotFound();
    }

    public function test_pagina_admin_genera_e_revoca_l_indirizzo(): void
    {
        $admin = $this->staff('admin_associazione');

        $this->actingAs($admin)->get(route('calendario-eventi.index'))
            ->assertOk()
            ->assertSee(route('calendario-personale.show'));

        $this->actingAs($admin)->get(route('calendario-personale.show'))
            ->assertOk()
            ->assertSee('Genera indirizzo');

        $this->actingAs($admin)->post(route('calendario-personale.genera'))
            ->assertRedirect(route('calendario-personale.show'));
        $token = session('calendario_token');
        $this->assertIsString($token);

        $this->actingAs($admin)->withSession(['calendario_token' => $token])
            ->get(route('calendario-personale.show'))
            ->assertSee(route('calendario-personale.feed', ['token' => $token]));

        $this->feed($token)->assertOk();

        $this->actingAs($admin)->delete(route('calendario-personale.revoca'))
            ->assertRedirect(route('calendario-personale.show'));
        $this->feed($token)->assertNotFound();
    }

    public function test_pagina_admin_richiede_login(): void
    {
        $this->get(route('calendario-personale.show'))->assertRedirect('/login');
        $this->post(route('calendario-personale.genera'))->assertRedirect('/login');
    }

    // ------------------------------------------------------------------
    // Revoca automatica
    // ------------------------------------------------------------------

    private function attivo(Utente|Socio $proprietario): bool
    {
        return CalendarioFeedToken::allTenants()->di($proprietario)->attivi()->exists();
    }

    public function test_sospensione_cessazione_o_perdita_dell_accesso_revocano_il_token_del_socio(): void
    {
        foreach ([Socio::STATO_SOSPESO, Socio::STATO_RADIATO, Socio::STATO_IN_ATTESA] as $stato) {
            $this->socio->forceFill(['stato' => Socio::STATO_ATTIVO])->save();
            $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);

            $this->socio->forceFill(['stato' => $stato])->save();

            $this->assertFalse($this->attivo($this->socio), 'Token ancora attivo dopo il passaggio a '.$stato);
            $this->feed($token)->assertNotFound();
        }

        // Un passaggio tra stati con accesso, o un'altra modifica, non revoca
        $this->socio->forceFill(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO])->save();
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $this->socio->forceFill(['stato' => Socio::STATO_ATTIVO, 'telefono' => '3330000000'])->save();
        $this->feed($token)->assertOk();

        // Password azzerata (accesso revocato) o cambiata
        $this->socio->forceFill(['password_hash' => null])->save();
        $this->assertFalse($this->attivo($this->socio));

        $this->socio->forceFill(['password_hash' => 'Nuova-Password-Sicura-2026!'])->save();
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $this->socio->forceFill(['password_hash' => 'Altra-Password-Sicura-2026!'])->save();
        $this->feed($token)->assertNotFound();
    }

    public function test_recupero_e_cambio_password_o_disattivazione_revocano_il_token_dello_staff(): void
    {
        $admin = $this->staff('admin_associazione');
        $password = 'Nuova-Password-Sicura-2026!';

        $token = CalendarioFeedToken::genera($admin, $this->associazione->id);
        app(ResetUserPassword::class)->reset($admin, ['password' => $password, 'password_confirmation' => $password]);
        $this->feed($token)->assertNotFound();

        $token = CalendarioFeedToken::genera($admin->fresh(), $this->associazione->id);
        $this->actingAs($admin);
        app(UpdateUserPassword::class)->update($admin->fresh(), [
            'current_password' => $password,
            'password' => 'Altra-Password-Sicura-2026!',
            'password_confirmation' => 'Altra-Password-Sicura-2026!',
        ]);
        // Il programma di calendario non ha la sessione del browser
        auth('web')->forgetUser();
        $this->flushSession();
        $this->feed($token)->assertNotFound();

        $token = CalendarioFeedToken::genera($admin->fresh(), $this->associazione->id);
        $admin->fresh()->forceFill(['last_login' => now()])->save();
        $this->feed($token)->assertOk();

        $admin->fresh()->forceFill(['attivo' => false])->save();
        $this->assertFalse($this->attivo($admin));
    }
}
