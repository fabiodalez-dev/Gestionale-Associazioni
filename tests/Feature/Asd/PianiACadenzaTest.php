<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Chiusura;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CorsiService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — piani a cadenza (una quota al mese o a trimestre del corso),
 * mesi già passati saltati per chi si iscrive tardi, rate allineate
 * all'inizio dell'iscrizione e scadenze spostate dai giorni di chiusura.
 */
class PianiACadenzaTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-06-10 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(string $cognome = 'Rondinelli'): Socio
    {
        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Giada',
            'cognome' => $cognome,
            'stato' => Socio::STATO_ATTIVO,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function corso(array $attributi = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Nuoto',
            'stato' => Corso::STATO_ATTIVO,
            'data_inizio' => '2026-09-15',
            'data_fine' => '2026-12-20',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mensile',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'fatturazione' => PianoAbbonamento::FATTURAZIONE_MENSILE,
            'prezzo' => 40,
        ]);
    }

    /** @return Collection<int, Quota> */
    private function quoteDi(Socio $socio): Collection
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->orderBy('data_scadenza')->get();
    }

    /** @return list<string> */
    private function scadenze(Socio $socio): array
    {
        return $this->quoteDi($socio)->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all();
    }

    public function test_mensile_una_quota_per_mese_del_corso(): void
    {
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano());

        $quote = $this->quoteDi($socio);
        $this->assertCount(4, $quote);
        $this->assertTrue($quote->every(fn (Quota $q) => (string) $q->importo === '40.00'
            && $q->riferimento_id === $iscrizione->id && $q->categoria === Quota::CATEGORIA_CORSO));
        // Ognissanti (1° novembre) è festivo: la scadenza slitta al 2
        $this->assertSame(['2026-09-15', '2026-10-01', '2026-11-02', '2026-12-01'], $this->scadenze($socio));
        $this->assertSame('Corso Nuoto · Mensile · settembre 2026', $quote[0]->tipo);
        $this->assertSame('Corso Nuoto · Mensile · dicembre 2026', $quote[3]->tipo);

        $iscrizione->refresh();
        $this->assertSame($quote[0]->id, $iscrizione->quota_id);
        $this->assertSame(4, $iscrizione->periodi);
        $this->assertSame('2026-09-15', $iscrizione->data_inizio->toDateString());
        $this->assertSame('2026-12-20', $iscrizione->data_fine->toDateString());
    }

    public function test_chi_si_iscrive_tardi_non_paga_i_mesi_passati(): void
    {
        $corso = $this->corso();
        Carbon::setTestNow('2026-11-10 10:00:00');
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano());

        // Novembre scade oggi (non prima dell'iscrizione), poi dicembre
        $this->assertSame(['2026-11-10', '2026-12-01'], $this->scadenze($socio));
        $this->assertSame('Corso Nuoto · Mensile · novembre 2026', $this->quoteDi($socio)[0]->tipo);
    }

    public function test_trimestrale_a_blocchi_di_tre_mesi_dall_iscrizione_e_ultimo_in_proporzione(): void
    {
        $corso = $this->corso(['data_inizio' => '2026-09-01', 'data_fine' => '2027-06-30']);
        $piano = $this->piano(['nome' => 'Trimestre', 'fatturazione' => PianoAbbonamento::FATTURAZIONE_TRIMESTRALE, 'prezzo' => 110]);
        Carbon::setTestNow('2026-11-10 10:00:00');
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $piano);

        // I trimestri partono da novembre, il mese dell'iscrizione; il 1°
        // maggio è festa e la scadenza slitta al 2
        $quote = $this->quoteDi($socio);
        $this->assertSame(['2026-11-10', '2027-02-01', '2027-05-02'], $this->scadenze($socio));
        $this->assertSame([
            'Corso Nuoto · Trimestre · 1° trimestre, novembre 2026–gennaio 2027',
            'Corso Nuoto · Trimestre · 2° trimestre, febbraio–aprile 2027',
            'Corso Nuoto · Trimestre · 3° trimestre, maggio–giugno 2027',
        ], $quote->pluck('tipo')->all());
        // L'ultimo è di due mesi: 110 × 2 / 3
        $this->assertSame(['110.00', '110.00', '73.33'], $quote->map(fn (Quota $q) => (string) $q->importo)->all());

        // Chi si iscrive prima dell'inizio parte dal mese di inizio del corso
        Carbon::setTestNow('2026-07-01 10:00:00');
        $puntuale = $this->socio('Puntuale');
        app(CorsiService::class)->iscrivi($corso, $puntuale, $piano);
        $this->assertSame(['2026-09-01', '2026-12-01', '2027-03-01', '2027-06-01'], $this->scadenze($puntuale));
        $this->assertSame(['110.00', '110.00', '110.00', '36.67'], $this->quoteDi($puntuale)->map(fn (Quota $q) => (string) $q->importo)->all());
    }

    public function test_servizi_a_periodo_su_ogni_quota_e_fissi_sulla_prima(): void
    {
        $corso = $this->corso(['data_inizio' => '2026-09-01', 'data_fine' => '2026-10-31']);
        $mensa = ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'nome' => 'Mensa', 'prezzo' => 10, 'per_periodo' => true,
        ]);
        $maglia = ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'nome' => 'Maglia', 'prezzo' => 25, 'per_periodo' => false,
        ]);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(), servizi: [$mensa, $maglia]);

        $this->assertSame(['75.00', '50.00'], $this->quoteDi($socio)->map(fn (Quota $q) => (string) $q->importo)->all());
    }

    public function test_un_giorno_di_chiusura_dell_associazione_sposta_la_scadenza(): void
    {
        Chiusura::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'descrizione' => 'Chiusura autunnale',
            'dal' => '2026-10-01',
            'al' => '2026-10-03',
        ]);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano());

        // Il 4 ottobre (San Francesco) è festivo dal 2026: si va al 5
        $this->assertSame('2026-10-05', $this->scadenze($socio)[1]);
    }

    public function test_promozione_dalla_lista_d_attesa_parte_dal_mese_della_promozione(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $piano = $this->piano();
        $primo = $this->socio('Primo');
        $atteso = $this->socio('Atteso');
        $corsi = app(CorsiService::class);
        $iscrizione = $corsi->iscrivi($corso, $primo, $piano);
        $inAttesa = $corsi->iscrivi($corso, $atteso, $piano);
        $this->assertCount(0, $this->quoteDi($atteso));

        Carbon::setTestNow('2026-11-10 10:00:00');
        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame(['2026-11-10', '2026-12-01'], $this->scadenze($atteso));
        $this->assertSame(2, $inAttesa->fresh()->periodi);
        // Il ritiro toglie al primo i mesi non pagati che scadono da oggi
        $this->assertSame(['2026-09-15', '2026-10-01', '2026-11-02'], $this->scadenze($primo));
    }

    public function test_senza_date_del_corso_o_a_corso_finito_l_iscrizione_e_rifiutata(): void
    {
        $socio = $this->socio();
        try {
            app(CorsiService::class)->iscrivi($this->corso(['data_inizio' => null, 'data_fine' => null]), $socio, $this->piano());
            $this->fail('Iscrizione accettata senza date del corso.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('date di inizio e di fine', $e->errors()['piano_id'][0]);
        }

        Carbon::setTestNow('2027-01-10 10:00:00');
        $this->expectException(ValidationException::class);
        app(CorsiService::class)->iscrivi($this->corso(['nome' => 'Finito']), $socio, $this->piano());
    }

    public function test_le_rate_partono_dall_inizio_dell_iscrizione_non_da_oggi_piu_30(): void
    {
        $corso = $this->corso(['data_inizio' => '2026-09-01', 'data_fine' => null]);
        $piano = $this->piano(['nome' => 'Stagionale', 'fatturazione' => null, 'durata_mesi' => 10, 'prezzo' => 300, 'rate' => 3, 'rate_ogni_mesi' => 2]);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($corso, $socio, $piano);

        // 1° novembre e 1° gennaio sono festivi: slittano al giorno dopo
        $this->assertSame(['2026-09-01', '2026-11-02', '2027-01-02'], $this->scadenze($socio));
    }

    public function test_un_piano_stagionale_resta_una_quota_sola(): void
    {
        $piano = $this->piano(['nome' => 'Stagionale', 'fatturazione' => null, 'durata_mesi' => 10, 'prezzo' => 300]);
        $socio = $this->socio();

        app(CorsiService::class)->iscrivi($this->corso(), $socio, $piano);

        $this->assertCount(1, $this->quoteDi($socio));
        $this->assertSame('300.00', (string) $this->quoteDi($socio)[0]->importo);
    }

    public function test_il_form_dei_piani_salva_la_fatturazione_e_rifiuta_combinazioni_senza_senso(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $base = ['nome' => 'Mensile', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'prezzo' => 40, 'fatturazione' => PianoAbbonamento::FATTURAZIONE_MENSILE];

        $this->post(route('piani-abbonamento.store'), $base + ['rate' => 3])->assertSessionHasErrors('rate');
        $this->post(route('piani-abbonamento.store'), $base + ['durata_mesi' => 3])->assertSessionHasErrors('durata_mesi');
        $this->post(route('piani-abbonamento.store'), ['tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 10] + $base)->assertSessionHasErrors('fatturazione');

        $this->post(route('piani-abbonamento.store'), $base)->assertSessionHasNoErrors();
        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Mensile')->firstOrFail();
        $this->assertTrue($piano->aCadenza());
        $this->assertStringContainsString('al mese', $piano->etichetta());
    }
}
