<?php

namespace Tests\Feature\Sistema;

use App\Models\Account;
use App\Models\Conto;
use App\Models\DistintaBonifici;
use App\Models\FatturaRicevuta;
use App\Models\PaymentGatewaySetting;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\RiduzioneQuota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Asd\ProlungaTessereStagione;
use App\Services\Dashboard\PanoramicaDashboard;
use App\Services\Economia\Scadenzario;
use App\Services\Operativita\AvvisiTopbar;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Rinnovi\RinnovoService;
use App\Services\Sepa\BonificiInUscita;
use App\Services\Tessere\TesseraQrService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\ModalitaAsd;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/**
 * Fra mezzanotte e le due in Italia il server, in UTC, è ancora al giorno
 * prima: quote, tessere e bonifici seguono il calendario italiano (#478).
 */
class OggiItalianoTest extends TestCase
{
    use ConfiguraTenantQuote;
    use ModalitaAsd;
    use RefreshDatabase;

    private Socio $socio;

    /** @return array<string, array{string, string}> istante UTC, giorno in Italia */
    public static function notti(): array
    {
        return ['ora legale' => ['2027-07-09 22:30:00', '2027-07-10'], 'ora solare' => ['2027-01-09 23:30:00', '2027-01-10']];
    }

    private function preparaNotte(string $istante): void
    {
        $this->travelTo($istante);
        $this->configuraTenant();
        $this->socio = $this->creaSocio(['cognome' => 'Nottini', 'stato' => Socio::STATO_ATTIVO, 'password_hash' => 'x']);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        session(['associazione_id' => $this->associazione->id]);
    }

    private function fra(string $oggi, int $giorni): string
    {
        return Carbon::parse($oggi)->addDays($giorni)->toDateString();
    }

