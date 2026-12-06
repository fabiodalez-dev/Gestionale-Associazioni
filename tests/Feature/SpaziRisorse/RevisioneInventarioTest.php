<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Attrezzatura;
use App\Models\PrestitoAttrezzatura;
use App\Models\RevisioneInventario;
use App\Models\RevisioneInventarioLettura;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Revisione inventariale (issue #64): snapshot all'apertura, classificazione
 * delle letture, conti che tornano, importazione da file, chiusura con i
 * pezzi persi riservata all'admin, report congelato e isolamento tenant.
 *
 * Inventario di prova (codici assegnati in ordine di creazione):
 * - ATT-000001 Proiettore: 3 pezzi nello spazio Sala, 1 in prestito
 * - ATT-000002 Microfono: 1 pezzo nello spazio Magazzino
 * - ATT-000003 Prolunga: 2 pezzi senza spazio
 */
class RevisioneInventarioTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Utente $operatore;

    private Spazio $sala;

    private Spazio $magazzino;

    private Attrezzatura $proiettore;

    private Attrezzatura $microfono;

    private Attrezzatura $prolunga;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);

        $this->sala = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Sala']);
        $this->magazzino = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Magazzino']);

        $this->proiettore = $this->attrezzatura('Proiettore', 3, $this->sala, 'Video');
        $this->microfono = $this->attrezzatura('Microfono', 1, $this->magazzino, 'Audio');
        $this->prolunga = $this->attrezzatura('Prolunga', 2, null, 'Elettrico');

        PrestitoAttrezzatura::factory()->create(['attrezzatura_id' => $this->proiettore->id, 'quantita' => 1]);
    }

    public function test_codici_assegnati_in_automatico(): void
    {
        $this->assertSame('ATT-000001', $this->proiettore->codice_inventario);
        $this->assertSame('ATT-000002', $this->microfono->codice_inventario);
        $this->assertSame('ATT-000003', $this->prolunga->codice_inventario);
    }

    public function test_index_e_create_rispondono(): void
    {
        $this->actingAs($this->operatore)->get(route('revisioni-inventario.index'))
            ->assertOk()->assertSee('Revisioni inventario');
        $this->actingAs($this->operatore)->get(route('revisioni-inventario.create'))
            ->assertOk()->assertSee('Apri revisione');
    }

    public function test_apertura_congela_le_righe_ed_esclude_le_perse(): void
    {
        $this->attrezzatura('Vecchia cassa', 1, null, 'Audio', Attrezzatura::STATO_PERSO);

        $response = $this->actingAs($this->operatore)->post(route('revisioni-inventario.store'), ['nome' => 'Conta di dicembre']);

        $revisione = RevisioneInventario::query()->sole();
        $response->assertRedirect(route('revisioni-inventario.show', $revisione));
        $this->assertSame(RevisioneInventario::STATO_APERTA, $revisione->stato);
        $this->assertSame($this->operatore->id, $revisione->aperta_da);
        $this->assertSame(3, $revisione->righe()->count());

        $riga = $revisione->righe()->where('attrezzatura_id', $this->proiettore->id)->sole();
        $this->assertSame('Proiettore', $riga->nome);
        $this->assertSame('ATT-000001', $riga->codice_inventario);
        $this->assertSame('Sala', $riga->spazio_nome);
        $this->assertSame(3, $riga->attese);
        $this->assertSame(1, $riga->in_prestito);
    }

    public function test_apertura_con_filtri_di_categoria_e_spazio(): void
    {
        $this->actingAs($this->operatore)->post(route('revisioni-inventario.store'), [
            'nome' => 'Solo audio',
            'filtro_categoria' => 'Audio',
        ]);
        $this->assertSame(['Microfono'], RevisioneInventario::query()->where('nome', 'Solo audio')->sole()->righe()->pluck('nome')->all());

        $this->actingAs($this->operatore)->post(route('revisioni-inventario.store'), [
            'nome' => 'Sala',
            'filtro_spazio_id' => $this->sala->id,
        ]);
        $this->assertSame(['Proiettore'], RevisioneInventario::query()->where('nome', 'Sala')->sole()->righe()->pluck('nome')->all());
    }

    public function test_pagina_della_revisione_ha_scanner_e_header_della_fotocamera(): void
    {
        $revisione = $this->apri();

        $this->actingAs($this->operatore)->get(route('revisioni-inventario.show', $revisione))
            ->assertOk()
            ->assertSee('html5-qrcode.min.js', false)
            ->assertSee('codice_revisione', false)
            ->assertSee('Proiettore')
            // Etichetta tenuta inquadrata: non si conta di nuovo
            ->assertSee('PAUSA_STESSO_CODICE', false)
            ->assertSee('allontana la fotocamera e inquadrala di nuovo')
            ->assertHeader('Permissions-Policy', 'geolocation=(), microphone=(), camera=(self)');
    }

    /**
     * @return array<string, array{0: list<array{0: string, 1: ?string}>, 1: list<string>, 2: array<string, int>}>
     */
    public static function scenari(): array
    {
        return [
            'nessuna lettura' => [
                [],
                [],
                ['attese' => 6, 'trovate' => 0, 'fuori_posto' => 0, 'in_prestito' => 1, 'mancanti' => 5],
            ],
            'tutto trovato' => [
                [['ATT-000001', null], ['ATT-000001', null], ['ATT-000002', null], ['ATT-000003', null], ['ATT-000003', null]],
                ['trovata', 'trovata', 'trovata', 'trovata', 'trovata'],
                ['attese' => 6, 'trovate' => 5, 'fuori_posto' => 0, 'in_prestito' => 1, 'mancanti' => 0],
            ],
            'fuori posto' => [
                [['ATT-000001', 'magazzino'], ['ATT-000002', 'magazzino'], ['ATT-000003', 'sala']],
                ['fuori_posto', 'trovata', 'trovata'],
                ['attese' => 6, 'trovate' => 2, 'fuori_posto' => 1, 'in_prestito' => 1, 'mancanti' => 2],
            ],
            'in prestito e ripetute' => [
                [['ATT-000001', 'sala'], ['ATT-000001', 'sala'], ['ATT-000001', 'sala'], ['ATT-000001', 'sala'], ['ATT-000002', null], ['ATT-000002', null]],
                ['trovata', 'trovata', 'in_prestito', 'ripetuta', 'trovata', 'ripetuta'],
                ['attese' => 6, 'trovate' => 3, 'fuori_posto' => 0, 'in_prestito' => 1, 'mancanti' => 2],
            ],
            'sconosciute e minuscole' => [
                [['XYZ-1', null], ['att-000002', null], ['  ATT-000003  ', null]],
                ['sconosciuta', 'trovata', 'trovata'],
                ['attese' => 6, 'trovate' => 2, 'fuori_posto' => 0, 'in_prestito' => 1, 'mancanti' => 3],
            ],
        ];
    }

    /**
     * @param  list<array{0: string, 1: ?string}>  $letture
     * @param  list<string>  $esitiAttesi
     * @param  array<string, int>  $totaliAttesi
     */
    #[DataProvider('scenari')]
    public function test_i_conti_tornano(array $letture, array $esitiAttesi, array $totaliAttesi): void
    {
        $revisione = $this->apri();
        $spazi = ['sala' => $this->sala->id, 'magazzino' => $this->magazzino->id];

        $esiti = [];
        foreach ($letture as [$codice, $spazio]) {
            $response = $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
                'codice' => $codice,
                'sorgente' => 'usb',
                'spazio_rilevato_id' => $spazio !== null ? $spazi[$spazio] : null,
            ]);
            $response->assertOk()->assertJsonPath('success', true);
            $esiti[] = $response->json('esito');
        }

        $this->assertSame($esitiAttesi, $esiti);

        $totali = app(\App\Services\SpaziRisorse\RevisioneInventario::class)->riepilogo($revisione);
        foreach ($totaliAttesi as $chiave => $valore) {
            $this->assertSame($valore, $totali[$chiave], "Totale {$chiave}");
        }
        $this->assertSame(
            $totali['attese'],
            $totali['trovate'] + $totali['fuori_posto'] + $totali['in_prestito'] + $totali['mancanti'],
            'attese = trovate + fuori posto + in prestito + mancanti'
        );
        $this->assertSame(count($letture), $revisione->letture()->count());
    }

    public function test_lettura_registra_sorgente_utente_e_attrezzatura_fuori_perimetro(): void
    {
        $revisione = $this->apri(['filtro_categoria' => 'Audio']);

        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ATT-000001',
            'sorgente' => 'camera',
        ])->assertOk()->assertJsonPath('esito', 'sconosciuta');

        $lettura = $revisione->letture()->sole();
        $this->assertSame('camera', $lettura->sorgente);
        $this->assertSame($this->operatore->id, $lettura->utente_id);
        $this->assertSame($this->proiettore->id, $lettura->attrezzatura_id);
        $this->assertNull($lettura->riga_id);
    }

    public function test_lettura_validata(): void
    {
        $revisione = $this->apri();

        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ATT-000001',
            'sorgente' => 'file',
        ])->assertUnprocessable()->assertJsonValidationErrors('sorgente');
    }

    public function test_importazione_da_csv_con_bom_e_punto_e_virgola(): void
    {
        $revisione = $this->apri();
        $contenuto = "\xEF\xBB\xBFATT-000001;12:00\r\nATT-000001;12:01\r\n\r\n\"ATT-000002\";12:02\r\nIGNOTO;12:03\r\nATT-000002;12:04\r\n";
        $file = UploadedFile::fake()->createWithContent('letture.csv', $contenuto);

        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.importa', $revisione), ['file' => $file, 'spazio_rilevato_id' => $this->sala->id])
            ->assertRedirect(route('revisioni-inventario.show', $revisione))
            ->assertSessionHas('importazione', [
                'trovata' => 2,
                'fuori_posto' => 1,
                'in_prestito' => 0,
                'sconosciuta' => 1,
                'ripetuta' => 1,
            ]);

        $this->assertSame(5, $revisione->letture()->where('sorgente', 'file')->count());
    }

    public function test_importazione_rifiuta_file_non_testuali_e_vuoti(): void
    {
        $revisione = $this->apri();

        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.importa', $revisione), ['file' => UploadedFile::fake()->image('foto.png')])
            ->assertSessionHasErrors('file');

        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.importa', $revisione), ['file' => UploadedFile::fake()->createWithContent('vuoto.txt', "\n\n  \n")])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, $revisione->letture()->count());
    }

    public function test_dopo_la_chiusura_letture_e_importazioni_rifiutate(): void
    {
        $revisione = $this->apri();

        $this->actingAs($this->operatore)->post(route('revisioni-inventario.chiudi', $revisione))
            ->assertRedirect(route('revisioni-inventario.show', $revisione));

        $revisione->refresh();
        $this->assertSame(RevisioneInventario::STATO_CHIUSA, $revisione->stato);
        $this->assertSame($this->operatore->id, $revisione->chiusa_da);
        $this->assertSame(RevisioneInventario::MANCANTI_NESSUNA_AZIONE, $revisione->esito_mancanti);

        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ATT-000001',
            'sorgente' => 'usb',
        ])->assertStatus(409)->assertJsonPath('code', 'revisione_chiusa');

        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.importa', $revisione), ['file' => UploadedFile::fake()->createWithContent('l.txt', "ATT-000001\n")])
            ->assertSessionHas('error');

        $this->actingAs($this->operatore)->post(route('revisioni-inventario.chiudi', $revisione))->assertSessionHas('error');

        $this->assertSame(0, $revisione->letture()->count());
        // Chiusura senza "persi": l'inventario non cambia
        $this->assertSame(3, $this->proiettore->fresh()->quantita);
    }

    public function test_report_congelato_dopo_la_chiusura(): void
    {
        $revisione = $this->apri();
        $this->leggi($revisione, 'ATT-000002');
        $this->actingAs($this->operatore)->post(route('revisioni-inventario.chiudi', $revisione));

        // Modifiche successive all'inventario non toccano il report
        $this->microfono->update(['nome' => 'Microfono rinominato', 'quantita' => 5]);
        $this->prolunga->delete();

        $csv = $this->actingAs($this->operatore)->get(route('revisioni-inventario.report-csv', $revisione));
        $csv->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csv->headers->get('Content-Type'));
        $contenuto = $csv->streamedContent();
        $this->assertStringContainsString('ATT-000002;Microfono;Audio;Magazzino;Magazzino;1;1;0;0;0', $contenuto);
        $this->assertStringContainsString('Prolunga', $contenuto);
        $this->assertStringNotContainsString('rinominato', $contenuto);

        $pdf = $this->actingAs($this->operatore)->get(route('revisioni-inventario.report-pdf', $revisione));
        $pdf->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
    }

    public function test_segna_perse_solo_per_l_admin(): void
    {
        $revisione = $this->apri();

        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.chiudi', $revisione), ['segna_perse' => 1])
            ->assertForbidden();
        $this->assertTrue($revisione->fresh()->isAperta());

        $this->actingAs($this->operatore)->get(route('revisioni-inventario.show', $revisione))
            ->assertDontSee('name="segna_perse"', false);
        $this->actingAs($this->admin)->get(route('revisioni-inventario.show', $revisione))
            ->assertSee('name="segna_perse"', false);
    }

    public function test_chiusura_con_perse_riduce_quantita_o_segna_perso(): void
    {
        $revisione = $this->apri();
        // Proiettore: 1 trovato su 3 (1 in prestito) → 1 mancante
        $this->leggi($revisione, 'ATT-000001');
        // Prolunga: 1 trovata su 2 → 1 mancante
        $this->leggi($revisione, 'ATT-000003');
        // Microfono: nessuna lettura → tutti mancanti

        $this->actingAs($this->admin)
            ->post(route('revisioni-inventario.chiudi', $revisione), ['segna_perse' => 1])
            ->assertRedirect(route('revisioni-inventario.show', $revisione));

        $this->assertSame(RevisioneInventario::MANCANTI_SEGNATI_PERSI, $revisione->fresh()->esito_mancanti);

        $this->assertSame(2, $this->proiettore->fresh()->quantita);
        $this->assertSame(Attrezzatura::STATO_BUONO, $this->proiettore->fresh()->stato);
        $this->assertSame(1, $this->prolunga->fresh()->quantita);
        $this->assertSame(Attrezzatura::STATO_PERSO, $this->microfono->fresh()->stato);
        $this->assertSame(1, $this->microfono->fresh()->quantita);

        $this->assertDatabaseHas('activity_log', [
            'subject_id' => $this->proiettore->id,
            'description' => 'Revisione inventariale "Revisione di prova": 1 pezzi mancanti, quantità da 3 a 2',
        ]);
        $this->assertTrue(DB::table('activity_log')
            ->where('subject_id', $this->microfono->id)
            ->where('description', 'like', '%segnata come persa%')
            ->exists());

        // Il report resta quello della conta
        $csv = $this->actingAs($this->admin)->get(route('revisioni-inventario.report-csv', $revisione))->streamedContent();
        $this->assertStringContainsString('ATT-000001;Proiettore;Video;Sala;Magazzino;3;1;0;1;1', $csv);
    }

    public function test_isolamento_tra_associazioni(): void
    {
        $revisione = $this->apri();

        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $attrezzaturaAltrui = Attrezzatura::factory()->create(['associazione_id' => $altra->id, 'codice_inventario' => 'ALTRUI-1']);

        $this->actingAs($estraneo)->get(route('revisioni-inventario.show', $revisione))->assertNotFound();
        $this->actingAs($estraneo)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ATT-000001',
            'sorgente' => 'usb',
        ])->assertNotFound();
        $this->actingAs($estraneo)->post(route('revisioni-inventario.chiudi', $revisione))->assertNotFound();
        $this->actingAs($estraneo)->get(route('revisioni-inventario.report-csv', $revisione))->assertNotFound();
        $this->actingAs($estraneo)->get(route('revisioni-inventario.index'))->assertOk()->assertDontSee('Revisione di prova');

        // Il codice di un'altra associazione è sconosciuto, senza riferimento
        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ALTRUI-1',
            'sorgente' => 'usb',
        ])->assertOk()->assertJsonPath('esito', 'sconosciuta');
        $this->assertNull($revisione->letture()->sole()->attrezzatura_id);
        $this->assertNotNull($attrezzaturaAltrui->id);

        // Lo spazio rilevato deve essere della stessa associazione
        $spazioAltrui = Spazio::factory()->create(['associazione_id' => $altra->id]);
        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => 'ATT-000001',
            'sorgente' => 'usb',
            'spazio_rilevato_id' => $spazioAltrui->id,
        ])->assertUnprocessable();
    }

    public function test_prestiti_a_soci_di_altre_sedi_non_risultano_mancanti(): void
    {
        $sedeA = $this->sede('Sede Centro');
        $sedeB = $this->sede('Sede Lido');
        $this->sala->update(['sede_id' => $sedeA->id]);
        $limitato = $this->operatoreLimitato($sedeA);

        // Due casse, entrambe in prestito a un socio della sede B
        $casse = $this->attrezzatura('Cassa', 2, $this->sala, 'Audio');
        $socioB = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $sedeB->id]);
        PrestitoAttrezzatura::factory()->create(['attrezzatura_id' => $casse->id, 'socio_id' => $socioB->id, 'quantita' => 2]);

        $this->actingAs($limitato)
            ->post(route('revisioni-inventario.store'), ['nome' => 'Conta del Centro', 'sede_id' => $sedeA->id])
            ->assertSessionHasNoErrors();
        $revisione = RevisioneInventario::query()->withoutGlobalScopes()->latest()->firstOrFail();

        $riga = $revisione->righe()->where('attrezzatura_id', $casse->id)->sole();
        $this->assertSame(2, $riga->in_prestito);
        $this->assertSame(0, $riga->mancanti());

        $this->actingAs($this->admin)
            ->post(route('revisioni-inventario.chiudi', $revisione), ['segna_perse' => 1])
            ->assertRedirect(route('revisioni-inventario.show', $revisione));

        $this->assertSame(Attrezzatura::STATO_BUONO, $casse->fresh()->stato);
        $this->assertSame(2, $casse->fresh()->quantita);
    }

    public function test_utente_limitato_lavora_solo_sulle_revisioni_della_sua_sede(): void
    {
        $sedeA = $this->sede('Sede Centro');
        $sedeB = $this->sede('Sede Lido');
        $this->sala->update(['sede_id' => $sedeA->id]);
        $limitato = $this->operatoreLimitato($sedeA);

        // Il form propone solo le sue sedi, senza "tutte le sedi"
        $this->actingAs($limitato)->get(route('revisioni-inventario.create'))
            ->assertOk()->assertSee('Sede Centro')->assertDontSee('Sede Lido')->assertDontSee('Tutte le sedi');

        // Apertura: sede obbligatoria e solo una delle sue
        $this->actingAs($limitato)->post(route('revisioni-inventario.store'), ['nome' => 'Tutto'])
            ->assertSessionHasErrors('sede_id');
        $this->actingAs($limitato)->post(route('revisioni-inventario.store'), ['nome' => 'Lido', 'sede_id' => $sedeB->id])
            ->assertSessionHasErrors('sede_id');
        $this->assertSame(0, RevisioneInventario::query()->withoutGlobalScopes()->count());

        // Revisione di tutta l'associazione: la vede ma non la modifica
        $generale = $this->apri();
        $this->actingAs($limitato)->get(route('revisioni-inventario.show', $generale))->assertOk();
        $this->actingAs($limitato)->postJson(route('revisioni-inventario.letture', $generale), [
            'codice' => 'ATT-000001',
            'sorgente' => RevisioneInventarioLettura::SORGENTE_USB,
        ])->assertForbidden();
        $this->actingAs($limitato)->post(route('revisioni-inventario.importa', $generale), [
            'file' => UploadedFile::fake()->createWithContent('letture.txt', "ATT-000001\n"),
        ])->assertForbidden();
        $this->actingAs($limitato)->post(route('revisioni-inventario.chiudi', $generale))->assertForbidden();
        $this->assertTrue($generale->fresh()->isAperta());
        $this->assertSame(0, $generale->letture()->count());

        // Revisione della sua sede: letture e chiusura consentite
        $this->actingAs($limitato)
            ->post(route('revisioni-inventario.store'), ['nome' => 'Centro', 'sede_id' => $sedeA->id])
            ->assertSessionHasNoErrors();
        $centro = RevisioneInventario::query()->withoutGlobalScopes()->where('nome', 'Centro')->sole();
        $this->actingAs($limitato)->get(route('revisioni-inventario.show', $centro))->assertOk();
        $this->actingAs($limitato)->postJson(route('revisioni-inventario.letture', $centro), [
            'codice' => 'ATT-000001',
            'sorgente' => RevisioneInventarioLettura::SORGENTE_USB,
        ])->assertOk()->assertJsonPath('esito', 'trovata');
        $this->actingAs($limitato)->post(route('revisioni-inventario.chiudi', $centro))
            ->assertRedirect(route('revisioni-inventario.show', $centro));
        $this->assertFalse($centro->fresh()->isAperta());
    }

    public function test_utente_senza_permessi_non_accede(): void
    {
        $this->seed(RolesSeeder::class);
        $senzaRuolo = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($senzaRuolo)->get(route('revisioni-inventario.index'))->assertForbidden();
        $this->actingAs($senzaRuolo)->post(route('revisioni-inventario.store'), ['nome' => 'X'])->assertForbidden();
    }

    /**
     * @param  array<string, string>  $filtri
     */
    private function apri(array $filtri = []): RevisioneInventario
    {
        $this->actingAs($this->operatore)
            ->post(route('revisioni-inventario.store'), ['nome' => 'Revisione di prova'] + $filtri)
            ->assertSessionHasNoErrors();

        return RevisioneInventario::query()->latest()->firstOrFail();
    }

    private function sede(string $nome): Sede
    {
        return Sede::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'citta' => 'Ferrara']);
    }

    private function operatoreLimitato(Sede $sede): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'limitato_sedi' => true]);
        $utente->sedi()->attach($sede->id);

        return $utente;
    }

    private function leggi(RevisioneInventario $revisione, string $codice): void
    {
        $this->actingAs($this->operatore)->postJson(route('revisioni-inventario.letture', $revisione), [
            'codice' => $codice,
            'sorgente' => RevisioneInventarioLettura::SORGENTE_USB,
        ])->assertOk();
    }

    private function attrezzatura(string $nome, int $quantita, ?Spazio $spazio, string $categoria, string $stato = Attrezzatura::STATO_BUONO): Attrezzatura
    {
        return Attrezzatura::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => $nome,
            'quantita' => $quantita,
            'spazio_id' => $spazio?->id,
            'categoria' => $categoria,
            'stato' => $stato,
        ]);
    }
}
