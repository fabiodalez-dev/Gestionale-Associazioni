<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\Elezione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\SchedaElezione;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VotanteElezione;
use App\Notifications\Struttura\CaricheElezioneDaConfermareNotification;
use App\Notifications\Struttura\ElezioneCandidatureAperteNotification;
use App\Notifications\Struttura\ElezioneRisultatoNotification;
use App\Services\Struttura\ElezioneNonValidaException;
use App\Services\Struttura\ElezioniService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Testing\Fakes\NotificationFake;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Elezioni e rinnovo delle cariche (issue #9): candidature con requisiti,
 * scheda segreta con preferenze, scrutinio con schede cartacee e parità,
 * proclamazione che aggiorna le cariche.
 */
class ElezioniTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Riunione $riunione;

    private ElezioniService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->riunione = Riunione::factory()->assemblea()->create([
            'associazione_id' => $this->associazione->id,
            'data_ora' => now()->addWeek()->setTime(18, 0),
            'voto_online' => true,
        ]);
        $this->service = app(ElezioniService::class);
    }

    private function actAsAdmin(): self
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    private function socio(array $attributi = [], bool $presente = false): Socio
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(array_merge(
            ['associazione_id' => $this->associazione->id, 'data_iscrizione' => OraItaliana::giorno()->subYears(2)->toDateString()],
            $attributi,
        ));

        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $this->riunione->id,
            'socio_id' => $socio->id,
            'carica_ruolo' => null,
            'stato' => $presente ? RiunionePartecipante::STATO_CONFERMATO : RiunionePartecipante::STATO_INVITATO,
        ]);

        return $socio;
    }

    private function elezione(array $attributi = []): Elezione
    {
        return Elezione::create(array_merge([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $this->riunione->id,
            'organo' => 'direttivo',
            'posti' => 2,
            'max_preferenze' => 2,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::giorno()->subDay()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(3)->toDateString(),
            'regola_parita' => 'anzianita_iscrizione',
        ], $attributi));
    }

    private function candidato(Elezione $elezione, Socio $socio): Candidatura
    {
        return $this->service->candida($elezione, $socio, 'segreteria', null, accettata: true);
    }

    /**
     * Elezione con il voto aperto, quorum raggiunto e i candidati indicati.
     *
     * @return array{0: Elezione, 1: list<Candidatura>}
     */
    private function elezioneAlVoto(int $candidati = 3, array $attributi = []): array
    {
        $elezione = $this->elezione($attributi);
        $candidature = [];
        for ($i = 0; $i < $candidati; $i++) {
            $candidature[] = $this->candidato($elezione, $this->socio(presente: true));
        }
        $this->service->apriVoto($elezione);

        return [$elezione->fresh(), $candidature];
    }

    public function test_admin_crea_l_elezione_dall_assemblea(): void
    {
        $this->actAsAdmin()->post(route('riunioni.elezioni.store', $this->riunione), [
            'organo' => 'direttivo',
            'posti' => 5,
            'max_preferenze' => 3,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::oggi()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(5)->toDateString(),
            'anzianita_minima_mesi' => 6,
            'regola_parita' => 'eta',
        ])->assertSessionHasNoErrors();

        $elezione = Elezione::query()->firstOrFail();
        $this->assertSame(Elezione::STATO_CANDIDATURE, $elezione->stato);
        $this->assertSame(6, $elezione->anzianita_minima_mesi);

        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertOk()->assertSee('Consiglio direttivo');
        $this->actAsAdmin()->get(route('riunioni.show', $this->riunione))->assertOk()->assertSee('Elezioni');
    }

    public function test_preferenze_non_oltre_i_posti_e_candidature_entro_l_assemblea(): void
    {
        $this->actAsAdmin()->post(route('riunioni.elezioni.store', $this->riunione), [
            'organo' => 'direttivo',
            'posti' => 2,
            'max_preferenze' => 3,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::oggi()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addMonth()->toDateString(),
            'regola_parita' => 'eta',
        ])->assertSessionHasErrors(['max_preferenze', 'candidature_al']);
    }

    public function test_autocandidatura_dall_area_soci_e_ritiro(): void
    {
        $elezione = $this->elezione();
        $socio = $this->socio();

        $this->actingAs($socio, 'socio')
            ->post(route('area-soci.elezioni.candida', $elezione), ['presentazione' => 'Mi occupo di eventi.'])
            ->assertSessionHas('success');

        $candidatura = Candidatura::query()->firstOrFail();
        $this->assertTrue($candidatura->isValida());
        $this->assertSame('area_soci', $candidatura->origine);

        $this->actingAs($socio, 'socio')->get(route('area-soci.assemblee'))->assertOk()->assertSee('Sei candidato/a.');

        $this->actingAs($socio, 'socio')
            ->delete(route('area-soci.elezioni.ritira', $elezione))
            ->assertSessionHas('success');
        $this->assertFalse($candidatura->fresh()->isValida());

        // Ci si può ricandidare finché le candidature sono aperte
        $this->actingAs($socio, 'socio')->post(route('area-soci.elezioni.candida', $elezione))->assertSessionHas('success');
        $this->assertTrue($candidatura->fresh()->isValida());
        $this->assertSame(1, Candidatura::query()->count());
    }

    public function test_candidatura_della_segreteria_vale_dopo_l_accettazione(): void
    {
        $elezione = $this->elezione();
        $socio = $this->socio(['numero_socio' => 'C-1']);

        $this->actAsAdmin()
            ->post(route('elezioni.candidature.store', $elezione), ['codice' => 'C-1'])
            ->assertSessionHas('success');

        $candidatura = Candidatura::query()->firstOrFail();
        $this->assertFalse($candidatura->isValida());

        $this->actingAs($socio, 'socio')->get(route('area-soci.assemblee'))->assertSee('Accetto la candidatura');
        $this->actingAs($socio, 'socio')->post(route('area-soci.elezioni.accetta', $elezione))->assertSessionHas('success');

        $this->assertTrue($candidatura->fresh()->isValida());
    }

    public function test_requisiti_dei_candidati(): void
    {
        $elezione = $this->elezione(['anzianita_minima_mesi' => 12]);

        $requisiti = [
            'non è un socio attivo' => Socio::factory()->sospeso()->create(['associazione_id' => $this->associazione->id]),
            'minorenne' => $this->socio(['data_nascita' => OraItaliana::giorno()->subYears(16)->toDateString()]),
            'mesi di iscrizione' => $this->socio(['data_iscrizione' => OraItaliana::giorno()->subMonths(3)->toDateString()]),
        ];

        foreach ($requisiti as $messaggio => $socio) {
            try {
                $this->candidato($elezione, $socio);
                $this->fail("Candidatura accettata: {$messaggio}");
            } catch (ElezioneNonValidaException $e) {
                $this->assertStringContainsString($messaggio, $e->getMessage());
            }
        }

        // Con l'elenco calcolato serve essere tra gli aventi diritto
        $this->riunione->forceFill(['aventi_diritto_at' => now()])->save();
        $fuoriElenco = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => OraItaliana::giorno()->subYears(3)->toDateString()]);
        $this->expectException(ElezioneNonValidaException::class);
        $this->candidato($elezione->fresh(), $fuoriElenco);
    }

    public function test_area_soci_non_si_candida_fuori_periodo(): void
    {
        $elezione = $this->elezione([
            'candidature_dal' => OraItaliana::giorno()->addDay()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(3)->toDateString(),
        ]);

        $this->actingAs($this->socio(), 'socio')
            ->post(route('area-soci.elezioni.candida', $elezione))
            ->assertSessionHas('error');

        $this->assertSame(0, Candidatura::query()->count());
    }

    public function test_apertura_del_voto_richiede_candidati_e_quorum(): void
    {
        $elezione = $this->elezione();
        $this->socio();

        try {
            $this->service->apriVoto($elezione);
            $this->fail('Voto aperto senza candidati');
        } catch (ElezioneNonValidaException $e) {
            $this->assertStringContainsString('candidature valide', $e->getMessage());
        }

        $this->candidato($elezione, $this->socio());
        $this->expectException(ElezioneNonValidaException::class);
        $this->expectExceptionMessage('quorum');
        $this->service->apriVoto($elezione);
    }

    public function test_scheda_segreta_dall_area_soci_con_preferenze(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();
        $elettore = $this->socio(presente: true);

        $this->actingAs($elettore, 'socio')
            ->get(route('area-soci.assemblee.show', $this->riunione))
            ->assertOk()
            ->assertSee('Elezione: Consiglio direttivo');

        $this->actingAs($elettore, 'socio')
            ->post(route('area-soci.elezioni.vota', $elezione), [
                'schede' => [$elettore->id => ['bianca', $candidature[0]->id, $candidature[1]->id]],
            ])
            ->assertSessionHas('success');

        $scheda = SchedaElezione::query()->firstOrFail();
        $this->assertEqualsCanonicalizing([$candidature[0]->id, $candidature[1]->id], $scheda->preferenze);
        $this->assertArrayNotHasKey('created_at', $scheda->getAttributes());
        $this->assertTrue(VotanteElezione::query()->where('rappresentato_socio_id', $elettore->id)->exists());

        // Seconda scheda per lo stesso socio rifiutata
        $this->actingAs($elettore, 'socio')
            ->post(route('area-soci.elezioni.vota', $elezione), ['schede' => [$elettore->id => ['bianca']]])
            ->assertSessionHas('error');
        $this->assertSame(1, SchedaElezione::query()->count());
    }

    public function test_scheda_con_troppe_preferenze_o_candidati_estranei(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();
        $elettore = $this->socio(presente: true);

        foreach ([
            [$candidature[0]->id, $candidature[1]->id, $candidature[2]->id],
            [$this->socio()->id],
        ] as $preferenze) {
            try {
                $this->service->vota($elezione, $elettore, [$elettore->id => $preferenze]);
                $this->fail('Scheda non valida accettata');
            } catch (ElezioneNonValidaException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, SchedaElezione::query()->count());
    }

    public function test_scrutinio_con_schede_cartacee_e_parita_per_anzianita(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();
        // A e B a pari preferenze: prevale chi è iscritto da più tempo
        $candidature[0]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(1)->toDateString()]);
        $candidature[1]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(5)->toDateString()]);

        $elettore = $this->socio(presente: true);
        $this->service->vota($elezione, $elettore, [$elettore->id => [$candidature[0]->id, $candidature[2]->id]]);

        $this->actAsAdmin()->post(route('elezioni.scrutinio', $elezione), [
            'schede_valide' => 1,
            'schede_bianche' => 1,
            'schede_nulle' => 0,
            'preferenze' => [$candidature[1]->id => 1, $candidature[2]->id => 1],
        ])->assertSessionHas('success');

        $esito = Candidatura::query()->orderBy('posizione')->get();
        $this->assertSame(Elezione::STATO_SCRUTINIO, $elezione->fresh()->stato);
        // C ha 2 preferenze; A e B 1 ciascuno, B iscritto da più tempo
        $this->assertSame([$candidature[2]->id, $candidature[1]->id, $candidature[0]->id], $esito->pluck('id')->all());
        $this->assertSame([2, 1, 1], $esito->pluck('preferenze_totali')->all());
        $this->assertSame([true, true, false], $esito->pluck('eletta')->all());
    }

    public function test_scrutinio_rifiuta_numeri_incoerenti(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();

        // Preferenze in sala oltre schede valide × preferenze massime
        $this->actAsAdmin()->post(route('elezioni.scrutinio', $elezione), [
            'schede_valide' => 1,
            'preferenze' => [$candidature[0]->id => 2, $candidature[1]->id => 1],
        ])->assertSessionHas('error');

        // Schede oltre i presenti (3 presenti)
        $this->actAsAdmin()->post(route('elezioni.scrutinio', $elezione), [
            'schede_valide' => 2,
            'schede_bianche' => 2,
        ])->assertSessionHas('error');

        $this->assertSame(Elezione::STATO_VOTO, $elezione->fresh()->stato);
    }

    public function test_proclamazione_chiude_le_cariche_uscenti_e_crea_le_nuove(): void
    {
        $uscente = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $presidente = Carica::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $uscente->id,
            'ruolo' => 'Presidente',
            'inizio' => OraItaliana::giorno()->subYears(3)->toDateString(),
        ]);
        $revisore = Carica::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $uscente->id,
            'ruolo' => 'Revisore dei Conti',
            'inizio' => OraItaliana::giorno()->subYears(3)->toDateString(),
        ]);

        [$elezione, $candidature] = $this->elezioneAlVoto();
        $this->service->vota($elezione, $candidature[0]->socio, [$candidature[0]->socio_id => [$candidature[0]->id, $candidature[1]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);

        $this->actAsAdmin()->post(route('elezioni.proclama', $elezione))->assertSessionHas('success');

        $giornoElezione = $this->riunione->data_ora->copy()->startOfDay();
        $this->assertSame($giornoElezione->copy()->subDay()->toDateString(), $presidente->fresh()->fine->toDateString());
        $this->assertNull($revisore->fresh()->fine, 'Le cariche di altri organi restano');

        $nuove = Carica::query()->where('ruolo', 'Consigliere')->get();
        $this->assertEqualsCanonicalizing([$candidature[0]->socio_id, $candidature[1]->socio_id], $nuove->pluck('socio_id')->all());
        $this->assertSame($giornoElezione->toDateString(), $nuove[0]->inizio->toDateString());
        $this->assertSame($giornoElezione->copy()->addMonths(36)->subDay()->toDateString(), $nuove[0]->fine->toDateString());
        $this->assertSame(Elezione::STATO_PROCLAMATA, $elezione->fresh()->stato);

        // Proclamazione non ripetibile
        $this->expectException(ElezioneNonValidaException::class);
        $this->service->proclama($elezione->fresh());
    }

    public function test_risultati_nel_verbale(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();
        $this->service->vota($elezione, $candidature[0]->socio, [$candidature[0]->socio_id => [$candidature[0]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);
        $this->riunione->update(['stato' => Riunione::STATO_SVOLTA]);

        $this->actAsAdmin()->post(route('riunioni.genera-verbale', $this->riunione));

        $verbale = Verbale::query()->firstOrFail();
        $this->assertStringContainsString('Elezione Consiglio direttivo (2 posti, massimo 2 preferenze)', $verbale->deliberazioni);
        $this->assertStringContainsString("1. {$candidature[0]->socio->nome_completo}: 1 preferenze — eletto/a", $verbale->deliberazioni);
    }

    public function test_elezione_di_altra_associazione_non_accessibile(): void
    {
        $altra = Riunione::factory()->assemblea()->create();
        $elezione = Elezione::create([
            'associazione_id' => $altra->associazione_id,
            'riunione_id' => $altra->id,
            'organo' => 'direttivo',
            'posti' => 1,
            'max_preferenze' => 1,
            'candidature_dal' => OraItaliana::oggi()->toDateString(),
            'candidature_al' => OraItaliana::oggi()->toDateString(),
        ]);

        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertNotFound();
    }

    /**
     * Utente con il solo permesso sulle riunioni (segretario, presidente...):
     * può proclamare, ma non gestisce le cariche (CaricaPolicy::create).
     */
    private function gestoreRiunioni(): Utente
    {
        $permessi = [Permission::findOrCreate('riunioni.view', 'web'), Permission::findOrCreate('riunioni.update', 'web')];
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->givePermissionTo($permessi);
        // Con i permessi definiti non vale più il fallback per ruolo: l'admin li riceve come da RolesSeeder
        $this->admin->givePermissionTo($permessi);

        return $utente;
    }

    /**
     * @return array{0: Elezione, 1: list<Candidatura>}
     */
    private function elezioneScrutinata(): array
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();
        $this->service->vota($elezione, $candidature[0]->socio, [$candidature[0]->socio_id => [$candidature[0]->id, $candidature[1]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);

        return [$elezione->fresh(), $candidature];
    }

    public function test_proclamazione_di_chi_non_gestisce_le_cariche_resta_da_confermare_dall_admin(): void
    {
        $uscente = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $presidente = Carica::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $uscente->id,
            'ruolo' => 'Presidente',
            'inizio' => OraItaliana::giorno()->subYears(3)->toDateString(),
        ]);
        [$elezione, $candidature] = $this->elezioneScrutinata();
        $segretario = $this->gestoreRiunioni();

        // Il segretario proclama: eletti registrati, cariche invariate
        $this->actingAs($segretario)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('elezioni.proclama', $elezione))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'va confermato da un amministratore'));

        $elezione->refresh();
        $this->assertSame(Elezione::STATO_PROCLAMATA, $elezione->stato);
        $this->assertNull($elezione->cariche_confermate_at);
        $this->assertNull($presidente->fresh()->fine);
        $this->assertSame(0, Carica::query()->where('ruolo', 'Consigliere')->count());
        Notification::assertSentTo($this->admin, CaricheElezioneDaConfermareNotification::class);

        // Il segretario non può confermare le cariche
        $this->actingAs($segretario)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('elezioni.conferma-cariche', $elezione))
            ->assertForbidden();

        // L'admin vede il pulsante e conferma
        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertOk()->assertSee('Conferma le cariche');
        $this->actAsAdmin()->post(route('elezioni.conferma-cariche', $elezione))->assertSessionHas('success');

        $this->assertNotNull($elezione->fresh()->cariche_confermate_at);
        $this->assertNotNull($presidente->fresh()->fine);
        $this->assertEqualsCanonicalizing(
            [$candidature[0]->socio_id, $candidature[1]->socio_id],
            Carica::query()->where('ruolo', 'Consigliere')->pluck('socio_id')->all(),
        );

        // Seconda conferma: nessuna carica doppia
        $this->actAsAdmin()->post(route('elezioni.conferma-cariche', $elezione))->assertSessionHas('error');
        $this->assertSame(2, Carica::query()->where('ruolo', 'Consigliere')->count());
    }

    public function test_proclamazione_dell_admin_aggiorna_subito_le_cariche(): void
    {
        [$elezione] = $this->elezioneScrutinata();

        $this->actAsAdmin()->post(route('elezioni.proclama', $elezione))->assertSessionHas('success');

        $this->assertNotNull($elezione->fresh()->cariche_confermate_at);
        $this->assertSame(2, Carica::query()->where('ruolo', 'Consigliere')->count());
        Notification::assertNotSentTo($this->admin, CaricheElezioneDaConfermareNotification::class);
        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertOk()->assertDontSee('Conferma le cariche');
    }

    public function test_doppia_proclamazione_con_istanza_vecchia_non_duplica_le_cariche(): void
    {
        [$elezione] = $this->elezioneScrutinata();
        $copiaVecchia = $elezione->fresh();

        $this->service->proclama($elezione);

        try {
            // Secondo invio con l'elezione letta prima della proclamazione
            $this->service->proclama($copiaVecchia);
            $this->fail('Seconda proclamazione accettata');
        } catch (ElezioneNonValidaException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(2, Carica::query()->where('ruolo', 'Consigliere')->count());
    }

    public function test_scrutinio_rifiuta_preferenze_di_un_candidato_oltre_le_schede_valide(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto();

        // 2 schede valide × 2 preferenze = 4: il totale (3) sta nel limite,
        // ma un candidato non può avere più preferenze delle schede valide
        $this->actAsAdmin()->post(route('elezioni.scrutinio', $elezione), [
            'schede_valide' => 2,
            'preferenze' => [$candidature[0]->id => 3],
        ])->assertSessionHas('error', fn (string $m) => str_contains($m, 'più delle schede valide'));

        $this->assertSame(Elezione::STATO_VOTO, $elezione->fresh()->stato);
    }

    public function test_riunione_con_elezione_proclamata_non_si_elimina(): void
    {
        [$elezione] = $this->elezioneScrutinata();
        $this->service->proclama($elezione);

        $this->actAsAdmin()->delete(route('riunioni.destroy', $this->riunione))
            ->assertRedirect(route('riunioni.show', $this->riunione))
            ->assertSessionHas('error');

        $this->assertNotNull(Riunione::query()->find($this->riunione->id));
    }

    public function test_la_migration_segna_come_confermate_le_elezioni_gia_proclamate(): void
    {
        [$proclamata] = $this->elezioneScrutinata();
        $this->service->proclama($proclamata);
        $inCorso = $this->elezione();

        $migration = require database_path('migrations/2026_11_13_130000_add_cariche_confermate_at_to_elezioni_table.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($proclamata->fresh()->cariche_confermate_at, 'Le elezioni già proclamate restano come sono');
        $this->assertNull($inCorso->fresh()->cariche_confermate_at);
    }

    public function test_creazione_a_candidature_aperte_avvisa_i_soci_con_diritto_di_voto(): void
    {
        $elettore = $this->socio();
        $sospeso = Socio::factory()->sospeso()->create(['associazione_id' => $this->associazione->id]);
        $altraAssociazione = Socio::factory()->create();

        $this->actAsAdmin()->post(route('riunioni.elezioni.store', $this->riunione), [
            'organo' => 'direttivo',
            'posti' => 3,
            'max_preferenze' => 2,
            'durata_mandato_mesi' => 36,
            'candidature_dal' => OraItaliana::oggi()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(5)->toDateString(),
            'regola_parita' => 'anzianita_iscrizione',
        ])->assertSessionHas('success', fn (string $m) => str_contains($m, 'Avviso dell\'apertura inviato'));

        Notification::assertSentTo($elettore, ElezioneCandidatureAperteNotification::class, function ($notifica) use ($elettore) {
            $mail = $notifica->toMail($elettore);

            return str_contains($mail->subject, 'candidature aperte') && $mail->actionUrl === route('area-soci.assemblee');
        });
        Notification::assertNotSentTo($sospeso, ElezioneCandidatureAperteNotification::class);
        Notification::assertNotSentTo($altraAssociazione, ElezioneCandidatureAperteNotification::class);

        $elezione = Elezione::query()->firstOrFail();
        $this->assertNotNull($elezione->candidature_avvisate_at);

        // Una sola volta per elezione
        $this->assertSame(0, $this->service->avvisaCandidatureAperte($elezione));
        Notification::assertSentToTimes($elettore, ElezioneCandidatureAperteNotification::class, 1);
    }

    public function test_con_l_elenco_calcolato_avvisa_solo_gli_aventi_diritto(): void
    {
        $avente = $this->socio();
        $fuoriElenco = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->riunione->forceFill(['aventi_diritto_at' => now()])->save();
        RiunionePartecipante::query()->where('socio_id', $avente->id)->update(['avente_diritto_voto' => true]);

        $this->service->avvisaCandidatureAperte($this->elezione());

        Notification::assertSentTo($avente, ElezioneCandidatureAperteNotification::class);
        Notification::assertNotSentTo($fuoriElenco, ElezioneCandidatureAperteNotification::class);
    }

    public function test_il_comando_giornaliero_avvisa_il_primo_giorno_delle_candidature(): void
    {
        $elettore = $this->socio();
        $elezione = $this->elezione([
            'candidature_dal' => OraItaliana::giorno()->addDay()->toDateString(),
            'candidature_al' => OraItaliana::giorno()->addDays(3)->toDateString(),
        ]);

        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();
        Notification::assertNotSentTo($elettore, ElezioneCandidatureAperteNotification::class);

        $this->travel(1)->days();

        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();
        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();

        Notification::assertSentToTimes($elettore, ElezioneCandidatureAperteNotification::class, 1);
        $this->assertNotNull($elezione->fresh()->candidature_avvisate_at);
    }

    public function test_la_proclamazione_avvisa_i_soci_del_risultato(): void
    {
        [$elezione, $candidature] = $this->elezioneScrutinata();
        $elettore = $this->socio();

        $this->actAsAdmin()->post(route('elezioni.proclama', $elezione))->assertSessionHas('success');

        Notification::assertSentTo($elettore, ElezioneRisultatoNotification::class, function ($notifica) use ($elettore, $candidature) {
            $testo = implode("\n", $notifica->toMail($elettore)->introLines);

            return str_contains($testo, $candidature[0]->socio->nome_completo)
                && str_contains($testo, $candidature[1]->socio->nome_completo)
                && ! str_contains($testo, $candidature[2]->socio->nome_completo);
        });
        $this->assertNotNull($elezione->fresh()->risultato_avvisato_at);
        $this->assertSame(0, $this->service->avvisaRisultato($elezione->fresh()));
    }

    public function test_avvisi_non_partiti_si_ritentano_col_comando_giornaliero(): void
    {
        $elettore = $this->socio();
        $elezione = $this->elezione();
        [$proclamata] = $this->elezioneScrutinata();
        $fake = Notification::getFacadeRoot();

        // Invio che fallisce: l'avviso non risulta inviato
        Notification::swap(new class extends NotificationFake
        {
            public function send($notifiables, $notification)
            {
                throw new \RuntimeException('invio non riuscito');
            }
        });

        $this->assertSame(0, $this->service->avvisaCandidatureAperte($elezione));
        $this->service->proclama($proclamata);
        $this->assertNull($elezione->fresh()->candidature_avvisate_at);
        $this->assertNull($proclamata->fresh()->risultato_avvisato_at);

        Notification::swap($fake);
        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();
        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();

        Notification::assertSentToTimes($elettore, ElezioneCandidatureAperteNotification::class, 1);
        Notification::assertSentToTimes($elettore, ElezioneRisultatoNotification::class, 1);
        $this->assertNotNull($elezione->fresh()->candidature_avvisate_at);
        $this->assertNotNull($proclamata->fresh()->risultato_avvisato_at);
    }

    public function test_la_migration_non_manda_il_risultato_delle_elezioni_gia_proclamate(): void
    {
        [$elezione] = $this->elezioneScrutinata();
        $elettore = $this->socio();
        $this->service->proclama($elezione);
        Elezione::query()->whereKey($elezione->id)->update(['risultato_avvisato_at' => null]);
        Notification::fake();

        $migration = require database_path('migrations/2026_12_02_100000_add_ballottaggio_liste_avvisi_to_elezioni.php');
        $migration->down();
        $migration->up();

        $this->assertNotNull($elezione->fresh()->risultato_avvisato_at);
        $this->artisan('elezioni:avvisa-candidature')->assertSuccessful();
        Notification::assertNotSentTo($elettore, ElezioneRisultatoNotification::class);
    }

    /**
     * Elezione con la regola "ballottaggio" scrutinata con A a 2 preferenze e
     * B e C a 1 per 2 posti: parità sull'ultimo posto.
     *
     * @return array{0: Elezione, 1: list<Candidatura>, 2: Socio, 3: Socio}
     */
    private function elezioneInBallottaggio(): array
    {
        [$elezione, $candidature] = $this->elezioneAlVoto(3, ['regola_parita' => 'ballottaggio']);
        $primo = $this->socio(presente: true);
        $secondo = $this->socio(presente: true);

        $this->service->vota($elezione, $primo, [$primo->id => [$candidature[0]->id, $candidature[1]->id]]);
        $this->service->vota($elezione, $secondo, [$secondo->id => [$candidature[0]->id, $candidature[2]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);

        return [$elezione->fresh(), $candidature, $primo, $secondo];
    }

    public function test_parita_sull_ultimo_posto_va_al_ballottaggio(): void
    {
        [$elezione, $candidature, $primo, $secondo] = $this->elezioneInBallottaggio();

        $this->assertSame(Elezione::STATO_BALLOTTAGGIO, $elezione->stato);
        $this->assertSame(1, $elezione->posti_ballottaggio);
        $this->assertTrue($candidature[0]->fresh()->eletta);
        foreach ([$candidature[1], $candidature[2]] as $pari) {
            $this->assertTrue($pari->fresh()->in_ballottaggio);
            $this->assertFalse($pari->fresh()->eletta);
        }

        // Con la parità aperta non si proclama
        try {
            $this->service->proclama($elezione);
            $this->fail('Proclamazione con il ballottaggio da fare');
        } catch (ElezioneNonValidaException) {
            $this->addToAssertionCount(1);
        }

        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertOk()->assertSee('Apri il ballottaggio');
        $this->actAsAdmin()->post(route('elezioni.apri-ballottaggio', $elezione))->assertSessionHas('success');

        $elezione->refresh();
        $this->assertSame(Elezione::STATO_VOTO, $elezione->stato);
        $this->assertSame(2, $elezione->turno);
        $this->assertSame(1, $elezione->maxPreferenzeTurno());

        // Sulla scheda del ballottaggio solo i candidati a pari preferenze
        $this->actingAs($primo, 'socio')
            ->get(route('area-soci.assemblee.show', $this->riunione))
            ->assertOk()
            ->assertSee('ballottaggio')
            ->assertSee($candidature[1]->socio->nome_completo)
            ->assertDontSee($candidature[0]->socio->nome_completo);

        // Chi ha votato al primo turno vota anche al ballottaggio, una volta
        $this->actingAs($primo, 'socio')
            ->post(route('area-soci.elezioni.vota', $elezione), ['schede' => [$primo->id => ['bianca', $candidature[2]->id]]])
            ->assertSessionHas('success');
        $this->actingAs($primo, 'socio')
            ->post(route('area-soci.elezioni.vota', $elezione), ['schede' => [$primo->id => ['bianca', $candidature[2]->id]]])
            ->assertSessionHas('error');

        foreach ([[$candidature[0]->id], [$candidature[1]->id, $candidature[2]->id]] as $nonValida) {
            try {
                $this->service->vota($elezione, $secondo, [$secondo->id => $nonValida]);
                $this->fail('Scheda del ballottaggio non valida accettata');
            } catch (ElezioneNonValidaException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->service->vota($elezione, $secondo, [$secondo->id => [$candidature[2]->id]]);
        $this->assertSame(2, SchedaElezione::query()->where('turno', 2)->count());

        // Le schede online ricevute sono solo quelle del ballottaggio
        $this->actAsAdmin()->get(route('elezioni.show', $elezione))
            ->assertOk()
            ->assertViewHas('schedeOnline', 2);

        // Una scheda cartacea per B: C vince 2 a 1
        $this->actAsAdmin()->post(route('elezioni.scrutinio', $elezione), [
            'schede_valide' => 1,
            'preferenze' => [$candidature[1]->id => 1],
        ])->assertSessionHas('success');

        $elezione->refresh();
        $this->assertSame(Elezione::STATO_SCRUTINIO, $elezione->stato);
        $this->assertTrue($candidature[2]->fresh()->eletta);
        $this->assertFalse($candidature[1]->fresh()->eletta);
        $this->assertSame(2, $candidature[2]->fresh()->preferenze_ballottaggio);
        $this->assertSame([1, 2, 3], Candidatura::query()->orderBy('posizione')->pluck('posizione')->all());
        $this->assertSame($candidature[2]->id, Candidatura::query()->where('posizione', 2)->value('id'));

        $verbale = $this->service->testoVerbale($elezione);
        $this->assertStringContainsString('ballottaggio per 1 posto', $verbale);
        $this->assertStringContainsString("{$candidature[2]->socio->nome_completo}: 1 preferenze (2 al ballottaggio) — eletto/a", $verbale);

        $this->service->proclama($elezione);
        $this->assertEqualsCanonicalizing(
            [$candidature[0]->socio_id, $candidature[2]->socio_id],
            Carica::query()->where('ruolo', 'Consigliere')->pluck('socio_id')->all(),
        );
    }

    public function test_parita_anche_al_ballottaggio_prevale_l_anzianita_di_iscrizione(): void
    {
        [$elezione, $candidature, $primo, $secondo] = $this->elezioneInBallottaggio();
        $candidature[1]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(1)->toDateString()]);
        $candidature[2]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(6)->toDateString()]);

        $this->service->apriBallottaggio($elezione);
        $this->service->vota($elezione, $primo, [$primo->id => [$candidature[1]->id]]);
        $this->service->vota($elezione, $secondo, [$secondo->id => [$candidature[2]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);

        $this->assertTrue($candidature[2]->fresh()->eletta);
        $this->assertFalse($candidature[1]->fresh()->eletta);
        $this->assertSame(Elezione::STATO_SCRUTINIO, $elezione->fresh()->stato);
    }

    public function test_ballottaggio_senza_voti_assegna_il_posto_per_anzianita(): void
    {
        [$elezione, $candidature] = $this->elezioneInBallottaggio();
        $candidature[1]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(6)->toDateString()]);
        $candidature[2]->socio->update(['data_iscrizione' => OraItaliana::giorno()->subYears(1)->toDateString()]);

        $this->service->apriBallottaggio($elezione);
        // Nessuna scheda online, solo schede bianche in sala: 0 a 0
        $this->service->scrutina($elezione, [], 0, 1, 0);

        $this->assertTrue($candidature[1]->fresh()->eletta);
        $this->assertFalse($candidature[2]->fresh()->eletta);
        $this->assertSame(0, $candidature[1]->fresh()->preferenze_ballottaggio);
        $this->assertSame(2, Candidatura::query()->where('eletta', true)->count());
    }

    public function test_rollback_della_migration_del_ballottaggio_con_voti_al_secondo_turno(): void
    {
        [$elezione, $candidature, $primo] = $this->elezioneInBallottaggio();
        $this->service->apriBallottaggio($elezione);
        $this->service->vota($elezione, $primo, [$primo->id => [$candidature[1]->id]]);

        $migration = require database_path('migrations/2026_12_02_100000_add_ballottaggio_liste_avvisi_to_elezioni.php');
        $migration->down();

        $this->assertSame(2, DB::table('votanti_elezione')->count());
        $this->assertSame(2, DB::table('schede_elezione')->count());

        $migration->up();
        $this->assertSame(2, DB::table('votanti_elezione')->where('turno', 1)->count());
    }

    public function test_senza_parita_sull_ultimo_posto_niente_ballottaggio(): void
    {
        [$elezione, $candidature] = $this->elezioneAlVoto(3, ['regola_parita' => 'ballottaggio']);
        $elettore = $this->socio(presente: true);
        // A e B a pari preferenze ma entrambi eletti: la parità non decide nulla
        $this->service->vota($elezione, $elettore, [$elettore->id => [$candidature[0]->id, $candidature[1]->id]]);
        $this->service->scrutina($elezione, [], 0, 0, 0);

        $this->assertSame(Elezione::STATO_SCRUTINIO, $elezione->fresh()->stato);
        $this->assertNull($elezione->fresh()->posti_ballottaggio);
        $this->assertSame(0, Candidatura::query()->where('in_ballottaggio', true)->count());
        $this->assertSame(2, Candidatura::query()->where('eletta', true)->count());
    }

    public function test_liste_dei_candidati_sulla_scheda(): void
    {
        $elezione = $this->elezione();
        $this->socio(['numero_socio' => 'L-1'], presente: true);
        $autocandidato = $this->socio(presente: true);

        $this->actAsAdmin()
            ->post(route('elezioni.candidature.store', $elezione), ['codice' => 'L-1', 'lista' => 'Insieme', 'accettata' => 1])
            ->assertSessionHas('success');
        $this->actingAs($autocandidato, 'socio')
            ->post(route('area-soci.elezioni.candida', $elezione), ['lista' => '  Futuro  '])
            ->assertSessionHas('success');

        $this->assertEqualsCanonicalizing(['Insieme', 'Futuro'], Candidatura::query()->pluck('lista')->all());
        $this->actAsAdmin()->get(route('elezioni.show', $elezione))->assertSee('Insieme')->assertSee('Futuro');

        $this->service->apriVoto($elezione);
        $this->actingAs($autocandidato, 'socio')
            ->get(route('area-soci.assemblee.show', $this->riunione))
            ->assertOk()
            ->assertSeeInOrder(['Lista: Futuro', 'Lista: Insieme']);
    }

    public function test_stessa_lista_scritta_in_modo_diverso_resta_un_solo_gruppo(): void
    {
        $elezione = $this->elezione();
        $this->candida($elezione, 'Insieme  per il Futuro');
        $this->candida($elezione, ' insieme per   il futuro ');
        $this->candida($elezione, 'Altra');

        $this->assertEqualsCanonicalizing(
            ['Insieme per il Futuro', 'Insieme per il Futuro', 'Altra'],
            Candidatura::query()->pluck('lista')->all(),
        );
    }

    private function candida(Elezione $elezione, string $lista): Candidatura
    {
        return $this->service->candida($elezione, $this->socio(), 'segreteria', null, accettata: true, lista: $lista);
    }
}
