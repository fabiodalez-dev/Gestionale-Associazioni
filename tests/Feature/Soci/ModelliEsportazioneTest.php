<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\ModelloEsportazione;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/** Modelli di esportazione: colonne scelte, permessi, perimetro e celle sicure. */
class ModelliEsportazioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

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

    /** @param  list<string>  $permessi */
    private function utenteCon(array $permessi, array $attributi = []): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id] + $attributi);
        $utente->givePermissionTo($permessi);

        return $utente;
    }

    /**
     * @param  array<string, string>  $colonne  campo => intestazione
     * @param  array<string, mixed>  $attributi
     */
    private function modello(array $colonne, array $attributi = []): ModelloEsportazione
    {
        return ModelloEsportazione::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id, 'nome' => 'Ente', 'formato' => 'csv',
            'colonne' => array_map(fn (string $campo, string $nome): array => ['campo' => $campo, 'intestazione' => $nome, 'valore' => $campo === 'fisso' ? 'ASD-01' : null], array_keys($colonne), $colonne),
        ])->refresh();
    }

    /** @param  array<string, mixed>  $attributi */
    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + ['associazione_id' => $this->associazione->id]);
    }

    /** @return list<list<string>> */
    private function righe(TestResponse $risposta, string $separatore = ';'): array
    {
        $risposta->assertOk();
        $testo = (string) preg_replace('/^\xEF\xBB\xBF/', '', $risposta->streamedContent());

        return array_map(fn (string $r): array => str_getcsv($r, $separatore, '"', ''), explode("\n", trim($testo)));
    }

    private function esporta(ModelloEsportazione $modello, array $parametri = []): TestResponse
    {
        return $this->get(route('soci.export', ['modello' => $modello->id, 'tessera_stato' => 'all'] + $parametri));
    }

    public function test_si_crea_dalla_pagina_e_l_ordine_e_quello_scelto(): void
    {
        $this->actingAs($this->admin)->get(route('modelli-esportazione.create'))->assertOk()->assertSee('Codice fiscale')->assertSee('Importo versato');
        $this->post(route('modelli-esportazione.store'), [
            'nome' => 'Assicurazione', 'formato' => 'csv', 'separatore' => '|', 'formato_data' => 'Ymd', 'con_intestazioni' => '1', 'condiviso' => '1',
            'colonne' => [
                'n9' => ['campo' => 'data_nascita', 'intestazione' => 'NATO_IL'],
                'n2' => ['campo' => 'fisso', 'intestazione' => 'POLIZZA', 'valore' => '00123'],
                'n5' => ['campo' => 'cognome', 'intestazione' => 'COGNOME'],
            ],
        ])->assertRedirect(route('modelli-esportazione.index'))->assertSessionHasNoErrors();

        $modello = ModelloEsportazione::query()->sole();
        $this->assertTrue($modello->isCondiviso());
        $this->socio(['cognome' => 'Rossi', 'data_nascita' => '1990-02-01']);

        $this->assertSame([['NATO_IL', 'POLIZZA', 'COGNOME'], ['19900201', '00123', 'Rossi']], $this->righe($this->esporta($modello), '|'));
        $registro = Activity::query()->where('event', 'esportato')->sole();
        $this->assertSame($this->admin->id, $registro->causer_id);
        $this->assertSame(1, $registro->getProperty('righe'));
    }

    public function test_campo_fuori_elenco_rifiutato(): void
    {
        $dati = ['nome' => 'X', 'formato' => 'csv', 'separatore' => ';', 'formato_data' => 'd/m/Y'];
        $altrove = CampoPersonalizzato::query()->withoutGlobalScopes()->create(['associazione_id' => Associazione::factory()->create()->id, 'nome_campo' => 'Altrui', 'tipo_campo' => 'text']);

        foreach (['password_hash', 'scheda_minore', 'sport_ente', 'personalizzato:'.$altrove->id] as $campo) {
            $this->actingAs($this->admin)->post(route('modelli-esportazione.store'), $dati + ['colonne' => [['campo' => $campo, 'intestazione' => 'X']]])
                ->assertSessionHasErrors('colonne.0.campo');
        }
        $this->post(route('modelli-esportazione.store'), $dati)->assertSessionHasErrors('colonne');
        $this->assertSame(0, ModelloEsportazione::query()->count());
    }

    public function test_celle_e_intestazioni_che_sembrano_formule_restano_innocue(): void
    {
        $modello = $this->modello(['cognome' => '=1+1', 'fisso' => '@x']);
        $modello->update(['colonne' => [['valore' => null] + $modello->colonne[0], ['valore' => '=cmd()'] + $modello->colonne[1]]]);
        $this->socio(['cognome' => '=HYPERLINK("http://x")']);

        $this->assertSame([["'=1+1", "'@x"], ["'=HYPERLINK(\"http://x\")", "'=cmd()"]], $this->righe($this->actingAs($this->admin)->esporta($modello)));
    }

    public function test_in_excel_codici_e_date_restano_testo_e_gli_importi_numeri(): void
    {
        $modello = $this->modello(['cap' => 'CAP', 'telefono' => 'Tel', 'data_nascita' => 'Nato', 'quote_versate' => 'Versato', 'quote_da_pagare' => 'Da pagare'], ['formato' => 'xlsx']);
        $socio = $this->socio(['cap' => '00184', 'telefono' => '3331234567', 'data_nascita' => '1990-02-01']);
        foreach ([[10.10, OraItaliana::giorno()], [20.20, OraItaliana::giorno()], [5.5, null]] as [$importo, $pagata]) {
            Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'anno' => OraItaliana::oggi()->year, 'importo' => $importo, 'data_pagamento' => $pagata]);
        }

        $foglio = IOFactory::load($this->actingAs($this->admin)->esporta($modello)->assertOk()->baseResponse->getFile()->getPathname())->getActiveSheet();

        $this->assertSame(['00184', '3331234567', '01/02/1990'], [$foglio->getCell('A2')->getValue(), $foglio->getCell('B2')->getValue(), $foglio->getCell('C2')->getValue()]);
        $this->assertSame(DataType::TYPE_STRING, $foglio->getCell('B2')->getDataType());
        $this->assertSame(DataType::TYPE_NUMERIC, $foglio->getCell('D2')->getDataType());
        $this->assertEqualsWithDelta(30.30, $foglio->getCell('D2')->getValue(), 0.001);
        $this->assertEqualsWithDelta(5.5, $foglio->getCell('E2')->getValue(), 0.001);
    }

    public function test_importi_delle_quote_solo_a_chi_le_vede(): void
    {
        $modello = $this->modello(['cognome' => 'Cognome', 'quote_versate' => 'Versato']);
        $senza = $this->utenteCon(['soci.view', 'soci.update']);

        $this->actingAs($senza)->esporta($modello)->assertForbidden();
        $this->get(route('modelli-esportazione.create'))->assertOk()->assertDontSee('Importo versato');
        $this->get(route('modelli-esportazione.index'))->assertOk()->assertSee('Contiene dati che non puoi vedere');
        $this->post(route('modelli-esportazione.duplica', $modello))->assertForbidden();
        $this->get(route('modelli-esportazione.edit', $modello))->assertForbidden();
        $this->post(route('modelli-esportazione.store'), ['nome' => 'X', 'formato' => 'csv', 'separatore' => ';', 'formato_data' => 'd/m/Y', 'colonne' => [['campo' => 'quote_versate', 'intestazione' => 'X']]])
            ->assertSessionHasErrors('colonne.0.campo');

        $this->socio(['cognome' => 'Rossi']);
        $this->assertSame(['Rossi', '0,00'], $this->righe($this->actingAs($this->utenteCon(['soci.view', 'quote.view']))->esporta($modello))[1]);
    }

    public function test_tessere_e_tesseramenti_in_piu_solo_a_chi_li_vede(): void
    {
        $this->attivaAsd($this->associazione);
        $this->socio(['cognome' => 'Rossi']);
        $senza = $this->utenteCon(['soci.view', 'soci.update']);
        $dati = ['nome' => 'X', 'formato' => 'csv', 'separatore' => ';', 'formato_data' => 'd/m/Y'];

        foreach (['tessera_emissione', 'tessera_stato', 'sport_agonista', 'sport_scadenza'] as $campo) {
            // Condiviso da un collega che può vederli
            $condiviso = $this->modello(['cognome' => 'Cognome', $campo => 'Riservata'], ['nome' => 'Con '.$campo]);
            $this->actingAs($senza)->esporta($condiviso)->assertForbidden();
            $this->post(route('modelli-esportazione.duplica', $condiviso))->assertForbidden();
            $this->get(route('soci.index'))->assertOk()->assertDontSee('Con '.$campo);
            $this->post(route('modelli-esportazione.store'), $dati + ['colonne' => [['campo' => $campo, 'intestazione' => 'X']]])->assertSessionHasErrors('colonne.0.campo');
            $this->righe($this->actingAs($this->utenteCon(['soci.view', 'tessere.view']))->esporta($condiviso));
        }
        // Quelle dell'export dei soci bastano i soci
        $comuni = $this->modello(['tessera_numero' => 'T', 'tessera_scadenza' => 'S', 'sport_ente' => 'E', 'qualifica' => 'Q']);
        $this->righe($this->actingAs($senza)->esporta($comuni));
    }

    public function test_csv_non_nasconde_formule_dopo_un_altro_separatore(): void
    {
        $this->socio(['cognome' => "Rossi;=1+1;x\n=1+1", 'nome' => 'x;"=1+1']);
        foreach ([',' => ',', 'tab' => "\t", '|' => '|'] as $scelto => $separatore) {
            $modello = $this->modello(['nome' => 'Nome', 'cognome' => 'Cognome'], ['separatore' => $scelto]);
            $testo = $this->actingAs($this->admin)->esporta($modello)->assertOk()->streamedContent();
            $this->assertStringContainsString("\"Nome\"{$separatore}\"Cognome\"\n", $testo);
            $this->assertStringContainsString("\"x,\"\"=1+1\"{$separatore}\"Rossi,=1+1,x =1+1\"\n", $testo);
            $this->assertStringNotContainsString(';', $testo);
        }
        $normale = $this->modello(['cognome' => 'Cognome']);
        $this->assertStringContainsString("\"Rossi;=1+1;x\n=1+1\"\n", $this->esporta($normale)->assertOk()->streamedContent());
    }

    public function test_modello_privato_non_diventa_di_tutti_quando_l_utente_si_elimina(): void
    {
        $collega = $this->utenteCon(['soci.view']);
        $privato = $this->modello(['cognome' => 'Cognome'], ['user_id' => $collega->id]);
        $condiviso = $this->modello(['cognome' => 'Cognome']);

        $collega->delete();

        $this->assertModelMissing($privato);
        $this->assertModelExists($condiviso);
    }

    public function test_campo_personalizzato_eliminato_segnalato_e_vuoto(): void
    {
        $campo = CampoPersonalizzato::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome_campo' => 'Taglia', 'tipo_campo' => 'text']);
        $socio = $this->socio(['cognome' => 'Rossi']);
        $socio->valoriCampiPersonalizzati()->create(['campo_id' => $campo->id, 'valore' => 'XL']);
        $modello = $this->modello(['personalizzato:'.$campo->id => 'Taglia maglia', 'cognome' => 'Cognome']);

        $this->actingAs($this->admin);
        $this->assertSame(['XL', 'Rossi'], $this->righe($this->esporta($modello))[1]);

        $campo->delete();
        $this->app->forgetScopedInstances();
        $this->assertSame(['', 'Rossi'], $this->righe($this->esporta($modello))[1]);
        $this->get(route('modelli-esportazione.index'))->assertOk()->assertSee('escono vuote: Taglia maglia');
        $this->get(route('modelli-esportazione.edit', $modello))->assertOk()->assertSee('Campo non disponibile');
    }

    public function test_perimetro_di_sede_selezione_e_altra_associazione(): void
    {
        $nord = Sede::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $mio = $this->socio(['cognome' => 'Nordico', 'sede_id' => $nord->id]);
        $altro = $this->socio(['cognome' => 'Sudista']);
        $estraneo = Socio::factory()->create(['cognome' => 'Estraneo']);
        $modello = $this->modello(['cognome' => 'Cognome']);
        $limitato = $this->utenteCon(['soci.view'], ['limitato_sedi' => true]);
        $limitato->sedi()->attach($nord->id);

        $this->assertSame([['Cognome'], ['Nordico']], $this->righe($this->actingAs($limitato)->esporta($modello)));
        $selezione = fn (): TestResponse => $this->post(route('soci.azioni-blocco.export'), ['modello' => $modello->id, 'soci_ids' => [$mio->id, $altro->id, $estraneo->id]]);
        $this->assertSame([['Cognome'], ['Nordico']], $this->righe($selezione()));

        $this->actingAs($this->admin);
        $this->assertSame([['Cognome'], ['Nordico'], ['Sudista']], $this->righe($selezione()));

        $altrui = $this->modello(['cognome' => 'Cognome'], ['associazione_id' => $estraneo->associazione_id]);
        $this->esporta($altrui)->assertNotFound();
        $this->get(route('modelli-esportazione.edit', $altrui))->assertNotFound();
        $this->delete(route('modelli-esportazione.destroy', $altrui))->assertNotFound();
    }

    public function test_modelli_personali_condivisi_e_copie(): void
    {
        $mio = $this->modello(['cognome' => 'Cognome'], ['nome' => 'Personale', 'user_id' => $this->admin->id]);
        $condiviso = $this->modello(['cognome' => 'Cognome'], ['nome' => 'Di tutti']);
        $lettore = $this->utenteCon(['soci.view']);

        $this->actingAs($lettore)->get(route('soci.index'))->assertOk()->assertSee('Di tutti')->assertDontSee('Personale');
        $this->esporta($mio)->assertForbidden();
        $this->delete(route('modelli-esportazione.destroy', $condiviso))->assertForbidden();
        $this->post(route('modelli-esportazione.duplica', $condiviso))->assertRedirect();
        $copia = ModelloEsportazione::query()->where('nome', 'Copia di Di tutti')->sole();
        $this->assertSame($lettore->id, $copia->user_id);
        // Senza la modifica dei soci non si condivide
        $this->put(route('modelli-esportazione.update', $copia), ['nome' => 'Mio', 'formato' => 'csv', 'separatore' => ';', 'formato_data' => 'd/m/Y', 'condiviso' => '1', 'colonne' => [['campo' => 'nome', 'intestazione' => 'Nome']]])->assertSessionHasNoErrors();
        $this->assertSame($lettore->id, $copia->refresh()->user_id);
        $this->assertFalse($copia->con_intestazioni);

        $this->actingAs($this->utenteCon(['tessere.view']))->get(route('modelli-esportazione.index'))->assertForbidden();
        $this->get(route('tessere.export', ['modello' => $condiviso->id]))->assertForbidden();
    }

    public function test_tessere_e_tesseramenti_una_riga_ciascuno(): void
    {
        // La stagione 2026 dei tesseramenti è quella in corso, e la tessera scaduta è di prima
        $this->travelTo('2026-10-15 10:00:00');
        $this->attivaAsd($this->associazione);
        $socio = $this->socio(['cognome' => 'Rossi']);
        $vecchia = Tessera::factory()->scaduta()->create(['socio_id' => $socio->id, 'numero_tessera' => '0001']);
        Tessera::factory()->create(['socio_id' => $socio->id, 'numero_tessera' => '0002']);
        foreach (['UISP' => '11', 'FIPAV' => '22'] as $ente => $numero) {
            TesseramentoSportivo::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ente_nome' => $ente, 'numero_tessera' => $numero, 'stagione' => 2026, 'qualifica_sportiva' => 'atleta']);
        }
        $modello = $this->modello(['cognome' => 'Cognome', 'tessera_numero' => 'Tessera', 'sport_ente' => 'Ente', 'sport_numero' => 'Numero']);
        TesseramentoSportivo::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'ente_nome' => 'UISP', 'numero_tessera' => '99', 'stagione' => $vecchia->anno_validita, 'qualifica_sportiva' => 'atleta']);

        $this->actingAs($this->admin);
        $tessere = $this->righe($this->get(route('tessere.export', ['modello' => $modello->id, 'anno' => $vecchia->anno_validita])));
        // Le colonne sportive sono quelle della stagione delle tessere
        $this->assertSame(['Rossi', '0001', 'UISP', '99'], $tessere[1]);
        $this->assertCount(2, $tessere);
        $sport = $this->righe($this->get(route('tesseramenti-sportivi.export', ['modello' => $modello->id, 'stagione' => 2026])));
        $this->assertEqualsCanonicalizing([['Rossi', '0002', 'UISP', '11'], ['Rossi', '0002', 'FIPAV', '22']], array_slice($sport, 1));

        // Spenta la modalità sportiva la colonna resta, vuota
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->assertSame(['Rossi', '0002', '', ''], $this->righe($this->esporta($modello))[1]);
    }
}