    private function quota(string $scadenza): Quota
    {
        return $this->creaQuota($this->socio, ['importo' => 10, 'anno' => 2027, 'data_scadenza' => $scadenza, 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);
    }

    private function tessera(string $scadenza, ?Socio $socio = null, int $anno = 2027): Tessera
    {
        return Tessera::factory()->create(['socio_id' => ($socio ?? $this->socio)->id, 'anno_validita' => $anno, 'data_scadenza' => $scadenza, 'stato' => Tessera::STATO_ATTIVA]);
    }

    #[TestWith(['2027-07-09 21:59:59', '2027-07-09'])]
    #[TestWith(['2027-07-09 22:00:00', '2027-07-10'])]
    #[TestWith(['2027-01-09 22:59:59', '2027-01-09'])]
    #[TestWith(['2027-01-09 23:00:00', '2027-01-10'])]
    public function test_oggi_cambia_a_mezzanotte_in_italia(string $istante, string $giorno): void
    {
        $this->travelTo($istante);

        $this->assertSame($giorno.' 00:00:00 UTC', OraItaliana::oggi()->format('Y-m-d H:i:s T'));
        $this->assertTrue(OraItaliana::oggi()->equalTo(Carbon::parse($giorno)));
    }

    #[DataProvider('notti')]
    public function test_lo_stato_delle_quote_e_i_loro_numeri(string $istante, string $oggi): void
    {
        $this->preparaNotte($istante);
        $attesi = [-1 => Quota::STATO_SCADUTA, 0 => Quota::STATO_IN_SCADENZA, 30 => Quota::STATO_IN_SCADENZA, 31 => Quota::STATO_DA_PAGARE];
        foreach ($attesi as $giorni => $stato) {
            $quota = $this->quota($this->fra($oggi, $giorni));
            $this->assertSame($stato, $quota->statoCalcolato(), "fra {$giorni} giorni");
            $this->assertTrue(Quota::query()->conStato($stato)->whereKey($quota->id)->exists(), "fra {$giorni} giorni");
        }
        $this->assertSame(1, Quota::query()->conStato(Quota::STATO_SCADUTA)->count());

        $kpi = $this->get(route('quote.index', ['year' => 2027]))->assertOk()->viewData('kpi');
        $this->assertSame([10.0, 1], [$kpi['scadute'], $kpi['numero_scadute']]);
        $this->assertSame(1, app(AvvisiTopbar::class)->per($this->admin, true)->firstWhere('testo', 'quota scaduta non pagata')['n'] ?? null);
        $arretrati = app(Scadenzario::class)->arretrati($this->admin, Carbon::parse('2028-01-01'), 'quota');
        $this->assertSame([1, $oggi], [$arretrati['numero'], $arretrati['prima']->toDateString()]);
        // Anche la pagina senza filtri comincia da oggi: quella di ieri è fra gli arretrati, non fra le prossime
        $pagina = $this->get(route('scadenzario.index', ['tipo' => 'quota']))->assertOk();
        $this->assertSame([1, 3], [$pagina->viewData('arretrati')['numero'], $pagina->viewData('voci')->count()]);
        $this->get(route('scadenzario.index', ['tipo' => 'quota', 'dal' => 'non-una-data', 'al' => 'nemmeno']))->assertOk()->assertViewHas('arretrati', fn (array $a): bool => $a['numero'] === 1);

        // Nell'area soci la prossima è quella di oggi, non quella scaduta ieri
        $this->actingAs($this->socio, 'socio')->get(route('area-soci.dashboard'))->assertOk()
            ->assertViewHas('prossimaQuota', fn (Quota $q): bool => $q->data_scadenza->toDateString() === $oggi);
    }

    #[DataProvider('notti')]
    public function test_la_validita_delle_tessere(string $istante, string $oggi): void
    {
        $this->preparaNotte($istante);
        $scadutaIeri = $this->tessera($this->fra($oggi, -1));
        $altro = $this->creaSocio(['cognome' => 'Oggini', 'stato' => Socio::STATO_ATTIVO, 'password_hash' => 'x']);
        $finoAOggi = $this->tessera($oggi, $altro);
        $lontana = $this->tessera($this->fra($oggi, 31), $this->creaSocio(['stato' => Socio::STATO_ATTIVO]));

        $this->assertSame([false, true, Tessera::STATO_SCADUTA], [$scadutaIeri->isValida(), $scadutaIeri->isScadutaEffettiva(), $scadutaIeri->statoVisualizzato()]);
        $this->assertSame([true, false, Tessera::STATO_ATTIVA], [$finoAOggi->isValida(), $finoAOggi->isScadutaEffettiva(), $finoAOggi->statoVisualizzato()]);
        $this->assertEqualsCanonicalizing([$finoAOggi->id, $lontana->id], Tessera::query()->valide()->pluck('id')->all());
        $this->assertSame([$scadutaIeri->id], Tessera::query()->scaduteEffettive()->pluck('id')->all());
        $this->assertSame([$finoAOggi->id], Tessera::query()->inScadenza()->pluck('id')->all());

        // Chi inquadra il QR riceve la stessa risposta
        foreach ([[$scadutaIeri, false], [$finoAOggi, true]] as [$tessera, $valida]) {
            $this->getJson('/api/v1/tessere/verify?tessera_id='.$tessera->id.'&signature='.app(TesseraQrService::class)->signature($tessera))
                ->assertOk()->assertJsonPath('valid', $valida);
        }

        $this->assertSame(2, app(PanoramicaDashboard::class)->calcola($this->admin)['tesserati']);
        $this->get(route('soci.index', ['tessera_stato' => 'scadute']))->assertOk()->assertSee('Nottini')->assertSee('Scaduta')->assertDontSee('Oggini');
        $this->get(route('soci.index', ['tessera_stato' => 'attive']))->assertOk()->assertSee('Oggini')->assertDontSee('Nottini');
        $this->get(route('soci.show', $this->socio))->assertOk();
        $this->get(route('tessere.index', ['year' => 2027]))->assertOk();
        $this->get(route('dashboard'))->assertOk();

        foreach ([[$this->socio, $scadutaIeri, Tessera::STATO_SCADUTA, null], [$altro, $finoAOggi, 'In Scadenza', $finoAOggi->id]] as [$socio, $tessera, $stato, $conQr]) {
            $this->actingAs($socio, 'socio')->get(route('area-soci.tessere'))->assertOk()->assertViewHas('statiCalcolati', fn ($s): bool => $s[$tessera->id] === $stato);
            $this->get(route('area-soci.convenzioni'))->assertOk()->assertViewHas('tessera', fn (?Tessera $t): bool => $t?->id === $conQr);
        }
    }

    public function test_il_rinnovo_si_apre_e_si_chiude_con_il_giorno_italiano(): void
    {
        $this->preparaNotte('2027-07-09 22:30:00');
        $rinnovi = app(RinnovoService::class);
        foreach ([-1 => false, 0 => true, 30 => true, 31 => false] as $giorni => $atteso) {
            $socio = $this->creaSocio(['stato' => Socio::STATO_ATTIVO]);
            $this->tessera($this->fra('2027-07-10', $giorni), $socio);
            $this->assertSame($atteso, $rinnovi->puoRinnovare($socio), "fra {$giorni} giorni");
        }
    }

    /** Alle 00:30 del 1° gennaio la tessera vecchia non vale più, ma l'anno da rinnovare è già quello nuovo. */
    public function test_a_capodanno_il_rinnovo_non_sparisce(): void
    {
        $this->preparaNotte('2026-12-31 22:30:00');
        $this->tessera('2026-12-31', $this->socio, 2026);
        $rinnovi = app(RinnovoService::class);
        $this->assertSame([2026, 2027, true], [$rinnovi->annoCorrente($this->socio), $rinnovi->annoRinnovo($this->socio), $rinnovi->puoRinnovare($this->socio)]);

        $this->travelTo('2026-12-31 23:30:00');
        $this->assertSame([2027, 2027, true], [$rinnovi->annoCorrente($this->socio), $rinnovi->annoRinnovo($this->socio), $rinnovi->puoRinnovare($this->socio)]);
    }

    /** Una quota pagata alle 00:30 è pagata oggi, non ieri: cambia anche l'anno della ricevuta. */
    public function test_un_pagamento_dopo_mezzanotte_ha_la_data_italiana(): void
    {
        $this->preparaNotte('2026-12-31 23:30:00');
        PaymentGatewaySetting::factory()->create(['associazione_id' => $this->associazione->id, 'auto_attivazione_pagamento' => true]);
        $this->socio->update(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $quota = $this->creaQuota($this->socio, ['importo' => 10, 'anno' => 2027, 'tipo' => 'Quota Associativa', 'data_scadenza' => '2027-02-01', 'data_pagamento' => null, 'stato' => Quota::STATO_DA_PAGARE]);

        $this->assertTrue(app(PaymentService::class)->onPaymentCompleted($quota->id, $this->associazione->id, 'stripe', 'pi_capodanno'));
        $this->assertSame('2027-01-01', $quota->fresh()->data_pagamento->toDateString());
        $this->assertSame([Socio::STATO_ATTIVO, '2027-01-01'], [$this->socio->fresh()->stato, $this->socio->fresh()->data_iscrizione->toDateString()]);

        // Allo sportello, senza scrivere la data
        $altro = $this->creaSocio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $this->post(route('soci.conferma-pagamento', $altro), ['importo' => '25.00', 'metodo' => 'contanti'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(['2027-01-01', '2027-01-01'], [$altro->quote()->sole()->data_pagamento->toDateString(), $altro->fresh()->data_iscrizione->toDateString()]);

        // I moduli propongono la stessa data
        $this->quota('2027-02-01');
        $this->get(route('quote.index'))->assertOk()->assertSee('id="paymentDate" value="2027-01-01"', false);
        $this->get(route('soci.index'))->assertOk()->assertSee('name="data_pagamento" value="2027-01-01"', false);
        $this->quota('2027-03-01');
        $this->get(route('soci.show', $this->socio))->assertOk()->assertSee('name="payment_date" value="2027-01-01"', false);
    }

    /** Chi si iscrive o viene ammesso alle 00:30 è iscritto da oggi, e la sua tessera è emessa oggi. */
    public function test_chi_entra_dopo_mezzanotte_e_iscritto_dal_giorno_italiano(): void
    {
        config(['honeypot.enabled' => false]);
        $this->preparaNotte('2026-12-31 23:30:00');
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $iscritto = fn (string $email): ?string => Socio::query()->withoutGlobalScopes()->where('email', $email)->sole()->data_iscrizione?->toDateString();

        // Domanda approvata senza delibera, con la tessera; con la delibera vale la sua data
        foreach ([[['genera_tessera' => '1'], '2027-01-01', ['2027-01-01']], [['delibera_numero' => '3', 'delibera_data' => '2026-12-20', 'genera_quota' => '0'], '2026-12-20', []]] as [$dati, $atteso, $emesse]) {
            $domanda = RichiestaIscrizione::factory()->inAttesa()->conSocio($this->creaSocio(['stato' => Socio::STATO_IN_ATTESA]))->create(['associazione_id' => $this->associazione->id]);
            $this->post(route('richieste-iscrizione.approva', $domanda), $dati)->assertSessionHasNoErrors()->assertSessionHas('success');
            $this->assertSame($atteso, $domanda->socio->fresh()->data_iscrizione->toDateString());
            $this->assertSame($emesse, Tessera::query()->where('socio_id', $domanda->socio_id)->get()->map(fn (Tessera $t): string => $t->data_emissione->toDateString())->all());
        }

        // Da un account e dai due moduli pubblici
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'promosso@example.test']);
        $this->post(route('accounts.promuovi-socio', $account))->assertSessionHas('success');
        $this->post('/preiscrizione/'.$this->associazione->id, ['nome' => 'Pre', 'cognome' => 'Iscritto', 'email' => 'pre@example.test', 'privacy_consenso' => '1'])->assertSessionHasNoErrors();
        $dalSito = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'email' => 'sito@example.test']);
        $this->actingAs($dalSito, 'account')->post('/a/'.$this->associazione->slug.'/iscriviti', ['telefono' => '3331234567', 'codice_fiscale' => 'RSSMRA85T10A562S', 'data_nascita' => '1985-12-10', 'citta' => 'Milano'])->assertSessionHasNoErrors();
        $this->assertSame(array_fill(0, 3, '2027-01-01'), array_map($iscritto, ['promosso@example.test', 'pre@example.test', 'sito@example.test']));
    }

