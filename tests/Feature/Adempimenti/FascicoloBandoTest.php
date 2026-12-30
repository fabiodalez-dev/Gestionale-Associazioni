<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\Bando;
use App\Models\FatturaRicevuta;
use App\Models\InterventoAttrezzatura;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\SpesaBando;
use App\Models\Utente;
use App\Services\Adempimenti\FascicoloBando;
use App\Support\Media\CaricaAllegato;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;
use ZipArchive;

/** Fascicolo di rendicontazione di un bando: prospetto, elenco e pezze giustificative (#383). */
class FascicoloBandoTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private Bando $bando;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-22 10:00:00');
        Storage::fake('media_private');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->bando = Bando::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Quartiere vivo', 'ente' => 'Comune', 'stato' => 'vinto', 'spese_dal' => '2026-10-01', 'spese_al' => '2026-12-31',
            'voci' => [['nome' => 'Materiali', 'importo' => '600'], ['nome' => 'Attività', 'importo' => '300']]]);
    }

    /** @param  array<string, mixed>  $dati */
    private function uscita(string $descrizione, string $data, array $dati = []): Movimento
    {
        return Movimento::create($dati + ['associazione_id' => $this->associazione->id, 'tipo' => 'uscita', 'importo' => 100, 'data' => $data, 'descrizione' => $descrizione, 'metodo' => 'bonifico']);
    }

    private function imputa(Movimento $movimento, string $voce, float $importo = 100): SpesaBando
    {
        return $this->bando->spese()->create(['associazione_id' => $this->associazione->id, 'movimento_id' => $movimento->id, 'voce' => $voce, 'importo' => $importo]);
    }

    private function pdf(string $nome): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, "%PDF-1.4\n%{$nome}\n%%EOF");
    }

    /** @return array{file: array<string, string>, righe: list<list<string|null>>} */
    private function fascicolo(): array
    {
        $percorso = $this->get(route('bandi.fascicolo', $this->bando))->assertOk()->assertDownload('fascicolo-quartiere-vivo.zip')->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($percorso));
        $file = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $file[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        $this->assertStringStartsWith('%PDF', $file['rendiconto-bando.pdf']);
        $righe = array_map(fn (string $r): array => str_getcsv($r, ';', '"', ''), explode("\n", trim(substr($file['spese-rendicontate.csv'], 3))));
        unset($file['rendiconto-bando.pdf'], $file['spese-rendicontate.csv']);

        return ['file' => $file, 'righe' => $righe];
    }

    public function test_file_numerati_come_nel_prospetto_e_nell_elenco(): void
    {
        $colori = $this->uscita('Colori', '2026-11-20', ['importo' => 122]);
        $colori->forceFill(['imposta_detraibile' => 22])->saveQuietly();
        CaricaAllegato::su($colori, $this->pdf('scontrino.pdf'));
        CaricaAllegato::su($colori, $this->pdf('quietanza.pdf'));
        $fattura = FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Ferramenta', 'numero' => '7', 'data' => '2026-11-01', 'totale' => 100]);
        CaricaAllegato::su($fattura, $this->pdf('fattura.pdf'));
        $viti = $this->uscita('=Viti', '2026-11-02', ['origine_type' => $fattura->getMorphClass(), 'origine_id' => $fattura->id]);
        // I colori divisi fra due voci: le righe sono due, i file no
        $this->imputa($colori, 'Materiali', 60);
        $this->imputa($viti, 'Materiali');
        $this->imputa($colori, 'Attività', 40);

        ['file' => $file, 'righe' => $righe] = $this->fascicolo();
        $colore = ['001-1_2026-11-20_colori.pdf', '001-2_2026-11-20_colori.pdf'];
        $this->assertSame(['giustificativi/'.$colore[0], 'giustificativi/'.$colore[1], 'giustificativi/002-1_2026-11-02_viti.pdf'], array_keys($file));
        $this->assertStringContainsString('quietanza.pdf', $file['giustificativi/'.$colore[1]]);
        $this->assertStringContainsString('fattura.pdf', $file['giustificativi/002-1_2026-11-02_viti.pdf']);
        $this->assertSame([
            ['N.', 'Voce', 'Data', 'Fornitore', 'Descrizione', 'Importo del movimento', 'IVA detraibile', 'Importo rendicontato', 'File', 'Da controllare'],
            ['1', 'Attività', '20/11/2026', '', 'Colori', '122,00', '22,00', '40,00', implode(' | ', $colore), ''],
            ['2', 'Materiali', '02/11/2026', 'Ferramenta', "'=Viti", '100,00', '0,00', '100,00', '002-1_2026-11-02_viti.pdf', ''],
            ['3', 'Materiali', '20/11/2026', '', 'Colori', '122,00', '22,00', '60,00', implode(' | ', $colore), ''],
        ], $righe);
        $riga = Activity::query()->where('event', 'esportato')->sole();
        $this->assertSame(['Fascicolo di rendicontazione', $this->bando->id, 3], [$riga->description, $riga->subject_id, $riga->properties['righe']]);

        // Lo stesso numero nel PDF
        $dati = [];
        View::composer('adempimenti.pdf.bando', function ($view) use (&$dati): void {
            $dati = $view->getData();
        });
        $this->get(route('bandi.pdf', $this->bando))->assertOk()->assertDownload('rendiconto-bando.pdf');
        $testo = (string) preg_replace('/\s+/', ' ', strip_tags(str_replace('</td>', ' </td>', view('adempimenti.pdf.bando', $dati)->render())));
        $this->assertStringContainsString('1 Attività 20/11/2026 Colori', $testo);
        $this->assertStringContainsString('3 Materiali 20/11/2026 Colori', $testo);
    }

    public function test_a_parita_di_voce_e_data_l_ordine_non_cambia(): void
    {
        foreach (['Uno', 'Due', 'Tre'] as $i => $nome) {
            $spesa = $this->imputa($this->uscita($nome, '2026-11-02'), 'Materiali');
            SpesaBando::query()->whereKey($spesa->id)->update(['created_at' => now()->subMinutes($i)]);
        }
        $spese = app(FascicoloBando::class)->spese($this->bando);
        $this->assertSame([1 => 'Tre', 2 => 'Due', 3 => 'Uno'], $spese->map(fn (SpesaBando $s): ?string => $s->movimento?->descrizione)->all());
    }

    public function test_perche_manca_un_giustificativo(): void
    {
        $senza = $this->uscita('Senza', '2026-11-01');
        $perso = $this->uscita('Perso', '2026-11-02');
        CaricaAllegato::su($perso, $this->pdf('andato.pdf'));
        $media = $perso->fresh()->getFirstMedia('allegati');
        Storage::disk('media_private')->delete($media->getPathRelativeToRoot());
        // La nota spese fatta dal gestionale non prova la spesa, ma accompagna
        $rimborso = RimborsoSpese::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'descrizione' => 'Treno', 'voci' => [], 'totale' => 9, 'stato' => RimborsoSpese::STATO_PAGATO]);
        $rimborso->addMedia($this->pdf('distinta.pdf'))->toMediaCollection(RimborsoSpese::COLLEZIONE_DISTINTA);
        $treno = $this->uscita('Treno', '2026-11-03', ['origine_type' => $rimborso->getMorphClass(), 'origine_id' => $rimborso->id]);
        foreach ([$senza, $perso, $treno] as $m) {
            $this->imputa($m, 'Materiali');
        }

        ['file' => $file, 'righe' => $righe] = $this->fascicolo();
        $this->assertSame(['nessun giustificativo', 'file non più presente: andato.pdf', 'nessun giustificativo'], array_column(array_slice($righe, 1), 9));
        $this->assertSame(['giustificativi/003-1_2026-11-03_treno.pdf'], array_keys($file));

        // La pagina avvisa prima; il prospetto per l'ente no
        $this->assertSame(['Senza', 'Treno'], app(FascicoloBando::class)->senzaGiustificativo($this->bando)->pluck('descrizione')->all());
        $this->get(route('bandi.show', $this->bando))->assertOk()->assertSee('2 spese rendicontate non hanno')->assertSee(route('allegati.index', ['movimenti', $senza]), false);
        CaricaAllegato::su($senza, $this->pdf('ok.pdf'));
        CaricaAllegato::su($rimborso, $this->pdf('biglietto.pdf'));
        $this->get(route('bandi.show', $this->bando))->assertDontSee('un giustificativo.');
    }

    public function test_allegati_che_chi_esporta_non_puo_vedere(): void
    {
        $attrezzo = Attrezzatura::factory()->create(['associazione_id' => $this->associazione->id]);
        $intervento = InterventoAttrezzatura::create(['associazione_id' => $this->associazione->id, 'attrezzatura_id' => $attrezzo->id, 'descrizione' => 'Revisione', 'data' => '2026-11-04', 'costo' => 100, 'registrato_da' => 'Segreteria']);
        CaricaAllegato::su($intervento, $this->pdf('officina.pdf'));
        $this->imputa($this->uscita('Revisione', '2026-11-04', ['origine_type' => $intervento->getMorphClass(), 'origine_id' => $intervento->id]), 'Materiali');
        $this->assertCount(1, $this->fascicolo()['file']);

        $contabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $contabile->syncPermissions(['progetti.view', 'economia.view']);
        $this->actingAs($contabile);
        ['file' => $file, 'righe' => $righe] = $this->fascicolo();
        $this->assertSame([], $file);
        $this->assertSame('altri allegati che chi ha preparato il fascicolo non può vedere', $righe[1][9]);
    }

    public function test_anche_senza_spese_e_solo_per_chi_puo(): void
    {
        $this->assertSame([[], 1], [$this->fascicolo()['file'], count($this->fascicolo()['righe'])]);

        $progettista = $this->creaUtenteSenzaPermessi();
        $progettista->givePermissionTo('progetti.view');
        $this->imputa($this->uscita('Vernice', '2026-11-01'), 'Materiali');
        $this->actingAs($progettista)->get(route('bandi.fascicolo', $this->bando))->assertForbidden();
        $this->get(route('bandi.show', $this->bando))->assertOk()->assertDontSee('Vernice')->assertDontSee(route('bandi.fascicolo', $this->bando), false);
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id])->get(route('bandi.fascicolo', $this->bando))->assertNotFound();
    }
}
