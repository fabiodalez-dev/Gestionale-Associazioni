<?php

namespace Tests\Feature\Economia;

use App\Models\Associazione;
use App\Models\ManifestazioneSorte;
use App\Models\RaccoltaFondi;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Lotterie, tombole e pesche: limiti, termini, registro dei biglietti e documenti. */
class ManifestazioneSorteTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = ['tipo' => 'lotteria', 'nome' => 'Lotteria di primavera', 'estrazione_il' => '2027-05-20T21:00', 'luogo' => 'Piazza Garibaldi', 'comune' => 'Trani'];

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2027-03-10 09:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->entra($this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entra(Associazione $associazione): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $utente->syncRoles(['admin_associazione']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function crea(array $dati = []): ManifestazioneSorte
    {
        return ManifestazioneSorte::query()->create($dati + ['associazione_id' => $this->associazione->id] + self::BASE);
    }

    private function avvisi(ManifestazioneSorte $m): string
    {
        return implode(' ', array_column($m->avvisi(), 'testo'));
    }

    /** @param  array<string, mixed>  $dati */
    private function salva(ManifestazioneSorte $m, array $dati = []): TestResponse
    {
        return $this->put(route('sorte.update', $m), $dati + self::BASE + ['fine' => 1]);
    }

    /** @param  list<array<string, mixed>>  $blocchetti */
    private function registro(ManifestazioneSorte $m, array $blocchetti): TestResponse
    {
        return $this->put(route('sorte.update', $m), ['sezione' => 'registro', 'blocchetti' => $blocchetti, 'fine' => 1]);
    }

    public function test_si_crea_con_la_raccolta_fondi_e_si_compila(): void
    {
        $this->post(route('sorte.store'), self::BASE + ['crea_raccolta' => '1'])->assertSessionHasNoErrors()->assertRedirect();
        $m = ManifestazioneSorte::query()->sole();
        $this->assertSame('2027-05-20', $m->raccolta->al->toDateString());
        $this->assertSame('2027-03-10', $m->raccolta->dal->toDateString());

        $this->salva($m, [
            'raccolta_id' => $m->raccolta_id, 'biglietti' => 1000, 'prezzo' => '2.50',
            'premi' => [['descrizione' => 'Bicicletta', 'valore' => '300'], ['descrizione' => '', 'valore' => '', 'vincente' => ''], ['descrizione' => 'Cesto', 'valore' => '50.50']],
        ])->assertSessionHasNoErrors();
        $this->registro($m, [['dal' => 101, 'al' => 200, 'a_chi' => 'Bar', 'resi' => 10], ['dal' => 1, 'al' => 100, 'a_chi' => 'Anna']])->assertSessionHasNoErrors();
        $m->refresh();
        $this->assertCount(2, $m->premi);
        $this->assertSame(350.5, $m->valorePremi());
        $this->assertSame(2500.0, $m->valoreBiglietti());
        $this->assertSame([1, 101], array_column($m->blocchetti, 'dal'));
        $this->assertSame(190, $m->venduti());
        $this->get(route('sorte.show', $m))->assertOk()->assertSee('Venduti 190, da incassare 475,00 €')->assertSee('Bicicletta');
        $this->get(route('sorte.index'))->assertOk()->assertSee('Lotteria di primavera')->assertSee('Entro il 20/04/2027');

        // Spostata l'estrazione, la raccolta la segue; se la sua data è stata cambiata a mano no
        $this->salva($m, ['raccolta_id' => $m->raccolta_id, 'estrazione_il' => '2028-01-06T18:00'])->assertSessionHasNoErrors();
        $this->assertSame(['2028-01-06', 190], [$m->raccolta->fresh()->al->toDateString(), $m->fresh()->venduti()]);
        $m->raccolta->fresh()->update(['al' => '2028-01-31']);
        $this->salva($m, ['raccolta_id' => $m->raccolta_id, 'estrazione_il' => '2028-02-06T18:00'])->assertSessionHasNoErrors();
        $this->assertSame('2028-01-31', $m->raccolta->fresh()->al->toDateString());

        $this->delete(route('sorte.destroy', $m))->assertRedirect(route('sorte.index'));
        $this->assertSame(1, RaccoltaFondi::query()->count());
    }

    public function test_i_limiti_valgono_sui_biglietti_per_la_lotteria_e_sui_premi_per_la_tombola(): void
    {
        $this->assertStringContainsString('I biglietti valgono 51.646,00 €', $this->avvisi($this->crea(['biglietti' => 51646, 'prezzo' => 1])));
        $this->assertStringNotContainsString('il limite', $this->avvisi($this->crea(['biglietti' => 51645, 'prezzo' => 1])));
        $tombola = $this->crea(['tipo' => 'tombola', 'biglietti' => 900000, 'prezzo' => 1, 'premi' => [['descrizione' => 'Premio', 'valore' => 12911.42]]]);
        $this->assertStringNotContainsString('il limite', $this->avvisi($tombola));
        $tombola->premi = [['descrizione' => 'Premio', 'valore' => 12911.43]];
        $this->assertStringContainsString('I premi valgono 12.911,43 €: il limite è 12.911,42 €', $this->avvisi($tombola));
        $this->assertStringNotContainsString('valore di tutti i premi', $this->avvisi($tombola));
        $tombola->premi = [['descrizione' => 'Premio']];
        $this->assertStringContainsString('valore di tutti i premi', $this->avvisi($tombola));

        // Per la pesca conta il ricavato, non quanti biglietti si stampano
        $pesca = $this->crea(['tipo' => 'pesca', 'biglietti' => 60000, 'prezzo' => 1, 'monopoli_il' => '2027-03-01']);
        $this->assertStringContainsString('Se vendi tutti i biglietti incassi 60.000,00 €', $this->avvisi($pesca));
        $this->assertFalse(collect($pesca->avvisi())->contains('grave', true));
        $pesca->invenduti = 30000;
        $this->assertStringNotContainsString('51.645,69', $this->avvisi($pesca));
        $pesca->invenduti = 0;
        $this->assertStringContainsString('Il ricavato è 60.000,00 €: il limite è 51.645,69 €', $this->avvisi($pesca));
    }

    public function test_i_monopoli_vengono_prima_di_prefetto_e_sindaco(): void
    {
        $m = $this->crea();
        $this->assertStringContainsString("all'ufficio dei Monopoli entro il 21/03/2027", $this->avvisi($m));
        $voci = array_column(ManifestazioneSorte::scadenze(Carbon::parse('2027-03-01'), Carbon::parse('2027-05-31')), 'data', 'titolo');
        $this->assertSame(['2027-03-21', '2027-04-20'], [$voci['Comunicazione ai Monopoli']->toDateString(), $voci['Comunicazione a Prefetto e Sindaco']->toDateString()]);

        $m->comunicata_il = Carbon::parse('2027-03-08');
        $this->assertTrue(collect($m->avvisi())->contains('grave', true));
        $m->monopoli_il = Carbon::parse('2027-03-09');
        $this->assertStringContainsString('partita prima di quella ai Monopoli', $this->avvisi($m));
        $m->monopoli_il = Carbon::parse('2027-03-08');
        $this->assertStringNotContainsString('Monopoli', $this->avvisi($m));
        // Trenta giorni non bastano prima dell'estrazione
        $m->estrazione_il = Carbon::parse('2027-04-07 21:00');
        $this->assertStringContainsString('possono rispondere fino al 07/04/2027', $this->avvisi($m));
        $m->estrazione_il = Carbon::parse('2027-04-08 21:00');
        $this->assertStringNotContainsString('possono rispondere', $this->avvisi($m));
    }

    public function test_la_comunicazione_va_mandata_trenta_giorni_prima(): void
    {
        $this->assertStringContainsString('Prefetto e Sindaco entro il 20/04/2027', $this->avvisi($this->crea()));
        // Trenta giorni esatti bastano ancora, venti no
        $this->assertFalse(collect($this->crea(['estrazione_il' => '2027-04-09 21:00'])->avvisi())->contains('grave', true));
        $tardi = $this->crea(['estrazione_il' => '2027-03-30 21:00']);
        $this->assertStringContainsString('Mancano meno di 30 giorni', $this->avvisi($tardi));
        $tardi->comunicata_il = Carbon::parse('2027-03-05');
        $this->assertStringContainsString('partita dopo il termine del 28/02/2027', $this->avvisi($tardi));
        $tardi->comunicata_il = Carbon::parse('2027-02-28');
        $this->assertStringNotContainsString('termine', $this->avvisi($tardi));
    }

    public function test_la_tombola_chiede_la_cauzione_e_la_prova_della_consegna(): void
    {
        $m = $this->crea(['tipo' => 'tombola', 'monopoli_il' => '2027-02-01', 'comunicata_il' => '2027-03-04', 'premi' => [['descrizione' => 'TV', 'valore' => 400]]]);
        $this->assertStringContainsString('pari al valore dei premi (400,00 €), valida almeno fino al 20/08/2027', $this->avvisi($m));
        $m->cauzione_scade_il = Carbon::parse('2027-08-19');
        $this->assertStringContainsString('scade troppo presto', $this->avvisi($m));
        $m->cauzione_scade_il = Carbon::parse('2027-08-20');
        $this->assertStringNotContainsString('cauzione', $this->avvisi($m));

        $voci = ManifestazioneSorte::scadenze(Carbon::parse('2027-06-01'), Carbon::parse('2027-06-30'));
        $this->assertSame(['Prova della consegna dei premi al Comune'], array_column($voci, 'titolo'));
        $this->assertSame('2027-06-19', $voci[0]['data']->toDateString());
        $m->update(['premi_consegnati_il' => '2027-06-01']);
        $this->assertSame([], ManifestazioneSorte::scadenze(Carbon::parse('2027-06-01'), Carbon::parse('2027-06-30')));
        // La lotteria non ha questo termine, ma ha quello della comunicazione
        $this->crea();
        $this->get(route('scadenzario.index'))->assertOk()->assertSee('Comunicazione a Prefetto e Sindaco');
    }

    public function test_un_biglietto_sta_in_un_solo_blocchetto(): void
    {
        $m = $this->crea(['biglietti' => 500]);
        foreach ([
            [['dal' => 1, 'al' => 100], ['dal' => 100, 'al' => 150]],
            [['dal' => 401, 'al' => 501]],
            [['dal' => 1, 'al' => 10, 'resi' => 11]],
            [['serie' => 'A', 'dal' => 1, 'al' => 300], ['serie' => 'B', 'dal' => 1, 'al' => 300]],
            [['serie' => 'a', 'dal' => 1, 'al' => 10], ['serie' => 'A', 'dal' => 10, 'al' => 20]],
        ] as $blocchetti) {
            $this->registro($m, $blocchetti)->assertSessionHasErrors('blocchetti');
        }
        $this->registro($m, [['dal' => 10, 'al' => 5]])->assertSessionHasErrors('blocchetti.0.al');
        $this->assertNull($m->refresh()->blocchetti);

        // Due serie con gli stessi numeri
        $this->registro($m, [['serie' => 'B', 'dal' => 1, 'al' => 250], ['serie' => 'A', 'dal' => 1, 'al' => 250]])->assertSessionHasNoErrors();
        $this->assertSame(['A', 'B'], array_column($m->refresh()->blocchetti, 'serie'));
        $this->salva($m, ['biglietti' => 400])->assertSessionHasErrors('blocchetti');
        // Un modulo tagliato da PHP non cancella nulla
        $this->put(route('sorte.update', $m), ['sezione' => 'registro', 'blocchetti' => [['dal' => 1, 'al' => 5]]])->assertSessionHasErrors('fine');
        $this->assertCount(2, $m->refresh()->blocchetti);
    }

    public function test_ogni_tipo_ha_i_suoi_documenti(): void
    {
        $pieno = ['biglietti' => 100, 'prezzo' => 1, 'invenduti' => 5, 'premi' => [['descrizione' => 'TV', 'valore' => 400, 'vincente' => '17']]];
        foreach (['lotteria', 'tombola', 'pesca'] as $tipo) {
            foreach ([$this->crea(['tipo' => $tipo]), $this->crea(['tipo' => $tipo] + $pieno)] as $m) {
                foreach (ManifestazioneSorte::DOCUMENTI as $documento => [, $tipi]) {
                    $risposta = $this->get(route('sorte.pdf', [$m, $documento]));
                    if (in_array($tipo, $tipi, true)) {
                        $this->assertStringStartsWith('%PDF', (string) $risposta->assertOk()->getContent());
                    } else {
                        $risposta->assertNotFound();
                    }
                }
            }
        }
        $this->get(route('sorte.pdf', [$m, 'altro']))->assertNotFound();
        $testo = view('economia.sorte.pdf.monopoli', ['m' => $this->crea(['tipo' => 'tombola', 'premi' => [['descrizione' => 'TV']]]), 'associazione' => $this->associazione, 'logoImg' => ''])->render();
        $this->assertStringContainsString('Ufficio dei Monopoli competente per Trani', $testo);
        $this->assertStringNotContainsString('0,00 €', $testo);
        $this->assertStringNotContainsString('Al Prefetto', $testo);
        $testo = view('economia.sorte.pdf.verbale', ['m' => $this->crea($pieno), 'associazione' => $this->associazione, 'logoImg' => ''])->render();
        $this->assertStringContainsString('17', $testo);
        $this->assertStringContainsString('incaricato del Sindaco', $testo);
    }

    public function test_un_altra_associazione_non_vede_nulla_e_non_si_collega_la_sua_raccolta(): void
    {
        $m = $this->crea();
        $altra = Associazione::factory()->create();
        $raccolta = RaccoltaFondi::withoutGlobalScopes()->create(['associazione_id' => $altra->id, 'nome' => 'Altrui', 'dal' => '2027-01-01', 'al' => '2027-01-02']);
        $this->salva($m, ['raccolta_id' => $raccolta->id])->assertSessionHasErrors('raccolta_id');

        $this->entra($altra);
        $this->get(route('sorte.show', $m))->assertNotFound();
        $this->get(route('sorte.pdf', [$m, 'verbale']))->assertNotFound();
        $this->get(route('sorte.index'))->assertOk()->assertDontSee('Lotteria di primavera');
    }
}
