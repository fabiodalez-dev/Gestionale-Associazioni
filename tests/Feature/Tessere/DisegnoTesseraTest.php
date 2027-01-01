<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\CategoriaSocio;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseraTemplate;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Notifications\Iscrizioni\IscrizioneApprovataNotification;
use App\Services\Struttura\CloneAssociazioneConfigService;
use App\Services\Tessere\Disegno\AnteprimaTessera;
use App\Services\Tessere\Disegno\DisegnoTessera;
use App\Services\Tessere\Disegno\DisposizioniTessera;
use App\Services\Tessere\Disegno\ImpaginaTessera;
use App\Services\Tessere\FormatoStampaTessera;
use App\Services\Tessere\InvioTessere;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;

/** Editor della tessera formato carta: disegno, bozza, uso, stampa in tutti i formati (#209). */
class DisegnoTesseraTest extends TessereTestCase
{
    use RefreshDatabase;

    private Associazione $assoc;

    private Utente $admin;

    /** @var list<array<string, mixed>> tessere passate alle viste di stampa */
    private array $stampate = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        Storage::fake('public');
        $this->assoc = Associazione::factory()->create(['nome' => 'Gli Amici']);
        $this->admin = $this->creaAdmin($this->assoc);
        View::composer(['tessere.pdf-cr80', 'tessere.pdf-a4-10'], function ($vista): void {
            $this->stampate = array_values($vista->getData()['pagine']->all());
        });
    }

    private function modello(?TipoSocio $tipo = null, array $dati = []): TesseraTemplate
    {
        return TesseraTemplate::create($dati + ['associazione_id' => $this->assoc->id, 'tipo_socio_id' => $tipo?->id, 'titolo' => 'Tessera', 'contenuto' => '', 'attivo' => true]);
    }

    private function tipo(string $nome = 'Ordinario'): TipoSocio
    {
        return TipoSocio::create(['associazione_id' => $this->assoc->id, 'nome' => $nome]);
    }

    private function tessera(array $socio = []): Tessera
    {
        $socio = Socio::factory()->create($socio + ['associazione_id' => $this->assoc->id, 'nome' => 'Anna', 'cognome' => 'Rossi']);

        return Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->assoc->id]);
    }

    /**
     * @param  list<array<string, mixed>>  $elementi
     * @return array<string, mixed>
     */
    private function disegno(array $elementi = [], ?string $immagine = null, ?array $retro = null): array
    {
        return ['fronte' => ['colore' => '#ffffff', 'immagine' => $immagine, 'elementi' => $elementi], 'retro' => $retro];
    }

    private function campo(string $campo = 'nome_completo', array $altro = []): array
    {
        return $altro + ['tipo' => 'campo', 'campo' => $campo, 'prefisso' => '', 'x' => 5, 'y' => 5, 'w' => 60, 'dimensione' => 12, 'colore' => '#112233', 'grassetto' => false, 'allinea' => 'left', 'bloccato' => false];
    }

    private function testo(string $testo, array $altro = []): array
    {
        return $altro + ['tipo' => 'testo', 'testo' => $testo, 'x' => 5, 'y' => 30, 'w' => 60, 'dimensione' => 8, 'colore' => '#000000', 'grassetto' => true, 'allinea' => 'center'];
    }

    private function salva(TesseraTemplate $modello, mixed $disegno, int $versione = 0, bool $attiva = false): TestResponse
    {
        return $this->actingAs($this->admin)->putJson(route('tessere.disegno.salva', $modello), ['disegno' => is_string($disegno) ? $disegno : json_encode($disegno), 'versione' => $versione, 'attiva' => $attiva]);
    }

    private function carica(TesseraTemplate $modello, ?UploadedFile $file = null): TestResponse
    {
        return $this->actingAs($this->admin)->post(route('tessere.disegno.immagine', $modello), ['immagine' => $file ?? UploadedFile::fake()->image('sfondo.jpg', 1100, 700)], ['Accept' => 'application/json']);
    }

    private function pagine(string $pdf): int
    {
        $this->assertStringStartsWith('%PDF', $pdf);

        return (int) preg_match_all('#/Type\s*/Page(?![a-zA-Z])#', $pdf);
    }

    private function pdf(Tessera $tessera, string $formato = 'cr80'): string
    {
        $this->stampate = [];

        return (string) $this->actingAs($this->admin)->get(route('tessere.pdf', ['tessera' => $tessera, 'formato' => $formato]))->assertOk()->assertHeader('content-type', 'application/pdf')->getContent();
    }

    /** @return list<array<string, mixed>> */
    private function pezzi(string $tipo, int $pagina = 0, string $lato = 'fronte'): array
    {
        return array_values(array_filter($this->stampate[$pagina]['disegno'][$lato]['pezzi'] ?? [], fn (array $p): bool => $p['tipo'] === $tipo));
    }

    /** @return list<string> */
    private function righe(int $pagina = 0, string $lato = 'fronte'): array
    {
        return array_column($this->pezzi('testo', $pagina, $lato), 'testo');
    }

    public function test_percorso_completo_dal_disegno_alla_tessera_classica(): void
    {
        $tessera = $this->tessera();
        $this->pdf($tessera);
        $this->assertNull($this->stampate[0]['disegno']);

        // Dai template si apre l'editor, con la disposizione di partenza e il QR
        $this->actingAs($this->admin)->get(route('tessere.templates.index'))->assertOk()->assertSee('Disegna la tessera');
        $apri = $this->post(route('tessere.disegno.nuovo'));
        $modello = TesseraTemplate::query()->sole();
        $apri->assertRedirect(route('tessere.disegno.modifica', $modello));
        $pagina = $this->get(route('tessere.disegno.modifica', $modello))->assertOk()->assertSee('disegno-tessera.js?v=', false)->assertSee('Non in uso');
        $this->assertContains('qr', array_column($pagina->viewData('dati')['disegno']['fronte']['elementi'], 'tipo'));

        // La bozza non cambia le tessere
        $nome = $this->carica($modello)->assertCreated()->json('nome');
        $disegno = $this->disegno([$this->campo(), $this->campo('numero_tessera', ['prefisso' => 'N.', 'y' => 15]), ['tipo' => 'qr', 'x' => 60, 'y' => 30, 'w' => 18]], $nome);
        $this->salva($modello, $disegno)->assertOk()->assertJson(['versione' => 1]);
        $this->pdf($tessera);
        $this->assertNull($this->stampate[0]['disegno']);
        $this->get(route('tessere.templates.index'))->assertSee('Bozza');

        // In uso: vale per CR80, A4 da 10, «Stampa card» e stampa massiva
        $this->salva($modello, $disegno, 1, true)->assertOk()->assertJson(['versione' => 2]);
        $this->get(route('tessere.disegno.modifica', $modello))->assertSee('In uso');
        foreach (['cr80', 'a4-10'] as $formato) {
            $this->assertSame(1, $this->pagine($this->pdf($tessera, $formato)));
            $this->assertSame(['Anna Rossi', 'N. '.$tessera->numero_tessera], $this->righe());
            $this->assertCount(2, $this->pezzi('immagine'), 'sfondo e QR');
        }
        $this->stampate = [];
        $stampa = $this->get(route('tessere.stampa', $tessera))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(1, $this->pagine((string) $stampa->getContent()));
        $this->assertSame('Anna Rossi', $this->righe()[0]);
        $this->tessera(['nome' => 'Bruno']);
        $massiva = $this->withSession(['associazione_id' => $this->assoc->id])->get(route('tessere.stampa-massiva', ['anno' => OraItaliana::oggi()->year, 'formato' => 'cr80']))->assertOk();
        $this->assertSame(2, $this->pagine((string) $massiva->streamedContent()));
        $this->assertEqualsCanonicalizing(['Anna Rossi', 'Bruno Rossi'], [$this->righe(0)[0], $this->righe(1)[0]]);

        // Ritorno alla classica: la bozza resta
        $this->delete(route('tessere.disegno.classica', $modello))->assertRedirect(route('tessere.templates.index'))->assertSessionHas('success');
        $modello->refresh();
        $this->assertNull($modello->disegno);
        $this->assertNotNull($modello->disegno_bozza);
        $this->pdf($tessera);
        $this->assertNull($this->stampate[0]['disegno']);
        $this->get(route('tessere.stampa', $tessera))->assertOk()->assertViewIs('tessere.stampa-card');
    }

    public function test_senza_disegno_in_uso_la_vista_e_quella_classica(): void
    {
        $tessera = $this->tessera();
        $html = function (string $vista) use ($tessera): string {
            $renderer = app(TesseraPdfRenderer::class);
            $formato = $vista === 'tessere.pdf-cr80' ? FormatoStampaTessera::CR80 : FormatoStampaTessera::A4_10;

            return view($vista, ['associazione' => $this->assoc, 'pagine' => collect([$renderer->datiCard($tessera, $this->assoc, true, $formato)]), 'layout' => $formato->layout(), 'logoImg' => '', 'dataOggi' => '01/01/2027'])->render();
        };
        foreach (['tessere.pdf-cr80', 'tessere.pdf-a4-10'] as $vista) {
            $prima = $html($vista);
            $this->assertStringNotContainsString('td-', $prima);
            // Una bozza, un disegno rovinato e un modello spento non cambiano un byte
            $modello = $this->modello(dati: ['disegno_bozza' => $this->disegno([$this->campo()])]);
            $this->assertSame($prima, $html($vista));
            $modello->update(['disegno' => ['fronte' => 'rotto']]);
            $this->assertSame($prima, $html($vista));
            $modello->update(['disegno' => $this->disegno([$this->campo()]), 'attivo' => false]);
            $this->assertSame($prima, $html($vista));
            $modello->update(['attivo' => true]);
            $this->assertStringContainsString('td-', $html($vista));
            $modello->delete();
        }
    }

    public function test_il_tipo_di_socio_ha_il_suo_disegno_gli_altri_quello_generico(): void
    {
        $tipo = $this->tipo('Sostenitore');
        $altro = $this->tipo('Junior');
        $this->modello(dati: ['disegno' => $this->disegno([$this->testo('Generica')])]);
        $delTipo = $this->modello($tipo, ['disegno' => $this->disegno([$this->testo('Sostenitori'), $this->campo('tipo_socio')])]);
        $sua = $this->tessera(['tipo_socio_id' => $tipo->id]);
        $altrui = $this->tessera(['tipo_socio_id' => $altro->id]);
        $senza = $this->tessera(['tipo_socio_id' => null]);

        $attese = [[$sua, ['Sostenitori', 'Sostenitore']], [$altrui, ['Generica']], [$senza, ['Generica']]];
        foreach ($attese as [$tessera, $righe]) {
            $this->pdf($tessera);
            $this->assertSame($righe, $this->righe());
        }
        $delTipo->update(['attivo' => false]);
        $this->pdf($sua);
        $this->assertSame(['Generica'], $this->righe());
    }

    public function test_eliminando_il_tipo_il_suo_disegno_non_passa_a_tutti(): void
    {
        $tipo = $this->tipo();
        $modello = $this->modello($tipo, ['disegno' => $this->disegno([$this->testo('Solo per loro')])]);
        $this->actingAs($this->admin)->delete(route('tipi-socio.destroy', $tipo))->assertRedirect();
        $modello->refresh();
        $this->assertNull($modello->tipo_socio_id);
        $this->assertNull($modello->disegno);
        $this->assertSame('Solo per loro', $modello->disegno_bozza['fronte']['elementi'][0]['testo']);
        $this->pdf($this->tessera());
        $this->assertNull($this->stampate[0]['disegno']);
    }

    public function test_apre_un_solo_modello_per_tipo_anche_con_due_clic(): void
    {
        $tipo = $this->tipo();
        $this->actingAs($this->admin);
        foreach ([null, null, $tipo->id, $tipo->id] as $id) {
            $this->post(route('tessere.disegno.nuovo'), ['tipo_socio_id' => $id])->assertRedirect();
        }
        $this->assertSame(2, TesseraTemplate::query()->count());
        $estraneo = TipoSocio::create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Altrui']);
        $this->post(route('tessere.disegno.nuovo'), ['tipo_socio_id' => $estraneo->id])->assertNotFound();
    }

    public function test_senza_testo_l_a4_storico_usa_ancora_quello_della_categoria(): void
    {
        $categoria = CategoriaSocio::create(['associazione_id' => $this->assoc->id, 'nome' => 'Volontari', 'testo_tessera' => 'Testo della categoria']);
        $tessera = $this->tessera(['categoria_socio_id' => $categoria->id]);
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo('categoria')])]);
        $this->assertStringContainsString('Testo della categoria', app(TesseraPdfRenderer::class)->datiCard($tessera, $this->assoc, false)['testoTessera']);

        // Il testo di un modello con il disegno si può lasciare vuoto, gli altri no
        $dati = ['titolo' => 'Tessera', 'contenuto' => '', 'attivo' => '1'];
        $this->actingAs($this->admin)->put(route('tessere.templates.update', $modello), $dati)->assertSessionHasNoErrors();
        $this->assertNotNull($modello->refresh()->disegno);
        $senza = $this->modello($this->tipo());
        $this->put(route('tessere.templates.update', $senza), $dati + ['tipo_socio_id' => $senza->tipo_socio_id])->assertSessionHasErrors('contenuto');
    }

    /** @return array<string, array{0: callable(self): mixed, 1: string}> */
    public static function disegniNonValidi(): array
    {
        $uno = fn (array $elemento): callable => fn (self $t): array => $t->disegno([$elemento]);
        $campo = fn (array $altro): callable => fn (self $t): array => $t->disegno([$t->campo('nome', $altro)]);

        return [
            'non è JSON' => [fn (): string => '{rotto', 'non è leggibile'],
            'senza fronte' => [fn (): array => ['retro' => null], 'Fronte'],
            'tipo sconosciuto' => [$uno(['tipo' => 'html', 'x' => 1, 'y' => 1, 'w' => 5]), 'tipo sconosciuto'],
            'codice fiscale' => [fn (self $t): array => $t->disegno([$t->campo('codice_fiscale')]), 'elemento 1'],
            'colore con CSS' => [$campo(['colore' => 'red;background:url(//x)']), 'colore'],
            'allineamento inventato' => [$campo(['allinea' => 'justify']), 'elemento 1'],
            'misura come testo' => [$campo(['x' => '1e1']), 'non è un numero'],
            'fuori dai limiti' => [$campo(['x' => 500]), 'distanza da sinistra'],
            'carattere enorme' => [$campo(['dimensione' => 400]), 'dimensione del testo'],
            'QR troppo piccolo' => [$uno(['tipo' => 'qr', 'x' => 1, 'y' => 1, 'w' => 8]), 'larghezza'],
            'QR fuori dalla carta' => [$uno(['tipo' => 'qr', 'x' => 75, 'y' => 1, 'w' => 18]), 'distanza da sinistra'],
            'testo vuoto' => [fn (self $t): array => $t->disegno([$t->testo('')]), 'scrivi il testo'],
            'testo troppo lungo' => [fn (self $t): array => $t->disegno([$t->testo(str_repeat('a', DisegnoTessera::MAX_TESTO + 1))]), 'elemento 1'],
            'troppi elementi' => [fn (self $t): array => $t->disegno(array_fill(0, DisegnoTessera::MAX_ELEMENTI + 1, $t->campo())), 'al massimo'],
            'percorso al posto dello sfondo' => [fn (self $t): array => $t->disegno([], '../../.env'), 'Fronte'],
            'sfondo che non è suo' => [fn (self $t): array => $t->disegno([], 'sfondo-aaaaaaaaaaaaaaaaaaaaaaaa.jpg'), 'caricala di nuovo'],
            'retro non valido' => [fn (self $t): array => $t->disegno([], null, ['colore' => '#fff', 'immagine' => null, 'elementi' => []]), 'Retro'],
        ];
    }

    #[DataProvider('disegniNonValidi')]
    public function test_un_disegno_non_valido_non_si_salva(callable $disegno, string $messaggio): void
    {
        $modello = $this->modello();
        $risposta = $this->salva($modello, $disegno($this), attiva: true)->assertUnprocessable()->assertJsonValidationErrors('disegno');
        $this->assertStringContainsString($messaggio, $risposta->json('errors.disegno.0'));
        $this->assertNull($modello->refresh()->disegno_bozza);
        $this->assertNull($modello->disegno);
    }

    public function test_si_salva_solo_cio_che_si_conosce_e_l_html_resta_testo(): void
    {
        $modello = $this->modello();
        $elemento = $this->testo("<img src=x onerror=alert(1)>\u{202E}", ['style' => 'position:fixed', 'src' => 'http://esempio.test/x.png', 'x' => 5.123456]);
        $this->salva($modello, $this->disegno([$elemento]) + ['css' => 'x'], attiva: true)->assertOk();
        $salvato = $modello->refresh()->disegno;
        $this->assertSame(['fronte', 'retro'], array_keys($salvato));
        $this->assertEqualsCanonicalizing(['tipo', 'x', 'y', 'w', 'bloccato', 'dimensione', 'colore', 'grassetto', 'maiuscolo', 'allinea', 'testo'], array_keys($salvato['fronte']['elementi'][0]));
        $this->assertSame([5.12, '<img src=x onerror=alert(1)>'], [$salvato['fronte']['elementi'][0]['x'], $salvato['fronte']['elementi'][0]['testo']]);

        $card = app(TesseraPdfRenderer::class)->datiCard($this->tessera(), $this->assoc);
        $html = view('tessere.partials.card-disegno', ['lato' => $card['disegno']['fronte']])->render();
        $this->assertStringContainsString('&lt;img', $html);
        $this->assertStringNotContainsString('<img', $html);
        // Nell'editor il JSON non può chiudere il suo <script>
        $modello->update(['disegno_bozza' => $this->disegno([$this->testo('</script><b>')])]);
        $this->get(route('tessere.disegno.modifica', $modello))->assertOk()->assertDontSee('</script><b>', false);
    }

    public function test_chi_salva_per_secondo_viene_avvisato(): void
    {
        $modello = $this->modello();
        $this->salva($modello, $this->disegno([$this->testo('Primo')]))->assertOk();
        $this->salva($modello, $this->disegno([$this->testo('Secondo')]))->assertConflict()->assertJson(['versione' => 1]);
        $this->assertSame('Primo', $modello->refresh()->disegno_bozza['fronte']['elementi'][0]['testo']);
        // Dopo l'avviso può scegliere di tenere il suo
        $this->salva($modello, $this->disegno([$this->testo('Secondo')]), 1)->assertOk();
        // Anche il ritorno alla classica conta come una modifica
        $this->salva($modello, $this->disegno([$this->testo('Terzo')]), 2, true)->assertOk();
        $this->delete(route('tessere.disegno.classica', $modello));
        $this->salva($modello, $this->disegno(), 3, true)->assertConflict();
        $this->assertNull($modello->refresh()->disegno);
    }

    public function test_un_modello_spento_tiene_solo_la_bozza(): void
    {
        $modello = $this->modello(dati: ['attivo' => false]);
        $this->salva($modello, $this->disegno([$this->campo()]), attiva: true)->assertUnprocessable()->assertJsonFragment(['message' => 'Questo modello non è attivo: attivalo dalla pagina dei template, poi usa il disegno.']);
        $this->salva($modello, $this->disegno([$this->campo()]))->assertOk();
        $this->assertNull($modello->refresh()->disegno);
    }

    public function test_senza_permesso_non_si_disegna(): void
    {
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo()])]);
        $this->actingAs(Utente::factory()->operatore()->create(['associazione_id' => $this->assoc->id]));
        $this->nessunAccesso($modello, 403);
        $this->post(route('tessere.disegno.nuovo'))->assertForbidden();
        $this->assertNotNull($modello->refresh()->disegno);
    }

    public function test_il_disegno_di_un_altra_associazione_non_si_tocca_e_non_si_vede(): void
    {
        $modello = $this->modello();
        $nome = $this->carica($modello)->json('nome');
        $modello->update(['disegno' => $this->disegno([$this->testo('Loro')], $nome)]);
        $altra = Associazione::factory()->create();
        $this->actingAs($this->creaAdmin($altra));
        $this->nessunAccesso($modello, 404, $nome);

        // Il nome dell'immagine di un altro non entra nel proprio disegno, e il disegno altrui non si stampa
        $mio = TesseraTemplate::create(['associazione_id' => $altra->id, 'titolo' => 'Mia', 'contenuto' => '', 'attivo' => true]);
        $this->putJson(route('tessere.disegno.salva', $mio), ['disegno' => json_encode($this->disegno([], $nome)), 'versione' => 0])->assertUnprocessable();
        $socio = Socio::factory()->create(['associazione_id' => $altra->id]);
        $tessera = Tessera::factory()->create(['associazione_id' => $altra->id, 'socio_id' => $socio->id]);
        $this->assertNull(app(TesseraPdfRenderer::class)->datiCard($tessera, $altra)['disegno']);
    }

    private function nessunAccesso(TesseraTemplate $modello, int $stato, string $nome = 'sfondo-x.jpg'): void
    {
        $disegno = json_encode($this->disegno());
        $this->get(route('tessere.disegno.modifica', $modello))->assertStatus($stato);
        $this->putJson(route('tessere.disegno.salva', $modello), ['disegno' => $disegno, 'versione' => 0])->assertStatus($stato);
        $this->delete(route('tessere.disegno.classica', $modello))->assertStatus($stato);
        $this->post(route('tessere.disegno.anteprima', $modello), ['disegno' => $disegno, 'esempio' => 'normale', 'formato' => 'cr80'])->assertStatus($stato);
        $this->postJson(route('tessere.disegno.immagine', $modello), ['immagine' => UploadedFile::fake()->image('a.jpg', 400, 300)])->assertStatus($stato);
        $this->get(route('tessere.disegno.file', [$modello, $nome]))->assertStatus($stato);
    }

    public function test_lo_sfondo_si_ricodifica_senza_metadati_e_avvisa_sotto_i_300_dpi(): void
    {
        $modello = $this->modello();
        $byte = (string) UploadedFile::fake()->image('a.jpg', 1100, 700)->getContent();
        $sporca = substr($byte, 0, 2)."\xFF\xFE\x00\x0DSEGRETO-GPS".substr($byte, 2).'<?php echo 1; ?>';
        $buona = $this->carica($modello, UploadedFile::fake()->createWithContent('nome della foto.jpg', $sporca))->assertCreated()->assertJson(['avviso' => null]);
        $this->assertMatchesRegularExpression('/\Asfondo-[0-9a-f]{24}\.jpg\z/', $buona->json('nome'));
        $salvata = (string) file_get_contents($modello->refresh()->getFirstMedia(TesseraTemplate::COLLEZIONE_SFONDI)->getPath());
        $this->assertStringNotContainsString('SEGRETO', $salvata);
        $this->assertStringNotContainsString('<?php', $salvata);
        $this->get($buona->json('url'))->assertOk()->assertHeader('content-type', 'image/jpeg');

        // Un PNG diventa JPEG; piccolo passa, ma con l'avviso
        $piccola = $this->carica($modello, UploadedFile::fake()->image('b.png', 500, 320))->assertCreated();
        $this->assertStringContainsString('dpi', $piccola->json('avviso'));
        $this->assertStringEndsWith('.jpg', $piccola->json('nome'));
    }

    public function test_i_file_che_non_sono_immagini_non_passano(): void
    {
        $modello = $this->modello();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="900" height="600"><script>alert(1)</script></svg>';
        foreach ([
            UploadedFile::fake()->createWithContent('a.jpg', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('a.png', $svg),
            UploadedFile::fake()->image('a.gif', 900, 600),
            UploadedFile::fake()->image('a.jpg', 100, 60),
            UploadedFile::fake()->image('a.jpg', 900, 600)->size(9000),
            // Intestazione giusta, contenuto troncato
            UploadedFile::fake()->createWithContent('a.jpg', substr((string) UploadedFile::fake()->image('a.jpg', 900, 600)->getContent(), 0, 200)),
        ] as $i => $file) {
            $this->assertSame(422, $this->carica($modello, $file)->status(), "file {$i}");
        }
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_le_immagini_non_usate_si_cancellano_e_quelle_del_modello_vanno_via_con_lui(): void
    {
        $modello = $this->modello();
        $vecchia = $this->carica($modello)->json('nome');
        $inUso = $this->carica($modello)->json('nome');
        $this->travel(2)->days();
        $nuova = $this->carica($modello)->json('nome');
        // La vecchia e quella «in uso» non sono ancora in un disegno: spariscono al caricamento
        $this->assertSame([$nuova], $modello->refresh()->getMedia(TesseraTemplate::COLLEZIONE_SFONDI)->pluck('file_name')->all());
        $this->assertNotContains($nuova, [$vecchia, $inUso]);

        $this->salva($modello, $this->disegno([], $nuova), attiva: true)->assertOk();
        $this->travel(2)->days();
        $this->salva($modello, $this->disegno(), 1)->assertOk();
        $this->assertCount(1, Storage::disk('media_private')->allFiles(), 'il disegno in uso la usa ancora');
        $this->delete(route('tessere.templates.destroy', $modello))->assertRedirect();
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_un_nome_lungo_si_riduce_fino_a_starci(): void
    {
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo('cognome', ['w' => 40, 'dimensione' => 14])])]);
        $this->pdf($this->tessera(['cognome' => 'Rossi']));
        $this->assertEquals(14, $this->pezzi('testo')[0]['punti']);

        $this->pdf($this->tessera(['cognome' => 'Della Rovere Montefeltro di Casalbuttano']));
        $pezzo = $this->pezzi('testo')[0];
        $this->assertSame('Della Rovere Montefeltro di Casalbuttano', $pezzo['testo']);
        $this->assertLessThan(14, $pezzo['punti']);
        $this->assertGreaterThanOrEqual(ImpaginaTessera::PUNTI_MINIMI, $pezzo['punti']);
        $metrica = app('dompdf')->getFontMetrics();
        $this->assertLessThanOrEqual(40.01, $metrica->getTextWidth($pezzo['testo'], $metrica->getFont('DejaVu Sans', 'normal'), $pezzo['punti']) * 25.4 / 72);

        // Oltre il minimo si taglia con i puntini, mai fuori dal riquadro
        $modello->update(['disegno' => $this->disegno([$this->campo('cognome', ['w' => 15, 'dimensione' => 14])])]);
        $this->pdf($this->tessera(['cognome' => 'Della Rovere Montefeltro di Casalbuttano']));
        $this->assertStringEndsWith('…', $this->righe()[0]);
        $this->assertEquals(ImpaginaTessera::PUNTI_MINIMI, $this->pezzi('testo')[0]['punti']);
    }

    public function test_il_maiuscolo_vale_per_dati_prefisso_e_testo_libero(): void
    {
        $modello = $this->modello();
        $this->salva($modello, $this->disegno([
            $this->campo('nome_completo', ['prefisso' => 'Socio', 'maiuscolo' => true]),
            $this->testo("Città più bella\nStraße", ['maiuscolo' => true]),
            $this->campo('cognome'),
        ]), attiva: true)->assertOk();
        $this->assertSame([true, true, false], array_column($modello->refresh()->disegno['fronte']['elementi'], 'maiuscolo'));

        $tessera = $this->tessera(['nome' => 'Niccolò', 'cognome' => "D'Amèlio"]);
        $this->pdf($tessera);
        $this->assertSame(["SOCIO NICCOLÒ D'AMÈLIO", 'CITTÀ PIÙ BELLA', 'STRASSE', "D'Amèlio"], $this->righe());

        // In maiuscolo è più largo: si riduce prima, e l'anagrafica resta com'era
        $misura = function (bool $maiuscolo) use ($modello, $tessera): float {
            $modello->update(['disegno' => $this->disegno([$this->campo('cognome', ['w' => 20, 'dimensione' => 14, 'maiuscolo' => $maiuscolo])])]);
            $this->pdf($tessera);

            return $this->pezzi('testo')[0]['punti'];
        };
        $this->assertLessThan($misura(false), $misura(true));
        $this->assertSame("D'Amèlio", $tessera->socio->fresh()->cognome);
        $this->salva($modello, $this->disegno([$this->campo('cognome', ['maiuscolo' => 'si'])]), $modello->refresh()->disegno_versione)->assertUnprocessable();
    }

    public function test_il_numero_socio_si_stampa_anche_senza_zeri_iniziali(): void
    {
        foreach (['042' => '42', '000' => '0', '7' => '7', '100' => '100', '0/12' => '0/12', 'A007' => 'A007', '007/2024' => '007/2024', '0042A' => '0042A', '' => ''] as $numero => $breve) {
            $this->assertSame($breve, DisegnoTessera::numeroBreve((string) $numero));
        }

        $this->modello(dati: ['disegno' => $this->disegno([$this->campo('numero_socio'), $this->campo('numero_socio_breve', ['prefisso' => 'N.'])])]);
        $tessera = $this->tessera(['numero_socio' => '042']);
        $this->pdf($tessera);
        $this->assertSame(['042', 'N. 42'], $this->righe());
        $this->assertSame('042', $tessera->socio->fresh()->numero_socio);
    }

    public function test_l_editor_offre_maiuscolo_e_numero_breve(): void
    {
        $this->actingAs($this->admin)->get(route('tessere.disegno.modifica', $this->modello()))->assertOk()
            ->assertSee('data-prop="maiuscolo"', false)->assertSee('data-aggiungi="numero_socio_breve"', false)->assertSee('Numero socio senza zeri iniziali');
        foreach (app(AnteprimaTessera::class)->esempi($this->assoc) as $esempio) {
            $this->assertEqualsCanonicalizing(array_keys(DisegnoTessera::CAMPI), array_keys($esempio['valori']));
        }
    }

    public function test_senza_foto_logo_o_sfondo_la_tessera_si_stampa_lo_stesso(): void
    {
        $modello = $this->modello();
        $nome = $this->carica($modello)->json('nome');
        $modello->update(['disegno' => $this->disegno([
            ['tipo' => 'foto', 'x' => 5, 'y' => 5, 'w' => 20, 'h' => 25], ['tipo' => 'logo', 'x' => 60, 'y' => 5, 'w' => 15, 'h' => 10], $this->campo('numero_socio', ['prefisso' => 'Socio']), $this->campo('tipo_socio', ['prefisso' => 'Tipo']),
        ], $nome)]);
        $tessera = $this->tessera(['numero_socio' => '0042', 'tipo_socio_id' => null]);

        $this->pdf($tessera);
        $this->assertCount(1, $this->pezzi('immagine'), 'solo lo sfondo');
        $this->assertSame(['Socio 0042'], $this->righe(), 'un dato vuoto non lascia il suo prefisso');

        Storage::disk('media_private')->delete(Storage::disk('media_private')->allFiles());
        $this->assertSame(1, $this->pagine($this->pdf($tessera)));
        $this->assertSame([], $this->pezzi('immagine'));
        $this->get(route('tessere.disegno.modifica', $modello))->assertOk();
        $this->get(route('tessere.disegno.file', [$modello, $nome]))->assertNotFound();
    }

    public function test_foto_logo_e_sfondo_entrano_nel_pdf_come_file_e_non_come_copie_in_memoria(): void
    {
        $modello = $this->modello();
        $nome = $this->carica($modello)->json('nome');
        $this->assoc->addMedia(UploadedFile::fake()->image('logo.png', 200, 100))->toMediaCollection('logo');
        $modello->update(['disegno' => $this->disegno([['tipo' => 'foto', 'x' => 5, 'y' => 5, 'w' => 20, 'h' => 25], ['tipo' => 'logo', 'x' => 60, 'y' => 5, 'w' => 15, 'h' => 10]], $nome)]);
        for ($i = 0; $i < 3; $i++) {
            $socio = $this->tessera()->socio;
            $socio->addMedia(UploadedFile::fake()->image("f{$i}.jpg", 200, 200))->toMediaCollection('foto');
        }
        $massiva = $this->actingAs($this->admin)->withSession(['associazione_id' => $this->assoc->id])->get(route('tessere.stampa-massiva', ['anno' => OraItaliana::oggi()->year, 'formato' => 'a4-10']))->assertOk();
        $this->assertSame(1, $this->pagine((string) $massiva->streamedContent()));
        $sfondi = [];
        foreach (array_keys($this->stampate) as $i) {
            $immagini = $this->pezzi('immagine', $i);
            $this->assertCount(3, $immagini);
            foreach ($immagini as $immagine) {
                $this->assertFileExists((string) $immagine['src']);
            }
            $sfondi[] = $immagini[0]['src'];
            // La foto quadrata riempie il riquadro 20 × 25 senza deformarsi, il logo ci sta dentro
            $this->assertEqualsWithDelta([25, 25], [$immagini[1]['iw'], $immagini[1]['ih']], 0.01);
            $this->assertEqualsWithDelta([15, 7.5], [$immagini[2]['iw'], $immagini[2]['ih']], 0.01);
        }
        $this->assertCount(3, $sfondi);
        $this->assertCount(1, array_unique($sfondi));
    }

    public function test_il_retro_aggiunge_una_pagina_anche_nella_stampa_massiva(): void
    {
        $retro = ['colore' => '#eeeeee', 'immagine' => null, 'elementi' => [$this->campo('data_scadenza', ['prefisso' => 'Scade il'])]];
        $tipo = $this->tipo();
        $this->modello($tipo, ['disegno' => $this->disegno([$this->campo('nome')], null, $retro)]);
        $this->modello(dati: ['disegno' => $this->disegno([$this->campo('nome')])]);
        $tessera = $this->tessera(['tipo_socio_id' => $tipo->id]);
        $this->assertSame(2, $this->pagine($this->pdf($tessera)));
        $this->assertSame(['Scade il '.$tessera->data_scadenza->format('d/m/Y')], $this->righe(0, 'retro'));
        $this->assertSame(2, $this->pagine($this->pdf($tessera, 'a4-10')));

        // Chi non ha il retro prende comunque due pagine: fronte e retro restano in ordine
        $this->tessera(['tipo_socio_id' => null]);
        $massiva = $this->withSession(['associazione_id' => $this->assoc->id])->get(route('tessere.stampa-massiva', ['anno' => OraItaliana::oggi()->year, 'formato' => 'cr80']))->assertOk();
        $this->assertSame(4, $this->pagine((string) $massiva->streamedContent()));
    }

    public function test_il_testo_libero_va_a_capo_e_l_ordine_degli_elementi_resta(): void
    {
        $this->modello(dati: ['disegno' => $this->disegno([
            ['tipo' => 'forma', 'x' => 0, 'y' => 0, 'w' => 85.6, 'h' => 10, 'colore' => '#AA0000'],
            $this->testo("Prima riga\nuna seconda frase abbastanza lunga da andare a capo", ['w' => 30]),
        ])]);
        $this->pdf($this->tessera());
        $this->assertSame(['forma', 'testo'], array_values(array_unique(array_column($this->stampate[0]['disegno']['fronte']['pezzi'], 'tipo'))));
        $this->assertSame('#aa0000', $this->pezzi('forma')[0]['colore']);
        $righe = $this->righe();
        $this->assertSame('Prima riga', $righe[0]);
        $this->assertGreaterThan(2, count($righe));
        $this->assertSame('una seconda frase abbastanza lunga da andare a capo', implode(' ', array_slice($righe, 1)));
    }

    public function test_l_anteprima_in_pdf_usa_dati_inventati_e_non_salva(): void
    {
        $modello = $this->modello();
        $this->tessera(['nome' => 'Persona', 'cognome' => 'Vera']);
        $disegno = json_encode($this->disegno([$this->campo('nome_completo', ['w' => 80]), ['tipo' => 'foto', 'x' => 5, 'y' => 20, 'w' => 20, 'h' => 25]]));
        $this->actingAs($this->admin);
        $attesi = [['normale', 'cr80', 1, 'Anna Rossi'], ['lungo', 'cr80', 1, 'Maria Antonietta Elisabetta Della Rovere Montefeltro di Casalbuttano'], ['minimo', 'a4-10', 10, 'Ugo Re']];
        foreach ($attesi as [$esempio, $formato, $copie, $nome]) {
            $pdf = $this->post(route('tessere.disegno.anteprima', $modello), ['disegno' => $disegno, 'esempio' => $esempio, 'formato' => $formato])->assertOk()->assertHeader('content-type', 'application/pdf');
            $this->assertSame(1, $this->pagine((string) $pdf->getContent()));
            $this->assertCount($copie, $this->stampate);
            $this->assertSame([$nome], $this->righe());
            // Il segnaposto della foto c'è solo quando l'esempio ha la foto
            $this->assertCount($esempio === 'minimo' ? 0 : 1, $this->pezzi('forma'));
        }
        $this->assertNull($modello->refresh()->disegno_bozza);
        $this->postJson(route('tessere.disegno.anteprima', $modello), ['disegno' => $disegno, 'esempio' => 'altro', 'formato' => 'a4'])->assertJsonValidationErrors(['esempio', 'formato']);
    }

    public function test_le_disposizioni_di_partenza_sono_valide_e_hanno_il_qr(): void
    {
        $disposizioni = DisposizioniTessera::tutte();
        $this->assertCount(4, $disposizioni);
        foreach ($disposizioni as $chiave => $disposizione) {
            $disegno = DisegnoTessera::valida(['fronte' => $disposizione['fronte'], 'retro' => null]);
            $this->assertContains('qr', array_column($disegno['fronte']['elementi'], 'tipo'), $chiave);
        }
        // Quella chiesta nella issue: grafica propria e sopra solo i dati essenziali
        $this->assertContains('anno', array_column($disposizioni['grafica']['fronte']['elementi'], 'campo'));
        $this->assertContains('numero_socio', array_column($disposizioni['grafica']['fronte']['elementi'], 'campo'));
        $this->expectException(ValidationException::class);
        DisegnoTessera::valida('niente');
    }

    public function test_il_font_dell_editor_e_quello_della_stampa(): void
    {
        $this->actingAs($this->admin);
        $risposta = $this->get(route('tessere.disegno.font', 'grassetto'))->assertOk()->assertHeader('content-type', 'font/ttf');
        $this->assertSame('DejaVuSans-Bold.ttf', $risposta->baseResponse->getFile()->getFilename());
        $this->get(route('tessere.disegno.font', 'altro'))->assertNotFound();
        $this->post('/logout');
        $this->app['auth']->forgetGuards();
        $this->get(route('tessere.disegno.font', 'normale'))->assertRedirect('/login');
    }

    public function test_nell_area_soci_si_scarica_la_tessera_disegnata(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->assoc->id, 'nome' => 'Anna', 'cognome' => 'Rossi']);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->assoc->id]);
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo()])]);
        $scarica = fn (): TestResponse => $this->actingAs($socio, 'socio')->get(route('area-soci.tessere.pdf', ['tessera' => $tessera->id]))->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->assertStringContainsString('attachment', (string) $scarica()->headers->get('content-disposition'));
        $this->assertSame(['Anna Rossi'], $this->righe());
        // Senza disegno torna il PDF di prima, che non passa dalla vista CR80
        $modello->update(['disegno' => null]);
        $this->stampate = [];
        $scarica();
        $this->assertSame([], $this->stampate);
    }

    public function test_dal_link_dell_email_si_scarica_la_tessera_disegnata(): void
    {
        $tessera = $this->tessera(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo()])]);
        auth()->logout();

        $this->get(InvioTessere::link($tessera))->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertSame(['Anna Rossi'], $this->righe());

        $modello->update(['disegno' => null]);
        $this->stampate = [];
        $this->get(InvioTessere::link($tessera))->assertOk();
        $this->assertSame([], $this->stampate);
    }

    public function test_l_email_di_benvenuto_allega_la_tessera_disegnata(): void
    {
        $tessera = $this->tessera(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $modello = $this->modello(dati: ['disegno' => $this->disegno([$this->campo()])]);
        $richiesta = RichiestaIscrizione::query()->create(['associazione_id' => $this->assoc->id, 'socio_id' => $tessera->socio_id, 'stato' => RichiestaIscrizione::STATO_APPROVATA, 'dati_form' => ['nome' => 'Anna']]);
        $email = fn (): MailMessage => (new IscrizioneApprovataNotification($richiesta, '1', $tessera->id))->toMail(new AnonymousNotifiable);

        $this->assertCount(1, $email()->rawAttachments);
        $this->assertSame(['Anna Rossi'], $this->righe());

        // Senza disegno resta l'A4 di sempre
        $modello->update(['disegno' => null]);
        $this->stampate = [];
        $this->assertCount(1, $email()->rawAttachments);
        $this->assertSame([], $this->stampate);
    }

    public function test_un_numero_socio_con_le_barre_non_rompe_il_nome_del_file(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->assoc->id, 'numero_socio' => 'A/12\\3']);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->assoc->id, 'anno_validita' => 2026]);
        $this->modello(dati: ['disegno' => $this->disegno([$this->campo('numero_socio')])]);
        $nome = fn (TestResponse $risposta): string => (string) $risposta->assertOk()->assertHeader('content-type', 'application/pdf')->headers->get('content-disposition');

        $this->assertStringContainsString('tessera_A123.pdf', $nome($this->get(InvioTessere::link($tessera))));
        $this->assertSame(['A/12\\3'], $this->righe(), 'sulla tessera il numero resta intero');
        $this->actingAs($this->admin);
        $this->assertStringContainsString('tessera_A123.pdf', $nome($this->get(route('tessere.stampa', $tessera))));
        // Anche sull'A4; l'area soci tiene il suo nome, con l'anno
        $this->assertStringContainsString('tessera_A123.pdf', $nome($this->get(route('tessere.pdf', $tessera))));
        $this->assertStringContainsString('tessera_A123_2026.pdf', $nome($this->actingAs($socio, 'socio')->get(route('area-soci.tessere.pdf', ['tessera' => $tessera->id]))));
    }

    public function test_uno_sfondo_appena_tolto_resta_almeno_un_giorno(): void
    {
        $modello = $this->modello();
        $nome = $this->carica($modello)->json('nome');
        $con = $this->disegno([], $nome);
        $this->salva($modello, $con, 0, true)->assertOk();

        // Caricato da tempo, tolto adesso: «Annulla» lo riporta e si salva ancora
        $this->travel(10)->days();
        $this->salva($modello, $this->disegno(), 1, true)->assertOk();
        $this->travel(20)->hours();
        $this->salva($modello, $con, 2, true)->assertOk();
        // Tornato in uso, il conto riparte
        $this->travel(20)->hours();
        $this->salva($modello, $this->disegno(), 3, true)->assertOk();
        $this->travel(20)->hours();
        $this->salva($modello, $this->disegno(), 4, true)->assertOk();
        $this->assertCount(1, Storage::disk('media_private')->allFiles());

        $this->travel(5)->hours();
        $this->salva($modello, $this->disegno(), 5, true)->assertOk();
        $this->assertSame([], Storage::disk('media_private')->allFiles());
    }

    public function test_generico_apre_il_modello_in_uso_e_non_quello_di_un_tipo_eliminato(): void
    {
        $tipo = $this->tipo();
        $delTipo = $this->modello($tipo, ['disegno' => $this->disegno([$this->testo('Del tipo')])]);
        $this->travel(1)->hours();
        $generico = $this->modello(dati: ['disegno' => $this->disegno([$this->testo('Di tutti')])]);
        $this->actingAs($this->admin)->delete(route('tipi-socio.destroy', $tipo))->assertRedirect();
        $this->assertNull($delTipo->refresh()->tipo_socio_id);

        $this->post(route('tessere.disegno.nuovo'))->assertRedirect(route('tessere.disegno.modifica', $generico));
        // Un modello spento non si stampa: non ha la precedenza
        $generico->update(['attivo' => false]);
        $this->post(route('tessere.disegno.nuovo'))->assertRedirect(route('tessere.disegno.modifica', $delTipo));
        $this->assertSame(2, TesseraTemplate::query()->count());
    }

    public function test_la_copia_della_configurazione_porta_disegno_e_immagini(): void
    {
        $tipo = $this->tipo();
        $generico = $this->modello();
        $nome = $this->carica($generico)->json('nome');
        $generico->update(['disegno' => $this->disegno([$this->campo()], $nome)]);
        $this->modello($tipo, ['disegno' => $this->disegno([$this->testo('Solo per il tipo')])]);

        $nuova = Associazione::factory()->create();
        app(CloneAssociazioneConfigService::class)->clone($this->assoc, $nuova, ['templates' => true]);
        $copie = TesseraTemplate::allTenants()->where('associazione_id', $nuova->id)->get();
        $this->assertCount(2, $copie);
        // Il tipo non è stato copiato: il suo disegno resta bozza e non finisce sulla tessera di tutti
        $this->assertSame([null], $copie->filter(fn (TesseraTemplate $t): bool => ($t->disegno_bozza['fronte']['immagine'] ?? null) === null)->pluck('disegno')->all());
        $copia = $copie->first(fn (TesseraTemplate $t): bool => $t->disegno !== null);
        $this->assertSame($nome, $copia->disegno['fronte']['immagine']);
        $this->assertNotSame($generico->getFirstMediaPath(TesseraTemplate::COLLEZIONE_SFONDI), $copia->getFirstMediaPath(TesseraTemplate::COLLEZIONE_SFONDI));

        // Cancellare l'originale non toglie lo sfondo alla copia
        $generico->delete();
        $socio = Socio::factory()->create(['associazione_id' => $nuova->id]);
        $tessera = Tessera::factory()->create(['associazione_id' => $nuova->id, 'socio_id' => $socio->id]);
        $card = app(TesseraPdfRenderer::class)->datiCard($tessera, $nuova);
        $this->assertSame('immagine', $card['disegno']['fronte']['pezzi'][0]['tipo']);
    }

    public function test_una_riga_vuota_nel_testo_lascia_lo_spazio(): void
    {
        $modello = $this->modello();
        $this->salva($modello, $this->disegno([$this->testo("Prima\n\nTerza")]), attiva: true)->assertOk();
        $this->pdf($this->tessera());
        $this->assertSame(['Prima', 'Terza'], $this->righe());
        [$prima, $terza] = $this->pezzi('testo');
        $this->assertEqualsWithDelta(2 * $prima['h'], $terza['y'] - $prima['y'], 0.001);
    }
}
