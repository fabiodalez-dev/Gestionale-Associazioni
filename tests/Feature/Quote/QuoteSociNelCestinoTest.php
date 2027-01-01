<?php

namespace Tests\Feature\Quote;

use App\Exports\AnagraficaPro\QuoteAnnoSheet;
use App\Models\ApiKey;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Banca\AbbinamentoBanca;
use App\Services\Dashboard\PanoramicaDashboard;
use App\Services\Dashboard\RiepilogoSettimanale;
use App\Services\Economia\PrevisioneCassa;
use App\Services\Economia\Scadenzario;
use App\Services\EventiVita\CalendarioPersonaleService;
use App\Services\Operativita\AvvisiTopbar;
use App\Services\Struttura\QuadroAssociazioni;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/**
 * Con il socio nel cestino la quota ancora da pagare non conta più da nessuna
 * parte, chi vede tutte le sedi e chi ne vede una leggono gli stessi numeri (#477).
 */
class QuoteSociNelCestinoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private Sede $sede;

    private Socio $cestinato;

    private Quota $aperta;

    private Quota $pagata;

    private Quota $annullata;

    private Utente $diSede;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 10:00:00');
        $this->configuraTenant();
        $this->sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $presente = $this->creaSocio(['cognome' => 'Presentini', 'sede_id' => $this->sede->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->cestinato = $this->creaSocio(['cognome' => 'Cestinelli', 'sede_id' => $this->sede->id, 'stato' => Socio::STATO_ATTIVO]);
        $this->quota($presente, 30);
        $this->aperta = $this->quota($this->cestinato, 50);
        $this->pagata = $this->quota($this->cestinato, 70, ['data_pagamento' => '2027-03-05', 'stato' => Quota::STATO_PAGATA]);
        $this->annullata = $this->quota($this->cestinato, 90, ['annullata_at' => now()]);
        $this->cestinato->delete();

        $this->diSede = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $this->diSede->syncRoles(['responsabile_sede']);
        $this->diSede->givePermissionTo('quote.view', 'soci.view');
        $this->diSede->assegnaSedi([$this->sede->id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function quota(Socio $socio, float $importo, array $dati = []): Quota
    {
        return $this->creaQuota($socio, $dati + ['importo' => $importo, 'anno' => 2027, 'data_scadenza' => '2027-02-28', 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);
    }

    private function entra(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        auth()->shouldUse('web');
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
        session(['associazione_id' => $utente->associazione_id]);
    }

    /** @return array<string, array{string}> */
    public static function chiGuarda(): array
    {
        return ['tutta l\'associazione' => ['admin'], 'una sede' => ['diSede']];
    }

    #[DataProvider('chiGuarda')]
    public function test_elenco_e_totali_senza_le_quote_aperte_del_cestino(string $chi): void
    {
        $this->entra($this->{$chi});

        $vista = $this->get(route('quote.index', ['year' => 2027]))->assertOk()
            ->assertSee('Presentini')->assertSee('Cestinelli');
        $this->assertEqualsCanonicalizing([30.0, 70.0], $vista->viewData('quote')->getCollection()->map(fn (Quota $q) => (float) $q->importo)->all());
        $kpi = $vista->viewData('kpi');
        $this->assertSame([70.0, 30.0, 1, 30.0, 1, 1], [$kpi['incassato'], $kpi['da_incassare'], $kpi['aperte'], $kpi['scadute'], $kpi['numero_scadute'], $kpi['pagate']]);
        $conteggi = $vista->viewData('conteggiStato');
        $this->assertSame([2, 1, 1, 1], [$conteggi['Tutti'], $conteggi[Quota::STATO_SCADUTA], $conteggi[Quota::STATO_PAGATA], $conteggi[Quota::STATO_ANNULLATA]]);

        // L'annullata resta nel suo filtro: da lì si può ancora ripristinare
        $this->get(route('quote.index', ['year' => 2027, 'status' => Quota::STATO_ANNULLATA]))->assertOk()->assertSee('Cestinelli');
        $this->get(route('quote.index', ['year' => 2027, 'status' => Quota::STATO_SCADUTA]))->assertOk()->assertDontSee('Cestinelli');

        $csv = $this->get(route('quote.export', ['year' => 2027]))->assertOk()->streamedContent();
        $this->assertSame([1, 1], [substr_count($csv, 'Presentini'), substr_count($csv, 'Cestinelli')]);
    }

    #[DataProvider('chiGuarda')]
    public function test_avvisi_dashboard_scadenzario_e_pagina_dei_soci_danno_lo_stesso_numero(string $chi): void
    {
        $utente = $this->{$chi};
        $this->entra($utente);

        $this->assertSame(1, app(AvvisiTopbar::class)->per($utente, true)->firstWhere('testo', 'quota scaduta non pagata')['n'] ?? null);
        $incassi = app(PanoramicaDashboard::class)->calcola($utente)['incassi'];
        $this->assertSame([70.0, 30.0], [$incassi['incassato_anno'], $incassi['da_incassare']]);
        $arretrati = app(Scadenzario::class)->arretrati($utente, Carbon::parse('2027-03-10'), 'quota');
        $this->assertSame([1, 30.0], [$arretrati['numero'], $arretrati['importo']]);
        $this->assertCount(1, app(Scadenzario::class)->voci($utente, Carbon::parse('2027-02-01'), Carbon::parse('2027-03-01'), 'quota'));
        $this->get(route('soci.index'))->assertOk()->assertViewIs('soci.index')->assertSeeInOrder(['Quote non pagate', '30']);
    }

    public function test_riepilogo_calendario_previsione_quadro_ed_esportazione(): void
    {
        $this->entra($this->admin);

        $righe = collect(app(RiepilogoSettimanale::class)->calcola($this->admin, $this->associazione))->pluck('testo', 'titolo');
        $this->assertStringStartsWith('1, per ', $righe['Quote scadute e non pagate']);
        $voci = app(CalendarioPersonaleService::class)->vociStaff($this->admin, $this->associazione)->filter(fn ($v) => str_contains($v->titolo, 'da incassare'));
        $this->assertSame(['1 quota da incassare in scadenza'], $voci->pluck('titolo')->values()->all());
        $quadro = app(QuadroAssociazioni::class)->righe()->firstWhere(fn (array $r) => $r['associazione']->id === $this->associazione->id);
        $this->assertSame([1, 1], [$quadro['numeri']['pagate'], $quadro['numeri']['non_pagate']]);
        $this->assertEqualsCanonicalizing([30.0, 70.0], (new QuoteAnnoSheet($this->associazione, 2027))->query()->get()->map(fn (Quota $q) => (float) $q->importo)->all());

        // Nella percentuale di chi ha pagato l'anno prima non pesa chi non pagherà più: 70 su 70, non su 120
        $this->travelTo('2028-03-10 10:00:00');
        Quota::query()->where('importo', 30)->delete();
        $presente = Socio::query()->where('cognome', 'Presentini')->firstOrFail();
        $this->quota($presente, 40, ['anno' => 2028, 'data_scadenza' => '2028-04-30']);
        $mesi = app(PrevisioneCassa::class)->calcola(3)['mesi'];
        $this->assertSame(4000, array_sum(array_column($mesi, 'entrate')));
    }

    public function test_chi_incassa_trova_ancora_la_quota_e_dal_cestino_torna_tutto(): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $chiave = str_repeat('ab12', 16), 'nome' => 'Quote', 'permessi' => ['quote:read'], 'attiva' => true]);
        $con = ['Authorization' => 'Bearer '.$chiave];

        $elenco = $this->getJson('/api/v1/quote?anno=2027', $con)->assertOk()->assertJsonPath('total', 2);
        // Anche la pagata di chi è nel cestino ha il suo nome
        $this->assertEqualsCanonicalizing(['Presentini', 'Cestinelli'], array_column($elenco->json('quote'), 'cognome'));
        $this->getJson('/api/v1/quote?stato=Scaduta', $con)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('quote.0.cognome', 'Presentini');
        // Un bonifico già partito si abbina: con il codice, o con l'id di un webhook
        foreach (['codice_pagamento='.$this->aperta->codice_pagamento, 'filter[codice_pagamento]='.$this->aperta->codice_pagamento] as $filtro) {
            $this->getJson('/api/v1/quote?'.$filtro, $con)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('quote.0.id', $this->aperta->id);
        }
        $this->getJson('/api/v1/quote/dettaglio/'.$this->aperta->id, $con)->assertOk()->assertJsonPath('quota.cognome', 'Cestinelli');

        // In banca: con il codice si propone e si legge di chi è, con il solo nome no
        $importo = number_format((float) $this->aperta->importo, 2, ',', '');
        $giorno = OraItaliana::oggi()->format('d/m/Y');
        $this->entra($this->admin);
        $this->post(route('banca.importa'), ['file' => UploadedFile::fake()->createWithContent('e.csv', "Data contabile;Descrizione;Dare;Avere\n{$giorno};Bonifico {$this->aperta->codice_pagamento};;{$importo}\n{$giorno};Bonifico {$this->cestinato->nome_completo};;{$importo}")])->assertSessionHasNoErrors();
        $proposte = app(AbbinamentoBanca::class)->proposte(RigaBanca::query()->get());
        $etichette = RigaBanca::query()->get()->mapWithKeys(fn (RigaBanca $r): array => [str_contains($r->descrizione, $this->aperta->codice_pagamento) ? 'codice' : 'nome' => array_column($proposte[$r->id] ?? [], 'etichetta')]);
        $this->assertSame(['Quota 2027 di '.$this->cestinato->nome_completo], $etichette['codice']);
        $this->assertSame([], $etichette['nome']);

        $this->cestinato->restore();
        $this->getJson('/api/v1/quote?anno=2027', $con)->assertOk()->assertJsonPath('total', 3);
    }

    public function test_una_sede_non_vede_le_quote_del_cestino_di_un_altra(): void
    {
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);
        $altrove = $this->creaSocio(['cognome' => 'Altrovi', 'sede_id' => $vicenza->id]);
        $this->quota($altrove, 11, ['data_pagamento' => '2027-03-01', 'stato' => Quota::STATO_PAGATA]);
        $altrove->delete();

        $this->entra($this->diSede);
        $this->assertSame([70.0], Quota::query()->whereNotNull('data_pagamento')->get()->map(fn (Quota $q) => (float) $q->importo)->all());
        $this->entra($this->admin);
        $this->assertSame(81.0, (float) Quota::query()->whereNotNull('data_pagamento')->sum('importo'));
    }
}
