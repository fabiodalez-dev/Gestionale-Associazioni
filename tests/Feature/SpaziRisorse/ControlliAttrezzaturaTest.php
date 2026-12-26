<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\ControlloAttrezzatura;
use App\Models\Esercizio;
use App\Models\InterventoAttrezzatura;
use App\Models\Movimento;
use App\Models\PrestitoAttrezzatura;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Notifications\SpaziRisorse\ControlliInScadenzaNotification;
use App\Services\Economia\PrimaNotaService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Controlli periodici, interventi, uscita in prima nota, promemoria e beni fermi. */
class ControlliAttrezzaturaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Attrezzatura $pulmino;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-03-10 09:00:00');
        Storage::fake('media_private');
        Notification::fake();
        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->utente('admin_associazione');
        $this->pulmino = $this->bene('Pulmino');
        $this->come($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function utente(string $ruolo, array $altro = []): Utente
    {
        $fabbrica = $ruolo === 'admin_associazione' ? Utente::factory()->adminAssociazione() : Utente::factory();
        $utente = $fabbrica->create($altro + ['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo === 'admin_associazione' ? $ruolo : 'operatore']);
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function bene(string $nome, array $altro = []): Attrezzatura
    {
        return Attrezzatura::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'nome' => $nome, 'quantita' => 1]);
    }

    /** @param  array<string, mixed>  $altro */
    private function controllo(array $altro = [], ?Attrezzatura $bene = null): ControlloAttrezzatura
    {
        $bene ??= $this->pulmino;

        return $bene->controlli()->create($altro + ['associazione_id' => $bene->associazione_id, 'tipo' => 'Revisione', 'ogni_mesi' => 24, 'prossima_data' => '2027-03-31']);
    }

    private function urlInterventi(?Attrezzatura $bene = null): string
    {
        return route('attrezzature.interventi.store', $bene ?? $this->pulmino);
    }

    public function test_dal_controllo_all_intervento_alla_prossima_scadenza(): void
    {
        $this->post(route('attrezzature.controlli.store', $this->pulmino), [
            'tipo' => 'Revisione', 'ogni_mesi' => 24, 'prossima_data' => '2027-03-31', 'fornitore' => 'Officina Verdi', 'costo_previsto' => '79,02', 'promemoria_giorni' => 30,
        ])->assertRedirect(route('attrezzature.show', $this->pulmino))->assertSessionHasNoErrors();
        $controllo = ControlloAttrezzatura::query()->sole();
        $this->assertSame([$this->associazione->id, '79.02'], [$controllo->associazione_id, $controllo->costo_previsto]);
        $this->get(route('scadenzario.index', ['tipo' => 'attrezzatura']))->assertOk()->assertSee('Revisione — Pulmino')->assertSee('31/03/2027')->assertSee(route('attrezzature.show', $this->pulmino));

        $dati = ['controllo_id' => $controllo->id, 'data' => '2027-03-08', 'costo' => '85,50', 'nota' => 'Cambiate le gomme', 'metodo' => 'bonifico', 'file' => UploadedFile::fake()->create('fattura.pdf', 20, 'application/pdf')];
        $this->post($this->urlInterventi(), $dati)->assertRedirect(route('attrezzature.show', $this->pulmino))->assertSessionHasNoErrors();

        $this->assertSame('2029-03-08', $controllo->refresh()->prossima_data->toDateString());
        $intervento = InterventoAttrezzatura::query()->sole();
        $this->assertSame(['Revisione', '85.50', $this->admin->nome_completo], [$intervento->descrizione, $intervento->costo, $intervento->registrato_da]);
        $this->assertCount(1, $intervento->getMedia('allegati'));
        $uscita = Movimento::query()->sole();
        $this->assertSame(
            [Movimento::TIPO_USCITA, '85.50', '2027-03-08', 'Revisione — Pulmino', 'bonifico', PrimaNotaService::CATEGORIA_ATTREZZATURE],
            [$uscita->tipo, $uscita->importo, $uscita->data->toDateString(), $uscita->descrizione, $uscita->metodo, $uscita->categoria?->nome],
        );

        // Doppio invio: nessun doppione, né dell'intervento né dell'uscita
        $this->post($this->urlInterventi(), ['file' => null] + $dati)->assertSessionHasErrors('data');
        $this->assertSame([1, 1], [InterventoAttrezzatura::query()->count(), Movimento::query()->count()]);

        // Nello scadenzario resta solo la data nuova
        $this->get(route('scadenzario.index', ['tipo' => 'attrezzatura', 'dal' => '2027-01-01', 'al' => '2030-01-01']))->assertSee('08/03/2029')->assertDontSee('31/03/2027');
        $this->get(route('attrezzature.show', $this->pulmino))->assertOk()->assertSee('Officina Verdi')->assertSee('Cambiate le gomme')->assertSee('In prima nota')->assertSee('08/03/2029');
        $this->get(route('allegati.index', ['interventi-attrezzatura', $intervento->id]))->assertOk()->assertSee('fattura.pdf')->assertSee(route('attrezzature.show', $this->pulmino));
        // La fattura allegata all'intervento vale come giustificativo dell'uscita
        $this->get(route('prima-nota.index'))->assertOk()->assertSee(route('allegati.index', ['interventi-attrezzatura', $intervento->id]));
        $this->assertSame(0, Movimento::query()->senzaGiustificativo()->count());
    }

    public function test_come_si_calcola_la_prossima_data(): void
    {
        // Fine mese: il 31 agosto più sei mesi è l'ultimo di febbraio
        $estintore = $this->controllo(['tipo' => 'Estintore', 'ogni_mesi' => 6, 'prossima_data' => '2026-09-01']);
        $this->post($this->urlInterventi(), ['controllo_id' => $estintore->id, 'data' => '2026-08-31'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-28', $estintore->refresh()->prossima_data->toDateString());

        // Un intervento vecchio scritto dopo non riporta indietro la data, nemmeno se poi si elimina
        $this->post($this->urlInterventi(), ['controllo_id' => $estintore->id, 'data' => '2025-02-01'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-28', $estintore->refresh()->prossima_data->toDateString());
        $this->delete(route('attrezzature.interventi.destroy', InterventoAttrezzatura::query()->whereDate('data', '2025-02-01')->sole()));
        $this->assertSame('2027-02-28', $estintore->refresh()->prossima_data->toDateString());

        // La data scritta a mano vince sul calcolo
        $this->post($this->urlInterventi(), ['controllo_id' => $estintore->id, 'data' => '2027-03-01', 'prossima_data' => '2027-10-15'])->assertSessionHasNoErrors();
        $this->assertSame('2027-10-15', $estintore->refresh()->prossima_data->toDateString());
        // Eliminato per errore di registrazione: torna la data di prima
        $this->delete(route('attrezzature.interventi.destroy', InterventoAttrezzatura::query()->whereDate('data', '2027-03-01')->sole()))->assertSessionHas('success');
        $this->assertSame('2027-02-28', $estintore->refresh()->prossima_data->toDateString());

        // Una volta sola: fatto, non c'è più una data
        $unico = $this->controllo(['tipo' => 'Collaudo', 'ogni_mesi' => null]);
        $this->post($this->urlInterventi(), ['controllo_id' => $unico->id, 'data' => '2027-03-02'])->assertSessionHasNoErrors();
        $this->assertNull($unico->refresh()->prossima_data);
        $this->get(route('attrezzature.show', $this->pulmino))->assertSee('Nessuna data');
        // Si può ancora correggere senza dare una data
        $this->put(route('attrezzature.controlli.update', $unico), ['tipo' => 'Collaudo finale'])->assertSessionHasNoErrors();
        $this->assertSame('Collaudo finale', $unico->refresh()->tipo);

        // Eliminato il controllo, gli interventi restano
        $this->delete(route('attrezzature.controlli.destroy', $unico))->assertSessionHas('success');
        $this->assertNull(InterventoAttrezzatura::query()->where('descrizione', 'Collaudo')->sole()->controllo_id);
    }

    public function test_eliminando_piu_interventi_la_data_torna_giusta(): void
    {
        $fatto = function (ControlloAttrezzatura $controllo, string $data): InterventoAttrezzatura {
            $this->post($this->urlInterventi(), ['controllo_id' => $controllo->id, 'data' => $data])->assertSessionHasNoErrors();

            return InterventoAttrezzatura::query()->where('controllo_id', $controllo->id)->whereDate('data', $data)->sole();
        };
        $senza = function (InterventoAttrezzatura $intervento, ControlloAttrezzatura $controllo): ?string {
            $this->delete(route('attrezzature.interventi.destroy', $intervento))->assertSessionHas('success');

            return $controllo->refresh()->prossima_data?->toDateString();
        };

        // Prima il più vecchio, poi l'altro: la revisione torna da fare
        $revisione = $this->controllo();
        [$otto, $nove] = [$fatto($revisione, '2027-03-08'), $fatto($revisione, '2027-03-09')];
        $this->assertSame('2029-03-09', $senza($otto, $revisione));
        $this->assertSame('2027-03-31', $senza($nove, $revisione));

        // Resta quello dell'8, registrato dopo: la data si conta da lì
        [$nove, $otto] = [$fatto($revisione, '2027-03-09'), $fatto($revisione, '2027-03-08')];
        $this->assertSame('2029-03-08', $senza($nove, $revisione));
        $this->assertSame('2027-03-31', $senza($otto, $revisione));

        // Una volta sola: è fatto finché resta un intervento
        $collaudo = $this->controllo(['tipo' => 'Collaudo', 'ogni_mesi' => null]);
        [$otto, $nove] = [$fatto($collaudo, '2027-03-08'), $fatto($collaudo, '2027-03-09')];
        $this->assertNull($senza($otto, $collaudo));
        $this->assertSame('2027-03-31', $senza($nove, $collaudo));

        // Una data scritta a mano nel mezzo non si perde
        $primo = $fatto($revisione, '2027-03-05');
        $revisione->update(['prossima_data' => '2028-01-15']);
        $secondo = $fatto($revisione, '2027-03-06');
        $this->assertSame('2029-03-06', $senza($primo, $revisione));
        $this->assertSame('2028-01-15', $senza($secondo, $revisione));
    }

    public function test_dati_sbagliati_si_rifiutano(): void
    {
        $this->post(route('attrezzature.controlli.store', $this->pulmino), ['tipo' => '', 'ogni_mesi' => 0, 'costo_previsto' => '-1'])->assertSessionHasErrors(['tipo', 'ogni_mesi', 'prossima_data', 'costo_previsto']);
        $this->post($this->urlInterventi(), ['data' => '2027-03-11', 'metodo' => 'bonifico'])->assertSessionHasErrors(['descrizione', 'data', 'costo']);
        $this->post($this->urlInterventi(), ['descrizione' => 'Lavaggio', 'data' => '2027-03-01', 'costo' => '0', 'metodo' => 'bonifico'])->assertSessionHasErrors('costo');
        $this->post($this->urlInterventi(), ['descrizione' => 'Lavaggio', 'data' => '2027-03-01', 'costo' => '5', 'metodo' => 'stripe'])->assertSessionHasErrors('metodo');
        // Il controllo di un altro bene
        $altro = $this->controllo([], $this->bene('Gazebo'));
        $this->post($this->urlInterventi(), ['controllo_id' => $altro->id, 'data' => '2027-03-01'])->assertSessionHasErrors('controllo_id');
        $this->assertSame([0, 0], [InterventoAttrezzatura::query()->count(), Movimento::query()->count()]);
    }

    public function test_l_uscita_si_registra_anche_dopo_e_una_volta_sola(): void
    {
        $dati = ['descrizione' => 'Cambio batteria', 'data' => '2027-02-10', 'costo' => '120'];
        $this->post($this->urlInterventi(), $dati)->assertSessionHasNoErrors();
        $this->post($this->urlInterventi(), $dati)->assertSessionHasErrors('data');
        $intervento = InterventoAttrezzatura::query()->sole();
        $this->assertSame(0, Movimento::query()->count());

        $url = route('attrezzature.interventi.uscita', $intervento);
        $this->post($url, ['metodo' => 'contanti', 'pagato_il' => '2027-02-15'])->assertSessionHas('success', 'Uscita registrata in prima nota.');
        $this->post($url, ['metodo' => 'contanti', 'pagato_il' => '2027-02-15'])->assertSessionHas('success', 'L\'uscita era già in prima nota.');
        $this->assertSame('2027-02-15', Movimento::query()->sole()->data->toDateString());

        // L'uscita non resta orfana: prima si elimina l'intervento, e con lui l'uscita
        $this->delete(route('attrezzature.destroy', $this->pulmino))->assertSessionHas('error');
        $this->delete(route('attrezzature.interventi.destroy', $intervento))->assertSessionHas('success');
        $this->assertSame(0, Movimento::query()->count());
        $this->delete(route('attrezzature.destroy', $this->pulmino))->assertSessionHas('success');

        // Senza costo non c'è niente da registrare
        $gratis = $this->bene('Gazebo')->interventi()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Pulizia', 'data' => '2027-02-01', 'registrato_da' => 'Prova']);
        $this->post(route('attrezzature.interventi.uscita', $gratis), ['metodo' => 'contanti', 'pagato_il' => '2027-02-15'])->assertSessionHasErrors('costo');
    }

    public function test_un_esercizio_chiuso_non_si_tocca(): void
    {
        $controllo = $this->controllo(['prossima_data' => '2026-12-31']);
        $this->post($this->urlInterventi(), ['descrizione' => 'Tagliando', 'data' => '2026-11-20', 'costo' => '200', 'metodo' => 'bonifico', 'file' => UploadedFile::fake()->create('fattura.pdf', 20, 'application/pdf')])->assertSessionHasNoErrors();
        $tagliando = InterventoAttrezzatura::query()->sole();
        $this->post(route('esercizi.chiudi'), ['anno' => 2026])->assertSessionHasNoErrors();
        $this->assertSame(1, Esercizio::query()->count());

        // O tutto o niente: senza l'uscita non nasce l'intervento e la data non si sposta
        $dati = ['controllo_id' => $controllo->id, 'data' => '2026-12-20', 'costo' => '80', 'metodo' => 'bonifico'];
        $this->post($this->urlInterventi(), $dati)->assertSessionHasErrors('data');
        $this->assertSame([1, 1, '2026-12-31'], [InterventoAttrezzatura::query()->count(), Movimento::query()->count(), $controllo->refresh()->prossima_data->toDateString()]);
        // Pagato nell'esercizio aperto: si registra
        $this->post($this->urlInterventi(), ['pagato_il' => '2027-01-08'] + $dati)->assertSessionHasNoErrors();
        $this->assertSame('2028-12-20', $controllo->refresh()->prossima_data->toDateString());

        // L'intervento con l'uscita chiusa resta, con la sua fattura
        $this->delete(route('attrezzature.interventi.destroy', $tagliando))->assertSessionHasErrors('data');
        $this->delete(route('allegati.destroy', ['interventi-attrezzatura', $tagliando->id, $tagliando->getFirstMedia('allegati')->id]))->assertSessionHasErrors('data');
        $this->assertCount(1, $tagliando->fresh()->getMedia('allegati'));
        $this->assertSame(2, Movimento::query()->count());
    }

    public function test_un_bene_fermo_non_si_presta_ma_rientra(): void
    {
        $casse = $this->bene('Casse', ['quantita' => 4]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $aperto = PrestitoAttrezzatura::factory()->create(['associazione_id' => $this->associazione->id, 'attrezzatura_id' => $casse->id, 'socio_id' => $socio->id, 'quantita' => 1]);
        $presta = fn () => $this->post(route('prestiti.store'), ['attrezzatura_id' => $casse->id, 'socio_id' => $socio->id, 'quantita' => 1, 'dal' => '2027-03-10', 'restituzione_prevista' => '2027-03-17']);

        // Da riparare si presta ancora, fuori uso no
        $casse->update(['stato' => Attrezzatura::STATO_DA_RIPARARE]);
        $presta()->assertSessionHasNoErrors();
        $this->put(route('attrezzature.update', $casse), ['nome' => 'Casse', 'quantita' => 4, 'stato' => Attrezzatura::STATO_FUORI_USO])
            ->assertSessionHasNoErrors()->assertSessionHas('warning', fn (string $a) => str_contains($a, '2 pezzi sono ancora in prestito'));
        $presta()->assertSessionHasErrors('attrezzatura_id');
        $this->assertSame([2, 0], [PrestitoAttrezzatura::query()->count(), $casse->fresh()->quantitaDisponibile()]);
        $this->get(route('prestiti.index'))->assertOk()->assertSee('Casse (fuori uso)');
        $this->get(route('attrezzature.show', $casse))->assertSee('Il bene è fermo')->assertSee('0 disponibili');

        $this->post(route('prestiti.restituisci', $aperto))->assertSessionHas('success');
        $this->assertNotNull($aperto->fresh()->restituito_at);
        $this->assertSame(0, $casse->fresh()->quantitaDisponibile());

        // Torna in funzione: tre pezzi su quattro
        $this->put(route('attrezzature.update', $casse), ['nome' => 'Casse', 'quantita' => 4, 'stato' => Attrezzatura::STATO_BUONO])->assertSessionMissing('warning');
        $this->assertSame(3, $casse->fresh()->quantitaDisponibile());
    }

    public function test_il_promemoria_parte_una_volta_per_ogni_data(): void
    {
        $revisione = $this->controllo(['promemoria_giorni' => 30, 'prossima_data' => '2027-04-09']);
        $this->controllo(['tipo' => 'Bollo', 'promemoria_giorni' => 30, 'prossima_data' => '2027-04-10']);
        $this->controllo(['tipo' => 'Senza email']);
        $this->controllo(['tipo' => 'Persa', 'promemoria_giorni' => 60], $this->bene('Tenda', ['stato' => Attrezzatura::STATO_PERSO]));
        $altra = Associazione::factory()->create();
        $altroAdmin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $this->controllo(['tipo' => 'Caldaia', 'promemoria_giorni' => 60], Attrezzatura::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Cucina']));
        $spenta = Associazione::factory()->create(['attiva' => false]);
        $adminSpenta = Utente::factory()->adminAssociazione()->create(['associazione_id' => $spenta->id]);
        $this->controllo(['promemoria_giorni' => 60], Attrezzatura::factory()->create(['associazione_id' => $spenta->id]));
        $this->app['auth']->forgetGuards();
        session()->flush();

        $this->artisan('scadenze:invia-promemoria')->expectsOutput('Promemoria inviati: 2')->assertSuccessful();
        $this->artisan('scadenze:invia-promemoria')->expectsOutput('Promemoria inviati: 0')->assertSuccessful();
        Notification::assertSentToTimes($this->admin, ControlliInScadenzaNotification::class, 1);
        Notification::assertSentTo($this->admin, ControlliInScadenzaNotification::class, function (ControlliInScadenzaNotification $n): bool {
            $testo = implode(' ', $n->toMail($this->admin)->introLines);

            return $n->righe === [['bene' => 'Pulmino', 'tipo' => 'Revisione', 'data' => '09/04/2027']] && str_contains($testo, 'Pulmino: Revisione, 09/04/2027');
        });
        Notification::assertSentTo($altroAdmin, ControlliInScadenzaNotification::class, fn (ControlliInScadenzaNotification $n): bool => array_column($n->righe, 'bene') === ['Cucina']);
        Notification::assertNotSentTo($adminSpenta, ControlliInScadenzaNotification::class);

        // Fatto l'intervento, il promemoria aspetta la data nuova
        $this->come($this->admin);
        $this->post($this->urlInterventi(), ['controllo_id' => $revisione->id, 'data' => '2027-03-10'])->assertSessionHasNoErrors();
        $this->assertNull($revisione->refresh()->promemoria_inviato_at);
        Carbon::setTestNow('2029-02-20 09:00:00');
        $this->artisan('scadenze:invia-promemoria')->assertSuccessful();
        $this->assertNotNull($revisione->refresh()->promemoria_inviato_at);
    }

    public function test_permessi_e_altre_associazioni(): void
    {
        $controllo = $this->controllo();
        $intervento = $this->pulmino->interventi()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Tagliando', 'data' => '2027-01-10', 'costo' => 50, 'registrato_da' => 'Prova']);

        // Sola lettura
        $this->come($this->utente('volontario'));
        $this->get(route('attrezzature.show', $this->pulmino))->assertOk()->assertSee('Revisione')->assertDontSee('Nuovo controllo')->assertDontSee('Registra intervento');
        $this->post(route('attrezzature.controlli.store', $this->pulmino), ['tipo' => 'X', 'prossima_data' => '2027-05-01'])->assertForbidden();
        $this->put(route('attrezzature.controlli.update', $controllo), ['tipo' => 'X'])->assertForbidden();
        $this->delete(route('attrezzature.controlli.destroy', $controllo))->assertForbidden();
        $this->post($this->urlInterventi(), ['descrizione' => 'X', 'data' => '2027-03-01'])->assertForbidden();
        $this->post(route('attrezzature.interventi.uscita', $intervento), ['metodo' => 'contanti', 'pagato_il' => '2027-03-01'])->assertForbidden();
        $this->delete(route('attrezzature.interventi.destroy', $intervento))->assertForbidden();

        // Chi non scrive in prima nota registra l'intervento ma non l'uscita
        $magazziniere = $this->utente('volontario');
        $magazziniere->givePermissionTo('spazi.create', 'spazi.update', 'spazi.delete');
        $this->come($magazziniere);
        $this->get(route('attrezzature.show', $this->pulmino))->assertSee('Nuovo controllo')->assertDontSee('Uscita in prima nota')->assertDontSee('Registra in prima nota');
        $this->post($this->urlInterventi(), ['descrizione' => 'Lavaggio', 'data' => '2027-03-01', 'costo' => 10, 'metodo' => 'contanti'])->assertForbidden();
        $this->post($this->urlInterventi(), ['descrizione' => 'Lavaggio', 'data' => '2027-03-01', 'costo' => 10])->assertSessionHasNoErrors();
        $this->post(route('attrezzature.interventi.uscita', $intervento), ['metodo' => 'contanti', 'pagato_il' => '2027-03-01'])->assertForbidden();

        // Un'altra associazione non trova niente
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->syncRoles(['admin_associazione']);
        $this->come($estraneo);
        $this->get(route('attrezzature.show', $this->pulmino))->assertNotFound();
        $this->post(route('attrezzature.controlli.store', $this->pulmino), ['tipo' => 'X', 'prossima_data' => '2027-05-01'])->assertNotFound();
        $this->put(route('attrezzature.controlli.update', $controllo), ['tipo' => 'X'])->assertNotFound();
        $this->post($this->urlInterventi(), ['controllo_id' => $controllo->id, 'data' => '2027-03-01'])->assertNotFound();
        $this->delete(route('attrezzature.interventi.destroy', $intervento))->assertNotFound();
        $this->get(route('allegati.index', ['interventi-attrezzatura', $intervento->id]))->assertNotFound();
        $this->get(route('scadenzario.index', ['tipo' => 'attrezzatura']))->assertOk()->assertDontSee('Pulmino');
        $this->assertSame('Revisione', $controllo->fresh()->tipo);
    }

    public function test_l_uscita_va_alla_sede_dello_spazio(): void
    {
        $nord = Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $nord->id]);
        $qui = $this->bene('Defibrillatore', ['spazio_id' => $spazio->id]);
        $responsabile = $this->utente('responsabile_sede', ['limitato_sedi' => true]);
        $responsabile->sedi()->attach($nord->id);
        $this->come($responsabile);

        $dati = ['descrizione' => 'Piastre nuove', 'data' => '2027-03-01', 'costo' => 60, 'metodo' => 'bonifico'];
        $this->post($this->urlInterventi($qui), $dati)->assertSessionHasNoErrors();
        $this->assertSame($nord->id, Movimento::query()->withoutGlobalScopes()->sole()->sede_id);
        // Il pulmino è di tutta l'associazione: l'uscita non la scrive chi vede una sede sola
        $this->post($this->urlInterventi(), $dati)->assertSessionHasErrors('metodo');
        $this->assertSame(1, InterventoAttrezzatura::query()->count());
    }

    public function test_con_il_bene_si_eliminano_controlli_interventi_e_file(): void
    {
        $this->controllo();
        $this->post($this->urlInterventi(), ['descrizione' => 'Tagliando', 'data' => '2027-03-01', 'file' => UploadedFile::fake()->create('foglio.pdf', 5, 'application/pdf')])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('media', 1);
        $this->delete(route('attrezzature.destroy', $this->pulmino))->assertSessionHas('success');
        foreach (['attrezzature', 'controlli_attrezzatura', 'interventi_attrezzatura', 'media'] as $tabella) {
            $this->assertDatabaseCount($tabella, 0);
        }
    }

    public function test_l_inventario_segnala_i_controlli_scaduti(): void
    {
        $this->controllo(['prossima_data' => '2027-03-09']);
        $this->controllo(['prossima_data' => '2027-05-09'], $this->bene('Gazebo'));
        $this->get(route('attrezzature.index'))->assertOk()->assertSee('Controllo scaduto il 09/03/2027')->assertSee('Prossimo controllo: 09/05/2027');
    }
}
