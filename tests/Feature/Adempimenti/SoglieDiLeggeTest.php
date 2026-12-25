<?php

namespace Tests\Feature\Adempimenti;

use App\Models\Associazione;
use App\Models\CategoriaMovimento;
use App\Models\Movimento;
use App\Models\RendicontoCassa;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VolontarioRegistro;
use App\Services\Adempimenti\ControlloSoglie;
use App\Services\Economia\RendicontoPerCassa;
use App\Settings\EnteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Soglie di legge: valori appena sotto e appena sopra, per tipo di ente.
 */
class SoglieDiLeggeTest extends TestCase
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

    private function ente(string $tipo, bool $personalita = false): void
    {
        $this->associazione->impostazioni(EnteSettings::class)->aggiorna(['tipo' => $tipo, 'personalita_giuridica' => $personalita]);
    }

    private function movimento(string $tipo, string $voce, float $importo, int $anno = 2026, ?string $metodo = null): Movimento
    {
        $categoria = CategoriaMovimento::query()->firstOrCreate(
            ['associazione_id' => $this->associazione->id, 'nome' => "{$tipo} {$voce}", 'tipo' => $tipo],
            ['voce_rendiconto' => $voce],
        );

        return Movimento::query()->create(['associazione_id' => $this->associazione->id, 'tipo' => $tipo, 'importo' => $importo, 'data' => "{$anno}-06-15", 'categoria_id' => $categoria->id, 'descrizione' => 'Prova', 'metodo' => $metodo]);
    }

    /** @return array<string, string> codice => stato */
    private function stati(int $anno = 2026): array
    {
        return array_column(app(ControlloSoglie::class)->calcola($this->associazione->fresh(), $anno), 'stato', 'codice');
    }

    public function test_senza_tipo_di_ente_segue_solo_i_contanti(): void
    {
        $this->assertSame(['contanti' => 'ok'], $this->stati());
        $this->ente('altro');
        $this->assertSame(['contanti' => 'ok'], $this->stati());
        $this->ente('ets');
        $this->assertSame(['rendiconto', 'compensi', 'bilancio_sociale', 'organo_controllo', 'revisione', 'diverse', 'ente_commerciale', 'contanti'], array_keys($this->stati()));
    }

    public function test_soglie_sulle_entrate_appena_sotto_e_appena_sopra(): void
    {
        $this->ente('ets');
        $movimento = $this->movimento('entrata', 'A.4', 79999.99);
        $casi = [
            [79999.99, 'compensi', 'ok'], [80000, 'compensi', 'vicina'], [100000, 'compensi', 'vicina'], [100000.01, 'compensi', 'superata'],
            [239999, 'rendiconto', 'ok'], [300000, 'rendiconto', 'vicina'], [300000.01, 'rendiconto', 'vicina'],
            [1000000, 'bilancio_sociale', 'vicina'], [1000000.01, 'bilancio_sociale', 'superata'],
        ];
        foreach ($casi as [$importo, $codice, $stato]) {
            $movimento->update(['importo' => $importo]);
            $this->assertSame($stato, $this->stati()[$codice], "{$codice} con {$importo}");
        }

        // Con la personalità giuridica il rendiconto per cassa si ferma a 60.000 euro
        $this->ente('ets', true);
        $movimento->update(['importo' => 60000]);
        $this->assertSame('vicina', $this->stati()['rendiconto']);
        $this->assertNull((new RendicontoPerCassa(2027))->limiteSuperato('E', true));
        $movimento->update(['importo' => 60000.01]);
        // Contano per il rendiconto dell'anno dopo, come nella pagina del rendiconto
        $this->assertSame('vicina', $this->stati()['rendiconto']);
        $this->assertSame('superata', $this->stati(2027)['rendiconto']);
        $this->assertSame('D', (new RendicontoPerCassa(2027))->limiteSuperato('D', true));
        $this->assertNull((new RendicontoPerCassa(2027))->limiteSuperato('D'));
    }

    public function test_organo_di_controllo_due_limiti_su_tre_per_due_anni(): void
    {
        $this->ente('ets');
        $this->assertSame('dati_mancanti', $this->stati()['organo_controllo']);

        $dati = fn (float $attivo, float $dipendenti) => ['totale_attivo' => $attivo, 'dipendenti_medi' => $dipendenti];
        $salva = fn (array $attuale, array $precedente) => $this->put(route('soglie.dati'), ['anno' => 2026, 'esercizi' => compact('attuale', 'precedente')])->assertSessionHasNoErrors();
        $salva($dati(119999, 5.5), $dati(150000.01, 7.5));
        $this->assertSame('ok', $this->stati()['organo_controllo']);
        // Due valori quasi al limite: avvisa prima che sia superato
        $salva($dati(120000, 5.6), $dati(100, 1));
        $this->assertSame('vicina', $this->stati()['organo_controllo']);
        $salva($dati(150000.01, 7.5), $dati(150000, 7.5));
        $this->assertSame('vicina', $this->stati()['organo_controllo']);
        $salva($dati(150000.01, 7.5), $dati(150000.01, 7.5));
        $this->assertSame('superata', $this->stati()['organo_controllo']);
        $this->assertSame('ok', $this->stati()['revisione']);

        // I saldi del rendiconto restano come sono
        $this->assertNull(RendicontoCassa::query()->where('anno', 2026)->sole()->saldo_cassa);
    }

    public function test_attivita_diverse_basta_una_delle_due_percentuali(): void
    {
        $this->ente('ets');
        $this->movimento('entrata', 'A.4', 6000);
        $diverse = $this->movimento('entrata', 'B.3', 4000);
        $uscite = $this->movimento('uscita', 'A.2', 6000);
        $this->assertSame('superata', $this->stati()['diverse']);   // 40% e 66,7%
        $uscite->update(['importo' => 6100]);
        $this->assertSame('vicina', $this->stati()['diverse']);     // 40% e 65,6%
        $diverse->update(['importo' => 1000]);
        $this->assertSame('ok', $this->stati()['diverse']);
    }

    public function test_lavoratori_volontari_e_soci_minimi(): void
    {
        $this->ente('odv');
        $this->assertSame('dati_mancanti', $this->stati()['lavoratori_odv']);
        $this->assertSame('superata', $this->stati()['soci_odv']);

        $soci = Socio::factory()->count(7)->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->assertSame('vicina', $this->stati()['soci_odv']);
        foreach ($soci->take(2) as $i => $socio) {
            VolontarioRegistro::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'numero' => $i + 1, 'sezione' => 'stabile', 'nome' => 'A', 'cognome' => 'B', 'residenza' => 'C', 'iniziato_il' => '2026-01-01']);
        }
        RendicontoCassa::query()->create(['associazione_id' => $this->associazione->id, 'anno' => 2026, 'dipendenti_medi' => 1.2]);
        $this->assertSame('superata', $this->stati()['lavoratori_odv']);
        // Esattamente all'80%: 2,4 lavoratori con un limite di 3
        foreach ($soci->slice(2, 4)->values() as $i => $socio) {
            VolontarioRegistro::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'numero' => $i + 3, 'sezione' => 'stabile', 'nome' => 'A', 'cognome' => 'B', 'residenza' => 'C', 'iniziato_il' => '2026-01-01']);
        }
        RendicontoCassa::query()->sole()->update(['dipendenti_medi' => 2.4]);
        $this->assertSame('vicina', $this->stati()['lavoratori_odv']);
        VolontarioRegistro::query()->where('numero', '>', 2)->delete();
        RendicontoCassa::query()->sole()->update(['dipendenti_medi' => 1.2]);

        // Nelle APS vale anche il 20% dei soci: 7 soci, 1,4 lavoratori
        $this->ente('aps');
        $this->assertSame('vicina', $this->stati()['lavoratori_aps']);
    }

    public function test_contanti_avviso_in_prima_nota_e_in_dashboard(): void
    {
        $categoria = $this->movimento('uscita', 'A.2', 10)->categoria_id;
        $invia = fn (float $importo, string $metodo) => $this->post(route('prima-nota.store'), ['tipo' => 'uscita', 'categoria_id' => $categoria, 'importo' => $importo, 'data' => '2026-11-01', 'descrizione' => 'Service', 'metodo' => $metodo])->assertSessionHasNoErrors();
        $invia(4999.99, 'contanti')->assertSessionMissing('warning');
        $invia(5000, 'bonifico')->assertSessionMissing('warning');
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-soglie', false);
        $invia(5000, 'Contanti')->assertSessionHas('warning');
        $this->assertSame('superata', $this->stati()['contanti']);
        $this->get(route('dashboard'))->assertOk()->assertSee('data-soglie', false);
    }

    public function test_pagina_permessi_e_isolamento(): void
    {
        $this->post(route('soglie.ente'), ['tipo' => 'aps', 'personalita_giuridica' => '1'])->assertSessionHasNoErrors();
        $this->movimento('entrata', 'A.4', 70000);
        $this->get(route('soglie.index'))->assertOk()->assertSee('70.000 €')->assertSee('data-soglia="soci_aps"', false);

        $altra = Associazione::factory()->create();
        $this->assertSame('', $altra->impostazioni(EnteSettings::class)->tipo);

        $semplice = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($semplice)->get(route('soglie.index'))->assertForbidden();
        $this->post(route('soglie.ente'), ['tipo' => 'odv'])->assertForbidden();
        $this->put(route('soglie.dati'), ['anno' => 2026, 'esercizi' => ['attuale' => []]])->assertForbidden();
    }

    public function test_a_gennaio_la_dashboard_ricorda_gli_obblighi_dell_anno_finito(): void
    {
        $this->ente('ets');
        $this->movimento('entrata', 'A.4', 120000);
        $this->travelTo('2027-01-02 09:00:00');

        $voci = app(ControlloSoglie::class)->daSeguire($this->associazione->fresh());
        $this->assertSame([['compensi', 'superata', '2026']], array_map(fn (array $v) => [$v['codice'], $v['stato'], $v['esercizio']], $voci));
        $this->get(route('dashboard'))->assertOk()->assertSee('Compensi da pubblicare 2026, superata');
    }
}
