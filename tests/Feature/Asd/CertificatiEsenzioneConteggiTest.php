<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Asd\CertificatoMedicoInScadenzaNotification;
use App\Services\Asd\CertificatiMedici;
use App\Services\Asd\CertificatoSocio;
use App\Services\Tessere\IdentificaSocio;
use App\Settings\AsdSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — esenzione per età (non con un certificato agonistico,
 * giudicata alla scadenza per i promemoria, al massimo 6 anni), promemoria
 * il giorno della scadenza (step 0) e conteggi della dashboard con una
 * query aggregata, uguali a quelli dell'elenco.
 */
class CertificatiEsenzioneConteggiTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 07:45:00');
        Notification::fake();

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'stato' => Socio::STATO_ATTIVO,
            'data_nascita' => '1990-05-01',
        ]);
    }

    private function asd(): AsdSettings
    {
        return $this->associazione->refresh()->asd();
    }

    private function stato(Socio $socio): string
    {
        $certificati = app(CertificatiMedici::class);

        return $certificati->valuta($socio, $certificati->documentoCorrente($socio), $this->asd());
    }

    public function test_solo_un_agonistico_verificato_e_valido_toglie_l_esenzione_per_eta(): void
    {
        $nonAgonistico = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($nonAgonistico, ['data_scadenza' => '2026-11-01']);
        // Agonistico della stagione passata, scaduto: l'esenzione resta
        $agonisticoScaduto = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($agonisticoScaduto, ['data_scadenza' => '2026-11-01', 'sottotipo' => 'agonistico']);
        // Agonistico caricato dal modulo e non ancora verificato: l'esenzione resta
        $agonisticoDaVerificare = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($agonisticoDaVerificare, ['data_scadenza' => '2027-11-01', 'sottotipo' => 'agonistico', 'verificato_at' => null]);
        $agonisticoValido = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($agonisticoValido, ['data_scadenza' => '2027-11-01', 'sottotipo' => 'agonistico']);

        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($nonAgonistico));
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($agonisticoScaduto));
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($agonisticoDaVerificare));
        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($agonisticoValido));

        // Al check-in in blocco il bambino con l'agonistico scaduto entra (è esente)
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => 'blocco']);
        app(IdentificaSocio::class)->controllaCertificato($agonisticoScaduto->refresh());
        app(IdentificaSocio::class)->controllaCertificato($agonisticoDaVerificare->refresh());
        $this->addToAssertionCount(2);
    }

    public function test_promemoria_esenzione_giudicata_alla_scadenza_del_certificato(): void
    {
        // Compie 6 anni dopo la scadenza: alla scadenza è ancora esente
        $esenteAllaScadenza = $this->socio(['data_nascita' => '2021-01-15']);
        $this->certificato($esenteAllaScadenza, ['data_scadenza' => '2027-01-05']);

        // Esente oggi, ma compie 6 anni prima della scadenza: il certificato gli servirà
        $compieSeiAnni = $this->socio(['data_nascita' => '2020-12-20']);
        $documento = $this->certificato($compieSeiAnni, ['data_scadenza' => '2027-01-05']);
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($compieSeiAnni));

        // Esente per età ma con un certificato agonistico: promemoria
        $agonista = $this->socio(['data_nascita' => '2022-03-01']);
        $this->certificato($agonista, ['data_scadenza' => '2027-01-05', 'sottotipo' => 'agonistico']);

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        Notification::assertNothingSentTo($esenteAllaScadenza);
        Notification::assertSentTo($compieSeiAnni, CertificatoMedicoInScadenzaNotification::class);
        Notification::assertSentTo($agonista, CertificatoMedicoInScadenzaNotification::class);
        $this->assertTrue(PromemoriaInviato::allTenants()->where('riferimento_id', $documento->id)->exists());
    }

    public function test_eta_di_esenzione_al_massimo_sei_anni(): void
    {
        $this->associazione->asd()->aggiorna(['certificato_eta_esenzione' => 12]);
        $this->assertSame(AsdSettings::ETA_ESENZIONE_MASSIMA, $this->asd()->certificato_eta_esenzione);
        $this->assertSame(6, AsdSettings::ETA_ESENZIONE_MASSIMA);

        $this->associazione->asd()->aggiorna(['certificato_eta_esenzione' => 4]);
        $this->assertSame(4, $this->asd()->certificato_eta_esenzione);

        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.asd'), [
            'attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 7,
        ])->assertSessionHasErrors('certificato_eta_esenzione');
    }

    public function test_promemoria_il_giorno_della_scadenza_con_lo_step_zero(): void
    {
        $this->associazione->asd()->aggiorna(['certificati_promemoria_prima' => '30, 7, 0', 'certificati_promemoria_dopo' => '0, 1']);
        $asd = $this->asd();
        $this->assertSame([30, 7, 0], $asd->certificati_promemoria_prima);
        $this->assertSame([1], $asd->certificati_promemoria_dopo, 'Dopo la scadenza si parte da 1');

        $socio = $this->socio();
        $documento = $this->certificato($socio, ['data_scadenza' => '2026-12-09']);
        // Step 30 e 7 già inviati nei giorni scorsi
        foreach ([30, 7] as $step) {
            PromemoriaInviato::create([
                'associazione_id' => $this->associazione->id,
                'socio_id' => $socio->id,
                'tessera_id' => null,
                'riferimento_id' => $documento->id,
                'tipo' => PromemoriaInviato::TIPO_CERTIFICATO_SCADENZA,
                'step' => $step,
                'inviato_at' => now()->subDays($step),
            ]);
        }

        $this->artisan('documenti:promemoria-scadenze')->assertSuccessful();

        Notification::assertSentTo($socio, CertificatoMedicoInScadenzaNotification::class);
        $this->assertTrue(PromemoriaInviato::allTenants()->where('riferimento_id', $documento->id)
            ->where('tipo', PromemoriaInviato::TIPO_CERTIFICATO_SCADENZA)->where('step', 0)->exists());

        // Il form accetta 0 prima della scadenza, non dopo
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.asd'), $base + ['certificati_promemoria_prima' => '30, 0', 'certificati_promemoria_dopo' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame([30, 0], $this->asd()->certificati_promemoria_prima);
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('configurazioni.asd'), $base + ['certificati_promemoria_prima' => '30', 'certificati_promemoria_dopo' => '0'])
            ->assertSessionHasErrors('certificati_promemoria_dopo');
    }

    public function test_conteggi_aggregati_uguali_a_quelli_dell_elenco_con_una_query(): void
    {
        // Oggi 2026-12-09, finestra "in scadenza" 30 giorni (default)
        $this->certificato($this->socio(), ['data_scadenza' => '2027-09-01']);              // valido
        $this->certificato($this->socio(), ['data_scadenza' => '2027-01-08']);              // in scadenza, ultimo giorno
        $this->certificato($this->socio(), ['data_scadenza' => '2027-01-09']);              // valido, il giorno dopo
        $this->certificato($this->socio(), ['data_scadenza' => '2026-12-09']);              // in scadenza, scade oggi
        $this->certificato($this->socio(), ['data_scadenza' => '2026-12-08']);              // scaduto ieri
        $this->socio();                                                                     // mancante
        $this->certificato($this->socio(), ['data_scadenza' => '2027-06-01', 'verificato_at' => null]); // da verificare
        $misto = $this->socio();                                                            // verificato scaduto + nuovo da verificare
        $this->certificato($misto, ['data_scadenza' => '2026-10-01', 'verificato_at' => now()->subYear()]);
        $this->certificato($misto, ['data_scadenza' => '2027-10-01', 'verificato_at' => null]);
        $rinnovato = $this->socio();                                                        // verificato valido + più recente da verificare
        $this->certificato($rinnovato, ['data_scadenza' => '2027-03-01', 'verificato_at' => now()->subMonth()]);
        $this->certificato($rinnovato, ['data_scadenza' => '2027-12-01', 'verificato_at' => null]);
        $this->certificato($this->socio(), ['data_scadenza' => '2027-05-01', 'sottotipo' => 'esenzione_under6']); // esente da dichiarazione
        $this->socio(['data_nascita' => '2022-03-01']);                                     // esente per età
        $this->socio(['data_nascita' => '2020-12-09']);                                     // 6 anni oggi: mancante
        $this->socio(['data_nascita' => '2020-12-10']);                                     // 6 anni domani: esente
        $this->certificato($this->socio(['data_nascita' => '2022-03-01']), ['data_scadenza' => '2026-11-01', 'sottotipo' => 'agonistico']); // agonista scaduto: esente
        $this->certificato($this->socio(['data_nascita' => '2022-03-01']), ['data_scadenza' => '2027-09-01', 'sottotipo' => 'agonistico', 'verificato_at' => null]); // agonista da verificare: esente
        $this->certificato($this->socio(['data_nascita' => '2022-03-01']), ['data_scadenza' => '2027-09-01', 'sottotipo' => 'agonistico']); // agonista valido: valido
        $this->certificato($this->socio(['data_nascita' => '2022-03-01']), ['data_scadenza' => '2027-01-01', 'sottotipo' => 'agonistico']); // agonista in scadenza
        $this->certificato($this->socio(['data_nascita' => '2022-03-01']), ['data_scadenza' => '2026-12-09', 'sottotipo' => 'agonistico']); // agonista che scade oggi: in scadenza
        $eliminato = $this->socio();                                                        // certificato nel cestino: mancante
        $this->certificato($eliminato, ['data_scadenza' => '2027-09-01'])->delete();
        $this->certificato($this->socio(['stato' => Socio::STATO_SOSPESO]), ['data_scadenza' => '2026-12-01']); // non attivo
        $altra = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $altra->id, 'stato' => Socio::STATO_ATTIVO]); // altro tenant

        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]));
        session(['associazione_id' => $this->associazione->id]);

        $certificati = app(CertificatiMedici::class);
        $asd = $this->asd();
        $elenco = $certificati->elenco($asd);

        DB::enableQueryLog();
        $aggregati = $certificati->conteggiAggregati($asd);
        $this->assertCount(1, DB::getQueryLog(), 'Una sola query per i conteggi');
        DB::disableQueryLog();

        $this->assertSame($certificati->conteggi($elenco), $aggregati);
        $this->assertSame([
            CertificatiMedici::STATO_VALIDO => 4,
            CertificatiMedici::STATO_IN_SCADENZA => 4,
            CertificatiMedici::STATO_SCADUTO => 1,
            CertificatiMedici::STATO_MANCANTE => 3,
            CertificatiMedici::STATO_DA_VERIFICARE => 2,
            CertificatiMedici::STATO_ESENTE => 5,
        ], $aggregati);

        // Da sistemare: stessi soci e stesso ordine dell'elenco filtrato
        $atteso = $elenco
            ->filter(fn (CertificatoSocio $r) => in_array($r->stato, [CertificatiMedici::STATO_SCADUTO, CertificatiMedici::STATO_IN_SCADENZA], true))
            ->sortBy(fn (CertificatoSocio $r) => $r->documento?->data_scadenza?->toDateString())
            ->map(fn (CertificatoSocio $r) => [$r->socio->id, $r->documento?->id, $r->stato])
            ->values()->all();
        $daSistemare = $certificati->daSistemare($asd, 10)
            ->map(fn (CertificatoSocio $r) => [$r->socio->id, $r->documento?->id, $r->stato])
            ->all();
        $this->assertSame($atteso, $daSistemare);
        $this->assertCount(2, $certificati->daSistemare($asd, 2));
    }
}
