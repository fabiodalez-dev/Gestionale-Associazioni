<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Convocato;
use App\Models\Convocazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\TesseramentoSportivo;
use App\Models\Tutela;
use App\Models\Utente;
use App\Notifications\Asd\ConvocazioneNotification;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\Convocazioni;
use App\Services\Privacy\DatiPersonali;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/** Squadre, convocazioni, risposte di atleti e tutori, promemoria e distinta. */
class SquadreTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Squadra $squadra;

    private Socio $mister;

    private Socio $adulto;

    private Socio $minore;

    private Account $tutore;

    private Tutela $tutela;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // Le 10 in Italia
        Carbon::setTestNow('2027-02-02 09:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        $this->squadra = Squadra::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Under 14']);
        $this->mister = $this->membro('Mister', SquadraMembro::ALLENATORE);
        $this->adulto = $this->membro('Grandi');
        $this->minore = $this->membro('Piccoli', altro: ['data_nascita' => '2014-05-05']);
        $this->tutore = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->tutela = Tutela::query()->create(['associazione_id' => $this->associazione->id, 'account_id' => $this->tutore->id, 'socio_id' => $this->minore->id, 'valida_dal' => '2026-01-01', 'verificata_at' => now()]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function membro(string $cognome, ?string $ruolo = SquadraMembro::ATLETA, array $altro = []): Socio
    {
        $socio = Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'cognome' => $cognome, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1995-01-01', 'password_hash' => 'Password-di-prova-1']);
        if ($ruolo !== null) {
            SquadraMembro::query()->create(['associazione_id' => $this->associazione->id, 'squadra_id' => $this->squadra->id, 'socio_id' => $socio->id, 'ruolo' => $ruolo]);
        }

        return $socio;
    }

    private function comeSegreteria(?Associazione $associazione = null): Utente
    {
        $associazione ??= $this->associazione;
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        app()->forgetInstance('tenant.pubblico');
        $this->actingAs($admin, 'web')->withSession(['associazione_id' => $associazione->id]);

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $altro
     * @return array<string, mixed>
     */
    private function dati(array $altro = []): array
    {
        return $altro + ['titolo' => 'Contro il Borgo', 'luogo' => 'Palestra', 'inizio' => '2027-02-10T15:00', 'ritrovo' => '2027-02-10T14:00', 'rispondi_entro' => '2027-02-08', 'soci' => [$this->adulto->id, $this->minore->id]];
    }

    private function gara(): Convocazione
    {
        $this->actingAs($this->mister, 'socio')->post("/area-soci/squadre/{$this->squadra->id}", $this->dati())->assertSessionHasNoErrors();

        return Convocazione::query()->withoutGlobalScopes()->latest('inizio')->firstOrFail();
    }

    private function convocato(Socio $socio): Convocato
    {
        return Convocato::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->sole();
    }

    public function test_la_segreteria_crea_la_squadra_e_convoca(): void
    {
        $this->comeSegreteria();
        $this->post('/squadre', ['nome' => 'Prima squadra', 'disciplina' => 'Calcio'])->assertSessionHasNoErrors();
        $squadra = Squadra::query()->where('nome', 'Prima squadra')->sole();
        $this->post("/squadre/{$squadra->id}/membri", ['socio_id' => $this->adulto->id, 'ruolo' => 'atleta', 'maglia' => 9])->assertSessionHasNoErrors();
        $this->post("/squadre/{$squadra->id}/membri", ['socio_id' => $this->adulto->id, 'ruolo' => 'atleta'])->assertSessionHasErrors('socio_id');
        $estraneo = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->post("/squadre/{$squadra->id}/membri", ['socio_id' => $estraneo->id, 'ruolo' => 'atleta'])->assertSessionHasErrors('socio_id');
        $this->get('/squadre')->assertOk()->assertSee('Prima squadra');
        $this->get("/squadre/{$squadra->id}")->assertOk()->assertSee('Grandi')->assertSee('Certificato mancante')->assertSee('Senza tesseramento sportivo');

        // Fuori dalla squadra, nel passato, termine dopo la gara
        $url = "/squadre/{$squadra->id}/convocazioni";
        $this->post($url, $this->dati())->assertSessionHasErrors();
        $solo = ['soci' => [$this->adulto->id]];
        $this->post($url, $this->dati($solo + ['inizio' => '2027-02-02T09:30', 'ritrovo' => null, 'rispondi_entro' => '2027-02-02']))->assertSessionHasErrors('inizio');
        $this->post($url, $this->dati($solo + ['rispondi_entro' => '2027-02-11']))->assertSessionHasErrors('rispondi_entro');
        $this->post($url, $this->dati(['soci' => []]))->assertSessionHasErrors('soci');
        $this->post($url, $this->dati($solo))->assertSessionHasNoErrors();
        Notification::assertSentToTimes($this->adulto, ConvocazioneNotification::class, 1);
        $gara = $squadra->convocazioni()->sole();
        $this->get("/convocazioni/{$gara->id}")->assertOk()->assertSee('Contro il Borgo')->assertSee('Non ha risposto');
        $this->delete("/squadre/{$squadra->id}")->assertSessionHas('error');

        // Un'altra associazione non vede nulla
        $this->comeSegreteria(tap(Associazione::factory()->create(), fn (Associazione $a) => $a->asd()->aggiorna(['attiva' => true])));
        $this->get("/squadre/{$squadra->id}")->assertNotFound();
        $this->get("/convocazioni/{$gara->id}")->assertNotFound();
        $this->get('/squadre')->assertOk()->assertDontSee('Prima squadra');
    }

    public function test_perimetro_di_sede_e_permesso_sui_documenti(): void
    {
        $gara = $this->gara();
        $centro = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $nord = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $this->adulto->update(['sede_id' => $nord->id]);
        Socio::query()->withoutGlobalScopes()->whereKeyNot($this->adulto->id)->update(['sede_id' => $centro->id]);
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => 'operatore', 'limitato_sedi' => true]);
        $utente->givePermissionTo(['corsi.view', 'corsi.create', 'corsi.update', 'corsi.delete']);
        $utente->sedi()->attach($centro->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente->fresh(), 'web')->withSession(['associazione_id' => $this->associazione->id]);

        $this->get("/squadre/{$this->squadra->id}")->assertOk()->assertDontSee('Grandi')->assertDontSee('Certificato mancante')->assertSee('Senza tesseramento sportivo');
        $this->put("/squadre/{$this->squadra->id}", ['nome' => 'Rubata'])->assertForbidden();
        $this->post("/squadre/{$this->squadra->id}/convocazioni", $this->dati())->assertForbidden();
        $this->post("/convocazioni/{$gara->id}/annulla")->assertForbidden();
        $this->adulto->update(['sede_id' => $centro->id]);
        $this->put("/squadre/{$this->squadra->id}", ['nome' => 'Under 15', 'attiva' => '1'])->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_risponde_l_atleta_e_per_il_minore_il_tutore(): void
    {
        $gara = $this->gara();
        Notification::assertSentToTimes($this->adulto, ConvocazioneNotification::class, 1);
        $this->assertCount(1, Notification::sent(new AnonymousNotifiable, ConvocazioneNotification::class, fn ($n, $canali, $chi): bool => $n->perTutore && $chi->routes['mail'] === $this->tutore->email && str_contains((string) $n->link, $this->tutela->id)));

        $sua = $this->convocato($this->adulto);
        $del_minore = $this->convocato($this->minore);
        $this->actingAs($this->adulto, 'socio')->get('/area-soci/squadre')->assertOk()->assertSee('Contro il Borgo')->assertDontSee('Le squadre che segui');
        $this->post("/area-soci/convocati/{$del_minore->id}", ['stato' => 'presente'])->assertNotFound();
        $this->post("/area-soci/convocati/{$sua->id}", ['stato' => 'forse'])->assertSessionHasErrors('stato');
        $this->post("/area-soci/convocati/{$sua->id}", ['stato' => 'assente', 'motivo' => 'Lavoro'])->assertSessionHasNoErrors();
        $this->assertSame([Convocato::ASSENTE, 'Lavoro', $this->adulto->nome_completo], [$sua->fresh()->stato, $sua->fresh()->motivo, $sua->fresh()->risposto_da]);

        // Il minore vede la gara ma risponde il tutore
        $this->actingAs($this->minore, 'socio')->get('/area-soci/squadre')->assertOk()->assertSee('fa da tutore');
        $this->post("/area-soci/convocati/{$del_minore->id}", ['stato' => 'presente'])->assertNotFound();

        $url = "/a/{$this->associazione->slug}/account/tutele/{$this->tutela->id}/convocazioni";
        $this->actingAs($this->tutore, 'account')->get($url)->assertOk()->assertSee('Contro il Borgo');
        $this->post("{$url}/{$sua->id}", ['stato' => 'presente'])->assertNotFound();
        $this->post("{$url}/{$del_minore->id}", ['stato' => 'presente'])->assertSessionHasNoErrors();
        $this->assertSame(Convocato::PRESENTE, $del_minore->fresh()->stato);

        // Tutela revocata: niente più accesso
        $this->tutela->update(['revocata_at' => now()]);
        $this->get($url)->assertNotFound();

        // A gara iniziata (le 15 in Italia) non si risponde più
        Carbon::setTestNow('2027-02-10 14:05:00');
        $this->actingAs($this->adulto, 'socio')->post("/area-soci/convocati/{$sua->id}", ['stato' => 'presente'])->assertSessionHasErrors('convocazione');
        $this->assertSame(Convocato::ASSENTE, $sua->fresh()->stato);
        $this->assertNotNull($gara->fresh());
    }

    public function test_solo_lo_staff_della_squadra_convoca_dall_area_soci(): void
    {
        $gara = $this->gara();
        $this->actingAs($this->mister, 'socio')->get('/area-soci/squadre')->assertOk()->assertSee('Le squadre che segui');
        $this->get("/area-soci/squadre/{$this->squadra->id}")->assertOk()->assertSee('Certificato mancante');
        $this->get("/area-soci/convocazioni/{$gara->id}")->assertOk()->assertSee('Piccoli');
        $this->post("/area-soci/convocazioni/{$gara->id}/convocati/{$this->convocato($this->adulto)->id}", ['stato' => 'presente'])->assertSessionHasNoErrors();
        $this->assertSame($this->mister->nome_completo, $this->convocato($this->adulto)->risposto_da);

        $collega = $this->membro('Collega', null);
        $altra = Squadra::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Altra']);
        SquadraMembro::query()->create(['associazione_id' => $this->associazione->id, 'squadra_id' => $altra->id, 'socio_id' => $collega->id, 'ruolo' => SquadraMembro::DIRIGENTE]);
        foreach ([$this->adulto, $collega] as $chi) {
            $this->actingAs($chi, 'socio')->get("/area-soci/squadre/{$this->squadra->id}")->assertNotFound();
            $this->get("/area-soci/convocazioni/{$gara->id}")->assertNotFound();
            $this->get("/area-soci/convocazioni/{$gara->id}/distinta/pdf")->assertNotFound();
            $this->post("/area-soci/convocazioni/{$gara->id}/annulla")->assertNotFound();
        }
        $this->squadra->update(['attiva' => false]);
        $this->actingAs($this->mister, 'socio')->get("/area-soci/squadre/{$this->squadra->id}")->assertNotFound();
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($this->mister->fresh(), 'socio')->get('/area-soci/squadre')->assertNotFound();
    }

    public function test_se_cambia_l_orario_si_risponde_di_nuovo(): void
    {
        $gara = $this->gara();
        $this->convocato($this->adulto)->update(['stato' => Convocato::PRESENTE, 'risposto_da' => 'x', 'risposto_il' => now()]);
        $nuovo = $this->membro('Nuovi');
        $this->actingAs($this->mister, 'socio')->put("/area-soci/convocazioni/{$gara->id}", $this->dati(['note' => 'Maglia bianca', 'soci' => [$nuovo->id]]))->assertSessionHasNoErrors();
        $this->assertSame(Convocato::PRESENTE, $this->convocato($this->adulto)->stato);
        Notification::assertSentToTimes($this->adulto, ConvocazioneNotification::class, 1);
        Notification::assertSentToTimes($nuovo, ConvocazioneNotification::class, 1);

        $this->put("/area-soci/convocazioni/{$gara->id}", $this->dati(['inizio' => '2027-02-10T17:00', 'soci' => []]))->assertSessionHasNoErrors();
        $this->assertSame(Convocato::IN_ATTESA, $this->convocato($this->adulto)->stato);
        Notification::assertSentTo($this->adulto, ConvocazioneNotification::class, fn ($n): bool => $n->esito === ConvocazioneNotification::CAMBIATA);

        $this->post("/area-soci/convocazioni/{$gara->id}/annulla")->assertSessionHasNoErrors();
        $this->post("/area-soci/convocazioni/{$gara->id}/annulla")->assertSessionHasErrors('convocazione');
        Notification::assertSentTo($nuovo, ConvocazioneNotification::class, fn ($n): bool => $n->esito === ConvocazioneNotification::ANNULLATA);
        $this->assertSame(0, app(Convocazioni::class)->promemoria());
    }

    public function test_promemoria_a_chi_tace_uno_al_giorno_fino_al_termine(): void
    {
        $this->gara();
        $this->convocato($this->adulto)->update(['stato' => Convocato::PRESENTE]);
        $servizio = app(Convocazioni::class);
        Carbon::setTestNow('2027-02-05 08:10:00');
        $this->assertSame(0, $servizio->promemoria());
        Carbon::setTestNow('2027-02-06 08:10:00');
        $this->artisan('convocazioni:promemoria')->assertSuccessful();
        $this->assertSame(0, $servizio->promemoria());
        Carbon::setTestNow('2027-02-08 08:10:00');
        $this->assertSame(1, $servizio->promemoria());
        Carbon::setTestNow('2027-02-09 08:10:00');
        $this->assertSame(0, $servizio->promemoria());
        $promemoria = fn ($n): bool => $n->esito === ConvocazioneNotification::PROMEMORIA;
        Notification::assertNotSentTo($this->adulto, ConvocazioneNotification::class, $promemoria);
        $this->assertCount(2, Notification::sent(new AnonymousNotifiable, ConvocazioneNotification::class, $promemoria));
    }

    public function test_avvisi_al_giorno_della_gara_distinta_e_risultato(): void
    {
        $tessera = TesseramentoSportivo::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->adulto->id, 'ente_nome' => 'Ente', 'qualifica_sportiva' => 'atleta', 'numero_tessera' => 'T-1', 'stagione' => 2026, 'data_inizio' => '2026-09-01', 'data_scadenza' => '2027-02-09']);
        $servizio = app(Convocazioni::class);
        $gara = $this->gara();
        $giorno = $gara->inizio->toImmutable();
        $this->assertNotContains('Senza tesseramento sportivo', $servizio->avvisi($this->adulto));
        $this->assertContains('Senza tesseramento sportivo', $servizio->avvisi($this->adulto, $giorno));
        $tessera->update(['data_scadenza' => '2027-08-31']);
        $this->assertNotContains('Senza tesseramento sportivo', $servizio->avvisi($this->adulto, $giorno));

        $this->convocato($this->adulto)->update(['stato' => Convocato::PRESENTE]);
        $pdf = $this->actingAs($this->mister, 'socio')->get("/area-soci/convocazioni/{$gara->id}/distinta/pdf")->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());

        $this->post("/area-soci/convocazioni/{$gara->id}/risultato", ['risultato' => '3-1'])->assertSessionHasErrors('risultato');
        Carbon::setTestNow('2027-02-10 16:00:00');
        $this->post("/area-soci/convocazioni/{$gara->id}/risultato", ['risultato' => '3-1'])->assertSessionHasNoErrors();
        $this->get('/area-soci/squadre')->assertOk();
        $this->assertSame('3-1', $gara->fresh()->risultato);
    }

    public function test_uscita_dalla_squadra_unione_ed_esportazione(): void
    {
        $gara = $this->gara();
        $doppio = $this->membro('Grandi', null);
        $dati = app(DatiPersonali::class)->socio($this->adulto->fresh());
        $this->assertSame('Under 14', $dati['squadre'][0]['squadra']);
        $this->assertSame('Contro il Borgo', $dati['convocazioni'][0]['gara']);

        $admin = $this->comeSegreteria();
        app(MergeSociService::class)->merge($doppio, $this->adulto, $admin);
        $this->assertSame($gara->id, $this->convocato($doppio)->convocazione_id);

        $membro = SquadraMembro::query()->withoutGlobalScopes()->where('socio_id', $doppio->id)->sole();
        $this->delete("/squadre/{$this->squadra->id}/membri/{$membro->id}")->assertSessionHasNoErrors();
        $this->assertSame(0, Convocato::query()->withoutGlobalScopes()->where('socio_id', $doppio->id)->count());
        $this->assertSame(1, Convocato::query()->withoutGlobalScopes()->count());
    }

    public function test_chi_e_nel_cestino_o_non_gioca_piu(): void
    {
        $gara = $this->gara();
        $terzo = $this->membro('Terzini');
        $this->put("/area-soci/convocazioni/{$gara->id}", $this->dati(['soci' => [$terzo->id]]))->assertSessionHasNoErrors();
        Convocato::query()->withoutGlobalScopes()->update(['stato' => Convocato::PRESENTE]);
        SquadraMembro::query()->withoutGlobalScopes()->where('socio_id', $terzo->id)->update(['ruolo' => SquadraMembro::DIRIGENTE]);
        $this->adulto->delete();

        $url = "/area-soci/convocazioni/{$gara->id}";
        $this->get($url)->assertOk()->assertDontSee('Grandi')->assertSee('Non è più tra gli atleti')->assertSee('(2 su 2)');
        $this->get("/area-soci/squadre/{$this->squadra->id}")->assertOk();
        $this->minore->update(['stato' => Socio::STATO_RADIATO]);
        $this->get($url)->assertOk()->assertSee('Non è più socio');
        $visti = [];
        View::composer('asd.squadre.pdf.distinta', function (\Illuminate\View\View $vista) use (&$visti): void {
            $visti[] = [$vista->getData()['atleti']->pluck('socio.cognome')->all(), $vista->getData()['staff']->pluck('socio.cognome')->all()];
        });
        $this->get("{$url}/distinta/pdf")->assertOk();
        // A gara iniziata resta chi c'era, una volta sola
        Carbon::setTestNow('2027-02-10 16:00:00');
        $this->get("{$url}/distinta/pdf")->assertOk();
        $this->assertSame([[], ['Mister', 'Terzini']], $visti[0]);
        $this->assertSame([['Piccoli', 'Terzini'], ['Mister']], $visti[1]);
    }

    public function test_la_risposta_della_scheda_doppia_non_si_perde(): void
    {
        $doppio = $this->membro('Grandi');
        $gara = $this->gara();
        $this->put("/area-soci/convocazioni/{$gara->id}", $this->dati(['soci' => [$doppio->id]]))->assertSessionHasNoErrors();
        $this->convocato($doppio)->update(['stato' => Convocato::ASSENTE, 'motivo' => 'Lavoro', 'risposto_da' => 'x', 'risposto_il' => now()]);
        app(MergeSociService::class)->merge($this->adulto, $doppio, $this->comeSegreteria());
        $this->assertSame([Convocato::ASSENTE, 'Lavoro'], [$this->convocato($this->adulto)->stato, $this->convocato($this->adulto)->motivo]);
        $this->assertSame(0, Convocato::query()->withoutGlobalScopes()->where('socio_id', $doppio->id)->count());
        $this->assertSame(0, SquadraMembro::query()->withoutGlobalScopes()->where('socio_id', $doppio->id)->count());
    }

    public function test_stessa_email_per_tutore_e_minore(): void
    {
        $this->minore->update(['email' => mb_strtoupper($this->tutore->email)]);
        $this->gara();
        Notification::assertNotSentTo($this->minore, ConvocazioneNotification::class);
        $this->assertCount(1, Notification::sent(new AnonymousNotifiable, ConvocazioneNotification::class, fn ($n): bool => $n->link !== null));

        // Modalità sportiva spenta: niente promemoria
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        Carbon::setTestNow('2027-02-07 08:10:00');
        $this->assertSame(0, app(Convocazioni::class)->promemoria());
        $this->associazione->fresh()->asd()->aggiorna(['attiva' => true]);
        $this->assertSame(2, app(Convocazioni::class)->promemoria());
    }
}
