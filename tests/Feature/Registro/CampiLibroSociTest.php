<?php

namespace Tests\Feature\Registro;

use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Services\Pdf\PdfABlocchi;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Mockery\MockInterface;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** «Scegli i campi» per l'export del libro soci, PDF ed Excel (#207). */
class CampiLibroSociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);

        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id, 'numero_socio' => 'S-77', 'cognome' => 'Rossini', 'nome' => 'Maria',
            'codice_fiscale' => 'RSSMRA80A41F205X', 'data_nascita' => '1980-01-01', 'indirizzo' => 'Via Roma 1', 'cap' => '35100',
            'citta' => 'Padova', 'provincia' => 'PD', 'data_iscrizione' => '2024-05-05', 'stato' => Socio::STATO_RADIATO,
            'tipo_socio_id' => TipoSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Ordinario'])->id,
        ]);
        RichiestaIscrizione::factory()->approvata($this->admin)->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'delibera_numero' => '7/2024', 'delibera_data' => '2024-05-02',
        ]);
        Cessazione::factory()->create([
            'socio_id' => $socio->id, 'associazione_id' => $this->associazione->id,
            'tipo' => Cessazione::TIPO_DIMISSIONI, 'data' => '2026-04-30', 'motivo' => 'Lite con il direttivo',
        ]);
    }

    /**
     * Foglio Excel riga per riga, dal file scaricato davvero.
     *
     * @param  array<string, mixed>  $parametri
     * @return array{nome: string, righe: list<list<mixed>>, a_capo: bool, altezza: float}
     */
    private function excel(array $parametri = []): array
    {
        $risposta = $this->actingAs($this->admin)->get(route('libro-soci.excel', $parametri))->assertOk();
        $foglio = IOFactory::load($risposta->baseResponse->getFile()->getPathname())->getActiveSheet();

        return ['nome' => (string) $risposta->headers->get('content-disposition'), 'righe' => $foglio->toArray(),
            'a_capo' => $foglio->getStyle('A1')->getAlignment()->getWrapText() === true, 'altezza' => $foglio->getRowDimension(1)->getRowHeight()];
    }

    /**
     * Pagina da cui nasce il PDF e nome del file.
     *
     * @param  array<string, mixed>  $parametri
     * @return array{nome: string, html: string}
     */
    private function pdf(array $parametri = []): array
    {
        $esito = [];
        $this->partialMock(PdfABlocchi::class, function (MockInterface $mock) use (&$esito): void {
            $mock->shouldReceive('rispondi')->once()->andReturnUsing(function (iterable $blocchi, string $vista, string $nome) use (&$esito) {
                foreach ($blocchi as $dati) {
                    $esito = ['nome' => $nome, 'html' => view($vista, $dati)->render()];
                }

                return new Response('');
            });
        });
        $this->actingAs($this->admin)->get(route('libro-soci.pdf', $parametri))->assertOk();

        return $esito;
    }

    /** @return list<string> */
    private function intestazioniPdf(string $html): array
    {
        preg_match_all('/<th style="width: ([\d.]+)%;">(.+?)<\/th>/', $html, $trovate);
        $this->assertEqualsWithDelta(100, array_sum($trovate[1]), 0.1, 'Le larghezze riempiono la pagina');

        return $trovate[2];
    }

    public function test_senza_scelte_i_file_sono_quelli_di_prima(): void
    {
        $excel = $this->excel();
        $this->assertStringContainsString('libro-soci-'.OraItaliana::adesso()->format('Ymd').'.xlsx', $excel['nome']);
        $this->assertSame([
            ['N. progressivo', 'Anno', 'Numero Socio', 'Cognome', 'Nome', 'Codice Fiscale', 'Data di Nascita', 'Indirizzo', 'Tipo Socio',
                'Data Ammissione', 'Delibera N.', 'Delibera Data', 'Stato', 'Data Cessazione', 'Tipo Cessazione', 'Motivo Cessazione'],
            ['1', '2024', 'S-77', 'Rossini', 'Maria', 'RSSMRA80A41F205X', '01/01/1980', 'Via Roma 1 35100 Padova PD', 'Ordinario',
                '05/05/2024', '7/2024', '02/05/2024', 'Radiato', '30/04/2026', Cessazione::TIPO_DIMISSIONI, 'Lite con il direttivo'],
        ], array_map(fn (array $riga) => array_map(strval(...), $riga), $excel['righe']));

        $pdf = $this->pdf();
        $this->assertSame('libro-soci-'.OraItaliana::adesso()->format('Ymd'), $pdf['nome']);
        preg_match_all('/<th style="(.+?)">(.+?)<\/th>/', $pdf['html'], $trovate);
        $this->assertSame([
            'N.' => 'width: 5%;', 'Socio' => 'width: 17%;', 'Codice fiscale' => 'width: 13%;', 'Nascita' => 'width: 8%;',
            'Indirizzo' => 'width: 18%;', 'Ammissione' => 'width: 8%;', 'Delibera' => 'width: 10%;', 'Stato' => 'width: 8%;', 'Cessazione' => 'width: 13%;',
        ], array_combine($trovate[2], $trovate[1]));
        $this->assertStringNotContainsString('Estratto', $pdf['html']);
        $this->assertStringNotContainsString('non sono più socie', $pdf['html']);
        $this->assertStringContainsString('Lite con il direttivo', $pdf['html']);
    }

    public function test_tutte_le_caselle_segnate_danno_il_libro_completo(): void
    {
        $tutti = ['scelta' => 1, 'campi' => ['numero_socio', 'codice_fiscale', 'data_nascita', 'indirizzo', 'tipo_socio', 'delibera', 'stato', 'cessazione', 'motivo_cessazione']];

        $this->assertSame($this->excel()['righe'], $this->excel($tutti)['righe']);
        $this->assertStringNotContainsString('Estratto', $this->pdf($tutti)['html']);
        // Il tipo di socio nel PDF non c'è mai stato: senza, il PDF resta completo e l'Excel no
        unset($tutti['campi'][4]);
        $this->assertStringNotContainsString('Estratto', $this->pdf($tutti)['html']);
        $this->assertStringStartsWith('Estratto', (string) $this->excel($tutti)['righe'][0][0]);
    }

    public function test_con_pochi_campi_i_dati_tolti_non_sono_nel_file_e_c_e_scritto_estratto(): void
    {
        $scelta = ['scelta' => 1, 'anno' => 2024, 'campi' => ['data_nascita', 'stato', 'password_hash']];

        $excel = $this->excel($scelta);
        $this->assertStringContainsString('libro-soci-estratto-2024-', $excel['nome']);
        $this->assertSame('Estratto del libro soci.', $excel['righe'][0][0]);
        $this->assertSame(['N. progressivo', 'Anno', 'Cognome', 'Nome', 'Data di Nascita', 'Data Ammissione', 'Stato'], $excel['righe'][1]);
        $this->assertSame(['1', '2024', 'Rossini', 'Maria', '01/01/1980', '05/05/2024', 'Radiato'], array_map(strval(...), $excel['righe'][2]));

        $pdf = $this->pdf($scelta);
        $this->assertStringStartsWith('libro-soci-estratto-2024-', $pdf['nome']);
        $this->assertStringContainsString('Estratto del libro soci 2024</h1>', $pdf['html']);
        $this->assertSame(['N.', 'Socio', 'Nascita', 'Ammissione', 'Stato'], $this->intestazioniPdf($pdf['html']));
        foreach (['1/2024', 'Rossini Maria', '01/01/1980', '05/05/2024', 'Radiato'] as $presente) {
            $this->assertStringContainsString($presente, $pdf['html']);
        }
        foreach (['S-77', 'RSSMRA80A41F205X', 'Via Roma', '7/2024 del', '30/04/2026', 'Lite'] as $tolto) {
            $this->assertStringNotContainsString($tolto, $pdf['html']);
        }
    }

    public function test_tolte_tutte_le_caselle_restano_solo_i_campi_fissi_con_l_avviso_sugli_ex_soci(): void
    {
        foreach ([['scelta' => 1], ['campi' => ''], ['campi' => ['inventato']]] as $scelta) {
            $excel = $this->excel($scelta);
            $righe = $excel['righe'];
            // Con cinque colonne strette l'avviso si legge tutto solo andando a capo
            $this->assertTrue($excel['a_capo']);
            $this->assertGreaterThanOrEqual(30, $excel['altezza']);
            $this->assertSame('Estratto del libro soci. Può comprendere anche persone che non sono più socie.', $righe[0][0]);
            $this->assertSame(['N. progressivo', 'Anno', 'Cognome', 'Nome', 'Data Ammissione'], $righe[1]);

            $html = $this->pdf($scelta)['html'];
            $this->assertSame(['N.', 'Socio', 'Ammissione'], $this->intestazioniPdf($html));
            $this->assertStringContainsString('Può comprendere anche persone che non sono più socie.', $html);
        }
    }

    public function test_il_motivo_della_cessazione_si_toglie_da_solo(): void
    {
        $senzaMotivo = ['scelta' => 1, 'campi' => ['cessazione']];

        $this->assertSame(['Data Ammissione', 'Data Cessazione', 'Tipo Cessazione'], array_slice($this->excel($senzaMotivo)['righe'][1], 4));
        $html = $this->pdf($senzaMotivo)['html'];
        $this->assertStringContainsString('30/04/2026', $html);
        $this->assertStringNotContainsString('Lite con il direttivo', $html);
        $this->assertStringNotContainsString('non sono più socie', $html);
    }

    public function test_il_pannello_riparte_sempre_da_tutti_i_campi(): void
    {
        $this->excel(['scelta' => 1, 'campi' => ['stato']]);

        $pagina = (string) $this->actingAs($this->admin)->get(route('libro-soci.index', ['anno' => 2024]))->assertOk()
            ->assertSee('Scegli i campi')
            ->assertSee('formaction="'.route('libro-soci.excel').'"', false)
            ->assertSee('<input type="hidden" name="anno" value="2024">', false)
            ->getContent();
        $this->assertSame(9, preg_match_all('/name="campi\[\]" value="[a-z_]+" checked>/', $pagina));
    }

    public function test_serve_il_permesso_sui_soci_e_restano_fuori_le_altre_associazioni(): void
    {
        Socio::factory()->create(['cognome' => 'Estraneo', 'data_iscrizione' => '2024-01-01']);
        $this->assertCount(3, $this->excel(['scelta' => 1])['righe'], 'Dicitura, intestazioni e il solo socio dell\'associazione');

        // Senza i permessi nel database la regola guarda il vecchio ruolo, che per la factory è admin
        $this->seed(RolesSeeder::class);
        Role::findOrCreate('senza_soci', 'web')->syncPermissions([]);
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles(['senza_soci']);
        $this->actingAs($utente)->get(route('libro-soci.excel', ['scelta' => 1]))->assertForbidden();
        $this->actingAs($utente)->get(route('libro-soci.pdf', ['scelta' => 1]))->assertForbidden();

        // È proprio quel permesso a decidere
        $utente->givePermissionTo('soci.view');
        $this->actingAs($utente)->get(route('libro-soci.excel', ['scelta' => 1]))->assertOk();
    }
}
