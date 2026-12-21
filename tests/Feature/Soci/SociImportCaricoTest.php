<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Importazioni\ImportSociABlocchi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

/**
 * Test di carico dell'import a blocchi (#57): 10.000 righe con un limite di
 * memoria di 128 MB per richiesta, come su un hosting condiviso.
 *
 * Il processo dei test parte già da decine di MB (framework, schema SQLite
 * in memoria): ogni richiesta (caricamento, anteprima, conferma, passi) ha
 * a disposizione 128 MB OLTRE quella base, e il picco di ciascuna deve
 * restare quello di un blocco, non crescere con il file.
 *
 * Gruppo "carico": escluso dalla suite di default (phpunit.xml) per i tempi,
 * gira in CI in un passo a sé (ci-quality.yml).
 */
#[Group('carico')]
class SociImportCaricoTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private const RIGHE = 10_000;

    /** Picco massimo di una richiesta oltre la base. */
    private const PICCO_MASSIMO = 64 * 1024 * 1024;

    private int $piccoPeggiore = 0;

    public function test_diecimila_righe_entro_128_mega_per_richiesta(): void
    {
        Storage::fake('local');

        $associazione = Associazione::factory()->create();
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]));

        $righe = ['nome;cognome;email;codice_fiscale;telefono;citta;provincia;cap;note'];
        foreach (range(1, self::RIGHE) as $n) {
            $righe[] = "Nome{$n};Cognome{$n};socio{$n}@example.com;;333".str_pad((string) $n, 7, '0', STR_PAD_LEFT).';Padova;PD;35100;Riga di prova numero '.$n;
        }
        $file = UploadedFile::fake()->createWithContent('soci.csv', implode("\n", $righe));
        unset($righe);

        $caricamento = $this->misura(fn () => $this->post(route('soci.import.store'), ['file' => $file]))->assertOk();
        $anteprima = $this->misura(fn () => $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ]))->assertOk();
        $this->misura(fn () => $this->post(route('soci.import.conferma'), ['token' => $anteprima->viewData('token')]))->assertRedirect();

        $importazione = Importazione::query()->latest()->firstOrFail();
        $passi = 0;
        do {
            $risposta = $this->misura(fn () => $this->postJson(route('soci.import.passo', $importazione)))->assertOk();
            $passi++;
        } while (! $risposta->json('completata') && $passi < 100);

        $importazione->refresh();
        $this->assertSame(Importazione::STATO_COMPLETATA, $importazione->stato);
        $this->assertSame([self::RIGHE, self::RIGHE, 0], [$importazione->righe_lette, $importazione->create, $importazione->scartate]);
        $this->assertSame(self::RIGHE, Socio::query()->count());
        // Il primo blocco lo fa la conferma; il blocco che arriva alla fine del
        // file chiude l'import da solo, senza un passo a vuoto
        $this->assertSame((int) ceil(self::RIGHE / ImportSociABlocchi::RIGHE_PER_BLOCCO) - 1, $passi);
        $this->assertLessThan(self::PICCO_MASSIMO, $this->piccoPeggiore, 'Picco di una richiesta oltre la base');
    }

    /**
     * Esegue una richiesta con memory_limit = base + 128 MB e registra il
     * picco oltre la base.
     *
     * @template T
     *
     * @param  callable(): T  $richiesta
     * @return T
     */
    private function misura(callable $richiesta): mixed
    {
        gc_collect_cycles();
        $base = memory_get_usage(true);
        memory_reset_peak_usage();
        $limitePrecedente = ini_set('memory_limit', (string) ($base + 128 * 1024 * 1024));

        try {
            $risposta = $richiesta();
            $this->piccoPeggiore = max($this->piccoPeggiore, memory_get_peak_usage(true) - $base);
        } finally {
            ini_set('memory_limit', (string) $limitePrecedente);
        }

        return $risposta;
    }
}
