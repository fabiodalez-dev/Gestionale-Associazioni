<?php

namespace Tests\Feature\Registro;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Rinnovi\StampaMassivaTesserePronta;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Test di carico dei PDF massivi (#58) ai volumi dei criteri di
 * accettazione: libro soci di 5.000 soci e stampa di 2.000 tessere, con
 * 128 MB di memoria oltre la base del processo dei test (come una richiesta
 * con memory_limit=128M). La stampa delle tessere passa dalla coda, che nei
 * test è sync: tutti i blocchi girano dentro la stessa richiesta, quindi il
 * picco misurato è quello del blocco più pesante.
 *
 * Gruppo "carico": escluso dalla suite di default, gira in CI a parte.
 */
#[Group('carico')]
class PdfMassiviCaricoTest extends TestCase
{
    use RefreshDatabase;

    /** Libro soci: il picco di un blocco, ben sotto i 128 MB. */
    private const PICCO_LIBRO = 64 * 1024 * 1024;

    /**
     * Tessere: con la coda sync tutti i 20 job girano nella richiesta dei
     * test, che tiene anche l'elenco delle tessere e la catena; un blocco
     * da solo (come in un worker reale) sta sotto i 64 MB
     * (LibroSociPdfBlocchiTest). Qui il criterio è quello dell'issue: tutto
     * dentro i 128 MB.
     */
    private const PICCO_TESSERE = 128 * 1024 * 1024;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    /**
     * @return list<string>
     */
    private function popolaSoci(int $quanti): array
    {
        $ids = [];
        $righe = [];
        $adesso = now()->toDateTimeString();

        foreach (range(1, $quanti) as $n) {
            $ids[] = $id = (string) Str::uuid();
            $righe[] = [
                'id' => $id, 'associazione_id' => $this->associazione->id, 'numero_socio' => (string) $n,
                'nome' => 'Nome'.$n, 'cognome' => 'Cognome'.$n, 'email' => "socio{$n}@example.com",
                'stato' => Socio::STATO_ATTIVO, 'data_iscrizione' => '2026-01-'.str_pad((string) (($n % 28) + 1), 2, '0', STR_PAD_LEFT),
                'privacy_consenso' => false, 'created_at' => $adesso, 'updated_at' => $adesso,
            ];
        }

        foreach (array_chunk($righe, 200) as $blocco) {
            DB::table('soci')->insert($blocco);
        }

        return $ids;
    }

    /**
     * @param  callable(): TestResponse  $richiesta
     */
    private function conPiccoSotto128M(callable $richiesta, int $piccoMassimo): TestResponse
    {
        gc_collect_cycles();
        $base = memory_get_usage(true);
        memory_reset_peak_usage();
        $limitePrecedente = ini_set('memory_limit', (string) ($base + 128 * 1024 * 1024));

        try {
            $risposta = $richiesta();
            $incremento = memory_get_peak_usage(true) - $base;
        } finally {
            ini_set('memory_limit', (string) $limitePrecedente);
        }

        $this->assertLessThan($piccoMassimo, $incremento, 'Picco della richiesta oltre la base');

        return $risposta;
    }

    public function test_libro_soci_di_5000_soci(): void
    {
        $this->popolaSoci(5000);
        $this->actingAs($this->admin);

        $risposta = $this->conPiccoSotto128M(fn () => $this->get(route('libro-soci.pdf')), self::PICCO_LIBRO);

        $risposta->assertOk();
        $this->assertSame('application/zip', $risposta->headers->get('content-type'));
    }

    public function test_stampa_di_2000_tessere_in_coda(): void
    {
        Notification::fake();
        $anno = (int) OraItaliana::oggi()->year;
        $adesso = now()->toDateTimeString();
        $righe = [];
        foreach ($this->popolaSoci(2000) as $i => $socioId) {
            $righe[] = Tessera::factory()->raw([
                'socio_id' => $socioId, 'associazione_id' => $this->associazione->id,
                'numero_tessera' => $anno.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
            ]) + ['id' => (string) Str::uuid(), 'created_at' => $adesso, 'updated_at' => $adesso];
        }
        foreach (array_chunk($righe, 200) as $blocco) {
            DB::table('tessere')->insert($blocco);
        }
        $this->actingAs($this->admin);

        $this->conPiccoSotto128M(fn () => $this->get(route('tessere.stampa-massiva', ['anno' => $anno])), self::PICCO_TESSERE)
            ->assertRedirect()
            ->assertSessionHas('success');

        $lotto = null;
        Notification::assertSentTo($this->admin, StampaMassivaTesserePronta::class, function (StampaMassivaTesserePronta $notifica) use (&$lotto) {
            $lotto = $notifica->lotto;

            return $notifica->url !== null && $notifica->tessere === 2000;
        });

        $cartella = (string) app(StampaMassivaInCoda::class)->cartella((string) $lotto);
        $this->assertCount(1, File::glob($cartella.'/*.zip'));
        File::deleteDirectory($cartella);
    }
}
