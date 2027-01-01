<?php

namespace Tests\Feature\Relazioni;

use App\Models\Associazione;
use App\Models\BilancioSociale;
use App\Models\Carica;
use App\Models\Cessazione;
use App\Models\Documento;
use App\Models\Evento;
use App\Models\Mansione;
use App\Models\Movimento;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Relazioni\BilancioSocialeService;
use App\Services\Struttura\LogoAssociazione;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Bilancio sociale annuale (issue #15): dati calcolati dal gestionale per
 * sezione, testi conservati alla rigenerazione, approvazione con il verbale,
 * PDF e pubblicazione in Trasparenza.
 */
class BilancioSocialeTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->associazione = Associazione::factory()->create(['nome' => 'Amici del Parco']);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    private function actAsAdmin(): self
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    public function test_crea_il_bilancio_con_i_dati_dell_anno(): void
    {
        $anno = (int) OraItaliana::oggi()->year - 1;

        // Soci: due iscritti entro l'anno, uno cessato nell'anno, uno iscritto dopo
        $restato = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => "{$anno}-03-01"]);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => ($anno - 2).'-05-10']);
        $cessato = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => ($anno - 1).'-01-10']);
        Cessazione::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $cessato->id, 'data' => "{$anno}-06-30"]);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => ($anno + 1).'-01-15']);

        Carica::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $restato->id, 'ruolo' => 'Presidente', 'inizio' => "{$anno}-01-01"]);

        // Un'assemblea svolta con 1 presente su 2 aventi diritto
        $assemblea = Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id, 'data_ora' => "{$anno}-04-20 18:00", 'stato' => Riunione::STATO_SVOLTA]);
        foreach ([RiunionePartecipante::STATO_CONFERMATO, RiunionePartecipante::STATO_INVITATO] as $stato) {
            RiunionePartecipante::factory()->create(['associazione_id' => $this->associazione->id, 'riunione_id' => $assemblea->id, 'socio_id' => Socio::factory()->create(['associazione_id' => $this->associazione->id])->id, 'carica_ruolo' => null, 'stato' => $stato]);
        }

        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_ENTRATA, 'importo' => 500, 'data' => "{$anno}-02-01"]);
        Movimento::factory()->create(['associazione_id' => $this->associazione->id, 'tipo' => Movimento::TIPO_USCITA, 'importo' => 200, 'data' => "{$anno}-09-01"]);

        $this->actAsAdmin()->post(route('bilancio-sociale.store'), ['anno' => $anno])->assertSessionHas('success');

        $bilancio = BilancioSociale::query()->firstOrFail();
        $dati = $bilancio->dati;

        $this->assertSame('Amici del Parco', $dati['ente']['nome']);
        $this->assertSame(1, $dati['governo']['assemblee']);
        $this->assertEquals(50.0, $dati['governo']['partecipazione_assemblee']);
        $this->assertSame([['ruolo' => 'Presidente', 'nome' => $restato->nome_completo]], $dati['governo']['cariche']);
        // Al 31/12: il socio iscritto nell'anno e quello di due anni prima (il cessato
        // no, i partecipanti all'assemblea sono iscritti oggi, dopo l'anno)
        $this->assertSame(2, $dati['persone']['soci_fine_anno']);
        $this->assertSame(1, $dati['persone']['cessazioni']);
        $this->assertEquals(500.0, $dati['economia']['entrate']);
        $this->assertEquals(300.0, $dati['economia']['saldo']);

        $this->actAsAdmin()->get(route('bilancio-sociale.show', $bilancio))
            ->assertOk()
            ->assertSee('Struttura, governo e amministrazione')
            ->assertSee('partecipazione media del 50');
    }

    public function test_un_bilancio_per_anno_e_anni_futuri_rifiutati(): void
    {
        $anno = (int) OraItaliana::oggi()->year - 1;
        $this->actAsAdmin()->post(route('bilancio-sociale.store'), ['anno' => $anno]);
        $this->actAsAdmin()->post(route('bilancio-sociale.store'), ['anno' => $anno])->assertSessionHas('warning');
        $this->actAsAdmin()->post(route('bilancio-sociale.store'), ['anno' => OraItaliana::oggi()->year + 1])->assertSessionHasErrors('anno');

        $this->assertSame(1, BilancioSociale::query()->count());
    }

    public function test_i_testi_restano_quando_si_rigenerano_i_dati(): void
    {
        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, (int) OraItaliana::oggi()->year - 1);

        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), [
            'testi' => ['ente' => 'La nostra missione è curare il parco.', 'sezione_inventata' => 'x'],
        ])->assertSessionHas('success');

        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_iscrizione' => (OraItaliana::oggi()->year - 1).'-02-02']);
        $this->actAsAdmin()->post(route('bilancio-sociale.rigenera', $bilancio))->assertSessionHas('success');

        $bilancio->refresh();
        $this->assertSame('La nostra missione è curare il parco.', $bilancio->testo('ente'));
        $this->assertArrayNotHasKey('sezione_inventata', $bilancio->testi);
        $this->assertSame(1, $bilancio->dati['persone']['soci_fine_anno']);
    }

    public function test_approvazione_pdf_e_pubblicazione_in_trasparenza(): void
    {
        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, (int) OraItaliana::oggi()->year - 1);
        $verbale = new Verbale([
            'titolo' => 'Assemblea di bilancio',
            'data_riunione' => OraItaliana::oggi()->toDateString(),
            'tipo_riunione' => 'Assemblea Ordinaria',
        ]);
        $verbale->associazione_id = $this->associazione->id;
        $verbale->anno = (int) OraItaliana::oggi()->year;
        $verbale->numero = Verbale::prossimoNumero((int) OraItaliana::oggi()->year);
        $verbale->save();

        // Non si pubblica una bozza
        $this->actAsAdmin()->post(route('bilancio-sociale.pubblica', $bilancio))->assertSessionHas('warning');

        $this->actAsAdmin()->post(route('bilancio-sociale.approva', $bilancio), ['verbale_id' => $verbale->id])->assertSessionHas('success');
        $bilancio->refresh();
        $this->assertSame(BilancioSociale::STATO_APPROVATO, $bilancio->stato);
        $this->assertSame($verbale->id, $bilancio->verbale_id);

        // Approvato: i dati non si rigenerano più
        $this->actAsAdmin()->post(route('bilancio-sociale.rigenera', $bilancio))->assertSessionHas('warning');

        $this->actAsAdmin()->get(route('bilancio-sociale.pdf', $bilancio))->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->actAsAdmin()->post(route('bilancio-sociale.pubblica', $bilancio))->assertSessionHas('success');
        $bilancio->refresh();
        $this->assertSame(BilancioSociale::STATO_PUBBLICATO, $bilancio->stato);

        $documento = Documento::query()->findOrFail($bilancio->documento_id);
        $this->assertTrue($documento->pubblico);
        $this->assertSame('bilancio', $documento->categoria_pubblica);
        $this->assertNotNull($documento->getFirstMedia(Documento::COLLEZIONE_FILE));

        // Pubblicato: non torna in bozza
        $this->actAsAdmin()->post(route('bilancio-sociale.riapri', $bilancio))->assertSessionHas('warning');
    }

    public function test_permessi_e_isolamento(): void
    {
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('bilancio-sociale.store'), ['anno' => OraItaliana::oggi()->year - 1])->assertForbidden();

        $altra = Associazione::factory()->create();
        $estraneo = BilancioSociale::withoutEvents(fn () => BilancioSociale::create(['associazione_id' => $altra->id, 'anno' => 2024]));
        $this->actAsAdmin()->get(route('bilancio-sociale.show', $estraneo))->assertNotFound();
    }

    public function test_bilancio_approvato_non_si_riapprova_ne_cambia_i_testi(): void
    {
        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, (int) OraItaliana::oggi()->year - 1);
        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), ['testi' => ['ente' => 'Testo approvato.']]);
        $this->actAsAdmin()->post(route('bilancio-sociale.approva', $bilancio))->assertSessionHas('success');
        $this->actAsAdmin()->post(route('bilancio-sociale.pubblica', $bilancio))->assertSessionHas('success');

        // Pubblicato: una nuova approvazione lo riporterebbe ad approvato con il PDF ancora pubblico
        $this->actAsAdmin()->post(route('bilancio-sociale.approva', $bilancio))->assertSessionHas('warning');
        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), ['testi' => ['ente' => 'Riscritto dopo.']])->assertSessionHas('warning');

        $bilancio->refresh();
        $this->assertSame(BilancioSociale::STATO_PUBBLICATO, $bilancio->stato);
        $this->assertSame('Testo approvato.', $bilancio->testo('ente'));
    }

    public function test_staff_limitato_a_una_sede_lo_consulta_ma_non_lo_genera(): void
    {
        $this->seed(RolesSeeder::class);
        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, (int) OraItaliana::oggi()->year - 2);

        $ruolo = Role::findOrCreate('documenti_test', 'web');
        $ruolo->syncPermissions(['documenti.view', 'documenti.create', 'documenti.update']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles([$ruolo]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sessione = fn () => $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id]);

        // Senza sedi assegnate vede tutta l'associazione: può generarlo
        $sessione()->post(route('bilancio-sociale.store'), ['anno' => OraItaliana::oggi()->year - 1])->assertSessionHas('success');

        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Nord']);
        $operatore->assegnaSedi([$sede->id]);

        $sessione()->get(route('bilancio-sociale.show', $bilancio))->assertOk();
        $sessione()->post(route('bilancio-sociale.rigenera', $bilancio))->assertForbidden();
        $sessione()->post(route('bilancio-sociale.store'), ['anno' => OraItaliana::oggi()->year - 3])->assertForbidden();
    }

    public function test_soci_per_sede_eventi_per_tipo_mansioni_e_missione(): void
    {
        $anno = (int) OraItaliana::oggi()->year - 1;
        $this->associazione->update(['descrizione_pubblica' => 'Curiamo il parco del quartiere.']);

        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Sud']);
        foreach ([$nord->id, $nord->id, $sud->id, null] as $sedeId) {
            Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sedeId, 'data_iscrizione' => "{$anno}-02-01"]);
        }

        $base = ['associazione_id' => $this->associazione->id, 'data_evento' => "{$anno}-05-10 18:00"];
        Evento::factory()->pubblicato()->create($base + ['solo_soci' => false, 'prezzo' => 0]);
        Evento::factory()->pubblicato()->create($base + ['solo_soci' => false, 'prezzo' => 0]);
        Evento::factory()->pubblicato()->create($base + ['solo_soci' => true, 'prezzo' => 10]);
        // Bozza e anno diverso non contano
        Evento::factory()->create($base + ['stato_pubblicazione' => Evento::STATO_BOZZA]);
        Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'data_evento' => ($anno - 1).'-05-10 18:00']);

        $cucina = Mansione::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Cucina']);
        $turno = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'mansione_id' => $cucina->id, 'data' => "{$anno}-06-01"]);
        $volontario = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sud->id, 'data_iscrizione' => "{$anno}-02-01"]);
        TurnoAssegnazione::factory()->confermata()->create(['associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $volontario->id, 'ore_effettive' => 3.5]);
        $turnoLibero = Turno::factory()->create(['associazione_id' => $this->associazione->id, 'data' => "{$anno}-07-01"]);
        TurnoAssegnazione::factory()->confermata()->create(['associazione_id' => $this->associazione->id, 'turno_id' => $turnoLibero->id, 'socio_id' => $volontario->id, 'ore_effettive' => 2]);

        $dati = app(BilancioSocialeService::class)->genera($this->associazione->fresh(), $anno)->dati;

        $this->assertSame('Curiamo il parco del quartiere.', $dati['ente']['missione']);
        $this->assertSame(['Sede Nord' => 2, 'Sede Sud' => 2, 'Senza sede' => 1], $dati['persone']['soci_per_sede']);
        $this->assertSame(['volontari' => 1, 'ore' => 3.5], $dati['persone']['mansioni_volontari']['Cucina']);
        // Lo snapshot passa da JSON: 2.0 torna come intero
        $this->assertEquals(['volontari' => 1, 'ore' => 2], $dati['persone']['mansioni_volontari']['Senza mansione']);
        $this->assertSame(3, $dati['attivita']['eventi']);
        $this->assertSame([
            'Aperti al pubblico, gratuiti' => 2,
            'Riservati ai soci, a pagamento' => 1,
        ], $dati['attivita']['eventi_per_tipo']);

        $bilancio = BilancioSociale::query()->firstOrFail();
        $this->actAsAdmin()->get(route('bilancio-sociale.show', $bilancio))
            ->assertOk()
            ->assertSee('Missione: Curiamo il parco del quartiere.')
            ->assertSee('Per sede: Sede Nord 2, Sede Sud 2, Senza sede 1')
            ->assertSee('Aperti al pubblico, gratuiti 2')
            ->assertSee('Cucina (1 volontari, 3,5 ore)');
    }

    public function test_immagini_dalla_galleria_eventi_e_pdf_con_il_brand(): void
    {
        Storage::fake('media_private');
        Storage::fake('public');
        $anno = (int) OraItaliana::oggi()->year - 1;
        $this->associazione->moduli()->aggiorna(['colore_primario' => '#AA3311']);

        $evento = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa del parco', 'galleria_pubblica' => true, 'data_evento' => "{$anno}-06-15 17:00"]);
        $foto = $evento->addMedia(UploadedFile::fake()->image('festa.jpg', 640, 480))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);
        $altroAnno = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'galleria_pubblica' => true, 'data_evento' => ($anno - 1).'-06-15 17:00']);
        $fotoVecchia = $altroAnno->addMedia(UploadedFile::fake()->image('vecchia.jpg', 100, 100))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);

        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, $anno);

        $this->actAsAdmin()->get(route('bilancio-sociale.show', $bilancio))
            ->assertOk()
            ->assertSee('Immagini dalle gallerie pubbliche degli eventi del '.$anno)
            ->assertSee('Festa del parco')
            ->assertSee(route('eventi.galleria.file', ['evento' => $evento->id, 'media' => $foto->id, 'conv' => 'thumb']), false);

        // Foto di un altro anno e sezioni inventate vengono scartate
        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), [
            'testi' => ['attivita' => 'Un anno di feste.'],
            'immagini' => ['attivita' => [$foto->id, $fotoVecchia->id], 'inventata' => [$foto->id]],
        ])->assertSessionHas('success');

        $bilancio->refresh();
        $this->assertSame(['attivita' => [$foto->id]], $bilancio->immagini);
        $this->assertSame([$foto->id], $bilancio->immaginiSezione('attivita'));

        // Oltre il massimo per sezione: errore di validazione
        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), [
            'immagini' => ['attivita' => array_fill(0, BilancioSocialeService::MAX_IMMAGINI_SEZIONE + 1, $foto->id)],
        ])->assertSessionHasErrors('immagini.attivita');

        // Rigenerare i dati non tocca le immagini scelte
        $this->actAsAdmin()->post(route('bilancio-sociale.rigenera', $bilancio))->assertSessionHas('success');
        $this->assertSame([$foto->id], $bilancio->fresh()->immaginiSezione('attivita'));

        $pdf = app(BilancioSocialeService::class)->immaginiPdf($bilancio->fresh());
        $this->assertCount(1, $pdf['attivita']);
        $this->assertStringStartsWith('<img src="data:image/', $pdf['attivita'][0]);

        // Brand e immagini come li passa davvero renderPdf() alla rotta del PDF
        app(LogoAssociazione::class)->salva($this->associazione, UploadedFile::fake()->image('logo.png', 300, 150));
        $dati = $this->datiVistaPdf(fn () => $this->actAsAdmin()->get(route('bilancio-sociale.pdf', $bilancio)));

        $this->assertStringStartsWith('<img src="data:image/', $dati['logoImg']);
        $this->assertSame('#AA3311', $dati['colore']);
        $this->assertCount(1, $dati['immagini']['attivita']);

        $html = view('relazioni.bilancio-sociale.pdf', $dati)->render();
        $this->assertStringContainsString('color: #AA3311', $html);
        $this->assertStringNotContainsString('#0D9488', $html);
        $this->assertStringContainsString($dati['logoImg'], $html);
        $this->assertStringContainsString('<table class="immagini">', $html);
    }

    /**
     * Dati passati alla vista del PDF dalla rotta vera (renderPdf), senza
     * dover leggere il binario compresso di dompdf.
     *
     * @return array<string, mixed>
     */
    private function datiVistaPdf(callable $richiesta): array
    {
        $dati = [];
        View::composer('relazioni.bilancio-sociale.pdf', function ($view) use (&$dati): void {
            $dati = $view->getData();
        });

        $richiesta()->assertOk()->assertHeader('content-type', 'application/pdf');

        return $dati;
    }

    public function test_foto_di_altre_sedi_restano_nel_pdf_di_uno_staff_limitato(): void
    {
        $this->seed(RolesSeeder::class);
        Storage::fake('media_private');
        $anno = (int) OraItaliana::oggi()->year - 1;

        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sede Sud']);
        $evento = Evento::factory()->pubblicato()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $nord->id, 'galleria_pubblica' => true, 'data_evento' => "{$anno}-06-15 17:00"]);
        $foto = $evento->addMedia(UploadedFile::fake()->image('festa.jpg', 640, 480))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);

        $bilancio = app(BilancioSocialeService::class)->genera($this->associazione, $anno);
        $bilancio->update(['immagini' => ['attivita' => [$foto->id]]]);

        $ruolo = Role::findOrCreate('documenti_test', 'web');
        $ruolo->syncPermissions(['documenti.view']);
        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $operatore->syncRoles([$ruolo]);
        $operatore->assegnaSedi([$sud->id]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $dati = $this->datiVistaPdf(fn () => $this->actingAs($operatore)->withSession(['associazione_id' => $this->associazione->id])->get(route('bilancio-sociale.pdf', $bilancio)));

        $this->assertCount(1, $dati['immagini']['attivita'] ?? []);
    }

    public function test_solo_foto_di_eventi_pubblici_con_galleria_pubblica(): void
    {
        Storage::fake('media_private');
        $anno = (int) OraItaliana::oggi()->year - 1;
        $base = ['associazione_id' => $this->associazione->id, 'data_evento' => "{$anno}-06-15 17:00"];
        $foto = fn (Evento $e) => $e->addMedia(UploadedFile::fake()->image('f.jpg', 100, 100))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);

        $buona = $foto(Evento::factory()->pubblicato()->create($base + ['galleria_pubblica' => true]));
        $bozza = $foto(Evento::factory()->create($base + ['stato_pubblicazione' => Evento::STATO_BOZZA, 'galleria_pubblica' => true]));
        $riservata = $foto(Evento::factory()->pubblicato()->create($base + ['solo_soci' => true, 'galleria_pubblica' => true]));
        $privata = $foto(Evento::factory()->pubblicato()->create($base + ['galleria_pubblica' => false]));

        $service = app(BilancioSocialeService::class);
        $this->assertSame([$buona->id], $service->fotoDisponibili($anno)->modelKeys());

        $bilancio = $service->genera($this->associazione, $anno);
        $this->actAsAdmin()->put(route('bilancio-sociale.update', $bilancio), [
            'immagini' => ['attivita' => [$buona->id, $bozza->id, $riservata->id, $privata->id]],
        ])->assertSessionHas('success');
        $this->assertSame([$buona->id], $bilancio->fresh()->immaginiSezione('attivita'));

        // Una scelta salvata prima che la galleria tornasse privata non entra nel PDF
        $bilancio->update(['immagini' => ['attivita' => [$buona->id, $privata->id]]]);
        $this->assertCount(1, $service->immaginiPdf($bilancio->fresh())['attivita']);
    }
}
