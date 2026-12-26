<?php

namespace Tests\Feature\Importazioni;

use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\ImportazioneErrore;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

class RegistroImportazioniTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    private function csv(string $nome, array $righe): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, implode("\n", $righe));
    }

    private function fileConErrori(): UploadedFile
    {
        return $this->csv('soci.csv', [
            'Nome,Cognome,E-mail,Note',
            'Mario,Rossi,mario@example.com,ok',
            'Luigi,Verdi,email-sbagliata,=SOMMA(A1)',
            ',Bianchi,anna@example.com,',
        ]);
    }

    public function test_import_soci_registra_conteggi_ed_errori_per_colonna(): void
    {
        $this->actingAs($this->admin)->importaSoci($this->fileConErrori())
            ->assertRedirect(route('soci.import'))
            ->assertSessionHas('importazione_id');

        $importazione = Importazione::query()->sole();
        $this->assertSame(Importazione::TIPO_SOCI, $importazione->tipo);
        $this->assertSame('soci.csv', $importazione->nome_file);
        $this->assertSame($this->admin->id, $importazione->utente_id);
        $this->assertSame($this->associazione->id, $importazione->associazione_id);
        $this->assertSame(['Nome', 'Cognome', 'E-mail', 'Note'], $importazione->intestazioni);
        $this->assertSame([3, 1, 2], [$importazione->righe_lette, $importazione->create, $importazione->scartate]);
        $this->assertGreaterThanOrEqual(0, $importazione->durata_ms);

        $email = ImportazioneErrore::query()->where('riga', 3)->sole();
        $this->assertSame('email', $email->colonna);
        $this->assertSame('email-sbagliata', $email->valore);
        $this->assertSame(['Luigi', 'Verdi', 'email-sbagliata', '=SOMMA(A1)'], $email->dati);

        $nome = ImportazioneErrore::query()->where('riga', 4)->sole();
        $this->assertSame('nome', $nome->colonna);

        // Il resoconto in sessione resta {riga, errori}
        $this->assertSame(['riga', 'errori'], array_keys(session('import_report')['errori'][0]));

        // Dettaglio e elenco
        $this->get(route('importazioni.index'))->assertOk()->assertSee('soci.csv');
        $this->get(route('importazioni.show', $importazione))->assertOk()
            ->assertSee('email-sbagliata')
            ->assertSee(route('importazioni.errori-csv', $importazione), false);
    }

    public function test_import_di_aggiornamento_registra_conteggi_e_non_trovati(): void
    {
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '001', 'citta' => 'Roma']);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => '002', 'citta' => 'Pisa']);

        $file = $this->csv('aggiornamento.csv', [
            'numero_socio,email,citta,provincia',
            '001,,Napoli,',      // aggiornata
            '002,,Pisa,',        // invariata
            '999,,Torino,',      // non trovata
            '001,,,TOO',         // errore: provincia di 3 lettere
        ]);

        $this->actingAs($this->admin)->post('/export-import/import/anteprima', ['file' => $file])->assertOk();
        $this->post('/export-import/import/applica', ['token' => session('anagrafica_pro_import')['token']])
            ->assertRedirect(route('export-import.index'))
            ->assertSessionHas('importazione_id');

        $importazione = Importazione::query()->sole();
        $this->assertSame(Importazione::TIPO_AGGIORNAMENTO_SOCI, $importazione->tipo);
        $this->assertSame(
            [4, 1, 1, 1, 1],
            [$importazione->righe_lette, $importazione->aggiornate, $importazione->invariate, $importazione->non_trovate, $importazione->scartate]
        );

        $nonTrovata = ImportazioneErrore::query()->where('riga', 4)->sole();
        $this->assertNull($nonTrovata->colonna);
        $this->assertStringContainsString('999', $nonTrovata->motivo);

        $provincia = ImportazioneErrore::query()->where('riga', 5)->sole();
        $this->assertSame('provincia', $provincia->colonna);
        $this->assertSame('TOO', $provincia->valore);
    }

    public function test_csv_degli_errori_corretto_e_reimportato_crea_le_righe_mancanti(): void
    {
        $this->actingAs($this->admin)->importaSoci($this->fileConErrori());
        $importazione = Importazione::query()->sole();

        $risposta = $this->get(route('importazioni.errori-csv', $importazione));
        $risposta->assertOk();
        $contenuto = $risposta->streamedContent();

        $righe = array_map(
            fn (string $riga) => str_getcsv($riga, ';', '"', ''),
            array_values(array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $contenuto)))),
        );
        $this->assertSame(['Nome', 'Cognome', 'E-mail', 'Note', 'riga_originale', 'colonne_errate', 'motivi'], $righe[0]);
        $this->assertCount(3, $righe, 'Intestazione + una riga per riga scartata');
        $this->assertSame(['Luigi', 'Verdi', 'email-sbagliata', "'=SOMMA(A1)", '3', 'email'], array_slice($righe[1], 0, 6));
        $this->assertSame('4', $righe[2][4]);

        // Correzione delle due righe e reimport del file così com'è
        $righe[1][2] = 'luigi@example.com';
        $righe[2][0] = 'Anna';
        $corretto = implode("\n", array_map(fn (array $riga) => implode(';', array_map(
            fn (string $cella) => str_contains($cella, ';') || str_contains($cella, '"') ? '"'.str_replace('"', '""', $cella).'"' : $cella,
            $riga
        )), $righe));

        $this->importaSoci($this->csv('errori-corretti.csv', [$corretto]))
            ->assertRedirect(route('soci.import'));

        $this->assertSame(2, session('import_report')['creati']);
        $this->assertSame([], session('import_report')['errori']);
        $this->assertSame(3, Socio::query()->count());

        // L'apostrofo anti-formula non finisce nei dati
        $this->assertSame('=SOMMA(A1)', Socio::query()->where('email', 'luigi@example.com')->value('note'));
    }

    public function test_csv_degli_errori_allineato_con_colonne_senza_intestazione(): void
    {
        // Colonna in coda senza intestazione (o celle formattate in un xlsx):
        // l'intestazione salvata la scarta, la riga grezza la conserva
        $this->actingAs($this->admin)->importaSoci($this->csv('soci.csv', [
            'Nome,Cognome,E-mail,',
            'Luigi,Verdi,email-sbagliata,appunto a margine',
        ]));
        $importazione = Importazione::query()->sole();
        $this->assertSame(['Nome', 'Cognome', 'E-mail'], $importazione->intestazioni);

        $contenuto = $this->get(route('importazioni.errori-csv', $importazione))->assertOk()->streamedContent();
        $righe = array_map(
            fn (string $riga) => str_getcsv($riga, ';', '"', ''),
            array_values(array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $contenuto)))),
        );

        $this->assertSame(['Nome', 'Cognome', 'E-mail', 'riga_originale', 'colonne_errate', 'motivi'], $righe[0]);
        $this->assertCount(6, $righe[1]);
        $this->assertSame(['Luigi', 'Verdi', 'email-sbagliata', '2', 'email'], array_slice($righe[1], 0, 5));
    }

    public function test_csv_degli_errori_letto_a_blocchi_ordinati_per_riga(): void
    {
        // Più errori per riga, inseriti fuori ordine: le righe a cavallo di
        // due blocchi devono restare una riga sola del CSV
        $importazione = new Importazione([
            'tipo' => Importazione::TIPO_SOCI,
            'nome_file' => 'soci.csv',
            'intestazioni' => ['Nome', 'Cognome', 'E-mail'],
        ]);
        $importazione->associazione_id = $this->associazione->id;
        $importazione->save();

        $righe = 700;
        $errori = [];
        foreach ([['email', 'Email non valida'], [null, 'Socio non trovato']] as [$colonna, $motivo]) {
            foreach (range($righe + 1, 2, -1) as $riga) {
                $errori[] = [
                    'importazione_id' => $importazione->id,
                    'riga' => $riga,
                    'colonna' => $colonna,
                    'motivo' => $motivo,
                    'valore' => null,
                    'dati' => json_encode(["Nome{$riga}", "Cognome{$riga}", "x{$riga}"]),
                ];
            }
        }
        foreach (array_chunk($errori, 200) as $blocco) {
            ImportazioneErrore::query()->insert($blocco);
        }

        DB::enableQueryLog();
        $contenuto = $this->actingAs($this->admin)->get(route('importazioni.errori-csv', $importazione))->assertOk()->streamedContent();
        // Il conteggio per il registro modifiche non carica le righe
        $letture = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query) => str_contains($query, 'from "importazioni_errori"') && ! str_starts_with($query, 'select count('));

        $csv = array_map(
            fn (string $riga) => str_getcsv($riga, ';', '"', ''),
            array_values(array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $contenuto)))),
        );

        $this->assertCount($righe + 1, $csv);
        $this->assertSame(['Nome2', 'Cognome2', 'x2', '2', 'email', 'Email non valida | Socio non trovato'], $csv[1]);
        $this->assertSame(array_map('strval', range(2, $righe + 1)), array_column(array_slice($csv, 1), 3));
        foreach (array_slice($csv, 1) as $riga) {
            $this->assertSame('Email non valida | Socio non trovato', $riga[5]);
        }

        // Letti a blocchi, mai tutti insieme
        $this->assertGreaterThan(1, $letture->count());
        $letture->each(fn (string $query) => $this->assertStringContainsString('limit', $query));
    }

    public function test_se_lo_storico_non_si_salva_l_import_viene_annullato_e_si_puo_ripetere(): void
    {
        $this->actingAs($this->admin);
        $caricamento = $this->post(route('soci.import.store'), ['file' => $this->fileConErrori()]);
        $anteprima = $this->post(route('soci.import.anteprima'), [
            'token' => $caricamento->viewData('token'),
            'mappatura' => $caricamento->viewData('mappatura'),
        ])->assertOk();
        $token = $anteprima->viewData('token');

        $guasto = true;
        Importazione::creating(function () use (&$guasto): void {
            if ($guasto) {
                throw new \RuntimeException('Storico non disponibile');
            }
        });

        $this->post(route('soci.import.conferma'), ['token' => $token])->assertStatus(500);
        $this->assertSame(0, Socio::query()->count(), 'Nessun socio scritto senza traccia nello storico');
        $this->assertSame(0, Importazione::query()->count());

        // Il file è ancora in attesa: la nuova conferma importa una volta sola
        $guasto = false;
        $this->post(route('soci.import.conferma'), ['token' => $token])->assertRedirect(route('soci.import'));
        $this->assertSame(1, Socio::query()->count());
        $this->assertSame(1, Importazione::query()->sole()->create);
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $this->actingAs($this->admin)->importaSoci($this->fileConErrori());
        $importazione = Importazione::query()->sole();

        $altroAdmin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => Associazione::factory()->create()->id,
        ]);

        $this->actingAs($altroAdmin)->get(route('importazioni.index'))->assertOk()->assertDontSee('soci.csv');
        $this->actingAs($altroAdmin)->get(route('importazioni.show', $importazione))->assertNotFound();
        $this->actingAs($altroAdmin)->get(route('importazioni.errori-csv', $importazione))->assertNotFound();
    }

    public function test_pulizia_dei_record_piu_vecchi_di_12_mesi(): void
    {
        $this->actingAs($this->admin)->importaSoci($this->fileConErrori());
        $recente = Importazione::query()->sole();

        $vecchia = $recente->replicate();
        $vecchia->created_at = now()->subMonths(13);
        $vecchia->save();
        ImportazioneErrore::query()->create([
            'importazione_id' => $vecchia->id, 'riga' => 2, 'motivo' => 'vecchio', 'dati' => ['x'],
        ]);

        Artisan::call('model:prune', ['--model' => [Importazione::class]]);

        $this->assertModelMissing($vecchia);
        $this->assertModelExists($recente);
        $this->assertFalse(ImportazioneErrore::query()->where('motivo', 'vecchio')->exists());
        $this->assertTrue(ImportazioneErrore::query()->where('importazione_id', $recente->id)->exists());
    }
}
