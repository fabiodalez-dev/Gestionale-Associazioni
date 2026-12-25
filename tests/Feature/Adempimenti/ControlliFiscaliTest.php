<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\FatturaEmessa;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\Utente;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\EntratePerNatura;
use App\Services\Economia\PrimaNotaService;
use App\Services\Fatture\FattureService;
use App\Settings\AsdSettings;
use App\Settings\EnteSettings;
use App\Support\VociRendiconto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Controlli fiscali: enti del Terzo settore dal 2026, forfettario di ODV e
 * APS, legge 398. Valori appena sotto e appena sopra, natura non scelta.
 */
class ControlliFiscaliTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param list<array{anno: int, mese: int}> $cambi */
    private function ente(string $tipo, string $regime = '', array $cambi = []): void
    {
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['tipo' => $tipo, 'regime_fiscale' => $regime, 'esercizio_cambi' => $cambi]);
    }

    /** @param string|null $natura null: nessuno l'ha scelta */
    private function entrata(?string $natura, float $importo, string $data = '2026-06-15', ?string $voce = null): Movimento
    {
        $categoria = CategoriaMovimento::query()->firstOrCreate(
            ['associazione_id' => $this->associazione->id, 'nome' => 'Prova '.($natura ?? 'da scegliere').$voce, 'tipo' => 'entrata'],
            ['voce_rendiconto' => $voce] + ($natura === null ? [] : ['natura' => $natura, 'natura_scelta' => true]),
        );

        return Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => 'entrata', 'importo' => $importo, 'data' => $data, 'categoria_id' => $categoria->id, 'descrizione' => 'Prova']);
    }

    /** @return array{codice: string, nome: string, stato: string, dato: string, testo: string, norma: string, url: string}|null */
    private function voce(string $codice, int $anno = 2026): ?array
    {
        return collect(app(ControlloSoglie::class)->calcola($this->associazione->fresh(), $anno))->firstWhere('codice', $codice);
    }

    public function test_entrate_commerciali_a_confronto_con_le_altre(): void
    {
        $this->ente('ets');
        $this->entrata('istituzionale', 1000);
        $movimento = $this->entrata('commerciale', 799.99);
        foreach ([[799.99, 'ok'], [800, 'vicina'], [1000, 'vicina'], [1000.01, 'superata']] as [$importo, $stato]) {
            $movimento->update(['importo' => $importo]);
            $this->assertSame($stato, $this->voce('ente_commerciale')['stato'], (string) $importo);
        }
        $this->assertStringContainsString('segnale da portare al consulente', $this->voce('ente_commerciale')['testo']);

        // Un giroconto o un prestito non è un'entrata da confrontare
        $this->entrata('istituzionale', 5000, voce: 'INV.1');
        $this->assertSame('superata', $this->voce('ente_commerciale')['stato']);

        // La natura scritta sul movimento vince su quella della categoria
        $movimento->update(['natura' => 'istituzionale']);
        $this->assertSame('ok', $this->voce('ente_commerciale')['stato']);
    }

    public function test_le_fatture_incassate_contano_senza_iva(): void
    {
        $this->ente('ets');
        $this->entrata('istituzionale', 600);
        $fattura = fn (string $numero, string $esigibilita): FatturaEmessa => FatturaEmessa::query()->create([
            'associazione_id' => $this->associazione->id, 'tipo' => FatturaEmessa::TIPO_FATTURA, 'stato' => FatturaEmessa::STATO_EMESSA, 'anno' => 2026, 'numero' => $numero,
            'data' => '2026-06-01', 'cliente' => ['nome' => 'Bar Centrale'], 'righe' => [], 'aliquota_iva' => 22, 'esigibilita' => $esigibilita,
            'imponibile' => 599.99, 'imposta' => 132, 'totale' => 731.99,
        ]);
        app(FattureService::class)->incassa($fattura('1', 'I'), '2026-06-10', 'Bonifico', null);

        // Incassati 731,99 €, ma le entrate sono 599,99
        $this->assertSame(731.99, (float) Movimento::query()->where('origine_type', (new FatturaEmessa)->getMorphClass())->sole()->importo);
        $entrate = new EntratePerNatura('2026-01-01', '2026-12-31');
        $this->assertSame([599.99, 600.0], [$entrate->commerciali, $entrate->istituzionali]);
        $this->assertSame('vicina', $this->voce('ente_commerciale')['stato']);

        // Scissione dei pagamenti: l'ente pubblico ha pagato solo l'imponibile, che non si riduce ancora
        app(FattureService::class)->incassa($fattura('2', 'S'), '2026-06-11', 'Bonifico', null);
        $this->assertSame(1199.98, (new EntratePerNatura('2026-01-01', '2026-12-31'))->commerciali);
    }

    public function test_con_la_modalita_sportiva_la_pagina_dice_quali_incassi_non_seguono_la_categoria(): void
    {
        $this->ente('altro', 'legge_398');
        $this->associazione->impostazioni(AsdSettings::class)->aggiorna(['attiva' => true]);
        $this->get(route('soglie.index'))->assertOk()->assertDontSee('data-natura-propria', false);

        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->creaSocio()->id, 'categoria' => Quota::CATEGORIA_CORSO, 'tipo' => 'Corso di nuoto', 'importo' => 500, 'natura' => null, 'data_pagamento' => '2026-06-15']);
        $movimento = app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($quota->id);
        $this->assertSame('istituzionale', $movimento?->natura);
        $categoria = $movimento->categoria;

        $this->put(route('soglie.nature'), ['nature' => [$categoria->id => 'commerciale']])->assertSessionHas('success');
        $this->assertSame(0.0, (new EntratePerNatura('2026-01-01', '2026-12-31'))->commerciali);
        $this->get(route('soglie.index'))->assertOk()->assertSee('data-natura-propria', false)->assertSee($categoria->nome.': 500,00 € contano come entrata istituzionale')->assertSee('come sulla sua ricevuta')->assertSee('le quote già create tengono la loro');

        // Un giroconto non conta nei controlli: non si elenca
        $voce = $categoria->voce_rendiconto;
        $categoria->update(['voce_rendiconto' => VociRendiconto::ESCLUSA]);
        $this->get(route('soglie.index'))->assertOk()->assertDontSee('data-natura-propria', false);
        $categoria->update(['voce_rendiconto' => $voce]);

        // Con la natura del movimento uguale a quella scelta l'avviso sparisce
        $movimento->update(['natura' => 'commerciale']);
        $this->get(route('soglie.index'))->assertOk()->assertDontSee('data-natura-propria', false);
    }

    public function test_solo_iscritti_al_runts_e_solo_dal_2026(): void
    {
        $this->entrata('commerciale', 500000);
        foreach (['', 'altro'] as $tipo) {
            $this->ente($tipo, 'forfettario');
            $this->assertNull($this->voce('ente_commerciale'));
            $this->assertNull($this->voce('forfettario'));
        }
        $this->ente('aps', 'forfettario');
        $this->assertNull($this->voce('ente_commerciale', 2025));
        $this->assertNotNull($this->voce('ente_commerciale'));

        // Settembre-agosto: il 2025/26 è cominciato prima del 2026, il 2026/27 no
        $this->ente('aps', 'forfettario', [['anno' => 0, 'mese' => 9]]);
        $this->assertNull($this->voce('ente_commerciale', 2026));
        $this->assertNotNull($this->voce('ente_commerciale', 2027));
    }

    public function test_entrate_senza_natura_scelta_restano_a_parte(): void
    {
        $this->ente('ets');
        $this->entrata('istituzionale', 1000);
        $this->entrata('commerciale', 100);
        $this->entrata(null, 50);
        // Comunque vada si resta sotto
        $this->assertSame('ok', $this->voce('ente_commerciale')['stato']);
        $this->assertStringContainsString('1 movimento per 50 € senza una natura scelta', $this->voce('ente_commerciale')['testo']);

        // Qui la risposta dipende da come si scelgono
        $senza = $this->entrata(null, 2000);
        $this->assertSame('dati_mancanti', $this->voce('ente_commerciale')['stato']);
        $this->assertSame('100 € commerciali, 1.000 € non commerciali', $this->voce('ente_commerciale')['dato']);

        // Senza categoria vale lo stesso
        $senza->update(['categoria_id' => null]);
        $this->assertSame('dati_mancanti', $this->voce('ente_commerciale')['stato']);

        $categoria = CategoriaMovimento::query()->where('nome', 'Prova da scegliere')->sole();
        $senza->update(['categoria_id' => $categoria->id]);
        $this->put(route('soglie.nature'), ['nature' => [$categoria->id => 'istituzionale']])->assertSessionHasNoErrors();
        $this->assertSame('ok', $this->voce('ente_commerciale')['stato']);
        $this->assertStringNotContainsString('senza una natura', $this->voce('ente_commerciale')['testo']);
        $this->put(route('soglie.nature'), ['nature' => [$categoria->id => '']])->assertSessionHasNoErrors();
        $this->assertFalse($categoria->fresh()->naturaAssegnata());
    }

    public function test_forfettario_guarda_l_anno_prima_e_quello_in_corso(): void
    {
        $this->ente('aps');
        $this->assertNull($this->voce('forfettario'));
        $this->ente('aps', 'forfettario');
        $prima = $this->entrata('commerciale', 1, '2025-06-15');
        foreach ([[67999.99, 'ok'], [68000, 'vicina'], [85000, 'vicina'], [85000.01, 'superata']] as [$importo, $stato]) {
            $prima->update(['importo' => $importo]);
            $this->assertSame($stato, $this->voce('forfettario')['stato'], (string) $importo);
        }
        $this->assertStringContainsString('potrebbe non valere per il 2026', $this->voce('forfettario')['testo']);

        // Superato quest'anno: si esce dall'anno prossimo
        $prima->update(['importo' => 10]);
        $this->entrata('commerciale', 85000.01);
        $this->assertSame('superata', $this->voce('forfettario')['stato']);
        $this->assertStringContainsString('dall\'anno prossimo', $this->voce('forfettario')['testo']);
    }

    public function test_forfettario_riporta_a_dodici_mesi_l_esercizio_corto(): void
    {
        // Dal 2027 si comincia a settembre: il 2026/27 è un ponte di otto mesi
        $this->ente('odv', 'forfettario', [['anno' => 2027, 'mese' => 9]]);
        $ponte = $this->entrata('commerciale', 56666.66, '2027-03-01');
        $this->travelTo('2027-10-10 09:00:00');
        $this->assertSame('vicina', $this->voce('forfettario', 2028)['stato']);
        $ponte->update(['importo' => 56666.67]);
        $this->assertSame('superata', $this->voce('forfettario', 2028)['stato']);
        $this->assertStringContainsString('riportati a dodici mesi', $this->voce('forfettario', 2028)['testo']);
    }

    public function test_legge_398_mese_per_mese(): void
    {
        $this->ente('altro', 'legge_398');
        $this->entrata('commerciale', 200000, '2026-02-10');
        $maggio = $this->entrata('commerciale', 119999.99, '2026-05-10');
        $this->assertSame('ok', $this->voce('legge_398')['stato']);
        foreach ([[120000, 'vicina'], [200000, 'vicina'], [200000.01, 'superata']] as [$importo, $stato]) {
            $maggio->update(['importo' => $importo]);
            $this->assertSame($stato, $this->voce('legge_398')['stato'], (string) $importo);
        }
        $testo = $this->voce('legge_398')['testo'];
        $this->assertStringContainsString('superato in maggio 2026: da giugno 2026', $testo);
        $this->assertStringContainsString('febbraio 2026 200.000 €, maggio 2026 400.000,01 €', $testo);

        // L'anno dopo conta quello prima
        $this->travelTo('2027-02-10 09:00:00');
        $this->assertSame('superata', $this->voce('legge_398', 2027)['stato']);
        // In dashboard una volta sola, anche se il limite è dell'anno finito
        $this->assertSame(['legge_398'], array_column(app(ControlloSoglie::class)->daSeguire($this->associazione->fresh()), 'codice'));
    }

    public function test_iscritto_al_runts_con_la_398_ha_un_avviso_al_posto_del_conto(): void
    {
        $this->ente('aps', 'legge_398');
        $this->entrata('commerciale', 500000);
        $this->entrata('istituzionale', 900000);
        $this->assertNull($this->voce('legge_398'));
        $this->assertSame('da_verificare', $this->voce('legge_398_runts')['stato']);
        $this->get(route('soglie.index'))->assertOk()->assertSee('I due regimi non stanno insieme')->assertSee('Da verificare');
        $this->get(route('dashboard'))->assertOk()->assertSee('Regime della legge 398, da verificare');
        // Fino al 2025 la 398 si poteva usare
        $this->assertNotNull($this->voce('legge_398', 2025));
    }

    public function test_avviso_prima_di_chiudere_l_esercizio(): void
    {
        $this->ente('aps');
        $this->entrata('commerciale', 500);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertDontSee('data-controlli-fiscali', false);
        $this->travelTo('2027-02-10 09:00:00');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('data-controlli-fiscali', false)->assertSee('500 € commerciali');
        $this->entrata('istituzionale', 5000);
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertDontSee('data-controlli-fiscali', false);
    }

    public function test_percorso_completo_dalla_prima_nota_alla_chiusura(): void
    {
        $this->post(route('soglie.ente'), ['tipo' => 'aps', 'regime_fiscale' => 'forfettario'])->assertSessionHasNoErrors();
        $this->get(route('prima-nota.index'))->assertOk();
        $eventi = CategoriaMovimento::query()->where(['nome' => 'Eventi', 'tipo' => 'entrata'])->sole();
        $this->post(route('prima-nota.store'), ['tipo' => 'entrata', 'categoria_id' => $eventi->id, 'importo' => 90000, 'data' => '2026-10-01', 'descrizione' => 'Festa', 'metodo' => 'bonifico'])->assertSessionHasNoErrors();

        // Nessuno ha scelto la natura: la pagina lo dice e non conclude nulla
        $this->get(route('soglie.index'))->assertOk()->assertSeeInOrder(['data-soglia="forfettario" data-stato="dati_mancanti"', '1 movimento per 90.000 € senza una natura scelta'], false);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Regime forfettario di ODV e APS');

        $this->put(route('soglie.nature'), ['nature' => [$eventi->id => 'commerciale']])->assertSessionHasNoErrors();
        $this->get(route('soglie.index'))->assertOk()->assertSee('data-soglia="forfettario" data-stato="superata"', false)->assertSee('data-soglia="ente_commerciale" data-stato="superata"', false);
        $this->get(route('dashboard'))->assertOk()->assertSee('Regime forfettario di ODV e APS 2026, superata');

        // A esercizio finito l'avviso è accanto al pulsante, ma chiudere si può
        $this->travelTo('2027-03-01 09:00:00');
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertSee('data-controlli-fiscali', false)->assertSee('Regime forfettario di ODV e APS');
        $this->post(route('esercizi.chiudi'), ['anno' => 2026])->assertSessionHasNoErrors();
        $this->get(route('rendiconto-cassa.index', ['anno' => 2026]))->assertOk()->assertDontSee('data-controlli-fiscali', false);
    }

    public function test_regime_natura_permessi_e_altra_associazione(): void
    {
        $this->post(route('soglie.ente'), ['tipo' => 'ets', 'regime_fiscale' => 'forfettario'])->assertSessionHasErrors('regime_fiscale');
        $this->post(route('soglie.ente'), ['tipo' => 'aps', 'regime_fiscale' => 'inventato'])->assertSessionHasErrors('regime_fiscale');
        $this->post(route('soglie.ente'), ['tipo' => 'aps', 'regime_fiscale' => 'forfettario'])->assertSessionHasNoErrors();
        $this->assertSame('forfettario', $this->associazione->fresh()->impostazioni(EnteSettings::class)->regime_fiscale);

        // La natura si sceglie anche senza la modalità sportiva, solo per le proprie entrate
        $mia = $this->entrata(null, 10)->categoria;
        $altra = Associazione::factory()->create();
        $altrui = CategoriaMovimento::query()->create(['associazione_id' => $altra->id, 'nome' => 'Altrui', 'tipo' => 'entrata']);
        CategoriaMovimento::allTenants()->whereKey($altrui->id)->update(['associazione_id' => $altra->id]);
        $this->get(route('soglie.index'))->assertOk()->assertSee('Prova da scegliere')->assertDontSee('Altrui');
        $this->put(route('soglie.nature'), ['nature' => [$mia->id => 'commerciale', $altrui->id => 'commerciale']])->assertSessionHasNoErrors();
        $this->assertTrue($mia->fresh()->isCommerciale());
        $this->assertFalse(CategoriaMovimento::allTenants()->find($altrui->id)->isCommerciale());
        $this->put(route('soglie.nature'), ['nature' => [$mia->id => 'altro']])->assertSessionHasErrors('nature.'.$mia->id);

        $operatore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($operatore);
        $this->put(route('soglie.nature'), ['nature' => [$mia->id => 'istituzionale']])->assertForbidden();
        $this->post(route('soglie.ente'), ['tipo' => 'aps', 'regime_fiscale' => 'altro'])->assertForbidden();
        // Chi vede l'economia legge, ma non cambia la natura
        $operatore->givePermissionTo(['economia.view', 'economia.update']);
        $this->actingAs($operatore->fresh())->get(route('soglie.index'))->assertOk()->assertDontSee(route('soglie.nature'))->assertSee('Prova da scegliere: commerciale');
        $this->put(route('soglie.nature'), ['nature' => [$mia->id => 'istituzionale']])->assertForbidden();
        $this->assertTrue($mia->fresh()->isCommerciale());
    }
}
