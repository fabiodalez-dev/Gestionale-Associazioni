<?php

namespace Tests\Feature\SpaziRisorse;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Movimento;
use App\Models\PrenotazioneSpazio;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Utente;
use App\Notifications\SpaziRisorse\PrenotazioneSpazioNotification;
use App\Services\Economia\PrimaNotaService;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Spazi prenotati dai soci: orari, regole, pagamento, annullo, approvazione.
 */
class PrenotazioneSociTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Spazio $spazio;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        // Martedì, le 11 in Italia
        Carbon::setTestNow('2027-02-02 10:00:00');
        Notification::fake();
        $this->associazione = Associazione::factory()->create();
        $this->socio = $this->nuovoSocio();
        $this->spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Campo', 'prenotabile_soci' => true,
            'soci_dalle' => '09:00', 'soci_alle' => '13:30', 'soci_durata' => 60, 'soci_anticipo_giorni' => 14, 'soci_ore_annullo' => 24]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $altro */
    private function nuovoSocio(array $altro = []): Socio
    {
        return Socio::factory()->create($altro + ['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1990-01-01', 'password_hash' => 'Password-di-prova-1']);
    }

    private function prenota(string $inizio, ?Socio $socio = null): TestResponse
    {
        return $this->actingAs($socio ?? $this->socio, 'socio')->post("/area-soci/spazi/{$this->spazio->id}", ['inizio' => $inizio]);
    }

    private function sua(?Socio $socio = null): PrenotazioneSpazio
    {
        return PrenotazioneSpazio::query()->withoutGlobalScopes()->where('socio_id', ($socio ?? $this->socio)->id)->latest('dal')->firstOrFail();
    }

    private function comeSegreteria(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    private function assertAvvisi(string $esito, int $quanti): void
    {
        $this->assertCount($quanti, Notification::sent(new AnonymousNotifiable, PrenotazioneSpazioNotification::class, fn (PrenotazioneSpazioNotification $n): bool => $n->esito === $esito), $esito);
    }

    public function test_orari_liberi_e_occupati(): void
    {
        PrenotazioneSpazio::factory()->create(['associazione_id' => $this->associazione->id, 'spazio_id' => $this->spazio->id, 'titolo' => 'Riservatissimo', 'dal' => '2027-02-03 09:30', 'al' => '2027-02-03 10:30']);
        Evento::factory()->create(['associazione_id' => $this->associazione->id, 'spazio_id' => $this->spazio->id, 'data_evento' => '2027-02-03 11:15', 'data_fine' => null]);

        $this->actingAs($this->socio, 'socio')->get('/area-soci/spazi')->assertOk()->assertSee('Campo');
        $this->get("/area-soci/spazi/{$this->spazio->id}")->assertOk()->assertSee('12:00–13:00')->assertDontSee('13:00–14:00')->assertDontSee('Riservatissimo');

        // Occupato dalla segreteria, dall'evento senza fine, già passato (le 11 in Italia), fuori orario
        foreach (['2027-02-03 09:00', '2027-02-03 10:00', '2027-02-03 11:00', '2027-02-02 11:00', '2027-02-03 13:00', '2027-02-03 12:15', 'domani'] as $inizio) {
            $this->prenota($inizio)->assertSessionHasErrors('inizio');
        }
        // La rotta accetta dieci richieste al minuto
        Carbon::setTestNow(now()->addMinutes(2));
        $this->prenota('2027-02-02 12:00')->assertSessionHasNoErrors();
        $this->prenota('2027-02-03 12:00')->assertSessionHasNoErrors();
        $this->prenota('2027-02-16 09:00')->assertSessionHasNoErrors();
        $this->prenota('2027-02-17 09:00')->assertSessionHasErrors('inizio');
    }

    public function test_due_soci_sullo_stesso_orario_ne_passa_uno(): void
    {
        $altro = $this->nuovoSocio();
        $this->prenota('2027-02-04 09:00')->assertRedirect(route('area-soci.spazi'))->assertSessionHasNoErrors();
        $this->prenota('2027-02-04 09:00', $altro)->assertSessionHasErrors('inizio');
        $this->assertSame(1, PrenotazioneSpazio::query()->withoutGlobalScopes()->count());
        $this->assertAvvisi(PrenotazioneSpazio::STATO_CONFERMATA, 1);

        $this->comeSegreteria();
        $this->post('/spazi/prenotazioni', ['spazio_id' => $this->spazio->id, 'titolo' => 'Riunione', 'dal' => '2027-02-04T09:30', 'al' => '2027-02-04T10:00'])->assertSessionHasErrors('dal');
        $this->delete("/spazi/{$this->spazio->id}")->assertSessionHas('error');
        $this->assertModelExists($this->spazio);
    }

    public function test_giorni_scelti_chiusura_e_limite_settimanale(): void
    {
        // Solo mercoledì e lunedì
        $this->spazio->update(['soci_giorni' => [1, 3], 'soci_max_settimana' => 2, 'soci_anticipo_giorni' => 90]);
        $this->prenota('2027-02-04 09:00')->assertSessionHasErrors('inizio');
        $this->prenota('2027-02-03 09:00')->assertSessionHasNoErrors();
        $this->prenota('2027-02-03 10:00')->assertSessionHasNoErrors();
        $this->prenota('2027-02-03 11:00')->assertSessionHasErrors('inizio');
        // La settimana dopo riparte; Pasquetta è chiuso
        $this->prenota('2027-02-08 09:00')->assertSessionHasNoErrors();
        $this->prenota('2027-03-29 09:00')->assertSessionHasErrors('inizio');
        $this->get("/area-soci/spazi/{$this->spazio->id}?settimana=2027-03-29")->assertOk()->assertSee('Chiuso:');
        // Una annullata non conta
        $this->delete('/area-soci/spazi/prenotazioni/'.PrenotazioneSpazio::query()->withoutGlobalScopes()->where('dal', '2027-02-03 10:00:00')->sole()->id)->assertSessionHas('error');
        Carbon::setTestNow('2027-02-01 08:00:00');
        $this->delete('/area-soci/spazi/prenotazioni/'.PrenotazioneSpazio::query()->withoutGlobalScopes()->where('dal', '2027-02-03 10:00:00')->sole()->id)->assertSessionHas('success');
        $this->prenota('2027-02-03 10:00')->assertSessionHasNoErrors();
    }

    public function test_annullo_entro_il_termine_e_solo_delle_proprie(): void
    {
        $this->prenota('2027-02-04 09:00');
        $url = "/area-soci/spazi/prenotazioni/{$this->sua()->id}";
        $this->actingAs($this->nuovoSocio(), 'socio')->delete($url)->assertNotFound();

        // 24 ore prima, ora italiana: le 9 del 3 febbraio sono le 8 UTC
        Carbon::setTestNow('2027-02-03 08:01:00');
        $this->actingAs($this->socio, 'socio')->delete($url)->assertSessionHas('error');
        $this->assertSame(PrenotazioneSpazio::STATO_CONFERMATA, $this->sua()->stato);
        Carbon::setTestNow('2027-02-03 07:59:00');
        $this->delete($url)->assertSessionHas('success');
        $this->assertSame(PrenotazioneSpazio::STATO_ANNULLATA, $this->sua()->stato);
        $this->prenota('2027-02-04 09:00', $this->nuovoSocio())->assertSessionHasNoErrors();
    }

    public function test_quota_non_pagata_libera_l_orario_e_quella_pagata_va_in_prima_nota(): void
    {
        $this->spazio->update(['soci_tariffa' => 15, 'soci_ore_pagamento' => 6]);
        $altro = $this->nuovoSocio();
        $this->prenota('2027-02-08 09:00');
        $this->prenota('2027-02-08 10:00', $altro);
        $quota = $this->sua()->quota()->withoutGlobalScopes()->sole();
        $this->assertSame([Quota::CATEGORIA_SPAZIO, '15.00', '2027-02-08'], [$quota->categoria, $quota->importo, $quota->data_scadenza->toDateString()]);
        $this->assertTrue($quota->hasValidPaymentToken());
        $this->actingAs($this->socio, 'socio')->get('/area-soci/spazi')->assertSee('Paga ora')->assertSee('Da pagare entro il 02/02/2027 17:00');
        // Annullata dalla segreteria: non c'è più niente da pagare
        $quota->forceFill(['annullata_at' => now()])->save();
        $this->get('/area-soci/spazi')->assertOk()->assertDontSee('Paga ora')->assertDontSee('Da pagare entro');
        $quota->forceFill(['annullata_at' => null])->save();

        $pagata = $this->sua($altro)->quota()->withoutGlobalScopes()->sole();
        $pagata->forceFill(['stato' => Quota::STATO_PAGATA, 'data_pagamento' => '2027-02-02', 'metodo_pagamento' => 'contanti'])->save();
        app(PrimaNotaService::class)->registraIncassoQuotaBestEffort($pagata->id);
        $this->assertSame(PrimaNotaService::CATEGORIA_SPAZI, Movimento::query()->withoutGlobalScopes()->where('origine_id', $pagata->id)->sole()->categoria()->withoutGlobalScopes()->sole()->nome);

        // Con un pagamento aperto poco prima del termine si aspetta un giorno
        Carbon::setTestNow('2027-02-02 15:30:00');
        CalcoloQuota::checkoutAperto($quota);
        Carbon::setTestNow('2027-02-03 12:00:00');
        $this->artisan('spazi:prenotazioni')->assertSuccessful();
        $this->assertSame(PrenotazioneSpazio::STATO_CONFERMATA, $this->sua()->stato);
        Carbon::setTestNow('2027-02-03 17:00:00');
        $this->artisan('spazi:prenotazioni')->assertSuccessful();
        $this->assertSame([PrenotazioneSpazio::STATO_ANNULLATA, null], [$this->sua()->stato, $this->sua()->quota_id]);
        $this->assertModelMissing($quota);
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_LIBERATA, 1);
        $this->assertSame([PrenotazioneSpazio::STATO_CONFERMATA, null], [$this->sua($altro)->stato, $this->sua($altro)->paga_entro]);

        // Annullata dopo il pagamento: la quota resta e la segreteria la vede
        $this->actingAs($altro, 'socio')->delete("/area-soci/spazi/prenotazioni/{$this->sua($altro)->id}")->assertSessionHas('success');
        $this->assertModelExists($pagata);
        $this->comeSegreteria();
        $this->get('/spazi/prenotazioni')->assertOk()->assertSee('Annullata, da rimborsare');
        Carbon::setTestNow('2027-03-01 09:00:00');
        $this->get('/spazi/prenotazioni')->assertOk()->assertSee('Annullata, da rimborsare');
        // Una prenotazione annullata non si sposta
        $id = $this->sua($altro)->id;
        $this->put("/spazi/prenotazioni/{$id}", ['spazio_id' => $this->spazio->id, 'titolo' => 'Prova', 'dal' => '2027-03-05T10:00', 'al' => '2027-03-05T11:00'])->assertSessionHasErrors('dal');
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_SPOSTATA, 0);
        $rimborso = "/spazi/prenotazioni/{$id}/rimborsata";
        $this->put($rimborso)->assertSessionHas('success');
        $this->put($rimborso)->assertSessionHas('error');
        $this->get('/spazi/prenotazioni')->assertOk()->assertDontSee('Annullata, da rimborsare');
    }

    public function test_pagata_l_orario_non_si_libera_piu_da_solo(): void
    {
        $this->spazio->update(['soci_tariffa' => 15, 'soci_ore_pagamento' => 24]);
        $this->prenota('2027-02-08 09:00');
        $quota = $this->sua()->quota()->withoutGlobalScopes()->sole();
        $this->assertNotNull($this->sua()->paga_entro);
        $this->assertTrue(app(PaymentService::class)->onPaymentCompleted($quota->id, $quota->associazione_id, 'stripe', 'pi_1'));
        $this->assertNull($this->sua()->paga_entro);
        // Tolto l'incasso, la quota è di nuovo da pagare ma l'orario resta
        $quota->fresh()->forceFill(['data_pagamento' => null, 'gateway_transaction_id' => null, 'stato' => Quota::STATO_DA_PAGARE])->save();
        Carbon::setTestNow('2027-02-07 12:00:00');
        $this->artisan('spazi:prenotazioni')->assertSuccessful();
        $this->assertSame(PrenotazioneSpazio::STATO_CONFERMATA, $this->sua()->stato);
        $this->assertStringContainsString('la prenotazione di '.$this->spazio->nome, (string) $this->sua()->nomeAttivita());
        foreach (PrenotazioneSpazio::CHIUSI as $chiusa) {
            $this->assertNull($this->sua()->forceFill(['stato' => $chiusa])->nomeAttivita());
        }
    }

    public function test_annullo_con_il_link_aperto_chiude_il_link_e_poi_toglie_la_quota(): void
    {
        $this->spazio->update(['soci_tariffa' => 15]);
        $this->prenota('2027-02-08 09:00');
        $quota = $this->sua()->quota()->withoutGlobalScopes()->sole();
        $this->assertNull($this->sua()->paga_entro);
        CalcoloQuota::checkoutAperto($quota);
        $this->delete("/area-soci/spazi/prenotazioni/{$this->sua()->id}")->assertSessionHas('success');
        $this->assertFalse($quota->fresh()->hasValidPaymentToken());
        $this->artisan('spazi:prenotazioni');
        $this->assertModelExists($quota);
        Carbon::setTestNow('2027-02-03 11:00:00');
        $this->artisan('spazi:prenotazioni');
        $this->assertModelMissing($quota);
    }

    public function test_approvazione_della_segreteria_e_spostamento(): void
    {
        $this->spazio->update(['soci_approvazione' => true, 'soci_tariffa' => 10]);
        $altro = $this->nuovoSocio();
        $this->prenota('2027-02-08 09:00');
        $this->prenota('2027-02-08 09:00', $altro)->assertSessionHasErrors('inizio');
        $this->prenota('2027-02-08 10:00', $altro);
        $this->assertSame([PrenotazioneSpazio::STATO_IN_APPROVAZIONE, null], [$this->sua()->stato, $this->sua()->quota_id]);
        // Il prezzo resta quello della richiesta
        $this->spazio->update(['soci_tariffa' => 50]);

        $this->comeSegreteria();
        $this->get('/spazi/prenotazioni')->assertOk()->assertSee('Da approvare')->assertSee($this->socio->cognome);
        $this->put("/spazi/prenotazioni/{$this->sua()->id}/richiesta", ['esito' => 'approva'])->assertSessionHas('success');
        $this->put("/spazi/prenotazioni/{$this->sua()->id}/richiesta", ['esito' => 'rifiuta'])->assertSessionHas('error');
        $this->put("/spazi/prenotazioni/{$this->sua($altro)->id}/richiesta", ['esito' => 'rifiuta'])->assertSessionHas('success');
        $this->assertSame('10.00', $this->sua()->quota()->withoutGlobalScopes()->sole()->importo);
        $this->assertSame(PrenotazioneSpazio::STATO_ANNULLATA, $this->sua($altro)->stato);
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_RIFIUTATA, 1);

        $this->put("/spazi/prenotazioni/{$this->sua()->id}", ['spazio_id' => $this->spazio->id, 'titolo' => 'Prenotazione di un socio', 'dal' => '2027-02-08T10:00', 'al' => '2027-02-08T11:00'])->assertSessionHasNoErrors();
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_SPOSTATA, 1);
        $this->put("/spazi/prenotazioni/{$this->sua()->id}", ['spazio_id' => $this->spazio->id, 'titolo' => 'Prenotazione di un socio', 'dal' => '2027-02-12T10:00', 'al' => '2027-02-12T11:00'])->assertSessionHasNoErrors();
        $quota = $this->sua()->quota()->withoutGlobalScopes()->sole();
        $this->assertSame(['2027-02-12', true, '2027-02-12 09:00:00'], [$quota->data_scadenza->toDateString(), str_contains($quota->tipo, '12/02/2027 10:00–11:00'), $quota->payment_token_expires->toDateTimeString()]);
        $this->delete("/spazi/prenotazioni/{$this->sua()->id}")->assertSessionHas('success');
        $this->assertSame(PrenotazioneSpazio::STATO_ANNULLATA, $this->sua()->stato);
        $this->assertAvvisi(PrenotazioneSpazio::STATO_ANNULLATA, 1);
    }

    public function test_orario_fino_a_mezzanotte_e_orario_non_pagato_subito_libero(): void
    {
        $this->comeSegreteria();
        $this->put("/spazi/{$this->spazio->id}", ['nome' => $this->spazio->nome, 'attivo' => '1', 'prenotabile_soci' => '1', 'soci_dalle' => '22:00', 'soci_alle' => '00:00',
            'soci_durata' => '60', 'soci_tariffa' => '15', 'soci_anticipo_giorni' => '30', 'soci_ore_annullo' => '0', 'soci_ore_pagamento' => '2'])->assertSessionHasNoErrors();
        $this->prenota('2027-02-04 23:00')->assertSessionHasNoErrors();
        $this->assertSame('04/02/2027 23:00–00:00', $this->sua()->quando());
        // Nessuno ha aperto il pagamento: passato il termine l'orario è di nuovo libero
        Carbon::setTestNow(now()->addHours(3));
        $this->artisan('spazi:prenotazioni')->assertSuccessful();
        $this->assertSame(PrenotazioneSpazio::STATO_ANNULLATA, $this->sua()->stato);
    }

    public function test_promemoria_una_volta_il_giorno_prima(): void
    {
        $this->prenota('2027-02-08 09:00');
        Carbon::setTestNow('2027-02-06 10:00:00');
        $this->artisan('spazi:prenotazioni');
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_PROMEMORIA, 0);
        Carbon::setTestNow('2027-02-07 10:00:00');
        $this->artisan('spazi:prenotazioni');
        $this->artisan('spazi:prenotazioni');
        $this->assertAvvisi(PrenotazioneSpazioNotification::ESITO_PROMEMORIA, 1);
    }

    public function test_solo_spazi_aperti_ai_soci_della_propria_associazione(): void
    {
        $chiuso = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ufficio']);
        $altrui = Spazio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Altrove', 'prenotabile_soci' => true, 'soci_dalle' => '09:00', 'soci_alle' => '12:00']);
        $this->actingAs($this->socio, 'socio')->get('/area-soci/spazi')->assertDontSee('Ufficio')->assertDontSee('Altrove');
        foreach ([$chiuso, $altrui] as $spazio) {
            $this->get("/area-soci/spazi/{$spazio->id}")->assertNotFound();
            $this->post("/area-soci/spazi/{$spazio->id}", ['inizio' => '2027-02-04 09:00'])->assertNotFound();
        }
        $this->prenota('2027-02-04 09:00', $this->nuovoSocio(['stato' => Socio::STATO_SOSPESO]))->assertSessionHasErrors('inizio');
    }

    public function test_la_segreteria_imposta_le_regole(): void
    {
        $this->comeSegreteria();
        $dati = ['nome' => 'Palestra', 'attivo' => '1', 'prenotabile_soci' => '1', 'soci_approvazione' => '0', 'soci_dalle' => '10:00', 'soci_alle' => '20:00', 'soci_giorni' => ['1', '5'],
            'soci_durata' => '90', 'soci_tariffa' => '12.50', 'soci_anticipo_giorni' => '20', 'soci_max_settimana' => '', 'soci_ore_annullo' => '12', 'soci_ore_pagamento' => '48', 'soci_natura' => 'commerciale'];
        $this->post('/spazi', ['soci_alle' => '09:00'] + $dati)->assertSessionHasErrors('soci_alle');
        $this->post('/spazi', ['soci_dalle' => ''] + $dati)->assertSessionHasErrors('soci_dalle');
        $this->post('/spazi', $dati)->assertSessionHasNoErrors();
        $spazio = Spazio::query()->withoutGlobalScopes()->where('nome', 'Palestra')->sole();
        $this->assertSame([[1, 5], 90, '12.50', null, 48, 'commerciale'], [$spazio->soci_giorni, $spazio->soci_durata, $spazio->soci_tariffa, $spazio->soci_max_settimana, $spazio->soci_ore_pagamento, $spazio->soci_natura]);
        $this->put("/spazi/{$spazio->id}", array_diff_key($dati, ['soci_giorni' => 1]))->assertSessionHasNoErrors();
        $this->assertNull($spazio->fresh()->soci_giorni);
        $this->get('/spazi')->assertOk()->assertSee('Anche i soci');
    }
}
