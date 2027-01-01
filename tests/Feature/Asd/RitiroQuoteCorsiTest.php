<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Carnet;
use App\Models\CarnetMovimento;
use App\Models\Corso;
use App\Models\IscrizioneCorso;
use App\Models\PagamentoDaVerificare;
use App\Models\PianoAbbonamento;
use App\Models\Quota;
use App\Models\ServizioCorso;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CarnetService;
use App\Services\Asd\CorsiService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\AnnulloQuota;
use App\Services\Quote\CalcoloQuota;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — ritiro da un corso e annullo di un carnet: le quote non
 * pagate che scadono da oggi in poi, di periodi non ancora cominciati, si
 * eliminano; restano quelle pagate (anche online), quelle già scadute e
 * quelle di periodi già cominciati. Una riattivazione addebita di nuovo
 * quello che il ritiro aveva tolto, una volta sola.
 */
class RitiroQuoteCorsiTest extends TestCase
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
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function corsoDaSettembre(array $attributi = []): Corso
    {
        return $this->corso($attributi + ['data_inizio' => '2026-09-01', 'data_fine' => '2027-06-30']);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function piano(array $attributi = []): PianoAbbonamento
    {
        return PianoAbbonamento::query()->withoutGlobalScopes()->create($attributi + [
            'associazione_id' => $this->associazione->id,
            'nome' => 'Trimestre',
            'tipo' => PianoAbbonamento::TIPO_PERIODO,
            'durata_mesi' => 3,
            'prezzo' => 90,
        ]);
    }

    /** @return Collection<int, Quota> */
    private function quoteDi(Socio $socio): Collection
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->orderBy('data_scadenza')->get();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function paga(Quota $quota, array $extra = []): void
    {
        $quota->forceFill($extra + ['stato' => Quota::STATO_PAGATA, 'data_pagamento' => OraItaliana::oggi()->toDateString()])->save();
    }

    public function test_una_rata_annullata_non_si_genera_di_nuovo_alla_riattivazione(): void
    {
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corsoDaSettembre(), $socio, $this->piano(['rate' => 3, 'rate_ogni_mesi' => 1]));
        $quote = $this->quoteDi($socio);
        $this->assertCount(3, $quote);
        $annullata = $quote->last();
        $this->assertNull(app(AnnulloQuota::class)->annulla($annullata, 'Sconto', $this->admin));

        app(CorsiService::class)->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
        app(CorsiService::class)->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);

        $scadenze = $this->quoteDi($socio)->map(fn (Quota $q): string => $q->data_scadenza->toDateString());
        $this->assertCount(2, $scadenze);
        $this->assertNotContains($annullata->data_scadenza->toDateString(), $scadenze);
    }

    public function test_il_ritiro_elimina_le_rate_future_non_pagate_e_tiene_pagate_e_scadute(): void
    {
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano(['rate' => 3, 'rate_ogni_mesi' => 1]));
        [$prima, $seconda, $terza] = $this->quoteDi($socio)->all();
        $this->paga($prima);

        // Un mese e mezzo dopo: la seconda rata è scaduta, la terza no
        Carbon::setTestNow('2026-07-20 09:00:00');
        app(CorsiService::class)->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $rimaste = $this->quoteDi($socio);
        $this->assertSame([$prima->id, $seconda->id], $rimaste->pluck('id')->all());
        $this->assertNull(Quota::allTenants()->find($terza->id));
        $iscrizione->refresh();
        $this->assertSame(IscrizioneCorso::STATO_RITIRATA, $iscrizione->stato);
        $this->assertSame($prima->id, $iscrizione->quota_id);
        // Resta addebitata: una riattivazione non genera altre quote
        $this->assertNotNull($iscrizione->attivata_at);
    }

    public function test_una_quota_pagata_online_o_con_scadenza_oggi_segue_le_regole(): void
    {
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano(['rate' => 2, 'rate_ogni_mesi' => 1]));
        [$prima, $seconda] = $this->quoteDi($socio)->all();
        // Pagamento online appena registrato dal gateway, data non ancora scritta
        $prima->forceFill(['gateway_transaction_id' => 'pi_123'])->save();

        app(CorsiService::class)->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $this->assertNotNull(Quota::allTenants()->find($prima->id));
        $this->assertNull(Quota::allTenants()->find($seconda->id));
    }

    public function test_senza_quote_rimaste_la_riattivazione_addebita_di_nuovo(): void
    {
        $socio = $this->socio();
        $corsi = app(CorsiService::class);
        // Il corso non è ancora cominciato: la quota unica si toglie
        $iscrizione = $corsi->iscrivi($this->corsoDaSettembre(), $socio, $this->piano());
        $this->assertCount(1, $this->quoteDi($socio));

        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
        $this->assertCount(0, $this->quoteDi($socio));
        $this->assertNull($iscrizione->fresh()->quota_id);
        $this->assertNull($iscrizione->fresh()->attivata_at);

        Carbon::setTestNow('2026-09-01 09:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);

        $quote = $this->quoteDi($socio);
        $this->assertCount(1, $quote);
        $this->assertSame('90.00', (string) $quote[0]->importo);
        $this->assertSame('2026-09-01', $iscrizione->fresh()->data_inizio->toDateString());
    }

    public function test_il_ritiro_promuove_ancora_il_primo_in_lista_d_attesa(): void
    {
        $corso = $this->corsoDaSettembre(['capienza' => 1]);
        $piano = $this->piano();
        $primo = $this->socio('Primo');
        $atteso = $this->socio('Atteso');
        $corsi = app(CorsiService::class);
        $iscrizione = $corsi->iscrivi($corso, $primo, $piano);
        $inAttesa = $corsi->iscrivi($corso, $atteso, $piano);
        $this->assertSame(IscrizioneCorso::STATO_LISTA_ATTESA, $inAttesa->stato);

        $promossa = $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame($inAttesa->id, $promossa?->id);
        $this->assertCount(0, $this->quoteDi($primo));
        $this->assertCount(1, $this->quoteDi($atteso));
    }

    public function test_il_ritiro_dalla_scheda_del_corso_lo_dice(): void
    {
        $corso = $this->corsoDaSettembre();
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio, $this->piano());

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->put(route('corsi.iscrizioni.update', [$corso, $iscrizione]), ['stato' => IscrizioneCorso::STATO_RITIRATA])
            ->assertRedirect(route('corsi.show', $corso))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'Eliminata 1 quota non pagata'));

        $this->assertCount(0, $this->quoteDi($socio));
    }

    public function test_l_annullo_del_carnet_elimina_la_quota_non_pagata(): void
    {
        $socio = $this->socio();
        $piano = $this->piano(['nome' => '10 ingressi', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'durata_mesi' => null, 'ingressi' => 10, 'prezzo' => 80]);
        $carnet = app(CarnetService::class)->acquista($socio, $piano);
        $this->assertNotNull($carnet->quota_id);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('carnet.annulla', $carnet))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'quota non ancora pagata'));

        $carnet->refresh();
        $this->assertSame(Carnet::STATO_ANNULLATO, $carnet->stato);
        $this->assertNull($carnet->quota_id);
        $this->assertCount(0, $this->quoteDi($socio));
    }

    public function test_l_annullo_del_carnet_tiene_la_quota_pagata_o_scaduta(): void
    {
        $piano = $this->piano(['nome' => '10 ingressi', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'durata_mesi' => null, 'ingressi' => 10, 'prezzo' => 80]);
        $pagato = app(CarnetService::class)->acquista($this->socio('Pagante'), $piano);
        $this->paga(Quota::allTenants()->findOrFail($pagato->quota_id));
        $scaduto = app(CarnetService::class)->acquista($this->socio('Ritardatario'), $piano);

        Carbon::setTestNow('2026-08-01 09:00:00');
        $this->assertSame(0, app(CarnetService::class)->annulla($pagato));
        $this->assertSame(0, app(CarnetService::class)->annulla($scaduto));

        $this->assertNotNull(Quota::allTenants()->find($pagato->quota_id));
        $this->assertNotNull(Quota::allTenants()->find($scaduto->quota_id));
    }

    public function test_il_ritiro_non_toglie_una_quota_con_un_pagamento_online_in_corso(): void
    {
        $socio = $this->socio();
        $iscrizione = app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano(['rate' => 3, 'rate_ogni_mesi' => 1]));
        [$conCheckout, $pagamentoFallito, $soloLink] = $this->quoteDi($socio)->all();
        // Pagina del gateway aperta: il pagamento può ancora arrivare
        CalcoloQuota::checkoutAperto($conCheckout);
        CalcoloQuota::checkoutFallito($pagamentoFallito, (string) CalcoloQuota::checkoutAperto($pagamentoFallito));
        // Un link mandato per email e mai aperto non trattiene la quota
        app(PaymentService::class)->generatePaymentToken($soloLink);

        app(CorsiService::class)->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame([$conCheckout->id], Quota::allTenants()->whereIn('id', [$conCheckout->id, $pagamentoFallito->id, $soloLink->id])->pluck('id')->all());
    }

    public function test_un_pagamento_online_per_una_quota_eliminata_resta_da_verificare(): void
    {
        $socio = $this->socio();
        app(CorsiService::class)->iscrivi($this->corso(), $socio, $this->piano());
        $quota = $this->quoteDi($socio)->first();
        $quotaId = $quota->id;
        $quota->delete();

        $pagamenti = app(PaymentService::class);
        $this->assertTrue($pagamenti->onPaymentCompleted($quotaId, $this->associazione->id, 'stripe', 'pi_orfano', 90.0));
        // Replay del webhook: nessun doppione
        $this->assertTrue($pagamenti->onPaymentCompleted($quotaId, $this->associazione->id, 'stripe', 'pi_orfano', 90.0));

        $record = PagamentoDaVerificare::query()->withoutGlobalScopes()->where('transaction_id', 'pi_orfano')->sole();
        $this->assertSame(PagamentoDaVerificare::STATO_DA_VERIFICARE, $record->stato);
        $this->assertNull($record->quota_id);
        $this->assertSame($this->associazione->id, $record->associazione_id);
        $this->assertSame('90.00', (string) $record->importo);
        $this->assertStringContainsString('non esiste più', (string) $record->nota);
    }

    public function test_la_riattivazione_dopo_il_ritiro_addebita_i_mesi_mancanti_una_volta_sola(): void
    {
        $socio = $this->socio();
        $corsi = app(CorsiService::class);
        $piano = $this->piano(['nome' => 'Mensile', 'durata_mesi' => 1, 'prezzo' => 40, 'fatturazione' => PianoAbbonamento::FATTURAZIONE_MENSILE]);
        $iscrizione = $corsi->iscrivi($this->corsoDaSettembre(), $socio, $piano);
        $quote = $this->quoteDi($socio);
        $this->assertCount(10, $quote);
        $this->paga($quote[0]);
        $this->paga($quote[1]);

        // Ritiro il 10 novembre: novembre è cominciato e resta dovuto
        Carbon::setTestNow('2026-11-10 09:00:00');
        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
        $this->assertSame(7, $corsi->quoteTolteAlRitiro());
        $this->assertCount(3, $this->quoteDi($socio));

        // Riattivazione il 1° dicembre: dicembre–giugno, 7 × 40 = 280 €
        Carbon::setTestNow('2026-12-01 09:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $quote = $this->quoteDi($socio);
        $this->assertCount(10, $quote);
        $this->assertSame('400.00', number_format((float) $quote->sum('importo'), 2, '.', ''));
        $this->assertStringEndsWith('dicembre 2026', (string) $quote[3]->tipo);
        $this->assertNull($iscrizione->fresh()->quote_tolte_al_ritiro);

        // Sospensione e ripresa: niente di nuovo da addebitare
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_SOSPESA);
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        // Un secondo ritiro e una seconda riattivazione: nessun doppione
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_RITIRATA);
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertCount(10, $this->quoteDi($socio));
        $this->assertSame('400.00', number_format((float) $this->quoteDi($socio)->sum('importo'), 2, '.', ''));
    }

    public function test_la_riattivazione_dopo_il_ritiro_addebita_di_nuovo_le_rate_tolte(): void
    {
        $socio = $this->socio();
        $corsi = app(CorsiService::class);
        $iscrizione = $corsi->iscrivi($this->corsoDaSettembre(), $socio, $this->piano(['rate' => 3, 'rate_ogni_mesi' => 1]));
        $rate = $this->quoteDi($socio);
        $this->assertSame(['2026-09-01', '2026-10-01', '2026-11-02'], $rate->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all());
        $this->paga($rate[0]);

        Carbon::setTestNow('2026-09-15 09:00:00');
        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
        $this->assertCount(1, $this->quoteDi($socio));

        Carbon::setTestNow('2026-10-15 09:00:00');
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $quote = $this->quoteDi($socio);
        $this->assertCount(3, $quote);
        $this->assertSame('90.00', number_format((float) $quote->sum('importo'), 2, '.', ''));
        // La rata passata scade oggi, l'altra alla sua data
        $this->assertSame(['2026-09-01', '2026-10-15', '2026-11-02'], $quote->map(fn (Quota $q) => $q->data_scadenza->toDateString())->all());
        $this->assertStringContainsString('rata 2/3', (string) $quote[1]->tipo);
    }

    public function test_il_ritiro_tiene_la_quota_unica_di_un_corso_gia_cominciato(): void
    {
        $socio = $this->socio();
        $corsi = app(CorsiService::class);
        $iscrizione = $corsi->iscrivi($this->corso(['data_inizio' => '2026-06-01', 'data_fine' => '2026-08-31']), $socio, $this->piano());

        $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);

        $this->assertSame(0, $corsi->quoteTolteAlRitiro());
        $this->assertCount(1, $this->quoteDi($socio));
        $this->assertNotNull($iscrizione->fresh()->attivata_at);
    }

    public function test_l_annullo_di_un_carnet_gia_usato_tiene_la_quota_e_lo_dice(): void
    {
        $socio = $this->socio();
        $piano = $this->piano(['nome' => '10 ingressi', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'durata_mesi' => null, 'ingressi' => 10, 'prezzo' => 80]);
        $carnet = app(CarnetService::class)->acquista($socio, $piano);
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $carnet->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
        ]);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->post(route('carnet.annulla', $carnet))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'La quota resta da pagare: 1 ingresso è già stato usato.'));

        $this->assertSame(Carnet::STATO_ANNULLATO, $carnet->fresh()->stato);
        $this->assertNotNull(Quota::allTenants()->find($carnet->quota_id));

        // Un ingresso stornato non conta: quel carnet non è stato usato
        $altro = app(CarnetService::class)->acquista($this->socio('Stornato'), $piano);
        $usato = CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $altro->id,
            'tipo' => CarnetMovimento::TIPO_SCALO,
            'quantita' => -1,
        ]);
        CarnetMovimento::query()->withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id,
            'carnet_id' => $altro->id,
            'tipo' => CarnetMovimento::TIPO_STORNO,
            'quantita' => 1,
            'storno_di_id' => $usato->id,
        ]);
        $this->assertSame(1, app(CarnetService::class)->annulla($altro));
    }

    public function test_senza_quota_o_senza_piano_la_riattivazione_non_si_rompe(): void
    {
        $corsi = app(CorsiService::class);
        $ritirata = function (Socio $socio) use ($corsi): IscrizioneCorso {
            $iscrizione = $corsi->iscrivi($this->corsoDaSettembre(), $socio, $this->piano(['rate' => 3, 'rate_ogni_mesi' => 1]));
            // Paga la seconda e si ritira prima dell'inizio: le altre si tolgono e l'iscrizione resta legata a quella pagata
            $this->paga($this->quoteDi($socio)[1]);
            $corsi->cambiaStato($iscrizione, IscrizioneCorso::STATO_RITIRATA);
            $this->assertSame($this->quoteDi($socio)->sole()->id, $iscrizione->fresh()->quota_id);

            return $iscrizione->fresh();
        };

        // Senza più il piano né il legame con la quota pagata, le quote tolte tornano con il loro importo e la prima si lega all'iscrizione
        $socio = $this->socio();
        $iscrizione = $ritirata($socio);
        $iscrizione->forceFill(['piano_id' => null, 'quota_id' => null])->save();
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $quote = $this->quoteDi($socio);
        $this->assertSame([3, '90.00'], [$quote->count(), number_format((float) $quote->sum('importo'), 2, '.', '')]);
        $this->assertSame($quote[0]->id, $iscrizione->fresh()->quota_id);

        // Chi non deve pagare non si trova quote nuove
        $gratis = $this->socio('Verdi');
        $iscrizione = $ritirata($gratis);
        $iscrizione->forceFill(['genera_quota' => false])->save();
        $corsi->cambiaStato($iscrizione->fresh(), IscrizioneCorso::STATO_ATTIVA);
        $this->assertCount(1, $this->quoteDi($gratis));
        $this->assertNull($iscrizione->fresh()->quote_tolte_al_ritiro);
    }

    public function test_con_un_carnet_gratuito_la_quota_dei_servizi_resta_legata_all_iscrizione(): void
    {
        $corso = $this->corsoDaSettembre();
        $divisa = ServizioCorso::query()->withoutGlobalScopes()->create(['associazione_id' => $this->associazione->id, 'corso_id' => $corso->id, 'nome' => 'Divisa', 'prezzo' => 15, 'per_periodo' => false, 'attivo' => true]);
        $piano = $this->piano(['nome' => 'Prova gratuita', 'tipo' => PianoAbbonamento::TIPO_CARNET, 'ingressi' => 3, 'prezzo' => 0]);
        $iscrizione = app(CorsiService::class)->iscrivi($corso, $socio = $this->socio(), $piano, servizi: [$divisa->id]);
        $quota = $this->quoteDi($socio)->sole();
        $this->assertSame(['15.00', $quota->id], [(string) $quota->importo, $iscrizione->fresh()->quota_id]);
    }
}
