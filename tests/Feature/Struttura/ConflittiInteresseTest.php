<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\ConflittoRiunione;
use App\Models\DelegaRiunione;
use App\Models\DichiarazioneInteressi;
use App\Models\Elezione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VotazioneRiunione;
use App\Models\VotoRiunione;
use App\Notifications\Struttura\DichiarazioneInteressiNotification;
use App\Services\Struttura\ConflittiService;
use App\Services\Struttura\ConflittoNonValidoException;
use App\Services\Struttura\VotoAssembleaService;
use App\Services\Struttura\VotoNonValidoException;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Conflitti di interesse (issue #11): dichiarazioni annuali dei titolari di
 * cariche con raccolta e promemoria, conflitti per punto che escludono dal
 * voto, verbale e registro.
 */
class ConflittiInteresseTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    private function actAsAdmin(): self
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    private function titolare(string $ruolo = 'Consigliere'): Socio
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ruolo' => $ruolo]);

        return $socio;
    }

    private function partecipante(Riunione $riunione, Socio $socio, bool $presente = true): void
    {
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
            'stato' => $presente ? RiunionePartecipante::STATO_CONFERMATO : RiunionePartecipante::STATO_INVITATO,
        ]);
    }

    public function test_titolare_dichiara_dall_area_soci_e_aggiorna(): void
    {
        $socio = $this->titolare();

        $this->actingAs($socio, 'socio')->get(route('area-soci.dichiarazione-interessi'))->assertOk()->assertSee('Invia la dichiarazione');

        $this->actingAs($socio, 'socio')->post(route('area-soci.dichiarazione-interessi.store'), ['nessun_conflitto' => '1'])->assertSessionHas('success');
        $dichiarazione = DichiarazioneInteressi::query()->firstOrFail();
        $this->assertTrue($dichiarazione->nessun_conflitto);
        $this->assertSame((int) OraItaliana::oggi()->year, $dichiarazione->anno);
        $this->assertNull($dichiarazione->registrata_da);

        $this->actingAs($socio, 'socio')->post(route('area-soci.dichiarazione-interessi.store'), [
            'nessun_conflitto' => '0',
            'interessi' => 'Socio della ditta fornitrice Alfa srl.',
        ])->assertSessionHas('success');

        $this->assertSame(1, DichiarazioneInteressi::query()->count());
        $this->assertSame('Socio della ditta fornitrice Alfa srl.', $dichiarazione->fresh()->interessi);
        $this->assertFalse($dichiarazione->fresh()->nessun_conflitto);
    }

    public function test_dichiarazione_vuota_o_di_chi_non_ha_cariche_rifiutata(): void
    {
        $titolare = $this->titolare();
        $this->actingAs($titolare, 'socio')->post(route('area-soci.dichiarazione-interessi.store'), ['nessun_conflitto' => '0'])->assertSessionHas('error');

        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($socio, 'socio')->get(route('area-soci.dichiarazione-interessi'))->assertOk()->assertSee('non risultano cariche');
        $this->actingAs($socio, 'socio')->post(route('area-soci.dichiarazione-interessi.store'), ['nessun_conflitto' => '1'])->assertSessionHas('error');

        $this->assertSame(0, DichiarazioneInteressi::query()->count());
    }

    public function test_raccolta_avvisa_chi_manca_e_il_promemoria_e_mensile(): void
    {
        $daAvvisare = $this->titolare('Presidente');
        $giaDichiarato = $this->titolare('Tesoriere');
        app(ConflittiService::class)->dichiara($giaDichiarato, (int) OraItaliana::oggi()->year, true, null);
        // Carica di un'altra associazione: mai coinvolta
        $estraneo = Socio::factory()->create();
        Carica::factory()->create(['associazione_id' => $estraneo->associazione_id, 'socio_id' => $estraneo->id]);

        $this->actAsAdmin()->post(route('conflitti.raccolta'), ['anno' => OraItaliana::oggi()->year])->assertSessionHas('success');

        Notification::assertSentToTimes($daAvvisare, DichiarazioneInteressiNotification::class, 1);
        Notification::assertNotSentTo($giaDichiarato, DichiarazioneInteressiNotification::class);
        Notification::assertNotSentTo($estraneo, DichiarazioneInteressiNotification::class);

        // Il comando mensile non reinvia nello stesso mese
        $this->artisan('conflitti:promemoria-dichiarazioni')->assertSuccessful();
        Notification::assertSentToTimes($daAvvisare, DichiarazioneInteressiNotification::class, 1);

        // Il mese dopo sì
        $this->travel(1)->months();
        $this->artisan('conflitti:promemoria-dichiarazioni')->assertSuccessful();
        Notification::assertSentToTimes($daAvvisare, DichiarazioneInteressiNotification::class, 2);

        // Raccolta fermata: niente promemoria
        $this->actAsAdmin()->delete(route('conflitti.raccolta.ferma'));
        $this->travel(1)->months();
        $this->artisan('conflitti:promemoria-dichiarazioni')->assertSuccessful();
        Notification::assertSentToTimes($daAvvisare, DichiarazioneInteressiNotification::class, 2);
    }

    public function test_registro_e_pdf_per_la_segreteria(): void
    {
        $socio = $this->titolare('Presidente');
        app(ConflittiService::class)->dichiara($socio, (int) OraItaliana::oggi()->year, false, 'Consigliere di altra associazione.');

        $this->actAsAdmin()->get(route('conflitti.index'))
            ->assertOk()
            ->assertSee($socio->nome_completo)
            ->assertSee('Consigliere di altra associazione.');

        $this->actAsAdmin()->get(route('conflitti.pdf'))->assertOk()->assertHeader('content-type', 'application/pdf');

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('conflitti.index'))->assertForbidden();
    }

    public function test_segreteria_registra_la_dichiarazione_cartacea(): void
    {
        $socio = $this->titolare();

        $this->actAsAdmin()->post(route('conflitti.dichiarazioni.store'), [
            'socio_id' => $socio->id,
            'anno' => OraItaliana::oggi()->year,
            'nessun_conflitto' => '1',
        ])->assertSessionHas('success');

        $this->assertSame($this->admin->id, DichiarazioneInteressi::query()->value('registrata_da'));
    }

    public function test_conflitto_nel_direttivo_limita_i_voti_e_compare_nel_verbale(): void
    {
        $riunione = Riunione::factory()->svolta()->create(['associazione_id' => $this->associazione->id]);
        $soci = collect(range(1, 3))->map(fn () => $this->titolare());
        $soci->each(fn (Socio $s) => $this->partecipante($riunione, $s));

        $this->actAsAdmin()->post(route('riunioni.conflitti.store', $riunione), [
            'punto_indice' => 0,
            'socio' => $soci[0]->id,
            'motivazione' => 'Fornitore coinvolto',
        ])->assertSessionHas('success');

        // 3 presenti, 1 in conflitto: al massimo 2 voti
        $this->actAsAdmin()->post(route('riunioni.votazioni.store', $riunione), [
            'punto_indice' => 0, 'esito' => 'approvato', 'favorevoli' => 3, 'contrari' => 0, 'astenuti' => 0,
        ])->assertSessionHas('error');

        $this->actAsAdmin()->post(route('riunioni.votazioni.store', $riunione), [
            'punto_indice' => 0, 'esito' => 'approvato', 'favorevoli' => 2, 'contrari' => 0, 'astenuti' => 0,
        ])->assertSessionHas('success');

        $this->actAsAdmin()->post(route('riunioni.genera-verbale', $riunione));
        $this->assertStringContainsString(
            "{$soci[0]->nome_completo} dichiara un conflitto di interesse e non partecipa al voto (Fornitore coinvolto).",
            Verbale::query()->firstOrFail()->deliberazioni,
        );
    }

    public function test_conflitto_solo_per_partecipanti_e_punti_esistenti(): void
    {
        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id]);
        $service = app(ConflittiService::class);
        $socio = $this->titolare();

        try {
            $service->dichiaraConflitto($riunione, 0, $socio, null);
            $this->fail('Conflitto di un non partecipante accettato');
        } catch (ConflittoNonValidoException) {
            $this->addToAssertionCount(1);
        }

        $this->partecipante($riunione, $socio);
        $this->expectException(ConflittoNonValidoException::class);
        $service->dichiaraConflitto($riunione, 99, $socio, null);
    }

    public function test_in_assemblea_chi_e_in_conflitto_non_vota_online_ne_per_delega_e_esce_dalla_base(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->subMinutes(5),
            'voto_online' => true,
        ]);
        $inConflitto = $this->titolare();
        $altri = collect(range(1, 3))->map(fn () => $this->titolare());
        $this->partecipante($riunione, $inConflitto);
        $altri->each(fn (Socio $s) => $this->partecipante($riunione, $s));

        app(ConflittiService::class)->dichiaraConflitto($riunione, 0, $inConflitto, null);
        $voto = app(VotoAssembleaService::class);

        $this->assertTrue($voto->rappresentati($riunione, $inConflitto, 0)->isEmpty());
        $this->assertTrue($voto->rappresentati($riunione, $inConflitto, 1)->has($inConflitto->id));

        $votazione = $voto->apri($riunione, 0, false);

        try {
            $voto->vota($votazione, $inConflitto, [$inConflitto->id => VotoRiunione::FAVOREVOLE]);
            $this->fail('Voto di chi è in conflitto accettato');
        } catch (VotoNonValidoException) {
            $this->addToAssertionCount(1);
        }

        // 4 presenti, 1 in conflitto: base 3; 2 favorevoli su 3 = maggioranza assoluta raggiunta
        $riunione->update(['odg' => [['punto' => 'Contratto', 'descrizione' => null, 'maggioranza' => 'assoluta'], ['punto' => 'Varie', 'descrizione' => null]]]);
        $voto->vota($votazione, $altri[0], [$altri[0]->id => VotoRiunione::FAVOREVOLE]);
        $voto->vota($votazione, $altri[1], [$altri[1]->id => VotoRiunione::FAVOREVOLE]);
        $voto->vota($votazione, $altri[2], [$altri[2]->id => VotoRiunione::CONTRARIO]);

        $this->assertSame(VotazioneRiunione::ESITO_APPROVATO, $voto->chiudi($votazione->fresh())->esito);
        $this->assertSame(1, ConflittoRiunione::query()->count());
    }

    public function test_le_deleghe_affidate_a_chi_e_in_conflitto_escono_dalla_base(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->subMinutes(5),
        ]);
        $delegato = $this->titolare();
        $this->partecipante($riunione, $delegato);

        foreach (range(1, 2) as $i) {
            $delegante = $this->titolare();
            $this->partecipante($riunione, $delegante, presente: false);
            DelegaRiunione::create([
                'associazione_id' => $this->associazione->id,
                'riunione_id' => $riunione->id,
                'delegante_socio_id' => $delegante->id,
                'delegato_socio_id' => $delegato->id,
                'origine' => DelegaRiunione::ORIGINE_SEGRETERIA,
            ]);
        }

        $service = app(ConflittiService::class);
        $service->dichiaraConflitto($riunione, 0, $delegato, null);

        // Il delegato in conflitto non vota né per sé né per i deleganti: tre voti fuori dalla base
        $this->assertTrue(app(VotoAssembleaService::class)->rappresentati($riunione, $delegato, 0)->isEmpty());
        $this->assertSame(3, $service->presentiInConflitto($riunione, 0));
        $this->assertSame(0, $service->presentiInConflitto($riunione, 1));
    }

    public function test_i_soci_cancellati_non_ricevono_la_richiesta_di_dichiarazione(): void
    {
        $attivo = $this->titolare('Presidente');
        $cancellato = $this->titolare('Tesoriere');
        $cancellato->delete();

        $titolari = app(ConflittiService::class)->titolari($this->associazione, (int) OraItaliana::oggi()->year);

        $this->assertSame([$attivo->id], $titolari->pluck('id')->all());
    }

    public function test_conflitti_non_modificabili_con_il_voto_del_punto_aperto_o_chiuso(): void
    {
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->subMinutes(5),
            'voto_online' => true,
            'odg' => [['punto' => 'Contratto', 'descrizione' => null], ['punto' => 'Varie', 'descrizione' => null]],
        ]);
        $soci = collect(range(1, 3))->map(fn () => $this->titolare());
        $soci->each(fn (Socio $s) => $this->partecipante($riunione, $s));
        $esistente = app(ConflittiService::class)->dichiaraConflitto($riunione, 0, $soci[0], null);

        $votazione = app(VotoAssembleaService::class)->apri($riunione, 0, false);

        // Voto aperto: niente nuovi conflitti né rimozioni sul punto
        $this->actAsAdmin()->post(route('riunioni.conflitti.store', $riunione), ['punto_indice' => 0, 'socio' => $soci[1]->id])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'già aperto'));
        $this->actAsAdmin()->delete(route('riunioni.conflitti.destroy', [$riunione, $esistente]))
            ->assertSessionHas('error');

        // Sugli altri punti si può ancora
        $this->actAsAdmin()->post(route('riunioni.conflitti.store', $riunione), ['punto_indice' => 1, 'socio' => $soci[1]->id])
            ->assertSessionHas('success');

        app(VotoAssembleaService::class)->chiudi($votazione->fresh());

        $this->actAsAdmin()->delete(route('riunioni.conflitti.destroy', [$riunione, $esistente]))
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'già chiuso'));
        $this->assertSame(2, ConflittoRiunione::query()->count());
    }

    public function test_stato_della_dichiarazione_nell_elenco_cariche_solo_per_chi_gestisce_le_riunioni(): void
    {
        $dichiarato = $this->titolare('Presidente');
        $this->titolare('Tesoriere');
        app(ConflittiService::class)->dichiara($dichiarato, (int) OraItaliana::oggi()->year, true, null);

        $this->actAsAdmin()->get(route('organi-sociali.index'))
            ->assertOk()
            ->assertSee('Dichiarazione '.OraItaliana::oggi()->year)
            ->assertSee('Dichiarato')
            ->assertSee('Mancante')
            ->assertSee(route('conflitti.index', ['anno' => OraItaliana::oggi()->year]), false);

        // Chi vede le cariche ma non le riunioni non vede lo stato delle dichiarazioni
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('organi-sociali.index'))
            ->assertOk()
            ->assertSee('Presidente')
            ->assertDontSee('Dichiarato')
            ->assertDontSee('Mancante');
    }

    public function test_la_colonna_segue_l_anno_della_raccolta_in_corso(): void
    {
        $this->titolare();
        app(ConflittiService::class)->avviaRaccolta($this->associazione, (int) OraItaliana::oggi()->year + 1);

        $this->actAsAdmin()->get(route('organi-sociali.index'))->assertOk()->assertSee('Dichiarazione '.(OraItaliana::oggi()->year + 1));
    }

    private function nuovaCarica(Socio $socio, string $ruolo = 'Consigliere'): TestResponse
    {
        return $this->actAsAdmin()->post(route('organi-sociali.store'), [
            'socio_id' => $socio->id,
            'ruolo' => $ruolo,
            'inizio' => OraItaliana::oggi()->toDateString(),
        ]);
    }

    public function test_nuova_nomina_con_la_raccolta_attiva_chiede_la_dichiarazione_una_volta(): void
    {
        $this->actAsAdmin()->post(route('conflitti.raccolta'), ['anno' => OraItaliana::oggi()->year])->assertSessionHas('success');
        $nuovo = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);

        $this->nuovaCarica($nuovo)->assertSessionHas('success', fn (string $m) => str_contains($m, 'mancante, richiesta inviata'));
        Notification::assertSentToTimes($nuovo, DichiarazioneInteressiNotification::class, 1);

        // Seconda carica dello stesso socio e promemoria mensile: nessun doppione nel mese
        $this->nuovaCarica($nuovo, 'Segretario')->assertSessionHas('success');
        $this->artisan('conflitti:promemoria-dichiarazioni')->assertSuccessful();
        Notification::assertSentToTimes($nuovo, DichiarazioneInteressiNotification::class, 1);

        // Chi ha già dichiarato non riceve la richiesta
        $dichiarato = $this->titolare();
        app(ConflittiService::class)->dichiara($dichiarato, (int) OraItaliana::oggi()->year, true, null);
        $this->nuovaCarica($dichiarato, 'Vicepresidente')->assertSessionHas('success', fn (string $m) => str_contains($m, 'già presentata'));
        Notification::assertNotSentTo($dichiarato, DichiarazioneInteressiNotification::class);
    }

    public function test_nuova_nomina_con_l_invio_che_fallisce_registra_la_carica_e_ritenta_col_promemoria(): void
    {
        app(ConflittiService::class)->avviaRaccolta($this->associazione, (int) OraItaliana::oggi()->year);
        $nuovo = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);

        $fake = Notification::getFacadeRoot();
        Notification::swap(new class extends NotificationFake
        {
            public function send($notifiables, $notification)
            {
                throw new \RuntimeException('invio non riuscito');
            }
        });

        $this->nuovaCarica($nuovo)->assertSessionHas('success', fn (string $m) => str_contains($m, 'ritentata con il promemoria mensile'));
        $this->assertTrue(Carica::query()->where('socio_id', $nuovo->id)->exists());

        Notification::swap($fake);
        $this->artisan('conflitti:promemoria-dichiarazioni')->assertSuccessful();
        Notification::assertSentToTimes($nuovo, DichiarazioneInteressiNotification::class, 1);
    }

    public function test_cambio_di_titolare_della_carica_chiede_la_dichiarazione_al_nuovo(): void
    {
        app(ConflittiService::class)->avviaRaccolta($this->associazione, (int) OraItaliana::oggi()->year);
        $uscente = $this->titolare();
        $carica = Carica::query()->where('socio_id', $uscente->id)->firstOrFail();
        $nuovo = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $dati = [
            'ruolo' => $carica->ruolo,
            'inizio' => $carica->inizio->toDateString(),
            'fine' => $carica->fine?->toDateString(),
        ];

        // Modifica senza cambio di titolare: nessuna nuova richiesta
        $this->actAsAdmin()->put(route('organi-sociali.update', $carica), $dati + ['socio_id' => $uscente->id])
            ->assertSessionHas('success', 'Carica aggiornata con successo!');

        $this->actAsAdmin()->put(route('organi-sociali.update', $carica), $dati + ['socio_id' => $nuovo->id])
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'mancante, richiesta inviata'));
        Notification::assertSentToTimes($nuovo, DichiarazioneInteressiNotification::class, 1);
    }

    public function test_nuova_nomina_senza_raccolta_non_invia_nulla(): void
    {
        $nuovo = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);

        $this->nuovaCarica($nuovo)->assertSessionHas('success', 'Carica registrata con successo!');
        Notification::assertNothingSentTo($nuovo);
    }

    public function test_cariche_create_dall_elezione_chiedono_la_dichiarazione_agli_eletti(): void
    {
        app(ConflittiService::class)->avviaRaccolta($this->associazione, (int) OraItaliana::oggi()->year);
        $riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->setTime(18, 0),
        ]);
        $elezione = Elezione::create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $riunione->id,
            'organo' => 'direttivo',
            'posti' => 1,
            'max_preferenze' => 1,
            'candidature_dal' => OraItaliana::giorno()->subWeek()->toDateString(),
            'candidature_al' => OraItaliana::oggi()->toDateString(),
            'stato' => Elezione::STATO_SCRUTINIO,
        ]);
        $eletto = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        $nonEletto = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id]);
        foreach ([$eletto, $nonEletto] as $i => $socio) {
            Candidatura::create([
                'associazione_id' => $this->associazione->id,
                'elezione_id' => $elezione->id,
                'socio_id' => $socio->id,
                'origine' => 'segreteria',
                'accettata_at' => now(),
                'preferenze_totali' => 2 - $i,
                'posizione' => $i + 1,
                'eletta' => $i === 0,
            ]);
        }

        $this->actAsAdmin()->post(route('elezioni.proclama', $elezione))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'richiesta a 1 nuovo titolare'));

        Notification::assertSentToTimes($eletto, DichiarazioneInteressiNotification::class, 1);
        Notification::assertNotSentTo($nonEletto, DichiarazioneInteressiNotification::class);
    }
}
