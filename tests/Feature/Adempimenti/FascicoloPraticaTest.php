<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\BilancioSociale;
use App\Models\Corso;
use App\Models\Esercizio;
use App\Models\Movimento;
use App\Models\PraticaRegistro;
use App\Models\RaccoltaFondi;
use App\Models\Riunione;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Economia\CalendarioEsercizi;
use App\Services\Economia\RendicontoPerCassa;
use App\Services\Pdf\PdfArchivio;
use App\Services\Verbali\PdfVerbale;
use App\Settings\EnteSettings;
use App\Support\Media\CaricaAllegato;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;
use ZipArchive;

/** ZIP con quello che serve per presentare una pratica al RUNTS (#406). */
class FascicoloPraticaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-05-10 10:00:00');
        Storage::fake('media_private');
        $this->configuraTenant();
        $this->associazione->update(['nome' => 'Circolo Prova', 'codice_fiscale' => '91000000001']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function pratica(string $tipo = 'bilancio', string $evento = '2026-12-31'): PraticaRegistro
    {
        return PraticaRegistro::create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'evento_il' => $evento]);
    }

    private function verbale(bool $approvato = true): Verbale
    {
        return Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Assemblea di bilancio', 'numero' => 1, 'anno' => 2027, 'data_riunione' => '2027-04-20',
            'tipo_riunione' => 'Assemblea ordinaria', 'presenti' => 'Ada Alfa', 'deliberazioni' => 'Si approva il bilancio.', 'approvato' => $approvato]);
    }

    private function chiudi(?Verbale $verbale, string $dal = '2026-01-01', string $al = '2026-12-31'): void
    {
        $riunione = Riunione::factory()->create(['associazione_id' => $this->associazione->id, 'data_ora' => '2027-04-20 21:00:00', 'stato' => Riunione::STATO_SVOLTA, 'verbale_id' => $verbale?->id]);
        Esercizio::create(['associazione_id' => $this->associazione->id, 'dal' => $dal, 'al' => $al, 'chiuso_il' => '2027-04-21 10:00:00', 'riunione_id' => $riunione->id,
            'rendiconto' => (new RendicontoPerCassa((int) substr($al, 0, 4), CalendarioEsercizi::per($this->associazione->refresh())))->daConservare()]);
    }

    /** @return array<string, string> nome => contenuto */
    private function fascicolo(PraticaRegistro $pratica, string $modello = 'D'): array
    {
        $percorso = $this->get(route('pratiche.fascicolo', ['pratica' => $pratica, 'modello' => $modello]))->assertOk()->assertHeader('Content-Type', 'application/zip')->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($percorso));
        $file = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $file[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $file;
    }

    public function test_per_il_bilancio_ci_sono_tutti_i_documenti_dell_esercizio(): void
    {
        $this->chiudi($this->verbale());
        RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => 'Arance della salute', 'dal' => '2026-01-20', 'al' => '2026-02-01']);
        // A cavallo: conta la data di fine
        RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => 'Stelle di Natale', 'dal' => '2026-12-20', 'al' => '2027-01-06']);
        BilancioSociale::create(['associazione_id' => $this->associazione->id, 'anno' => 2026, 'stato' => BilancioSociale::STATO_APPROVATO]);
        $pratica = $this->pratica();
        CaricaAllegato::su($pratica, UploadedFile::fake()->createWithContent('Relazione del revisore.pdf', "%PDF-1.4\n%%EOF"));

        $file = $this->fascicolo($pratica);
        $this->assertSame(['dati-portale.csv', 'rendiconto-per-cassa-2026-modello-D.pdf', 'verbale-di-approvazione.pdf', 'raccolte-fondi/01-arance-della-salute.pdf', 'bilancio-sociale-2026.pdf',
            'allegati/01-relazione-del-revisore.pdf', 'LEGGIMI.txt'], array_keys($file));
        foreach (array_filter($file, fn (string $nome): bool => str_ends_with($nome, '.pdf') && ! str_starts_with($nome, 'allegati/'), ARRAY_FILTER_USE_KEY) as $nome => $pdf) {
            $this->assertStringStartsWith('%PDF', $pdf, $nome);
            $this->assertStringContainsString('GTS_PDFA1', $pdf, $nome);
        }
        $this->assertStringContainsString('"Codice fiscale";91000000001', $file['dati-portale.csv']);
        foreach (['RUNTS: Deposito del bilancio', 'Da inviare entro il 29/06/2027', '[ ] Rendiconti delle raccolte fondi', 'Rendiconto: mancano i saldi', 'non sono passati da un validatore'] as $atteso) {
            $this->assertStringContainsString($atteso, $file['LEGGIMI.txt']);
        }
        $this->assertStringNotContainsString('Non ci sono:', $file['LEGGIMI.txt']);
        $riga = Activity::query()->where('event', 'esportato')->sole();
        $this->assertSame(['Fascicolo della pratica', $pratica->id, 6], [$riga->description, $riga->subject_id, $riga->properties['righe']]);

        $this->assertArrayHasKey('rendiconto-per-cassa-2026-modello-E.pdf', $this->fascicolo($pratica, 'E'));
        // Un modello che non esiste torna al D
        $this->assertArrayHasKey('rendiconto-per-cassa-2026-modello-D.pdf', $this->fascicolo($pratica, '../X'));
    }

    public function test_le_bozze_restano_fuori_e_il_leggimi_dice_perche(): void
    {
        Movimento::create(['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 10, 'data' => '2026-11-03', 'descrizione' => 'Senza voce', 'metodo' => 'contanti']);
        $this->chiudi($this->verbale(approvato: false));
        BilancioSociale::create(['associazione_id' => $this->associazione->id, 'anno' => 2026]);

        $file = $this->fascicolo($this->pratica());
        $this->assertSame(['dati-portale.csv', 'rendiconto-per-cassa-2026-modello-D.pdf', 'LEGGIMI.txt'], array_keys($file));
        foreach (['Verbale di approvazione: è ancora una bozza', 'Bilancio sociale: è ancora una bozza', 'nessuna raccolta finita in questo esercizio', '1 movimento senza voce non è compreso'] as $atteso) {
            $this->assertStringContainsString($atteso, $file['LEGGIMI.txt']);
        }
        $this->assertStringNotContainsString('non è chiuso', $file['LEGGIMI.txt']);
    }

    public function test_senza_chiusura_ne_documenti_lo_zip_si_scarica_lo_stesso(): void
    {
        $leggimi = $this->fascicolo($this->pratica())['LEGGIMI.txt'];
        foreach (["L'esercizio 2026 non è chiuso", 'nessun verbale collegato', "Bilancio sociale: non c'è"] as $atteso) {
            $this->assertStringContainsString($atteso, $leggimi);
        }
    }

    public function test_con_l_esercizio_non_solare_vale_quello_che_finisce_nella_data_della_pratica(): void
    {
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['esercizio_cambi' => [['anno' => 2020, 'mese' => 9]]]);
        $this->chiudi($this->verbale(), '2025-09-01', '2026-08-31');
        foreach (['Dentro' => '2025-10-10', 'Fuori' => '2026-09-10'] as $nome => $giorno) {
            RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'dal' => $giorno, 'al' => $giorno]);
        }

        $file = $this->fascicolo($this->pratica(evento: '2026-08-31'));
        $this->assertArrayHasKey('rendiconto-per-cassa-2026-modello-D.pdf', $file);
        $this->assertArrayHasKey('verbale-di-approvazione.pdf', $file);
        $this->assertSame(['raccolte-fondi/01-dentro.pdf'], array_values(preg_grep('#^raccolte#', array_keys($file))));
        $this->assertStringContainsString("dell'esercizio 2025/26", $file['LEGGIMI.txt']);
    }

    public function test_chi_non_vede_l_economia_non_la_trova_nello_zip(): void
    {
        $this->chiudi($this->verbale());
        RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => 'Arance', 'dal' => '2026-01-20', 'al' => '2026-02-01']);
        $segreteria = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $segreteria->givePermissionTo('scadenze.view', 'verbali.view', 'documenti.view');
        $pratica = $this->pratica();

        $file = $this->actingAs($segreteria)->fascicolo($pratica);
        $this->assertSame([], preg_grep('#rendiconto|raccolte#', array_keys($file)));
        $this->assertArrayHasKey('verbale-di-approvazione.pdf', $file);
        foreach (['Rendiconto per cassa: chi ha scaricato questo file non può vederlo', 'raccolte fondi: chi ha scaricato questo file non può vederli'] as $atteso) {
            $this->assertStringContainsString($atteso, $file['LEGGIMI.txt']);
        }
        $this->assertStringNotContainsString('Arance', $file['LEGGIMI.txt']);

        $this->actingAs($this->creaUtenteSenzaPermessi())->get(route('pratiche.fascicolo', $pratica))->assertForbidden();
    }

    public function test_la_pratica_di_un_altra_associazione_non_si_scarica(): void
    {
        $altra = Associazione::factory()->create();
        $estranea = PraticaRegistro::withoutEvents(fn () => PraticaRegistro::create(['associazione_id' => $altra->id, 'tipo' => 'bilancio', 'evento_il' => '2026-12-31']));
        $this->get(route('pratiche.fascicolo', $estranea))->assertNotFound();
    }

    public function test_le_altre_pratiche_hanno_dati_e_allegati(): void
    {
        $pratica = $this->pratica('statuto', '2027-05-01');
        // Due file con lo stesso nome non si coprono, un nome con percorsi resta nella sua cartella
        foreach (['statuto.pdf', 'statuto.pdf', '..\\..\\fuori.pdf'] as $nome) {
            CaricaAllegato::su($pratica, UploadedFile::fake()->createWithContent($nome, "%PDF-1.4\n%%EOF"));
        }
        CaricaAllegato::su($pratica, UploadedFile::fake()->createWithContent('perso.pdf', "%PDF-1.4\n%%EOF"));
        $sparito = $pratica->media()->orderByDesc('order_column')->firstOrFail();
        Storage::disk($sparito->disk)->delete($sparito->getPathRelativeToRoot());

        $file = $this->fascicolo($pratica);
        $nomi = array_keys($file);
        $this->assertSame(['dati-portale.csv', 'allegati/01-statuto.pdf', 'allegati/02-statuto.pdf'], array_slice($nomi, 0, 3));
        $this->assertCount(5, $nomi);
        foreach ($nomi as $nome) {
            $this->assertStringNotContainsString('..', $nome);
        }
        $this->assertStringContainsString("Allegato «perso.pdf»: il file non c'è più", $file['LEGGIMI.txt']);
        $this->get(route('pratiche.show', $pratica))->assertOk()->assertSee('Scarica lo ZIP')->assertDontSee('Modello del rendiconto');
        $this->get(route('pratiche.show', $this->pratica()))->assertOk()->assertSee('Modello del rendiconto');
    }

    /** Un carattere che i font da archivio non hanno: quel documento esce in PDF normale, e lo si dice. */
    public function test_un_simbolo_che_il_pdf_a_non_ammette_non_ferma_lo_zip(): void
    {
        $verbale = $this->verbale();
        $verbale->update(['deliberazioni' => "Si approva:\n\u{F0B7} il bilancio"]);
        $this->chiudi($verbale);
        foreach (['Arance 🍊', 'Uova'] as $nome) {
            RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'dal' => '2026-03-01', 'al' => '2026-03-20']);
        }
        $file = $this->fascicolo($this->pratica());
        $raccolte = collect($file)->filter(fn (string $c, string $n): bool => str_starts_with($n, 'raccolte-fondi/'));
        $arance = (string) $raccolte->keys()->first(fn (string $n): bool => str_contains($n, 'arance'));
        $uova = (string) $raccolte->keys()->first(fn (string $n): bool => str_contains($n, 'uova'));
        foreach (['verbale-di-approvazione.pdf' => false, $arance => false, $uova => true, 'rendiconto-per-cassa-2026-modello-D.pdf' => true] as $nome => $archivio) {
            $this->assertStringStartsWith('%PDF', $file[$nome]);
            $this->assertSame($archivio, str_contains($file[$nome], 'GTS_PDFA1'), $nome);
            $this->assertSame(! $archivio, str_contains($file['LEGGIMI.txt'], $nome.' non è in PDF/A'), $nome);
        }
    }

    public function test_le_tabulazioni_di_un_verbale_diventano_spazi(): void
    {
        $verbale = $this->verbale();
        $verbale->update(['presenti' => "Ada Alfa\tpresidente", 'ordine_del_giorno' => "1.\tBilancio", 'deliberazioni' => "Voti:\t12"]);
        $html = app(PdfVerbale::class)->documento($verbale->fresh())->getDomPDF()->outputHtml();
        foreach (['Ada Alfa    presidente', '1.    Bilancio', 'Voti:    12'] as $testo) {
            $this->assertStringContainsString($testo, $html);
        }
    }

    public function test_per_lo_sport_c_e_l_elenco_delle_attivita(): void
    {
        $this->associazione->asd()->aggiorna(['attiva' => true]);
        Corso::create(['associazione_id' => $this->associazione->id, 'nome' => '=Vela', 'stato' => Corso::STATO_ATTIVO, 'data_inizio' => '2026-10-01', 'data_fine' => '2027-05-31']);

        $csv = $this->fascicolo($this->pratica('sport'))['attivita-2026.csv'];
        $this->assertStringContainsString('Partecipanti', $csv);
        // Niente formule nel foglio di calcolo
        $this->assertStringContainsString("'=Vela", $csv);
    }

    public function test_il_pdf_da_archivio_dichiara_il_formato_e_gli_altri_no(): void
    {
        $html = '<html><head><title>Prova</title><style>* { font-family: DejaVu Sans, sans-serif; }</style></head><body><p>Prova</p></body></html>';
        // Anche dopo un PDF normale nello stesso processo
        $this->assertStringNotContainsString('GTS_PDFA1', Pdf::loadHTML($html)->output());
        $this->assertStringContainsString('GTS_PDFA1', PdfArchivio::output(Pdf::loadHTML($html)));
    }
}
