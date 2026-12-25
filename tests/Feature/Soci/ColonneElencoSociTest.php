<?php

namespace Tests\Feature\Soci;

use App\Models\Associazione;
use App\Models\CategoriaSocio;
use App\Models\GruppoDinamico;
use App\Models\SavedFilter;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Colonne da scegliere e ordinamento dalle intestazioni nell'elenco soci (#207). */
class ColonneElencoSociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(string $cognome, array $dati = []): Socio
    {
        return Socio::factory()->create(array_merge([
            'associazione_id' => $this->associazione->id, 'cognome' => $cognome, 'nome' => 'Prova',
        ], $dati));
    }

    /**
     * Cognomi nell'ordine della tabella.
     *
     * @param  array<string, mixed>  $parametri
     * @return list<string>
     */
    private function elenco(array $parametri): array
    {
        $html = (string) $this->actingAs($this->admin)
            ->get(route('soci.index', ['ajax' => 1, 'tessera_stato' => 'all', ...$parametri]))->assertOk()->json('html');
        preg_match_all('/class="who-name">(\S+) Prova</', $html, $trovati);

        return $trovati[1];
    }

    public function test_senza_scelte_l_elenco_e_quello_di_oggi(): void
    {
        $this->socio('Verdi', ['codice_fiscale' => 'VRDPRV80A01F205X', 'telefono' => null, 'numero_socio' => '1']);
        $this->socio('Bianchi', ['numero_socio' => '2']);

        $pagina = $this->actingAs($this->admin)->get('/soci?tessera_stato=all')->assertOk()
            ->assertSeeInOrder(['Bianchi Prova', 'Verdi Prova'])
            ->assertDontSee('VRDPRV80A01F205X');

        preg_match('/<thead>.*?<\/thead>/s', (string) $pagina->getContent(), $testata);
        $this->assertSame('Socio Tessera Categoria Stato Contatti Azioni', trim((string) preg_replace('/\s+/', ' ', strip_tags($testata[0]))));
    }

    public function test_si_scelgono_le_colonne_e_si_ripristinano(): void
    {
        $this->socio('Verdi', ['codice_fiscale' => 'VRDPRV80A01F205X', 'citta' => 'Padova', 'stato' => Socio::STATO_SOSPESO]);
        $scelta = '{"colonne":["codice_fiscale","citta"],"ordina":"nome"}';

        $this->actingAs($this->admin)->from('/soci?tessera_stato=all&page=1')
            ->post(route('soci.colonne'), ['colonne' => ['citta', 'codice_fiscale', 'password_hash']])
            ->assertRedirect('/soci?tessera_stato=all&page=1')
            ->assertCookie('elenco_soci', $scelta);

        // La scelta vale per la pagina e per la risposta AJAX dei filtri
        $this->withCookie('elenco_soci', $scelta);
        $html = (string) $this->get('/soci?tessera_stato=all&ajax=1')->assertOk()->json('html');
        $this->assertStringContainsString('VRDPRV80A01F205X', $html);
        $this->assertStringContainsString('Padova', $html);
        $this->assertStringNotContainsString('Contatti rapidi', $html);
        $this->assertStringNotContainsString('>Sospeso<', $html);
        $this->get('/soci?tessera_stato=all')->assertOk()->assertSee('VRDPRV80A01F205X')->assertSee('value="citta" checked', false);

        $this->post(route('soci.colonne'), ['colonne' => ['citta'], 'ripristina' => 1])
            ->assertCookie('elenco_soci', '{"colonne":["tessera","categoria","stato","contatti"],"ordina":"nome"}');
    }

    public function test_un_cookie_guasto_vale_come_nessuna_scelta(): void
    {
        $this->socio('Verdi');

        foreach (['non-json', '"testo"', '{"colonne":"citta","ordina":["nome"]}'] as $guasto) {
            $this->withCookie('elenco_soci', $guasto)->actingAs($this->admin)->get('/soci?tessera_stato=all')
                ->assertOk()->assertSee('Verdi Prova')->assertSee('aria-sort="ascending"', false)->assertSee('Contatti rapidi');
        }
    }

    public function test_il_numero_socio_segue_l_ordine_numerico_con_gli_altri_in_fondo(): void
    {
        foreach (['Dieci' => '10', 'Due' => '002', 'Lettera' => 'A12', 'Barra' => '3/B', 'Cento' => '100'] as $cognome => $numero) {
            $this->socio($cognome, ['numero_socio' => $numero]);
        }

        $this->assertSame(['Due', 'Dieci', 'Cento', 'Barra', 'Lettera'], $this->elenco(['ordina' => 'numero_socio']));
        $this->assertSame(['Cento', 'Dieci', 'Due', 'Lettera', 'Barra'], $this->elenco(['ordina' => '-numero_socio']));
    }

    public function test_ogni_colonna_ordina_nei_due_versi_con_i_vuoti_in_fondo(): void
    {
        $categorie = collect(['Alfa', 'Zeta'])->map(fn ($nome) => CategoriaSocio::create([
            'associazione_id' => $this->associazione->id, 'nome' => $nome,
        ])->id);
        $primo = $this->socio('Primo', [
            'codice_fiscale' => 'AAAPRV80A01F205X', 'telefono' => '333', 'citta' => 'Asti', 'data_nascita' => '1970-01-01',
            'data_iscrizione' => '2020-01-01', 'categoria_socio_id' => $categorie[0], 'stato' => Socio::STATO_ATTIVO,
        ]);
        $ultimo = $this->socio('Ultimo', [
            'codice_fiscale' => 'ZZZPRV80A01F205X', 'telefono' => '347', 'citta' => 'Zara', 'data_nascita' => '1990-01-01',
            'data_iscrizione' => '2024-01-01', 'categoria_socio_id' => $categorie[1], 'stato' => Socio::STATO_SOSPESO,
        ]);
        $this->socio('Vuoto', [
            'codice_fiscale' => null, 'telefono' => null, 'citta' => '', 'data_nascita' => null,
            'data_iscrizione' => '2022-01-01', 'categoria_socio_id' => null, 'stato' => Socio::STATO_RADIATO,
        ]);
        // Per la tessera conta l'ultima emessa, non quella vecchia
        Tessera::factory()->create(['socio_id' => $primo->id, 'numero_tessera' => '900', 'anno_validita' => 2020, 'data_emissione' => '2020-01-01']);
        Tessera::factory()->create(['socio_id' => $primo->id, 'numero_tessera' => '9', 'anno_validita' => 2024, 'data_emissione' => '2024-01-01']);
        Tessera::factory()->create(['socio_id' => $ultimo->id, 'numero_tessera' => '10', 'anno_validita' => 2024, 'data_emissione' => '2024-01-01']);

        foreach (['codice_fiscale', 'telefono', 'citta', 'data_nascita', 'categoria', 'tessera'] as $colonna) {
            $this->assertSame(['Primo', 'Ultimo', 'Vuoto'], $this->elenco(['ordina' => $colonna]), $colonna);
            $this->assertSame(['Ultimo', 'Primo', 'Vuoto'], $this->elenco(['ordina' => '-'.$colonna]), '-'.$colonna);
        }

        $this->assertSame(['Primo', 'Vuoto', 'Ultimo'], $this->elenco(['ordina' => 'data_iscrizione']));
        $this->assertSame(['Ultimo', 'Vuoto', 'Primo'], $this->elenco(['ordina' => '-stato']));
        $this->assertSame(['Vuoto', 'Ultimo', 'Primo'], $this->elenco(['ordina' => '-nome']));
    }

    public function test_un_ordine_non_previsto_vale_come_quello_iniziale(): void
    {
        $this->socio('Verdi');
        $this->socio('Bianchi');

        foreach (['password_hash', 'nome; drop table soci', '--nome', '-', ['nome'], "nome\n"] as $ordine) {
            $this->assertSame(['Bianchi', 'Verdi'], $this->elenco(['ordina' => $ordine]));
        }
    }

    public function test_a_parita_di_valore_la_paginazione_non_ripete_ne_salta_soci(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->socio('Uguale', ['citta' => 'Padova']);
        }

        $id = [];
        foreach ([1, 2] as $pagina) {
            $risposta = $this->actingAs($this->admin)->get('/soci?tessera_stato=all&ordina=-citta&page='.$pagina)->assertOk();
            $id = [...$id, ...$risposta->viewData('soci')->pluck('id')->all()];
        }

        $this->assertCount(30, array_unique($id));
        $risposta->assertSee('ordina=-citta', false);
    }

    public function test_l_intestazione_attiva_e_accessibile_e_il_secondo_clic_inverte(): void
    {
        $this->socio('Verdi');
        $url = '/soci?tessera_stato=all&status=Attivo';

        $crescente = (string) $this->actingAs($this->admin)->get($url.'&ordina=stato')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<th\s+aria-sort="ascending"\s*>\s*<button type="submit" form="ordinaForm" name="ordina" value="-stato"/', $crescente);
        $this->assertSame(1, substr_count($crescente, 'aria-sort='));
        // Il modulo dell'ordine porta con sé i filtri, quello dei filtri porta l'ordine
        $this->assertMatchesRegularExpression('/id="ordinaForm">.*?name="status" value="Attivo".*?<\/form>/s', $crescente);
        $this->assertStringContainsString('<input type="hidden" name="ordina" value="stato">', $crescente);

        $decrescente = (string) $this->get($url.'&ordina=-stato')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<th\s+aria-sort="descending"\s*>\s*<button[^>]*value="stato"/', $decrescente);
        $this->assertStringContainsString('<option value="-stato" selected>', $decrescente);
    }

    public function test_l_ordine_resta_nel_browser_ma_vince_quello_dell_indirizzo(): void
    {
        $this->socio('Bianchi', ['citta' => 'Zara']);
        $this->socio('Verdi', ['citta' => 'Asti']);

        $this->actingAs($this->admin)->get('/soci?ordina=citta&ricorda=1')
            ->assertCookie('elenco_soci', '{"colonne":["tessera","categoria","stato","contatti"],"ordina":"citta"}');

        $this->withCookie('elenco_soci', '{"colonne":["citta"],"ordina":"citta"}');
        $this->assertSame(['Verdi', 'Bianchi'], $this->elenco([]));
        $this->assertSame(['Bianchi', 'Verdi'], $this->elenco(['ordina' => 'nome']));
    }

    public function test_un_preset_salva_l_ordine_e_un_clic_lo_cambia_senza_uscirne(): void
    {
        $this->socio('Bianchi', ['citta' => 'Zara', 'stato' => Socio::STATO_SOSPESO]);
        $this->socio('Verdi', ['citta' => 'Asti', 'stato' => Socio::STATO_SOSPESO]);
        $this->socio('Attivi', ['citta' => 'Bari']);

        $this->actingAs($this->admin)->post('/soci/filtri', [
            'preset_name' => 'Sospesi per città', 'status' => Socio::STATO_SOSPESO, 'tessera_stato' => 'all', 'ordina' => 'citta',
        ])->assertRedirect();
        $preset = SavedFilter::query()->sole();
        $this->assertSame('citta', $preset->params_json['ordina']);

        // Il preset vince sull'ordine ricordato, il clic sull'intestazione vince sul preset
        $this->withCookie('elenco_soci', '{"colonne":[],"ordina":"-nome"}');
        $this->assertSame(['Verdi', 'Bianchi'], $this->elenco(['preset_id' => $preset->id]));
        $this->assertSame(['Bianchi', 'Verdi'], $this->elenco(['preset_id' => $preset->id, 'ordina' => '-citta']));
        $this->get(route('soci.index', ['preset_id' => $preset->id, 'ordina' => '-citta', 'ricorda' => 1]))
            ->assertOk()->assertCookieMissing('elenco_soci')
            ->assertSee('<input type="hidden" name="preset_id" value="'.$preset->id.'">', false);

        // Un filtro o un'altra pagina portano con sé l'ordine del preset, ma non è una scelta da ricordare
        $this->get(route('soci.index', ['ajax' => 1, 'citta' => 'Asti', 'ordina' => 'citta']))->assertOk()->assertCookieMissing('elenco_soci');
        $this->get(route('soci.index', ['page' => 1, 'ordina' => 'citta']))->assertOk()->assertCookieMissing('elenco_soci');
    }

    public function test_i_soci_selezionati_si_esportano_nell_ordine_dell_elenco(): void
    {
        $soci = collect(['10' => 'Bianchi', '2' => 'Verdi'])->map(fn (string $cognome, string|int $numero) => $this->socio($cognome, ['numero_socio' => (string) $numero]));
        $this->assertStringContainsString('name="ordina" value="numero_socio" form="bulkForm"', (string) $this->actingAs($this->admin)
            ->get(route('soci.index', ['ajax' => 1, 'tessera_stato' => 'all', 'ordina' => 'numero_socio']))->json('html'));

        $ordine = function (array $parametri) use ($soci): array {
            $file = $this->actingAs($this->admin)->post(route('soci.azioni-blocco.export'), ['soci_ids' => $soci->pluck('id')->values()->all()] + $parametri)->assertOk();
            $righe = IOFactory::load($file->baseResponse->getFile()->getPathname())->getActiveSheet()->toArray();

            return array_values(array_intersect(array_merge(...array_slice($righe, 1)), ['Bianchi', 'Verdi']));
        };
        $this->assertSame(['Bianchi', 'Verdi'], $ordine([]));
        $this->assertSame(['Verdi', 'Bianchi'], $ordine(['ordina' => 'numero_socio']));
        $this->assertSame(['Bianchi', 'Verdi'], $ordine(['ordina' => 'inventato']));
    }

    public function test_da_telefono_si_vede_anche_la_categoria_scelta(): void
    {
        $categoria = CategoriaSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Ordinari']);
        $this->socio('Verdi', ['categoria_socio_id' => $categoria->id]);
        $scheda = fn (): string => explode('d-md-none', (string) $this->actingAs($this->admin)->get('/soci?tessera_stato=all&ajax=1')->json('html'))[1];

        $this->assertStringContainsString('Ordinari', $scheda());
        $this->withCookie('elenco_soci', '{"colonne":["stato"],"ordina":"nome"}');
        $this->assertStringNotContainsString('Ordinari', $scheda());
    }

    public function test_l_ordine_vale_anche_con_un_gruppo_dinamico_e_nell_export(): void
    {
        $this->socio('Bianchi', ['citta' => 'Padova', 'numero_socio' => '10']);
        $this->socio('Verdi', ['citta' => 'Padova', 'numero_socio' => '2']);
        $gruppo = GruppoDinamico::create([
            'associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Padovani', 'filtri_json' => ['citta' => 'Padova'],
        ]);

        $this->assertSame(['Verdi', 'Bianchi'], $this->elenco(['gruppo_id' => $gruppo->id, 'ordina' => 'numero_socio']));

        $csv = $this->get('/soci/export?format=csv&tessera_stato=all&ordina=numero_socio')->assertOk()->streamedContent();
        $this->assertLessThan(strpos($csv, 'Bianchi'), strpos($csv, 'Verdi'));
    }

    public function test_serve_il_permesso_sui_soci_e_non_si_vedono_quelli_di_altre_associazioni(): void
    {
        Socio::factory()->create(['cognome' => 'Estraneo', 'nome' => 'Prova']);
        $this->socio('Verdi');
        $this->assertSame(['Verdi'], $this->elenco(['ordina' => 'tessera']));

        // Senza i permessi nel database la regola guarda il vecchio ruolo, che per la factory è admin
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('senza_soci', 'web')->syncPermissions([]);
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['senza_soci']);
        $this->actingAs($utente);
        // Nella stessa prova la coda dei cookie resta piena dalle richieste precedenti
        app('cookie')->flushQueuedCookies();
        $this->post(route('soci.colonne'), ['colonne' => ['codice_fiscale']])->assertForbidden()->assertCookieMissing('elenco_soci');
        $this->get(route('soci.index', ['ordina' => 'codice_fiscale']))->assertForbidden()->assertDontSee('Verdi');
        $this->get(route('soci.index', ['ajax' => 1, 'ordina' => 'codice_fiscale']))->assertForbidden()->assertDontSee('Verdi');
        $this->get(route('soci.export', ['format' => 'csv', 'ordina' => 'codice_fiscale']))->assertForbidden();

        // È proprio quel permesso a decidere
        $utente->givePermissionTo('soci.view');
        $this->post(route('soci.colonne'), ['colonne' => ['codice_fiscale']])->assertRedirect()->assertCookie('elenco_soci');
    }
}
