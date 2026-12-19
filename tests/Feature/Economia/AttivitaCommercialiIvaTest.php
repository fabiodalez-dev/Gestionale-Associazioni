<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\Utente;
use App\Services\Economia\DatiFiscaliMovimento;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * #114 — Attività istituzionali e commerciali: natura e IVA delle
 * categorie, scorporo sui movimenti come istantanea, riepilogo per periodo
 * e per aliquota con export CSV, permessi e isolamento tra associazioni.
 */
class AttivitaCommercialiIvaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
    }

    private function categoria(array $attributi = []): CategoriaMovimento
    {
        return CategoriaMovimento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'tipo' => CategoriaMovimento::TIPO_ENTRATA,
            ...$attributi,
        ]);
    }

    private function commerciale(string $tipo = CategoriaMovimento::TIPO_ENTRATA, float $aliquota = 22, ?string $naturaIva = null, int $detraibilita = 100, array $altri = []): CategoriaMovimento
    {
        return $this->categoria([
            'tipo' => $tipo,
            'natura' => CategoriaMovimento::NATURA_COMMERCIALE,
            'aliquota_iva' => $naturaIva !== null ? 0 : $aliquota,
            'natura_iva' => $naturaIva,
            'detraibilita_iva' => $detraibilita,
            ...$altri,
        ]);
    }

    private function movimento(CategoriaMovimento $categoria, string|float $importo, string $data = '2026-03-10', array $altri = []): Movimento
    {
        return Movimento::factory()->create([
            'associazione_id' => $categoria->associazione_id,
            'tipo' => $categoria->tipo,
            'categoria_id' => $categoria->id,
            'importo' => $importo,
            'data' => $data,
            ...$altri,
        ]);
    }

    // ---- Scorporo ----------------------------------------------------

    public function test_scorporo_arrotonda_al_centesimo_e_somma_esattamente_il_lordo(): void
    {
        $casi = [
            ['100.00', 22, '81.97', '18.03'],
            ['0.01', 22, '0.01', '0.00'],
            ['10.00', 10, '9.09', '0.91'],
            ['1.00', 4, '0.96', '0.04'],
            ['33.33', 22, '27.32', '6.01'],
            ['0.61', 22, '0.50', '0.11'],
            ['99999999.99', 22, '81967213.11', '18032786.88'],
            ['50.00', 0, '50.00', '0.00'],
            ['21.00', 5, '20.00', '1.00'],
        ];

        foreach ($casi as [$lordo, $aliquota, $imponibile, $iva]) {
            $this->assertSame(
                ['imponibile' => $imponibile, 'iva' => $iva],
                DatiFiscaliMovimento::scorpora($lordo, $aliquota),
                "Scorporo di {$lordo} al {$aliquota}%"
            );
        }

        // Su tutti gli importi da 0,01 a 20,00 la somma torna al centesimo
        foreach ([22, 10, 5, 4] as $aliquota) {
            for ($centesimi = 1; $centesimi <= 2000; $centesimi++) {
                $lordo = number_format($centesimi / 100, 2, '.', '');
                $r = DatiFiscaliMovimento::scorpora($lordo, $aliquota);
                $this->assertSame(
                    $centesimi,
                    (int) round((float) $r['imponibile'] * 100) + (int) round((float) $r['iva'] * 100),
                    "{$lordo} al {$aliquota}%"
                );
            }
        }
    }

    public function test_movimento_commerciale_registra_imponibile_e_iva(): void
    {
        $categoria = $this->commerciale(aliquota: 22, altri: ['nome' => 'Bar']);

        $this->actingAs($this->admin)->post(route('prima-nota.store'), [
            'tipo' => 'entrata',
            'importo' => '100',
            'data' => '2026-03-10',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Incasso bar',
        ])->assertRedirect(route('prima-nota.index'));

        $movimento = Movimento::query()->sole();
        $this->assertSame(CategoriaMovimento::NATURA_COMMERCIALE, $movimento->natura);
        $this->assertSame('100.00', $movimento->importo);
        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertNull($movimento->natura_iva);
        $this->assertSame('81.97', $movimento->imponibile);
        $this->assertSame('18.03', $movimento->iva);
        // Sulle entrate la detraibilità non si applica
        $this->assertNull($movimento->iva_detraibile);

        $this->actingAs($this->admin)->get(route('prima-nota.index'))
            ->assertOk()
            ->assertSee('Commerciale')
            ->assertSee('imp. 81,97', false)
            ->assertSee('IVA 18,03', false);
    }

    public function test_movimento_istituzionale_e_senza_categoria_non_hanno_iva(): void
    {
        $istituzionale = $this->categoria(['nome' => 'Quote']);
        $conCategoria = $this->movimento($istituzionale, 50);
        $senza = Movimento::factory()->entrata()->create([
            'associazione_id' => $this->associazione->id,
            'importo' => 30,
            'data' => '2026-03-10',
        ]);

        foreach ([$conCategoria, $senza] as $movimento) {
            $movimento->refresh();
            $this->assertSame(CategoriaMovimento::NATURA_ISTITUZIONALE, $movimento->natura);
            $this->assertNull($movimento->imponibile);
            $this->assertNull($movimento->iva);
            $this->assertNull($movimento->aliquota_iva);
        }
    }

    public function test_esenzione_n4_ha_iva_zero_e_imponibile_pari_al_lordo(): void
    {
        $categoria = $this->commerciale(naturaIva: 'N4', altri: ['nome' => 'Corsi']);

        $movimento = $this->movimento($categoria, '75.50')->refresh();

        $this->assertSame(CategoriaMovimento::NATURA_COMMERCIALE, $movimento->natura);
        $this->assertSame('0.00', $movimento->aliquota_iva);
        $this->assertSame('N4', $movimento->natura_iva);
        $this->assertSame('75.50', $movimento->imponibile);
        $this->assertSame('0.00', $movimento->iva);
        $this->assertSame('N4', $movimento->etichettaIva());
    }

    public function test_detraibilita_parziale_sulle_uscite(): void
    {
        $acquisti = $this->commerciale(CategoriaMovimento::TIPO_USCITA, 22, detraibilita: 50, altri: ['nome' => 'Attrezzatura']);

        $pari = $this->movimento($acquisti, '122.00')->refresh();
        $this->assertSame('100.00', $pari->imponibile);
        $this->assertSame('22.00', $pari->iva);
        $this->assertSame('11.00', $pari->iva_detraibile);

        // 0,11 di IVA al 50%: mezzo centesimo arrotondato per eccesso
        $dispari = $this->movimento($acquisti, '0.61')->refresh();
        $this->assertSame('0.11', $dispari->iva);
        $this->assertSame('0.06', $dispari->iva_detraibile);

        $indetraibile = $this->commerciale(CategoriaMovimento::TIPO_USCITA, 10, detraibilita: 0, altri: ['nome' => 'Rappresentanza']);
        $this->assertSame('0.00', $this->movimento($indetraibile, '11.00')->refresh()->iva_detraibile);
    }

    public function test_istantanea_non_cambia_quando_cambia_la_categoria(): void
    {
        $categoria = $this->commerciale(aliquota: 22, altri: ['nome' => 'Bar']);
        $movimento = $this->movimento($categoria, '100.00');

        // La categoria passa al 10% e poi a istituzionale: il movimento resta al 22%
        $this->actingAs($this->admin)->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'Bar',
            'tipo' => 'entrata',
            'natura' => 'commerciale',
            'aliquota_iva' => '10',
        ])->assertRedirect(route('categorie-movimento.index'));
        $this->assertSame('10.00', $categoria->refresh()->aliquota_iva);

        $categoria->update(['natura' => CategoriaMovimento::NATURA_ISTITUZIONALE, 'aliquota_iva' => null]);

        $movimento->refresh();
        $this->assertSame(CategoriaMovimento::NATURA_COMMERCIALE, $movimento->natura);
        $this->assertSame('22.00', $movimento->aliquota_iva);
        $this->assertSame('18.03', $movimento->iva);

        // Cambiare solo la descrizione non ricalcola
        $this->actingAs($this->admin)->put(route('prima-nota.update', $movimento), [
            'tipo' => 'entrata',
            'importo' => '100.00',
            'data' => '2026-03-10',
            'categoria_id' => $categoria->id,
            'descrizione' => 'Corretta',
        ])->assertRedirect();
        $movimento->refresh();
        $this->assertSame('Corretta', $movimento->descrizione);
        $this->assertSame('18.03', $movimento->iva);

        // Cambiare l'importo ricalcola con i dati attuali della categoria
        $categoria->update(['natura' => CategoriaMovimento::NATURA_COMMERCIALE, 'aliquota_iva' => 10]);
        $movimento->update(['importo' => '110.00']);
        $this->assertSame('10.00', $movimento->aliquota_iva);
        $this->assertSame('100.00', $movimento->imponibile);
        $this->assertSame('10.00', $movimento->iva);
    }

    public function test_movimenti_automatici_seguono_la_categoria_commerciale(): void
    {
        // Le categorie del tenant esistono già: il seeding non le ricrea
        $this->commerciale(aliquota: 22, altri: ['nome' => PrimaNotaService::CATEGORIA_QUOTE]);

        $socio = $this->creaSocio();
        $quota = $this->creaQuota($socio, ['importo' => 61, 'anno' => 2026, 'data_pagamento' => '2026-04-01']);

        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);

        $this->assertNotNull($movimento);
        $movimento->refresh();
        $this->assertSame(CategoriaMovimento::NATURA_COMMERCIALE, $movimento->natura);
        $this->assertSame('50.00', $movimento->imponibile);
        $this->assertSame('11.00', $movimento->iva);
    }

    public function test_righe_esistenti_restano_istituzionali_senza_iva(): void
    {
        // Riga inserita senza le colonne nuove, come i dati di prima della migration
        $id = (string) Str::uuid();
        DB::table('categorie_movimento')->insert([
            'id' => $id, 'associazione_id' => $this->associazione->id, 'nome' => 'Vecchia', 'tipo' => 'entrata',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('movimenti')->insert([
            'id' => (string) Str::uuid(), 'associazione_id' => $this->associazione->id, 'tipo' => 'entrata',
            'importo' => 10, 'data' => '2026-01-10', 'categoria_id' => $id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $categoria = CategoriaMovimento::query()->findOrFail($id);
        $this->assertSame(CategoriaMovimento::NATURA_ISTITUZIONALE, $categoria->natura);
        $this->assertSame(100, $categoria->detraibilita_iva);
        $this->assertNull($categoria->aliquota_iva);

        $movimento = Movimento::query()->sole();
        $this->assertSame(CategoriaMovimento::NATURA_ISTITUZIONALE, $movimento->natura);
        $this->assertNull($movimento->iva);
    }

    // ---- Categorie ---------------------------------------------------

    public function test_crea_categoria_commerciale_con_validazione(): void
    {
        $this->actingAs($this->admin);

        // Commerciale senza aliquota
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Bar', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '',
        ])->assertSessionHasErrors('aliquota_iva');

        // Aliquota 0 senza codice di esenzione
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Corsi', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '0',
        ])->assertSessionHasErrors('natura_iva');

        // Aliquota non prevista e codice non ammesso
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Corsi', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '0', 'natura_iva' => 'N6.1',
        ])->assertSessionHasErrors('natura_iva');
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Corsi', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '21',
        ])->assertSessionHasErrors('aliquota_iva');

        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Corsi', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '0', 'natura_iva' => 'N4',
        ])->assertSessionHasNoErrors()->assertRedirect(route('categorie-movimento.index'));

        // Con un'aliquota diversa da 0 il codice di esenzione si scarta
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Acquisti bar', 'tipo' => 'uscita', 'natura' => 'commerciale', 'aliquota_iva' => '22', 'natura_iva' => 'N4', 'detraibilita_iva' => '40',
        ])->assertSessionHasNoErrors();

        // Istituzionale: i campi IVA si scartano
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Contributi', 'tipo' => 'entrata', 'natura' => 'istituzionale', 'aliquota_iva' => '22', 'natura_iva' => 'N4',
        ])->assertSessionHasNoErrors();

        $corsi = CategoriaMovimento::query()->where('nome', 'Corsi')->sole();
        $this->assertTrue($corsi->isCommerciale());
        $this->assertSame('0.00', $corsi->aliquota_iva);
        $this->assertSame('N4', $corsi->natura_iva);

        $bar = CategoriaMovimento::query()->where('nome', 'Acquisti bar')->sole();
        $this->assertSame('22.00', $bar->aliquota_iva);
        $this->assertNull($bar->natura_iva);
        $this->assertSame(40, $bar->detraibilita_iva);

        $contributi = CategoriaMovimento::query()->where('nome', 'Contributi')->sole();
        $this->assertFalse($contributi->isCommerciale());
        $this->assertNull($contributi->aliquota_iva);
        $this->assertNull($contributi->natura_iva);

        // Nome duplicato per lo stesso tipo
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Corsi', 'tipo' => 'entrata', 'natura' => 'istituzionale',
        ])->assertSessionHasErrors('nome');

        $this->get(route('categorie-movimento.index'))
            ->assertOk()
            ->assertSee('Corsi')
            ->assertSee('IVA 22%')
            ->assertSee('40%');
    }

    public function test_categorie_automatiche_e_con_movimenti_non_si_eliminano_ne_si_rinominano(): void
    {
        $this->actingAs($this->admin);

        $quote = $this->categoria(['nome' => PrimaNotaService::CATEGORIA_QUOTE]);
        $this->put(route('categorie-movimento.update', $quote), [
            'nome' => 'Quote rinominate', 'tipo' => 'uscita', 'natura' => 'commerciale', 'aliquota_iva' => '22',
        ])->assertSessionHasNoErrors();
        $quote->refresh();
        $this->assertSame(PrimaNotaService::CATEGORIA_QUOTE, $quote->nome);
        $this->assertSame('entrata', $quote->tipo);
        $this->assertTrue($quote->isCommerciale());

        $this->delete(route('categorie-movimento.destroy', $quote))->assertSessionHas('error');
        $this->assertModelExists($quote);

        $usata = $this->categoria(['nome' => 'Usata']);
        $this->movimento($usata, 10);
        $this->delete(route('categorie-movimento.destroy', $usata))->assertSessionHas('error');
        $this->assertModelExists($usata);

        $libera = $this->categoria(['nome' => 'Libera']);
        $this->delete(route('categorie-movimento.destroy', $libera))->assertSessionHas('success');
        $this->assertModelMissing($libera);
    }

    public function test_categorie_richiedono_i_permessi_della_contabilita(): void
    {
        $categoria = $this->categoria(['nome' => 'Bar']);
        $senzaPermessi = $this->creaUtenteSenzaPermessi();

        $this->get(route('categorie-movimento.index'))->assertRedirect();

        $this->actingAs($senzaPermessi)->get(route('categorie-movimento.index'))->assertForbidden();
        $this->actingAs($senzaPermessi)->post(route('categorie-movimento.store'), [
            'nome' => 'X', 'tipo' => 'entrata', 'natura' => 'istituzionale',
        ])->assertForbidden();
        $this->actingAs($senzaPermessi)->put(route('categorie-movimento.update', $categoria), [
            'nome' => 'X', 'tipo' => 'entrata', 'natura' => 'istituzionale',
        ])->assertForbidden();
        $this->actingAs($senzaPermessi)->delete(route('categorie-movimento.destroy', $categoria))->assertForbidden();
    }

    public function test_categorie_di_un_altra_associazione_non_sono_raggiungibili(): void
    {
        $altra = Associazione::factory()->create();
        $estranea = CategoriaMovimento::factory()->entrata()->create([
            'associazione_id' => $altra->id,
            'nome' => 'Bar estraneo',
        ]);

        $this->actingAs($this->admin);

        $this->get(route('categorie-movimento.index'))->assertOk()->assertDontSee('Bar estraneo');
        $this->put(route('categorie-movimento.update', $estranea), [
            'nome' => 'Presa', 'tipo' => 'entrata', 'natura' => 'commerciale', 'aliquota_iva' => '22',
        ])->assertNotFound();
        $this->delete(route('categorie-movimento.destroy', $estranea))->assertNotFound();

        $this->assertSame('Bar estraneo', $estranea->refresh()->nome);
        $this->assertFalse($estranea->isCommerciale());

        // Il nome è unico solo dentro la propria associazione
        $this->post(route('categorie-movimento.store'), [
            'nome' => 'Bar estraneo', 'tipo' => 'entrata', 'natura' => 'istituzionale',
        ])->assertSessionHasNoErrors();
    }

    // ---- Riepilogo ---------------------------------------------------

    private function popolaPeriodo(): void
    {
        $quote = $this->categoria(['nome' => 'Quote']);
        $bar = $this->commerciale(aliquota: 22, altri: ['nome' => 'Bar']);
        $corsi = $this->commerciale(naturaIva: 'N4', altri: ['nome' => 'Corsi']);
        $editoria = $this->commerciale(aliquota: 4, altri: ['nome' => 'Libri']);
        $acquisti = $this->commerciale(CategoriaMovimento::TIPO_USCITA, 22, detraibilita: 50, altri: ['nome' => 'Acquisti bar']);
        $utenze = $this->categoria(['nome' => 'Utenze', 'tipo' => CategoriaMovimento::TIPO_USCITA]);

        $this->movimento($quote, '300.00');
        $this->movimento($bar, '100.00');
        $this->movimento($bar, '22.00', '2026-05-01');
        $this->movimento($corsi, '80.00');
        $this->movimento($editoria, '10.40');
        $this->movimento($acquisti, '61.00');
        $this->movimento($utenze, '45.00');

        // Fuori periodo
        $this->movimento($bar, '1000.00', '2025-12-31');

        // Altra associazione, nello stesso periodo
        $altra = Associazione::factory()->create();
        $barAltrui = CategoriaMovimento::factory()->entrata()->create([
            'associazione_id' => $altra->id,
            'nome' => 'Bar',
            'natura' => CategoriaMovimento::NATURA_COMMERCIALE,
            'aliquota_iva' => 22,
        ]);
        $this->movimento($barAltrui, '500.00');
    }

    public function test_riepilogo_separa_le_nature_e_totalizza_per_aliquota(): void
    {
        $this->popolaPeriodo();

        $response = $this->actingAs($this->admin)
            ->get(route('riepilogo-iva.index', ['dal' => '2026-01-01', 'al' => '2026-12-31']));

        $response->assertOk()
            ->assertSee('Vendite (entrate commerciali)')
            ->assertSee('N4')
            ->assertSee('IVA 22%')
            ->assertSee('liquidazione periodica');

        $totali = $response->viewData('totali');
        $this->assertSame(300.0, $totali['entrate']['istituzionale']);
        $this->assertSame(212.4, $totali['entrate']['commerciale']);
        $this->assertSame(512.4, $totali['entrate']['totale']);
        $this->assertSame(45.0, $totali['uscite']['istituzionale']);
        $this->assertSame(61.0, $totali['uscite']['commerciale']);

        $perAliquota = $response->viewData('perAliquota');
        $vendite22 = $perAliquota->first(fn ($r) => $r['tipo'] === 'entrata' && $r['trattamento'] === 'IVA 22%');
        $this->assertSame(2, $vendite22['numero']);
        $this->assertSame(122.0, $vendite22['lordo']);
        $this->assertSame(100.0, $vendite22['imponibile']);
        $this->assertSame(22.0, $vendite22['iva']);

        $vendite4 = $perAliquota->first(fn ($r) => $r['tipo'] === 'entrata' && $r['trattamento'] === 'IVA 4%');
        $this->assertSame(10.0, $vendite4['imponibile']);
        $this->assertSame(0.4, $vendite4['iva']);

        $esenti = $perAliquota->first(fn ($r) => $r['trattamento'] === 'N4');
        $this->assertSame(80.0, $esenti['imponibile']);
        $this->assertSame(0.0, $esenti['iva']);

        // Ordine: aliquote dalla più alta, poi i codici di esenzione
        $this->assertSame(['IVA 22%', 'IVA 4%', 'N4'], $perAliquota->where('tipo', 'entrata')->pluck('trattamento')->all());

        $acquisti = $perAliquota->first(fn ($r) => $r['tipo'] === 'uscita');
        $this->assertSame(50.0, $acquisti['imponibile']);
        $this->assertSame(11.0, $acquisti['iva']);
        $this->assertSame(5.5, $acquisti['iva_detraibile']);

        $saldo = $response->viewData('saldoIva');
        $this->assertSame(22.4, $saldo['iva_vendite']);
        $this->assertSame(11.0, $saldo['iva_acquisti']);
        $this->assertSame(5.5, $saldo['iva_detraibile']);
        $this->assertSame(5.5, $saldo['iva_indetraibile']);
        $this->assertSame(16.9, $saldo['saldo']);
    }

    public function test_riepilogo_rispetta_il_periodo(): void
    {
        $this->popolaPeriodo();

        $response = $this->actingAs($this->admin)
            ->get(route('riepilogo-iva.index', ['dal' => '2026-04-01', 'al' => '2026-06-30']))
            ->assertOk();

        $this->assertSame(22.0, $response->viewData('totali')['entrate']['commerciale']);
        // 22,00 al 22%: 18,03 + 3,97
        $this->assertSame(3.97, $response->viewData('saldoIva')['iva_vendite']);

        // Date non valide: si torna all'anno in corso senza errori
        $this->actingAs($this->admin)
            ->get(route('riepilogo-iva.index', ['dal' => '2026-02-30', 'al' => 'ieri']))
            ->assertOk();
    }

    public function test_export_csv_del_riepilogo(): void
    {
        $this->popolaPeriodo();
        // Descrizione che inizia come una formula
        $bar = CategoriaMovimento::query()->where('associazione_id', $this->associazione->id)->where('nome', 'Bar')->sole();
        $this->movimento($bar, '12.20', '2026-06-01', ['descrizione' => '=SOMMA(A1)']);

        $response = $this->actingAs($this->admin)
            ->get(route('riepilogo-iva.csv', ['dal' => '2026-01-01', 'al' => '2026-12-31']));

        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $this->assertStringContainsString('attivita-commerciali-iva-2026-01-01-2026-12-31.csv', (string) $response->headers->get('Content-Disposition'));

        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Entrate;300,00;224,60;524,60', $csv);
        $this->assertStringContainsString('Vendite;"IVA 22%";3;134,20;110,00;24,20;', $csv);
        $this->assertStringContainsString('Acquisti;"IVA 22%";1;61,00;50,00;11,00;5,50', $csv);
        $this->assertStringContainsString('Vendite;N4;1;80,00;80,00;0,00;', $csv);
        $this->assertStringContainsString('"IVA detraibile";5,50', $csv);
        $this->assertStringContainsString("'=SOMMA(A1)", $csv);
        // L'altra associazione e il fuori periodo non compaiono
        $this->assertStringNotContainsString('500,00', $csv);
        $this->assertStringNotContainsString('1000,00', $csv);
    }

    public function test_riepilogo_ed_export_richiedono_il_permesso(): void
    {
        $this->get(route('riepilogo-iva.index'))->assertRedirect();

        $senzaPermessi = $this->creaUtenteSenzaPermessi();
        $this->actingAs($senzaPermessi)->get(route('riepilogo-iva.index'))->assertForbidden();
        $this->actingAs($senzaPermessi)->get(route('riepilogo-iva.csv'))->assertForbidden();

        // Il consigliere vede la contabilità in sola lettura
        $lettore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $lettore->givePermissionTo('economia.view');
        $this->actingAs($lettore)->get(route('riepilogo-iva.index'))->assertOk();
        $this->actingAs($lettore)->get(route('categorie-movimento.index'))->assertOk()->assertDontSee('id="btnNuovaCategoria"', false);
    }
}
