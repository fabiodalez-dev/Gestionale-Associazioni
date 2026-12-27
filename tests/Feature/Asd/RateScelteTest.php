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
use App\Settings\CorsiSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/** Piani dei corsi con le rate scritte a mano: ognuna con il suo importo e la sua scadenza. */
class RateScelteTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private const RATE = [
        ['importo' => '120.00', 'scadenza' => '2026-09-15'],
        ['importo' => '80.50', 'scadenza' => '2026-12-01'],
        ['importo' => '99.50', 'scadenza' => '2027-02-15'],
    ];

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Carbon::setTestNow('2026-09-10 10:00:00');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->attivaAsd($this->associazione);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(): static
    {
        return $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function socio(): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    /** @param  array<string, mixed>  $altro */
    private function corso(array $altro = []): Corso
    {
        return Corso::query()->withoutGlobalScopes()->create($altro + ['associazione_id' => $this->associazione->id, 'nome' => 'Nuoto', 'stato' => Corso::STATO_ATTIVO]);
    }

    /** @param  array<string, mixed>  $altro */
    private function piano(array $altro = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($altro + [
            'associazione_id' => $this->associazione->id, 'nome' => 'Stagione', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 9, 'prezzo' => 300, 'rate_scelte' => self::RATE,
        ]);
    }

    /** @return list<array{0: string, 1: string}> scadenza e importo delle quote del socio */
    private function quoteDi(Socio $socio): array
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->orderBy('data_scadenza')->orderBy('tipo')->get()
            ->map(fn (Quota $q): array => [$q->data_scadenza->toDateString(), (string) $q->importo])->all();
    }

    /** @param  array<string, mixed>  $altro */
    private function modulo(array $altro = []): array
    {
        return $altro + ['nome' => 'Dal modulo', 'tipo' => PianoAbbonamento::TIPO_PERIODO, 'durata_mesi' => 9, 'prezzo' => '0.00'];
    }

    public function test_le_quote_hanno_gli_importi_e_le_date_scelti(): void
    {
        // Una data scelta resta quella anche se la sede è chiusa
        Chiusura::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Ponte', 'dal' => '2026-12-01', 'al' => '2026-12-02']);
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano());

        $this->assertSame([['2026-09-15', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
        $this->assertSame(['Corso Nuoto · Stagione · rata 1/3', 'Corso Nuoto · Stagione · rata 2/3', 'Corso Nuoto · Stagione · rata 3/3'], $iscrizione->quote()->pluck('tipo')->all());
        $this->assertSame($iscrizione->quote()->first()?->id, $iscrizione->fresh()->quota_id);
    }

    public function test_chi_si_iscrive_dopo_una_scadenza_la_paga_subito(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $socio = $this->socio();
        app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano());

        $this->assertSame([['2026-12-10', '120.00'], ['2026-12-10', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
    }

    public function test_periodi_e_servizi_si_sommano_senza_perdere_centesimi(): void
    {
        $corso = $this->corso();
        $divisa = ServizioCorso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'nome' => 'Divisa', 'prezzo' => 30.10, 'per_periodo' => false, 'attivo' => true,
        ]);
        $socio = $this->socio();
        app(CorsiService::class)->iscrivi($corso, $socio, $this->piano(), periodi: 2, servizi: [$divisa->id]);

        // Il doppio per due periodi; il servizio con la prima rata
        $this->assertSame([['2026-09-15', '270.10'], ['2026-12-01', '161.00'], ['2027-02-15', '199.00']], $this->quoteDi($socio));
    }

    public function test_una_sola_data_scelta_fa_una_quota_con_quella_scadenza(): void
    {
        $socio = $this->socio();
        $piano = $this->piano(['prezzo' => 150, 'rate_scelte' => [['importo' => '150.00', 'scadenza' => '2026-10-31']]]);
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $piano);

        $this->assertSame([['2026-10-31', '150.00']], $this->quoteDi($socio));
        $this->assertSame('Corso Nuoto · Stagione', $iscrizione->quote()->sole()->tipo);
        $this->assertSame('entro il 31/10/2026', $piano->descrizioneRate());
    }

    public function test_ritiro_e_ritorno_tolgono_e_rimettono_le_rate_future(): void
    {
        Chiusura::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Ponte', 'dal' => '2026-12-01', 'al' => '2026-12-02']);
        $socio = $this->socio();
        $corsi = app(CorsiService::class);
        $iscrizione = $corsi->iscrivi($this->corso(), $socio, $this->piano());

        Carbon::setTestNow('2026-09-20 10:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame([['2026-09-15', '120.00']], $this->quoteDi($socio));

        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertSame([['2026-09-15', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
    }

    public function test_chi_si_ritira_prima_dell_inizio_non_deve_l_acconto(): void
    {
        Carbon::setTestNow('2026-09-20 10:00:00');
        $corso = $this->corso(['data_inizio' => '2026-11-01', 'data_fine' => '2027-05-31']);
        $corsi = app(CorsiService::class);
        $socio = $this->socio();
        $iscrizione = $corsi->iscrivi($corso, $socio, $this->piano());
        $this->assertSame([['2026-09-20', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));

        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame([], $this->quoteDi($socio));

        // Tornato a corso iniziato: ora la rata di oggi è di un periodo cominciato e resta dovuta
        Carbon::setTestNow('2026-11-10 10:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertSame([['2026-11-10', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame([['2026-11-10', '120.00']], $this->quoteDi($socio));
    }

    public function test_un_acconto_gia_scaduto_resta_dovuto_dopo_il_ritiro(): void
    {
        $corsi = app(CorsiService::class);
        $socio = $this->socio();
        $iscrizione = $corsi->iscrivi($this->corso(['data_inizio' => '2026-11-01', 'data_fine' => '2027-05-31']), $socio, $this->piano());

        // Come per ogni quota: quella scaduta il 15 non si toglie, decide la segreteria
        Carbon::setTestNow('2026-09-20 10:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame([['2026-09-15', '120.00']], $this->quoteDi($socio));
    }

    public function test_dalla_lista_d_attesa_si_addebitano_le_rate_scelte(): void
    {
        $corso = $this->corso(['capienza' => 1]);
        $corsi = app(CorsiService::class);
        $primo = $corsi->iscrivi($corso, $this->socio(), $this->piano());
        $socio = $this->socio();
        $corsi->iscrivi($corso, $socio, $this->piano());
        $this->assertSame([], $this->quoteDi($socio));

        $corsi->cambiaStato($primo->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame([['2026-09-15', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
    }

    public function test_dal_modulo_il_prezzo_e_la_somma_e_le_righe_vuote_si_ignorano(): void
    {
        $this->come()->get(route('piani-abbonamento.index'))->assertOk()->assertSee('data-rate-scelte-modulo', false)->assertSee('name="rate_scelte[11][importo]"', false);
        $this->post(route('piani-abbonamento.store'), $this->modulo(['rate_scelte' => [
            ['importo' => '99,50', 'scadenza' => '2027-02-15'], ['importo' => '', 'scadenza' => ''], ['importo' => '120', 'scadenza' => '2026-09-15'],
        ]]))->assertSessionHasNoErrors();

        $piano = PianoAbbonamento::query()->withoutGlobalScopes()->where('nome', 'Dal modulo')->sole();
        $this->assertSame('219.50', (string) $piano->prezzo);
        $this->assertEquals([['importo' => '120.00', 'scadenza' => '2026-09-15'], ['importo' => '99.50', 'scadenza' => '2027-02-15']], $piano->rate_scelte);
        $this->assertSame('in 2 rate, dal 15/09/2026 al 15/02/2027', $piano->descrizioneRate());
        $this->get(route('piani-abbonamento.index'))->assertOk()->assertSee('15/09/2026: € 120,00 · 15/02/2027: € 99,50')->assertSee('value="99.50"', false)
            ->assertSee('data-prezzo-da-rate', false);

        // Tolte le rate, il piano torna a rata unica con il prezzo scritto
        $this->put(route('piani-abbonamento.update', $piano), $this->modulo(['prezzo' => '200', 'rate_scelte' => [['importo' => '', 'scadenza' => '']]]))->assertSessionHasNoErrors();
        $piano->refresh();
        $this->assertSame([null, '200.00', 1, ''], [$piano->rate_scelte, (string) $piano->prezzo, $piano->numeroRate(), $piano->descrizioneRate()]);
        $this->get(route('piani-abbonamento.index'))->assertOk()->assertDontSee('data-prezzo-da-rate', false);
    }

    public function test_dal_modulo_le_rate_sbagliate_non_si_salvano(): void
    {
        $rata = ['importo' => '50', 'scadenza' => '2026-10-01'];
        $this->come();
        foreach ([
            'rate_scelte.0.importo' => ['rate_scelte' => [['importo' => '', 'scadenza' => '2026-10-01']]],
            'rate_scelte.0.scadenza' => ['rate_scelte' => [['importo' => '50', 'scadenza' => '']]],
            'rate_scelte.1.importo' => ['rate_scelte' => [$rata, ['importo' => '-1', 'scadenza' => '2026-11-01']]],
            'rate_scelte.1.scadenza' => ['rate_scelte' => [$rata, ['importo' => '10', 'scadenza' => '2026-02-30']]],
            'rate' => ['rate' => 3, 'rate_scelte' => [$rata]],
        ] as $campo => $dati) {
            $this->post(route('piani-abbonamento.store'), $this->modulo($dati))->assertSessionHasErrors($campo);
        }
        foreach ([
            ['rate_scelte' => array_fill(0, 13, $rata)],
            ['fatturazione' => 'mensile', 'durata_mesi' => null, 'rate_scelte' => [$rata]],
            ['tipo' => PianoAbbonamento::TIPO_CARNET, 'durata_mesi' => null, 'ingressi' => 10, 'rate_scelte' => [$rata]],
        ] as $dati) {
            $this->post(route('piani-abbonamento.store'), $this->modulo($dati))->assertSessionHasErrors('rate_scelte');
        }
        $this->assertSame(0, PianoAbbonamento::query()->withoutGlobalScopes()->count());
    }

    public function test_chi_si_iscrive_dal_sito_vede_le_rate_prima_di_confermare(): void
    {
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
        $corso = $this->corso(['data_inizio' => '2026-10-01', 'data_fine' => '2027-05-31', 'sul_sito' => true, 'iscrizioni_online' => true, 'iscrizioni_approvazione' => true]);
        $piano = $this->piano(['corso_id' => $corso->id]);

        $rate = '(15/09/2026: € 120,00; 01/12/2026: € 80,50; 15/02/2027: € 99,50)';
        $this->get("/a/{$this->associazione->slug}/corsi/{$corso->id}")->assertOk()->assertSee($rate);

        $socio = $this->socio();
        $this->actingAs($socio, 'socio')->get('/area-soci/corsi/'.$corso->id)->assertOk()->assertSee('name="piano_id"', false)->assertSee($rate);
        $this->post('/area-soci/corsi/'.$corso->id, ['piano_id' => $piano->id])->assertSessionHasNoErrors();

        // La richiesta aspetta la segreteria: le rate arrivano con l'approvazione
        $this->assertSame([], $this->quoteDi($socio));
        $iscrizione = IscrizioneCorso::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->sole();
        $this->assertSame(IscrizioneCorso::STATO_IN_APPROVAZIONE, $iscrizione->stato);
        app(CorsiService::class)->cambiaStato($iscrizione, IscrizioneCorso::STATO_ATTIVA);
        $this->assertSame([['2026-09-15', '120.00'], ['2026-12-01', '80.50'], ['2027-02-15', '99.50']], $this->quoteDi($socio));
    }

    public function test_sul_sito_le_rate_gia_scadute_si_leggono_subito(): void
    {
        $this->associazione->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);
        $corso = $this->corso(['data_inizio' => '2026-10-01', 'data_fine' => '2027-05-31', 'sul_sito' => true, 'iscrizioni_online' => true]);
        $this->piano(['corso_id' => $corso->id]);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $rate = '(subito: € 120,00; 01/12/2026: € 80,50; 15/02/2027: € 99,50)';
        $this->get("/a/{$this->associazione->slug}/corsi/{$corso->id}")->assertOk()->assertSee($rate);
        $this->actingAs($this->socio(), 'socio')->get('/area-soci/corsi/'.$corso->id)->assertOk()->assertSee('name="piano_id"', false)->assertSee($rate);
    }

    public function test_lo_schema_dell_installer_ha_la_colonna(): void
    {
        $schema = (string) file_get_contents(database_path('installer/schema.sql'));
        $this->assertStringContainsString('`rate_scelte` json DEFAULT NULL', $schema);
        $this->assertStringContainsString("('2026_12_29_010001_add_rate_scelte_to_piani_abbonamento_table', 1)", $schema);
    }
}
