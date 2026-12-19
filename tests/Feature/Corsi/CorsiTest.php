<?php

namespace Tests\Feature\Corsi;

use App\Models\Associazione;
use App\Models\Corso;
use App\Models\EstrattoContoRiga;
use App\Models\IscrizioneCorso;
use App\Models\Istruttore;
use App\Models\PianoCorso;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Corsi\IscrizioneCorsoService;
use App\Services\Integrita\Regole\QuoteDoppie;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\RinnovoService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * #111 — Corsi sportivi: anagrafica con stagione, istruttore e posti; piani
 * tariffari mensile, trimestrale, stagionale e rateizzato; iscrizione con la
 * generazione delle quote, posti non superabili, ritiro con l'eliminazione
 * delle quote non pagate future; le quote dei corsi non sono la quota
 * associativa dell'anno; permessi corsi.* e isolamento fra associazioni.
 */
class CorsiTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-15 10:00:00');
        Notification::fake();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create(['costo_tessera' => 30]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * @param  list<string>  $ruoli
     */
    private function staff(array $ruoli, ?Associazione $associazione = null): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => ($associazione ?? $this->associazione)->id]);
        $utente->syncRoles($ruoli);

        return $utente;
    }

    /** Corso di nuoto dal 1° ottobre 2026 al 31 maggio 2027. */
    private function corso(array $attributi = []): Corso
    {
        return Corso::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Nuoto bambini',
            'disciplina' => 'Nuoto',
            ...$attributi,
        ]);
    }

    private function piano(Corso $corso, string $tipo, ?string $importo = '40.00', ?array $rate = null): PianoCorso
    {
        return PianoCorso::factory()->create([
            'associazione_id' => $corso->associazione_id,
            'corso_id' => $corso->id,
            'tipo' => $tipo,
            'importo' => $importo,
            'rate' => $rate,
        ]);
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, ...$attributi]);
    }

    private function iscrivi(Corso $corso, Socio $socio, PianoCorso $piano, string $data = '2026-11-15'): IscrizioneCorso
    {
        return app(IscrizioneCorsoService::class)->iscrivi($corso, $socio, $piano, Carbon::parse($data));
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}> scadenza, importo, tipo
     */
    private function quoteDi(IscrizioneCorso $iscrizione): array
    {
        return Quota::query()->where('corso_iscrizione_id', $iscrizione->id)->orderBy('data_scadenza')->get()
            ->map(fn (Quota $q) => [$q->data_scadenza->toDateString(), (string) $q->importo, $q->tipo])
            ->all();
    }

    public function test_crea_un_corso_con_un_piano_e_mostra_le_pagine(): void
    {
        $istruttore = Istruttore::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Giulia', 'cognome' => 'Neri']);

        $this->actingAs($this->admin)
            ->get(route('corsi.create'))
            ->assertOk()
            ->assertSee('2026/2027')
            ->assertSee('2026-09-01')
            ->assertSee('2027-08-31');

        $this->post(route('corsi.store'), [
            'nome' => 'Nuoto bambini',
            'disciplina' => 'Nuoto',
            'stagione' => '2026 - 2027',
            'data_inizio' => '2026-10-01',
            'data_fine' => '2027-05-31',
            'istruttore_id' => $istruttore->id,
            'posti_massimi' => '12',
            'descrizione' => 'Martedì e giovedì',
            'attivo' => '1',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $corso = Corso::query()->sole();
        $this->assertSame('2026/2027', $corso->stagione);
        $this->assertSame(12, $corso->posti_massimi);
        $this->assertSame($istruttore->id, $corso->istruttore_id);
        $this->assertSame(2026, $corso->annoStagione());

        $this->post(route('corsi.piani.store', $corso), [
            'tipo' => PianoCorso::TIPO_MENSILE,
            'nome' => 'Mensile',
            'importo' => '45,50',
        ])->assertSessionHasNoErrors();

        $piano = PianoCorso::query()->sole();
        $this->assertSame('45.50', $piano->importo);
        $this->assertNull($piano->rate);
        $this->assertTrue($piano->attivo);

        $this->get(route('corsi.index'))->assertOk()->assertSee('Nuoto bambini')->assertSee('0 / 12', false);
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee('Neri Giulia')->assertSee('45,50 € al mese');
        $this->get(route('corsi.edit', $corso))->assertOk();
    }

    public function test_validazione_del_corso(): void
    {
        $estraneo = Istruttore::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);

        $this->actingAs($this->admin)
            ->post(route('corsi.store'), [
                'nome' => 'Yoga',
                'disciplina' => 'Yoga',
                'stagione' => '26-27',
                'data_inizio' => '2026-10-01',
                'data_fine' => '2026-09-01',
                'istruttore_id' => $estraneo->id,
                'posti_massimi' => '0',
            ])
            ->assertSessionHasErrors(['stagione', 'data_fine', 'istruttore_id', 'posti_massimi']);

        $this->post(route('corsi.store'), [
            'nome' => 'Yoga',
            'disciplina' => 'Yoga',
            'stagione' => '2026/2027',
            'data_inizio' => '2026-10-01',
            'data_fine' => '2028-12-31',
        ])->assertSessionHasErrors(['data_fine']);

        $this->assertSame(0, Corso::query()->count());
    }

    public function test_piano_mensile_una_quota_per_mese_dal_mese_dell_iscrizione(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_MENSILE, '40.00');
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('corsi.iscrizioni.store', $corso), [
                'socio_id' => $socio->id,
                'piano_id' => $piano->id,
                'data_iscrizione' => '2026-11-15',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $iscrizione = IscrizioneCorso::query()->sole();
        $quote = $this->quoteDi($iscrizione);

        // Da novembre a maggio: 7 mesi. Novembre scade all'iscrizione, gli
        // altri il primo del mese; il 1° gennaio e il 1° maggio sono festivi
        // e slittano al giorno dopo
        $this->assertSame([
            ['2026-11-15', '40.00', 'Corso Nuoto bambini – novembre 2026'],
            ['2026-12-01', '40.00', 'Corso Nuoto bambini – dicembre 2026'],
            ['2027-01-02', '40.00', 'Corso Nuoto bambini – gennaio 2027'],
            ['2027-02-01', '40.00', 'Corso Nuoto bambini – febbraio 2027'],
            ['2027-03-01', '40.00', 'Corso Nuoto bambini – marzo 2027'],
            ['2027-04-01', '40.00', 'Corso Nuoto bambini – aprile 2027'],
            ['2027-05-02', '40.00', 'Corso Nuoto bambini – maggio 2027'],
        ], $quote);

        $quota = Quota::query()->where('corso_iscrizione_id', $iscrizione->id)->first();
        $this->assertSame(2026, $quota->anno);
        $this->assertSame($socio->id, $quota->socio_id);
        $this->assertTrue($quota->isQuotaCorso());
        $this->assertSame(Quota::STATO_DA_PAGARE, $quota->stato);

        // Estratto conto: un addebito per quota (QuotaObserver)
        $this->assertSame(7, EstrattoContoRiga::query()->where('socio_id', $socio->id)->where('tipo', EstrattoContoRiga::TIPO_ADDEBITO)->count());

        // Storico del socio e scheda del corso
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $socio->id, 'tipo_attivita' => 'Iscrizione corso']);
        $this->get(route('corsi.show', $corso))->assertOk()->assertSee($socio->nome_completo)->assertSee('0 / 7');
    }

    public function test_piano_trimestrale_a_blocchi_di_tre_mesi_dall_inizio_del_corso(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_TRIMESTRALE, '110.00');

        $dallInizio = $this->iscrivi($corso, $this->socio(), $piano, '2026-09-20');
        $this->assertSame([
            ['2026-10-01', '110.00', 'Corso Nuoto bambini – 1° trimestre, ottobre–dicembre 2026'],
            ['2027-01-02', '110.00', 'Corso Nuoto bambini – 2° trimestre, gennaio–marzo 2027'],
            ['2027-04-01', '110.00', 'Corso Nuoto bambini – 3° trimestre, aprile–maggio 2027'],
        ], $this->quoteDi($dallInizio));

        // Iscrizione a febbraio: il trimestre in corso (scade all'iscrizione) e l'ultimo
        $aMeta = $this->iscrivi($corso, $this->socio(), $piano, '2027-02-10');
        $this->assertSame([
            ['2027-02-10', '110.00', 'Corso Nuoto bambini – 2° trimestre, gennaio–marzo 2027'],
            ['2027-04-01', '110.00', 'Corso Nuoto bambini – 3° trimestre, aprile–maggio 2027'],
        ], $this->quoteDi($aMeta));

        // Trimestre a cavallo dell'anno
        $inverno = $this->corso(['nome' => 'Sci', 'data_inizio' => '2026-11-10', 'data_fine' => '2027-03-31']);
        $pianoInverno = $this->piano($inverno, PianoCorso::TIPO_TRIMESTRALE, '150.00');
        $this->assertSame([
            ['2026-11-15', '150.00', 'Corso Sci – 1° trimestre, novembre 2026–gennaio 2027'],
            ['2027-02-01', '150.00', 'Corso Sci – 2° trimestre, febbraio–marzo 2027'],
        ], $this->quoteDi($this->iscrivi($inverno, $this->socio(), $pianoInverno)));
    }

    public function test_piano_stagionale_una_quota_sola(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '320.00');

        $this->assertSame([
            ['2026-11-15', '320.00', 'Corso Nuoto bambini – stagione 2026/2027'],
        ], $this->quoteDi($this->iscrivi($corso, $this->socio(), $piano)));

        $this->assertSame([
            ['2026-10-01', '320.00', 'Corso Nuoto bambini – stagione 2026/2027'],
        ], $this->quoteDi($this->iscrivi($corso, $this->socio(), $piano, '2026-09-01')));
    }

    public function test_piano_rateizzato_creato_dal_modulo_e_una_quota_per_rata(): void
    {
        $corso = $this->corso();

        $this->actingAs($this->admin)
            ->post(route('corsi.piani.store', $corso), [
                'tipo' => PianoCorso::TIPO_RATEIZZATO,
                'nome' => 'In tre rate',
                'importo' => '',
                'rate' => [
                    ['importo' => '100', 'scadenza' => '2027-01-01'],
                    ['importo' => '120,50', 'scadenza' => '2026-10-15'],
                    ['importo' => '', 'scadenza' => ''],
                    ['importo' => '80', 'scadenza' => '2027-03-01'],
                ],
            ])
            ->assertSessionHasNoErrors();

        $piano = PianoCorso::query()->sole();
        $this->assertNull($piano->importo);
        $this->assertSame([
            ['importo' => '120.50', 'scadenza' => '2026-10-15'],
            ['importo' => '100.00', 'scadenza' => '2027-01-01'],
            ['importo' => '80.00', 'scadenza' => '2027-03-01'],
        ], $piano->rate);
        $this->assertSame('300,50 € in 3 rate', $piano->prezzo());

        // La prima rata è già passata: scade all'iscrizione. Le scadenze delle
        // rate sono scelte a mano: il 1° gennaio festivo non slitta
        $this->assertSame([
            ['2026-11-15', '120.50', 'Corso Nuoto bambini – rata 1 di 3'],
            ['2027-01-01', '100.00', 'Corso Nuoto bambini – rata 2 di 3'],
            ['2027-03-01', '80.00', 'Corso Nuoto bambini – rata 3 di 3'],
        ], $this->quoteDi($this->iscrivi($corso, $this->socio(), $piano)));

        // Senza rate valide il piano non si salva
        $this->post(route('corsi.piani.store', $corso), [
            'tipo' => PianoCorso::TIPO_RATEIZZATO,
            'rate' => [['importo' => '50', 'scadenza' => '']],
        ])->assertSessionHasErrors(['rate.0.scadenza']);
        $this->post(route('corsi.piani.store', $corso), ['tipo' => PianoCorso::TIPO_RATEIZZATO])->assertSessionHasErrors(['rate']);
        $this->post(route('corsi.piani.store', $corso), ['tipo' => PianoCorso::TIPO_MENSILE])->assertSessionHasErrors(['importo']);
    }

    public function test_i_posti_non_si_superano_e_il_ritiro_li_libera(): void
    {
        $corso = $this->corso(['posti_massimi' => 1]);
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');
        $primo = $this->socio();
        $secondo = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $primo->id, 'piano_id' => $piano->id])
            ->assertSessionHas('success');

        // Lo stesso socio non si iscrive due volte
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $primo->id, 'piano_id' => $piano->id])
            ->assertSessionHas('error');

        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $secondo->id, 'piano_id' => $piano->id])
            ->assertSessionHas('error', 'Posti esauriti: il corso ha 1 posti, tutti occupati.');
        $this->assertSame(1, IscrizioneCorso::query()->count());
        $this->assertSame(1, Quota::query()->whereNotNull('corso_iscrizione_id')->count());

        // Meno posti degli iscritti: la modifica del corso è respinta
        $this->put(route('corsi.update', $corso), [
            'nome' => $corso->nome, 'disciplina' => $corso->disciplina, 'stagione' => $corso->stagione,
            'data_inizio' => '2026-10-01', 'data_fine' => '2027-05-31', 'posti_massimi' => '0',
        ])->assertSessionHasErrors(['posti_massimi']);

        $iscrizione = IscrizioneCorso::query()->sole();
        $this->post(route('corsi.iscrizioni.ritiro', [$corso, $iscrizione]))->assertSessionHas('success');

        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $secondo->id, 'piano_id' => $piano->id])
            ->assertSessionHas('success');
        $this->assertSame(1, $corso->iscrizioniAttive()->count());
    }

    public function test_il_ritiro_elimina_le_quote_non_pagate_future_e_tiene_le_altre(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_MENSILE, '40.00');
        $socio = $this->socio();
        $iscrizione = $this->iscrivi($corso, $socio, $piano, '2026-10-01');
        $this->assertCount(8, $this->quoteDi($iscrizione));

        // Ottobre pagata, gennaio pagata in anticipo
        foreach (['2026-10-01', '2027-01-02'] as $scadenza) {
            $quota = Quota::query()->where('corso_iscrizione_id', $iscrizione->id)->whereDate('data_scadenza', $scadenza)->sole();
            app(PaymentService::class)->registerOfflinePayment($quota, 'contanti', '2026-11-10');
        }

        Carbon::setTestNow('2026-12-10 09:00:00');

        $this->actingAs($this->admin)
            ->post(route('corsi.iscrizioni.ritiro', [$corso, $iscrizione]))
            ->assertSessionHas('success', 'Socio ritirato dal corso. Eliminate 4 quote non pagate non ancora scadute. Le quote pagate restano.');

        $iscrizione->refresh();
        $this->assertSame('2026-12-10', $iscrizione->data_ritiro->toDateString());

        // Restano: ottobre e gennaio (pagate), novembre e dicembre (già scadute)
        $this->assertSame(
            ['2026-10-01', '2026-11-02', '2026-12-01', '2027-01-02'],
            array_column($this->quoteDi($iscrizione), 0),
        );

        // Le quote eliminate sono stornate nell'estratto conto
        $this->assertSame(4, EstrattoContoRiga::query()->where('socio_id', $socio->id)->where('tipo', EstrattoContoRiga::TIPO_STORNO)->count());
        $this->assertDatabaseHas('storico_attivita_socio', ['socio_id' => $socio->id, 'tipo_attivita' => 'Ritiro dal corso']);

        // Un secondo ritiro non fa nulla
        $this->post(route('corsi.iscrizioni.ritiro', [$corso, $iscrizione]))->assertSessionHas('warning');
        $this->assertCount(4, $this->quoteDi($iscrizione));
    }

    public function test_reiscrizione_dopo_il_ritiro_e_quote_doppie(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_MENSILE, '40.00');
        $socio = $this->socio();
        $prima = $this->iscrivi($corso, $socio, $piano, '2026-10-01');
        app(IscrizioneCorsoService::class)->ritira($prima);

        // Di nuovo iscritto: novembre resta (scaduta) e torna con la nuova iscrizione
        $seconda = $this->iscrivi($corso, $socio, $piano);
        $this->assertSame(1, $corso->iscrizioniAttive()->count());
        $this->assertSame(2, Quota::query()->where('socio_id', $socio->id)->where('tipo', 'Corso Nuoto bambini – novembre 2026')->count());
        $this->assertCount(7, $this->quoteDi($seconda));

        // Non sono quote associative doppie
        $this->assertSame(0, app(QuoteDoppie::class)->query($this->associazione->id)->count());
    }

    public function test_corso_non_attivo_piano_non_attivo_e_corso_terminato(): void
    {
        $corso = $this->corso(['attivo' => false]);
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');
        $socio = $this->socio();

        $this->actingAs($this->admin)
            ->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $socio->id, 'piano_id' => $piano->id])
            ->assertSessionHas('error');

        $corso->update(['attivo' => true]);
        $piano->update(['attivo' => false]);
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $socio->id, 'piano_id' => $piano->id])
            ->assertSessionHas('error');

        $piano->update(['attivo' => true]);
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $socio->id, 'piano_id' => $piano->id, 'data_iscrizione' => '2027-06-01'])
            ->assertSessionHas('error', 'Il corso è terminato il 31/05/2027: non si possono aggiungere iscritti.');

        $this->assertSame(0, IscrizioneCorso::query()->count());
        $this->assertSame(0, Quota::query()->count());
    }

    public function test_le_quote_dei_corsi_non_sono_la_quota_associativa_dell_anno(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');
        $socio = $this->socio();
        $iscrizione = $this->iscrivi($corso, $socio, $piano);
        $quota = Quota::query()->where('corso_iscrizione_id', $iscrizione->id)->sole();

        // Pagare la quota del corso non emette la tessera dell'anno
        app(PaymentService::class)->onPaymentCompleted($quota->id, $this->associazione->id, 'stripe', 'tx_corso_1');
        $this->assertNotNull($quota->fresh()->data_pagamento);
        $this->assertSame(0, Tessera::allTenants()->where('socio_id', $socio->id)->count());

        // Per il rinnovo la quota dell'anno non è pagata, e non si riusa quella del corso
        $rinnovi = app(RinnovoService::class);
        $this->assertFalse($rinnovi->quotaAnnoPagata($socio, 2026));
        $rinnovo = $rinnovi->quotaPerRinnovo($socio, 2026);
        $this->assertNotNull($rinnovo);
        $this->assertNull($rinnovo->corso_iscrizione_id);
        $this->assertSame('30.00', $rinnovo->importo);

        // L'apertura dell'anno crea la quota associativa a chi ha solo quote di corsi
        $altro = $this->socio();
        $this->iscrivi($corso, $altro, $piano);
        $this->assertSame(1, app(AperturaAnnoService::class)->apri($this->associazione, 2026));
        $this->assertSame(1, Quota::query()->where('socio_id', $altro->id)->whereNull('corso_iscrizione_id')->where('anno', 2026)->count());
    }

    public function test_eliminazione_di_corsi_e_piani_solo_senza_iscrizioni_ed_export_csv(): void
    {
        $corso = $this->corso();
        $usato = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');
        $libero = $this->piano($corso, PianoCorso::TIPO_MENSILE, '40.00');
        $socio = $this->socio(['nome' => 'Anna', 'cognome' => 'Verdi']);
        $this->iscrivi($corso, $socio, $usato);

        $this->actingAs($this->admin);

        $csv = $this->get(route('corsi.iscritti.csv', $corso));
        $csv->assertOk();
        $contenuto = $csv->streamedContent();
        $this->assertStringContainsString('Cognome;Nome;Email', $contenuto);
        $this->assertStringContainsString('Verdi;Anna', $contenuto);
        $this->assertStringContainsString('200,00', $contenuto);

        $this->delete(route('corsi.piani.destroy', [$corso, $usato]))->assertSessionHas('error');
        $this->delete(route('corsi.piani.destroy', [$corso, $libero]))->assertSessionHas('success');
        $this->assertSame(['200.00'], PianoCorso::query()->pluck('importo')->all());

        $this->delete(route('corsi.destroy', $corso))->assertSessionHas('error');
        $this->assertNotNull($corso->fresh());

        $vuoto = $this->corso(['nome' => 'Vuoto']);
        $this->piano($vuoto, PianoCorso::TIPO_MENSILE);
        $this->delete(route('corsi.destroy', $vuoto))->assertRedirect(route('corsi.index'));
        $this->assertNull($vuoto->fresh());
    }

    public function test_permessi_dei_ruoli(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');

        $operatore = $this->staff(['operatore']);
        $this->actingAs($operatore)->get(route('corsi.index'))->assertForbidden();

        $consigliere = $this->staff(['consigliere']);
        $this->actingAs($consigliere)->get(route('corsi.index'))->assertOk();
        $this->get(route('corsi.show', $corso))->assertOk()->assertDontSee('Iscrivi un socio');
        $this->get(route('corsi.create'))->assertForbidden();
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $this->socio()->id, 'piano_id' => $piano->id])->assertForbidden();
        $this->get(route('corsi.cerca-soci', ['q' => 'a']))->assertForbidden();

        $segretario = $this->staff(['segretario']);
        $this->actingAs($segretario)
            ->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $this->socio()->id, 'piano_id' => $piano->id])
            ->assertSessionHas('success');
        $this->post(route('corsi.piani.store', $corso), ['tipo' => PianoCorso::TIPO_MENSILE, 'importo' => '35'])->assertSessionHasNoErrors();
        $this->delete(route('corsi.destroy', $corso))->assertForbidden();
        $this->delete(route('corsi.piani.destroy', [$corso, $piano]))->assertForbidden();

        $tesoriere = $this->staff(['tesoriere']);
        $this->actingAs($tesoriere)->get(route('corsi.create'))->assertOk();
    }

    public function test_isolamento_fra_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $corsoAltrui = Corso::factory()->create(['associazione_id' => $altra->id]);
        $pianoAltrui = PianoCorso::factory()->create(['associazione_id' => $altra->id, 'corso_id' => $corsoAltrui->id]);
        $socioAltrui = Socio::factory()->create(['associazione_id' => $altra->id, 'nome' => 'Estraneo']);

        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');

        $this->actingAs($this->admin);
        $this->get(route('corsi.show', $corsoAltrui))->assertNotFound();
        $this->post(route('corsi.iscrizioni.store', $corsoAltrui), ['socio_id' => $this->socio()->id, 'piano_id' => $pianoAltrui->id])->assertNotFound();
        $this->get(route('corsi.index'))->assertOk()->assertDontSee($corsoAltrui->nome.'</a>', false);

        // Socio di un'altra associazione e piano di un altro corso
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $socioAltrui->id, 'piano_id' => $piano->id])
            ->assertSessionHasErrors(['socio_id']);
        $altroCorso = $this->corso(['nome' => 'Altro']);
        $pianoAltroCorso = $this->piano($altroCorso, PianoCorso::TIPO_STAGIONALE, '10.00');
        $this->post(route('corsi.iscrizioni.store', $corso), ['socio_id' => $this->socio()->id, 'piano_id' => $pianoAltroCorso->id])
            ->assertSessionHasErrors(['piano_id']);
        $this->put(route('corsi.piani.update', [$corso, $pianoAltroCorso]), ['tipo' => PianoCorso::TIPO_MENSILE, 'importo' => '1'])->assertNotFound();

        $this->getJson(route('corsi.cerca-soci', ['q' => 'Estraneo']))->assertOk()->assertExactJson([]);

        $this->assertSame(0, IscrizioneCorso::allTenants()->count());
    }

    public function test_l_unione_dei_duplicati_sposta_le_iscrizioni(): void
    {
        $corso = $this->corso();
        $piano = $this->piano($corso, PianoCorso::TIPO_STAGIONALE, '200.00');
        $principale = $this->socio();
        $duplicato = $this->socio();
        $iscrizione = $this->iscrivi($corso, $duplicato, $piano);

        app(MergeSociService::class)->merge($principale, $duplicato);

        $this->assertSame($principale->id, $iscrizione->fresh()->socio_id);
        $this->assertSame($principale->id, Quota::query()->where('corso_iscrizione_id', $iscrizione->id)->value('socio_id'));
    }
}
