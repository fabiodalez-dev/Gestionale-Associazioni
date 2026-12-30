<?php

namespace Tests\Feature\VolontariTurni;

use App\Jobs\InviaNotificaPush;
use App\Models\Abilitazione;
use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\IscrizionePush;
use App\Models\Mansione;
use App\Models\ScambioTurno;
use App\Models\Sede;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Notifications\VolontariTurni\RinunciaTurnoNotification;
use App\Notifications\VolontariTurni\ScambioTurnoNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Privacy\DatiPersonali;
use App\Services\VolontariTurni\CandidaturaService;
use App\Services\VolontariTurni\RegistroOreService;
use App\Services\VolontariTurni\SostituzioniTurno;
use App\Settings\VolontariatoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** «Cerco un sostituto» e scambi di turno: chi può, chi viene avvisato, chi arriva primo. */
class ScambioTurnoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Mansione $mansione;

    private Socio $ada;

    private Socio $bruno;

    private Turno $turno;

    private TurnoAssegnazione $assegnazione;

    protected function setUp(): void
    {
        parent::setUp();
        // Sabato: in Italia sono le 10
        Carbon::setTestNow('2027-03-20 09:00:00');
        Notification::fake();
        $this->configuraTenant();
        $this->regola(true);
        SmtpSetting::create(['associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.test', 'smtp_port' => 587, 'smtp_user' => 'prova', 'smtp_pass_encrypted' => 'segretissima', 'from_email' => 'info@example.com', 'from_name' => 'Prova']);
        $this->mansione = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Accoglienza']);
        $this->ada = $this->volontario(['nome' => 'Ada', 'cognome' => 'Neri']);
        $this->bruno = $this->volontario(['nome' => 'Bruno', 'cognome' => 'Verdi']);
        // Lunedì mattina
        $this->turno = $this->turno('2027-03-22');
        $this->assegnazione = $this->assegna($this->turno, $this->ada);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function regola(bool $sostituti, bool $approva = false): void
    {
        $this->associazione->fresh()->impostazioni(VolontariatoSettings::class)->aggiorna(['sostituti' => $sostituti, 'approva_sostituti' => $approva]);
    }

    /** @param  array<string, mixed>  $dati */
    private function volontario(array $dati = [], bool $conMansione = true): Socio
    {
        $socio = $this->creaSocio($dati + ['stato' => Socio::STATO_ATTIVO, 'volontario_attivo' => true, 'disponibilita' => ['lun' => ['mattina']], 'password_hash' => 'segreta-lunga', 'data_nascita' => '1980-01-01']);
        if ($conMansione) {
            $socio->mansioni()->attach($this->mansione->id);
        }

        return $socio;
    }

    /** @param  array<string, mixed>  $dati */
    private function turno(string $giorno, array $dati = []): Turno
    {
        return Turno::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Turno del '.$giorno, 'data' => $giorno, 'mansione_id' => $this->mansione->id, 'posti' => 1]);
    }

    private function assegna(Turno $turno, Socio $socio, string $stato = TurnoAssegnazione::STATO_CONFERMATO): TurnoAssegnazione
    {
        return TurnoAssegnazione::factory()->create(['turno_id' => $turno->id, 'socio_id' => $socio->id, 'stato' => $stato]);
    }

    private function entra(Socio|Utente $chi): void
    {
        $this->app['auth']->forgetGuards();
        $chi instanceof Socio ? $this->actingAs($chi, 'socio') : $this->actingAs($chi)->withSession(['associazione_id' => $chi->associazione_id]);
    }

    private function cerca(?Socio $chi = null, ?TurnoAssegnazione $assegnazione = null): TestResponse
    {
        $this->entra($chi ?? $this->ada);

        return $this->post('/area-soci/volontariato/assegnazioni/'.($assegnazione ?? $this->assegnazione)->id.'/sostituto');
    }

    private function aperta(): ScambioTurno
    {
        $this->cerca()->assertSessionHasNoErrors();

        return ScambioTurno::where('aperto', true)->sole();
    }

    /** @param  array<string, mixed>  $dati */
    private function fa(Socio $chi, ScambioTurno $scambio, string $azione, array $dati = []): TestResponse
    {
        $this->entra($chi);

        return $this->post("/area-soci/volontariato/scambi/{$scambio->id}/{$azione}", $dati);
    }

    private function decide(ScambioTurno $scambio, string $approva, ?Turno $turno = null): TestResponse
    {
        return $this->post('/turni/'.($turno ?? $this->turno)->id."/scambi/{$scambio->id}", ['approva' => $approva, 'sostituto' => ScambioTurno::withoutGlobalScopes()->findOrFail($scambio->id)->sostituto_id]);
    }

    private function abilitazione(): TipoAbilitazione
    {
        $tipo = TipoAbilitazione::create(['associazione_id' => $this->associazione->id, 'nome' => 'Primo soccorso', 'durata_mesi' => 24, 'riservata' => false]);
        $this->mansione->requisiti()->attach($tipo->id);

        return $tipo;
    }

    private function abilita(Socio $socio, TipoAbilitazione $tipo, string $scade): void
    {
        Abilitazione::create(['associazione_id' => $this->associazione->id, 'tipo_id' => $tipo->id, 'socio_id' => $socio->id, 'conseguita_il' => '2025-01-01', 'scade_il' => $scade, 'registrata_da' => 'Prova']);
    }

    /** @return list<string> chi copre il turno */
    private function coprono(Turno $turno): array
    {
        // Senza filtri: vale anche quando è entrato qualcuno di un'altra associazione
        return $turno->assegnazioni()->withoutGlobalScopes()->confermate()->pluck('socio_id')->all();
    }

    /** @return list<string> */
    private function avvisati(): array
    {
        return EmailQueue::orderBy('to_email')->pluck('socio_id')->all();
    }

    public function test_spento_finche_l_associazione_non_lo_accende(): void
    {
        $this->regola(false);
        $this->cerca()->assertNotFound();
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Cerco un sostituto');

        $this->entra($this->admin);
        $this->get('/configurazioni?section=volontariato')->assertOk()->assertSee('I volontari possono cercare un sostituto');
        $this->post('/configurazioni/volontariato', ['sostituti' => '1', 'approva_sostituti' => '0'])->assertSessionHasNoErrors();
        $this->entra($this->ada);
        $this->get('/area-soci/volontariato')->assertOk()->assertSee('Cerco un sostituto');

        $this->entra(Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => Utente::RUOLO_OPERATORE]));
        $this->post('/configurazioni/volontariato', ['sostituti' => '0'])->assertForbidden();
    }

    public function test_il_sostituto_prende_il_turno_e_le_ore(): void
    {
        $scambio = $this->aperta();
        // Finché nessuno accetta il turno è di chi lo aveva
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
        $this->get('/area-soci/volontariato')->assertOk()->assertSee('Stai cercando un sostituto');

        $this->entra($this->bruno);
        $this->get('/area-soci/volontariato')->assertOk()->assertSee('lo lascia Ada Neri')->assertDontSee($this->ada->email)->assertDontSee((string) $this->ada->telefono);
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHas('success', 'Il turno è tuo. Grazie!');

        $this->assertSame([$this->bruno->id], $this->coprono($this->turno));
        $this->assertSame(TurnoAssegnazione::STATO_RINUNCIATO, $this->assegnazione->refresh()->stato);
        $this->assertSame([ScambioTurno::FATTO, null], [$scambio->refresh()->stato, $scambio->aperto]);
        foreach ([$this->ada, $this->bruno, $this->admin] as $persona) {
            Notification::assertSentToTimes($persona, ScambioTurnoNotification::class, 1);
        }

        // Le presenze, e quindi le ore, sono di chi ha fatto il turno
        $registro = app(RegistroOreService::class);
        $nuova = TurnoAssegnazione::where('socio_id', $this->bruno->id)->sole();
        $registro->registraPresenze($this->turno, [$this->assegnazione->id => 3.0, $nuova->id => 3.0]);
        $this->assertSame([0.0, 3.0], [$registro->totaleOreSocio($this->ada), $registro->totaleOreSocio($this->bruno)]);

        // Dalla pagina rimasta aperta chi l'ha lasciato non rinuncia una seconda volta
        $this->entra($this->ada);
        $this->post("/area-soci/volontariato/assegnazioni/{$this->assegnazione->id}/rinuncia")->assertSessionHas('error', 'Questo turno non è più tuo.');
    }

    public function test_se_due_accettano_insieme_passa_solo_il_primo(): void
    {
        $carla = $this->volontario();
        $scambio = $this->aperta();
        // Tutti e due hanno letto la richiesta quando era ancora aperta
        [$perBruno, $perCarla] = [ScambioTurno::findOrFail($scambio->id), ScambioTurno::findOrFail($scambio->id)];
        $servizio = app(SostituzioniTurno::class);

        $this->assertTrue($servizio->accetta($perBruno, $this->bruno));
        try {
            $servizio->accetta($perCarla, $carla);
            $this->fail('Il secondo non deve passare.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Troppo tardi', $e->getMessage());
        }
        $this->assertSame([$this->bruno->id], $this->coprono($this->turno));
        $this->assertSame(0, TurnoAssegnazione::where('socio_id', $carla->id)->count());
    }

    public function test_avvisa_solo_chi_e_adatto_e_riceve(): void
    {
        $this->volontario(['nome' => 'Senzamansione'], conMansione: false);
        $this->volontario(['disponibilita' => ['mar' => ['mattina']]]);
        $this->volontario(['volontario_attivo' => false]);
        $this->volontario(['stato' => Socio::STATO_RADIATO]);
        $this->volontario(['email_opt_out' => true]);
        $occupato = $this->volontario();
        $this->assegna($this->turno('2027-03-22', ['ora_inizio' => '11:00', 'ora_fine' => '13:00']), $occupato);
        $minore = $this->volontario(['email' => null, 'data_nascita' => '2011-01-01', 'tutore_nome' => 'Ivo Blu', 'tutore_email' => 'ivo@example.com']);
        $altra = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $altra->id, 'volontario_attivo' => true, 'disponibilita' => ['lun' => ['mattina']]]);

        $this->cerca()->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'Abbiamo avvisato 2 volontari.'));
        $this->assertEqualsCanonicalizing([$this->bruno->id, $minore->id], $this->avvisati());
        $this->assertSame('ivo@example.com', EmailQueue::where('socio_id', $minore->id)->sole()->to_email);
        $email = EmailQueue::where('socio_id', $this->bruno->id)->sole();
        $this->assertStringContainsString('Ada Neri', $email->body_html);
        $this->assertStringNotContainsString((string) $this->ada->email, $email->body_html);

        // Chiudere e riaprire non manda altri avvisi
        $this->fa($this->ada, ScambioTurno::sole(), 'annulla')->assertSessionHasNoErrors();
        $this->cerca()->assertSessionHasNoErrors();
        $this->assertCount(2, $this->avvisati());
        $this->cerca()->assertSessionHasErrors('scambio');
        $this->assertSame(1, ScambioTurno::where('aperto', true)->count());
    }

    public function test_chi_non_riceve_email_ma_ha_il_telefono(): void
    {
        Queue::fake();
        $this->bruno->update(['email_opt_out' => true]);
        IscrizionePush::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->bruno->id, 'impronta' => str_repeat('a', 64), 'endpoint' => 'https://fcm.googleapis.com/x', 'p256dh' => 'x', 'auth' => 'y']);
        $this->cerca()->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'Abbiamo avvisato un volontario.'));
        $this->assertSame([], $this->avvisati());
        Queue::assertPushed(InviaNotificaPush::class, 1);
    }

    public function test_un_turno_di_una_sede_cerca_solo_in_quella_sede(): void
    {
        [$nord, $sud] = [Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']), Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud'])];
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $nord->id]);
        $this->turno->update(['evento_id' => $evento->id]);
        $delNord = $this->volontario(['sede_id' => $nord->id]);
        $delSud = $this->volontario(['sede_id' => $sud->id]);
        $scambio = $this->aperta();
        $this->assertEqualsCanonicalizing([$this->bruno->id, $delNord->id], $this->avvisati());
        $this->fa($delSud, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
    }

    public function test_chi_segue_un_altra_sede_non_riceve_i_nomi(): void
    {
        [$milano, $padova] = [Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Milano']), Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova'])];
        $operatori = array_map(function (Sede $sede): Utente {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $utente->assignRole('operatore');
            $utente->assegnaSedi([$sede->id]);

            return $utente;
        }, [$milano, $padova]);
        $this->ada->update(['sede_id' => $milano->id]);
        $this->bruno->update(['sede_id' => $milano->id]);

        // Turno senza evento: conta la sede dei due volontari
        $this->fa($this->bruno, $this->aperta(), 'accetta');
        Notification::assertSentToTimes($operatori[0], ScambioTurnoNotification::class, 1);
        Notification::assertNotSentTo($operatori[1], ScambioTurnoNotification::class);

        // Turno di un evento di Padova: chi segue solo Milano non lo apre
        $altro = $this->turno('2027-03-29', ['evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $padova->id])->id]);
        app(CandidaturaService::class)->avvisaAdmin($this->assegna($altro, $this->ada), new ScambioTurnoNotification($this->associazione, 'Prova', 'Ada Neri', 'https://example.com'));
        Notification::assertSentToTimes($operatori[0], ScambioTurnoNotification::class, 1);
        Notification::assertNotSentTo($operatori[1], ScambioTurnoNotification::class);
    }

    public function test_senza_abilitazione_niente_avviso_e_niente_turno_e_serve_sempre_l_ok(): void
    {
        $tipo = $this->abilitazione();
        $carla = $this->volontario(['nome' => 'Carla', 'cognome' => 'Blu']);
        $scaduta = $this->volontario();
        $this->abilita($carla, $tipo, '2027-12-31');
        // Valida oggi, non il giorno del turno
        $this->abilita($scaduta, $tipo, '2027-03-21');

        $scambio = $this->aperta();
        $this->assertSame([$carla->id], $this->avvisati());
        $this->entra($this->bruno);
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Prendo io il turno');
        foreach ([$this->bruno, $scaduta] as $socio) {
            $this->fa($socio, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        }

        $this->fa($carla, $scambio, 'accetta')->assertSessionHas('success', fn (string $m): bool => str_contains($m, 'Manca l\'ok'));
        $this->assertSame([[$this->ada->id], ScambioTurno::DA_APPROVARE], [$this->coprono($this->turno), $scambio->refresh()->stato]);

        $this->entra($this->admin);
        $this->get("/turni/{$this->turno->id}")->assertOk()->assertSee('Carla Blu')->assertSee('Approva il passaggio');
        // Chi approva ha letto un altro nome: deve rileggere
        $this->post("/turni/{$this->turno->id}/scambi/{$scambio->id}", ['approva' => '1', 'sostituto' => $this->bruno->id])->assertSessionHasErrors('scambio');
        $this->decide($scambio, '1')->assertSessionHasNoErrors();
        $this->assertSame([$carla->id], $this->coprono($this->turno));
        // Un secondo clic non fa niente
        $this->decide($scambio, '0')->assertSessionHasErrors('scambio');
        $this->assertSame([$carla->id], $this->coprono($this->turno));
    }

    public function test_chi_non_e_nel_registro_dei_volontari_aspetta_l_ok(): void
    {
        $riga = fn (Socio $s) => VolontarioRegistro::create(['associazione_id' => $this->associazione->id, 'socio_id' => $s->id, 'numero' => 1 + (int) VolontarioRegistro::query()->max('numero'), 'nome' => $s->nome, 'cognome' => $s->cognome, 'residenza' => 'Modena', 'iniziato_il' => '2027-01-01']);
        $this->turno->update(['richiede_registro_volontari' => true]);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasNoErrors();
        $this->assertSame([ScambioTurno::DA_APPROVARE, [$this->ada->id]], [$scambio->fresh()->stato, $this->coprono($this->turno)]);

        $this->entra($this->admin);
        $this->get(route('turni.show', $this->turno))->assertOk()->assertSee('Prima di approvare controlla la copertura assicurativa');
        $this->decide($scambio, '1')->assertSessionHas('success', 'Turno passato.');
        $this->assertSame([$this->bruno->id], $this->coprono($this->turno));
        $this->assertSame(1, Activity::query()->where('description', 'Passaggio del turno approvato con la copertura assicurativa da verificare')->count());

        // Nello scambio contano tutti e due: qui manca chi riceve il turno in cambio
        $riga($this->bruno);
        $primo = $this->turno('2027-03-29', ['richiede_registro_volontari' => true]);
        $secondo = $this->turno('2027-04-05', ['richiede_registro_volontari' => true]);
        $diAda = $this->assegna($primo, $this->ada);
        $diBruno = $this->assegna($secondo, $this->bruno);
        $this->cerca($this->ada, $diAda)->assertSessionHasNoErrors();
        $scambio = ScambioTurno::where('aperto', true)->sole();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id])->assertSessionHasNoErrors();
        $servizio = app(SostituzioniTurno::class);
        $this->assertTrue($servizio->copertureDaVerificare($scambio->fresh()));
        $riga($this->ada);
        $this->assertFalse($servizio->copertureDaVerificare($scambio->fresh()));
    }

    public function test_l_abilitazione_si_ricontrolla_quando_si_approva(): void
    {
        $tipo = $this->abilitazione();
        $this->abilita($this->bruno, $tipo, '2027-12-31');
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'accetta');
        Abilitazione::query()->update(['scade_il' => '2027-03-01']);
        $this->entra($this->admin);
        $this->decide($scambio, '1')->assertSessionHasErrors('scambio');
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
    }

    public function test_se_l_associazione_vuole_approva_e_puo_dire_di_no(): void
    {
        $this->regola(true, approva: true);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'accetta');
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));

        $lettore = tap(Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => Utente::RUOLO_OPERATORE]), fn (Utente $u) => $u->syncRoles(['volontario']));
        $this->entra($lettore);
        $this->get("/turni/{$this->turno->id}")->assertOk()->assertDontSee('Approva il passaggio');
        $this->decide($scambio, '1')->assertForbidden();
        $this->entra(Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]));
        $this->decide($scambio, '1')->assertNotFound();

        $this->entra($this->admin);
        $altro = $this->turno('2027-03-23');
        $this->decide($scambio, '1', $altro)->assertNotFound();
        $this->decide($scambio, '0')->assertSessionHasNoErrors();
        $this->assertSame([[$this->ada->id], ScambioTurno::RIFIUTATO], [$this->coprono($this->turno), $scambio->refresh()->stato]);
        // Chi cerca può riprovare
        $this->cerca()->assertSessionHasNoErrors();
    }

    public function test_un_turno_gia_iniziato_e_rifiutato_con_l_ora_italiana(): void
    {
        // Alle 9:30 di oggi: in Italia sono le 10, nel server le 9
        $iniziato = $this->assegna($this->turno('2027-03-20', ['ora_inizio' => '09:30', 'ora_fine' => '12:00']), $this->ada);
        $this->cerca(assegnazione: $iniziato)->assertSessionHasErrors('scambio');
        $this->assertSame(0, ScambioTurno::count());

        $scambio = $this->aperta();
        Carbon::setTestNow('2027-03-22 08:00:00');
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Prendo io il turno');
    }

    public function test_due_volontari_si_scambiano_i_turni(): void
    {
        $martedi = $this->turno('2027-03-23');
        $diBruno = $this->assegna($martedi, $this->bruno);
        $scambio = $this->aperta();

        // In cambio si dà solo un turno proprio
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $this->assegnazione->id])->assertSessionHasErrors('scambio');
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id])->assertSessionHasNoErrors();
        $this->assertSame([[$this->ada->id], [$this->bruno->id]], [$this->coprono($this->turno), $this->coprono($martedi)]);
        $this->entra($this->ada);
        $this->get('/area-soci/volontariato')->assertOk()->assertSee('Accetto lo scambio')->assertSee('Turno del 2027-03-23');

        // Chi propone non può accettare per l'altra persona
        // Né si accetta una proposta diversa da quella letta
        $this->fa($this->ada, $scambio, 'accetta-scambio', ['in_cambio' => $this->assegnazione->id])->assertSessionHasErrors('scambio');
        $this->fa($this->bruno, $scambio, 'accetta-scambio', ['in_cambio' => $diBruno->id])->assertForbidden();
        $this->fa($this->ada, $scambio, 'accetta-scambio', ['in_cambio' => $diBruno->id])->assertSessionHas('success', 'Turni scambiati.');
        $this->assertSame([[$this->bruno->id], [$this->ada->id]], [$this->coprono($this->turno), $this->coprono($martedi)]);
        $this->fa($this->ada, $scambio, 'accetta-scambio', ['in_cambio' => $diBruno->id])->assertSessionHasErrors('scambio');
    }

    public function test_no_allo_scambio_e_chi_prende_il_turno_senza_cambio_passa_avanti(): void
    {
        $diBruno = $this->assegna($this->turno('2027-03-23'), $this->bruno);
        $carla = $this->volontario();
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id]);
        $this->fa($this->ada, $scambio, 'lascia')->assertSessionHasNoErrors();
        $this->assertSame([ScambioTurno::CERCA, null, null], [$scambio->refresh()->stato, $scambio->sostituto_id, $scambio->con_assegnazione_id]);

        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id]);
        $this->fa($carla, $scambio, 'lascia')->assertForbidden();
        $this->fa($carla, $scambio, 'accetta')->assertSessionHasNoErrors();
        $this->assertSame([[$carla->id], TurnoAssegnazione::STATO_CONFERMATO], [$this->coprono($this->turno), $diBruno->refresh()->stato]);
    }

    public function test_se_il_turno_offerto_in_cambio_e_passato_la_ricerca_non_si_blocca(): void
    {
        $domenica = $this->assegna($this->turno('2027-03-21'), $this->bruno);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $domenica->id])->assertSessionHasNoErrors();
        Carbon::setTestNow('2027-03-21 12:00:00');

        $this->fa($this->ada, $scambio, 'accetta-scambio', ['in_cambio' => $domenica->id])->assertSessionHasErrors('scambio');
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
        $this->get('/area-soci/volontariato')->assertOk()->assertSee('Tengo il turno');
        $this->fa($this->ada, $scambio, 'lascia')->assertSessionHasNoErrors();
        $this->fa($this->volontario(), $scambio, 'accetta')->assertSessionHas('success', 'Il turno è tuo. Grazie!');
    }

    public function test_nessuno_agisce_sui_turni_degli_altri(): void
    {
        $this->cerca($this->bruno)->assertForbidden();
        $scambio = $this->aperta();
        $this->fa($this->ada, $scambio, 'accetta')->assertForbidden();
        $this->fa($this->bruno, $scambio, 'annulla')->assertForbidden();
        $altra = Associazione::factory()->create();
        $altra->impostazioni(VolontariatoSettings::class)->aggiorna(['sostituti' => true]);
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id, 'stato' => Socio::STATO_ATTIVO, 'volontario_attivo' => true, 'password_hash' => 'segreta-lunga']);
        $this->fa($estraneo, $scambio, 'accetta')->assertNotFound();
        $this->assertSame([$this->ada->id], $this->coprono($this->turno));
    }

    public function test_rinunciare_o_essere_tolti_chiude_la_richiesta(): void
    {
        $scambio = $this->aperta();
        $this->post("/area-soci/volontariato/assegnazioni/{$this->assegnazione->id}/rinuncia")->assertSessionHasNoErrors();
        $this->assertSame([ScambioTurno::ANNULLATO, null], [$scambio->refresh()->stato, $scambio->aperto]);
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        $this->assertSame([], $this->coprono($this->turno));

        // Chi aveva offerto un turno in cambio e lo perde: la ricerca dell'altro continua
        [$ada, $bruno] = [$this->assegna($this->turno('2027-03-24'), $this->ada), $this->assegna($this->turno('2027-03-25'), $this->bruno)];
        $this->cerca(assegnazione: $ada)->assertSessionHasNoErrors();
        $scambio = ScambioTurno::where('aperto', true)->sole();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $bruno->id])->assertSessionHasNoErrors();
        $this->entra($this->admin);
        $this->delete("/turni/{$bruno->turno_id}/assegnazioni/{$bruno->id}")->assertSessionHasNoErrors();
        $this->assertSame([ScambioTurno::CERCA, null], [$scambio->refresh()->stato, $scambio->sostituto_id]);
    }

    public function test_se_chi_cede_rinuncia_chi_era_pronto_lo_sa(): void
    {
        $this->regola(true, approva: true);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasNoErrors();
        $this->entra($this->ada);
        $this->post("/area-soci/volontariato/assegnazioni/{$this->assegnazione->id}/rinuncia")->assertSessionHasNoErrors();

        Notification::assertSentTo($this->bruno, ScambioTurnoNotification::class, fn (ScambioTurnoNotification $n): bool => $n->toMail($this->bruno)->subject === 'Il passaggio del turno non si fa');
        // L'ufficio sa chi chiamare; chi segue solo un'altra sede sa che qualcuno c'era, non chi
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assegnaSedi([Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova'])->id]);
        Notification::assertSentTo($this->admin, RinunciaTurnoNotification::class, function (RinunciaTurnoNotification $n) use ($operatore): bool {
            $testo = fn (Utente $a): string => implode(' ', $n->toMail($a)->introLines);

            return str_contains($testo($this->admin), 'Bruno Verdi era pronto')
                && str_contains($testo($operatore), 'Un altro volontario era pronto') && ! str_contains($testo($operatore), 'Bruno');
        });
    }

    public function test_chi_offriva_uno_scambio_non_risulta_pronto_a_prendere_il_turno(): void
    {
        $diBruno = $this->assegna($this->turno('2027-03-23'), $this->bruno);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id])->assertSessionHasNoErrors();
        $this->entra($this->ada);
        $this->post("/area-soci/volontariato/assegnazioni/{$this->assegnazione->id}/rinuncia")->assertSessionHasNoErrors();

        Notification::assertSentTo($this->bruno, ScambioTurnoNotification::class, fn (ScambioTurnoNotification $n): bool => $n->toMail($this->bruno)->subject === 'Il passaggio del turno non si fa');
        Notification::assertSentTo($this->admin, RinunciaTurnoNotification::class, fn (RinunciaTurnoNotification $n): bool => ! str_contains(implode(' ', $n->toMail($this->admin)->introLines), 'era pronto'));
        $this->assertSame(TurnoAssegnazione::STATO_CONFERMATO, $diBruno->refresh()->stato);
    }

    public function test_due_turni_alla_stessa_ora_si_scambiano_dalla_pagina(): void
    {
        $stessaOra = $this->assegna($this->turno('2027-03-22', ['titolo' => 'Magazzino']), $this->bruno);
        $altroGiorno = $this->assegna($this->turno('2027-03-23', ['titolo' => 'Biblioteca']), $this->bruno);
        $scambio = $this->aperta();

        // Prenderlo e basta non può; in cambio dà solo quello che lo tiene occupato
        $this->entra($this->bruno);
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Prendo io il turno')->assertSee('puoi scambiarli')
            ->assertSee('value="'.$stessaOra->id.'"', false)->assertDontSee('value="'.$altroGiorno->id.'"', false);
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $stessaOra->id])->assertSessionHasNoErrors();
        $this->fa($this->ada, $scambio, 'accetta-scambio', ['in_cambio' => $stessaOra->id])->assertSessionHas('success', 'Turni scambiati.');
        $this->assertSame([[$this->bruno->id], [$this->ada->id]], [$this->coprono($this->turno), $this->coprono($stessaOra->turno)]);
    }

    public function test_chi_e_gia_nello_stesso_turno_non_ha_nulla_da_scambiare(): void
    {
        $this->turno->update(['posti' => 2]);
        $insieme = $this->assegna($this->turno, $this->bruno);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $insieme->id])->assertSessionHasErrors('scambio');
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Cercano un sostituto');
    }

    public function test_eliminare_il_turno_offerto_in_cambio_non_cancella_la_ricerca(): void
    {
        $diBruno = $this->assegna($this->turno('2027-03-23'), $this->bruno);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'proponi', ['in_cambio' => $diBruno->id])->assertSessionHasNoErrors();

        $this->entra($this->admin);
        $this->delete("/turni/{$diBruno->turno_id}")->assertRedirect('/turni');
        $this->assertSame([ScambioTurno::CERCA, null, null], [$scambio->refresh()->stato, $scambio->sostituto_id, $scambio->con_assegnazione_id]);
        Notification::assertSentTo($this->ada, ScambioTurnoNotification::class, fn (ScambioTurnoNotification $n): bool => $n->toMail($this->ada)->subject === 'Lo scambio non si fa');

        // Se si elimina il turno da coprire, lo sa chi aveva già detto di sì
        $this->regola(true, approva: true);
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasNoErrors();
        $this->entra($this->admin);
        $this->delete("/turni/{$this->turno->id}")->assertRedirect('/turni');
        Notification::assertSentTo($this->bruno, ScambioTurnoNotification::class, fn (ScambioTurnoNotification $n): bool => str_contains(implode(' ', $n->toMail($this->bruno)->introLines), 'tolto dal programma'));
    }

    public function test_per_un_evento_annullato_non_si_cerca_un_sostituto(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->turno->update(['evento_id' => $evento->id]);
        $scambio = $this->aperta();
        $evento->forceFill(['annullato_at' => now()])->save();

        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasErrors('scambio');
        $this->get('/area-soci/volontariato')->assertOk()->assertDontSee('Cercano un sostituto');
        $scambio->delete();
        EmailQueue::query()->delete();
        $this->cerca()->assertSessionHasErrors('scambio');
        $this->assertSame([0, 0], [ScambioTurno::count(), EmailQueue::count()]);
    }

    public function test_il_no_di_chi_segue_una_sede_arriva_anche_al_sostituto_di_un_altra(): void
    {
        $this->regola(true, approva: true);
        [$milano, $padova] = [Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Milano']), Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova'])];
        $this->ada->update(['sede_id' => $milano->id]);
        $this->bruno->update(['sede_id' => $padova->id]);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->assignRole('operatore');
        $operatore->assegnaSedi([$milano->id]);
        $scambio = $this->aperta();
        $this->fa($this->bruno, $scambio, 'accetta')->assertSessionHasNoErrors();

        $this->entra($operatore);
        $this->decide($scambio, '0')->assertSessionHasNoErrors();
        foreach ([$this->ada, $this->bruno] as $socio) {
            Notification::assertSentTo($socio, ScambioTurnoNotification::class, fn (ScambioTurnoNotification $n): bool => str_contains(implode(' ', $n->toMail($socio)->introLines), 'ha detto di no'));
        }
    }

    public function test_dati_personali_e_unione_dei_doppi(): void
    {
        $doppio = $this->volontario();
        $scambio = $this->aperta();
        $this->fa($doppio, $scambio, 'accetta')->assertSessionHasNoErrors();
        $this->entra($this->admin);
        app(MergeSociService::class)->merge($this->bruno, $doppio);
        $this->assertSame($this->bruno->id, $scambio->refresh()->sostituto_id);

        $dati = app(DatiPersonali::class);
        $suoi = $dati->socio($this->ada->refresh())['sostituzioni_turni'];
        $this->assertSame(['cercava un sostituto', 'Turno del 2027-03-22', '2027-03-22'], [$suoi[0]['ruolo'], $suoi[0]['turno'], $suoi[0]['data']]);
        $this->assertStringNotContainsString($this->bruno->id, (string) json_encode($suoi));
        $this->assertSame('sostituto', $dati->socio($this->bruno->refresh())['sostituzioni_turni'][0]['ruolo']);
    }
}