    public function test_la_riduzione_di_chi_entra_ad_anno_iniziato_parte_a_mezzanotte_in_italia(): void
    {
        $this->preparaNotte('2027-06-30 21:30:00');
        RiduzioneQuota::query()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Da luglio', 'tipo' => 'ingresso', 'parametri' => ['dal_mese' => 7], 'percentuale' => 50]);
        $this->associazione->update(['costo_tessera' => 20]);
        $importo = fn (): float => (float) app(CalcoloQuota::class)->ingresso($this->socio->fresh())['importo'];

        $this->assertSame(20.0, $importo());
        $this->travelTo('2027-06-30 22:30:00');
        $this->assertSame(10.0, $importo());
    }

    public function test_la_dashboard_scrive_il_mese_che_conta(): void
    {
        $this->preparaNotte('2027-01-31 22:30:00');
        $this->get(route('dashboard'))->assertOk()->assertSee('Nuovi soci (gennaio)');
        $this->travelTo('2027-01-31 23:30:00');
        $this->get(route('dashboard'))->assertOk()->assertSee('Nuovi soci (febbraio)');
    }

    public function test_una_stagione_finita_in_italia_non_riattiva_la_tessera(): void
    {
        $this->preparaNotte('2027-08-31 21:30:00');
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 9]);
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE]);
        $associazione = $this->associazione->fresh();
        $crea = fn (): Tessera => tap($this->tessera('2027-07-31', $this->creaSocio(['stato' => Socio::STATO_ATTIVO]), 2026))->update(['stato' => Tessera::STATO_SCADUTA]);

        // Alle 23:30 del 31 agosto la stagione vale ancora, alle 00:30 non più
        $prima = $crea();
        app(ProlungaTessereStagione::class)->prolunga($associazione);
        $this->assertSame([Tessera::STATO_ATTIVA, '2027-08-31'], [$prima->fresh()->stato, $prima->fresh()->data_scadenza->toDateString()]);

        $this->travelTo('2027-08-31 22:30:00');
        $dopo = $crea();
        app(ProlungaTessereStagione::class)->prolunga($associazione);
        $this->assertSame(Tessera::STATO_SCADUTA, $dopo->fresh()->stato);
    }

    #[DataProvider('notti')]
    public function test_la_distinta_dei_bonifici_accetta_il_giorno_italiano(string $istante, string $oggi): void
    {
        $this->preparaNotte($istante);
        $ieri = $this->fra($oggi, -1);
        $conto = Conto::create(['associazione_id' => $this->associazione->id, 'nome' => 'Banca', 'tipo' => 'banca', 'iban' => 'IT60X0542811101000000123456', 'saldo_iniziale' => 0, 'saldo_dal' => '2027-01-01']);
        FatturaRicevuta::create(['associazione_id' => $this->associazione->id, 'fornitore' => 'Tipografia', 'numero' => '12', 'data' => '2027-01-02', 'totale' => 122, 'iban' => 'DE89370400440532013000', 'scadenza' => $ieri]);
        $invia = fn (string $data) => $this->post(route('bonifici.store'), ['conto_id' => $conto->id, 'esecuzione_il' => $data, 'voci' => [app(BonificiInUscita::class)->daPagare()->sole()['valore']]]);

        $this->get(route('bonifici.index'))->assertOk()->assertSee('min="'.$oggi.'"', false)->assertSee('text-nowrap text-danger', false);
        $invia($ieri)->assertSessionHasErrors('esecuzione_il');
        $invia(Carbon::parse($oggi)->addYear()->toDateString())->assertSessionHasErrors('esecuzione_il');
        $invia($oggi)->assertSessionHasNoErrors();

        $distinta = DistintaBonifici::query()->sole();
        $this->assertSame($oggi, $distinta->nataIl());
        $this->get(route('bonifici.show', $distinta))->assertOk()->assertSee('min="'.$oggi.'" max="'.$oggi.'" value="'.$oggi.'"', false);

        // Il giorno di creazione in UTC è ieri: in Italia la distinta non c'era ancora
        $this->post(route('bonifici.esegui', $distinta), ['data' => $ieri])->assertSessionHasErrors('data');
        $this->post(route('bonifici.esegui', $distinta), ['data' => $this->fra($oggi, 1)])->assertSessionHasErrors('data');
        $this->post(route('bonifici.esegui', $distinta), ['data' => $oggi])->assertSessionHasNoErrors();
        $this->assertSame($oggi, $distinta->fresh()->eseguita_il?->toDateString());
    }

    public function test_senza_data_di_creazione_vale_il_giorno_dei_bonifici(): void
    {
        $this->assertSame('2027-03-11', (new DistintaBonifici(['esecuzione_il' => '2027-03-11']))->nataIl());
    }
}
