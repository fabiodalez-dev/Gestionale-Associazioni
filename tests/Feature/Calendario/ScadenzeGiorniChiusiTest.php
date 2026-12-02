<?php

namespace Tests\Feature\Calendario;

use App\Models\Account;
use App\Models\Chiusura;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Scadenza;
use App\Models\Sede;
use App\Models\SmtpSetting;
use App\Models\Tessera;
use App\Notifications\Rinnovi\PromemoriaRinnovoNotification;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Pagamenti\PaymentService;
use App\Services\Rinnovi\AperturaAnnoService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Prenotazioni\PrenotazioneServiceSpia;
use Tests\Feature\Rinnovi\RinnoviTestCase;

/**
 * Scadenze nei giorni chiusi (#35): le scadenze calcolate slittano al
 * primo giorno aperto (stessa ora), i solleciti non partono nei giorni
 * chiusi e le date inserite a mano restano com'erano, con un avviso.
 */
class ScadenzeGiorniChiusiTest extends RinnoviTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
    }

    private function usaCalendario(CalendarioAperture $calendario): void
    {
        $this->app->instance(CalendarioAperture::class, $calendario);
    }

    public function test_slitta_se_chiuso_mantiene_l_ora(): void
    {
        $this->usaCalendario(CalendarioChiusureFinto::chiusoLaDomenica());
        $calendario = app(CalendarioAperture::class);

        $this->assertSame('2026-11-16 18:30', $calendario->slittaSeChiuso(CarbonImmutable::parse('2026-11-15 18:30'))->format('Y-m-d H:i'));
        $this->assertSame('2026-11-14 18:30', $calendario->slittaSeChiuso(CarbonImmutable::parse('2026-11-14 18:30'))->format('Y-m-d H:i'));
    }

    public function test_promozione_del_24_dicembre_scade_il_27_alle_10(): void
    {
        $this->travelTo('2026-12-24 10:00:00');
        $service = new PrenotazioneServiceSpia;
        $evento = Evento::factory()->pubblicato()->conCapienza(1)->aPagamento(15.0)->create([
            'associazione_id' => $this->associazione->id,
            'data_evento' => now()->addWeeks(2),
        ]);
        $primo = Account::factory()->create(['associazione_id' => $evento->associazione_id]);
        $secondo = Account::factory()->create(['associazione_id' => $evento->associazione_id]);

        $prima = $service->crea($primo, $evento, 1);
        $inCoda = $service->crea($secondo, $evento, 1);
        $service->annulla($prima, $primo);

        // 24 ore dopo è Natale, poi Santo Stefano: il 27 (domenica) è aperto
        $this->assertSame(
            '2026-12-27 10:00:00',
            Prenotazione::allTenants()->findOrFail($inCoda->id)->scadenza_pagamento_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_promozione_usa_la_sede_dell_evento(): void
    {
        $this->travelTo('2026-11-13 10:00:00'); // venerdì: +24h = sabato 14
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Chiusa il sabato']);
        $this->usaCalendario(new CalendarioChiusureFinto(fn (CarbonImmutable $g, ?string $s) => $s === $sede->id && $g->isWeekend() ? 'Weekend' : null));

        $service = new PrenotazioneServiceSpia;
        $evento = Evento::factory()->pubblicato()->conCapienza(1)->aPagamento(15.0)->create([
            'associazione_id' => $this->associazione->id,
            'sede_id' => $sede->id,
            'data_evento' => now()->addWeeks(2),
        ]);
        $primo = Account::factory()->create(['associazione_id' => $evento->associazione_id]);
        $secondo = Account::factory()->create(['associazione_id' => $evento->associazione_id]);
        $prima = $service->crea($primo, $evento, 1);
        $inCoda = $service->crea($secondo, $evento, 1);
        $service->annulla($prima, $primo);

        $this->assertSame('2026-11-16 10:00', Prenotazione::allTenants()->findOrFail($inCoda->id)->scadenza_pagamento_at->format('Y-m-d H:i'));
    }

    public function test_apertura_anno_con_la_sede_chiusa_il_31_dicembre(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'descrizione' => 'Inventario', 'dal' => '2026-12-31', 'al' => '2026-12-31']);
        $inSede = $this->creaSocio(['stato' => 'Attivo', 'sede_id' => $sede->id]);
        $senzaSede = $this->creaSocio(['stato' => 'Attivo', 'sede_id' => null]);

        $create = app(AperturaAnnoService::class)->apri($this->associazione, 2026);

        $this->assertSame(2, $create);
        // 31/12 chiuso per la sede, 1/1 Capodanno: si arriva al 2 gennaio
        $this->assertSame('2027-01-02', Quota::allTenants()->where('socio_id', $inSede->id)->sole()->data_scadenza->toDateString());
        $this->assertSame('2026-12-31', Quota::allTenants()->where('socio_id', $senzaSede->id)->sole()->data_scadenza->toDateString());
    }

    public function test_quota_creata_da_altri_flussi_slitta(): void
    {
        $this->travelTo('2026-03-10 09:00:00');
        $this->usaCalendario(new CalendarioChiusureFinto(fn (CarbonImmutable $g) => $g->toDateString() === '2026-12-31' ? 'Chiuso' : null));
        $socio = $this->creaSocio(['stato' => 'Attivo']);

        $quota = PaymentService::createQuotaForSocio($socio, 20.0, null, 'Quota Associativa', 2026);

        $this->assertSame('2027-01-01', $quota->data_scadenza->toDateString());
    }

    public function test_il_sollecito_non_parte_di_domenica_e_parte_il_lunedi(): void
    {
        $this->usaCalendario(CalendarioChiusureFinto::chiusoLaDomenica());
        SmtpSetting::create([
            'associazione_id' => $this->associazione->id,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente',
            'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls',
            'from_email' => 'noreply@example.com', 'from_name' => 'Associazione Test', 'max_per_hour' => 100,
        ]);
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $socio = $this->creaSocio(['stato' => 'Attivo', 'email' => 'socio@example.com']);
        Tessera::factory()->create([
            'socio_id' => $socio->id, 'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva', 'data_scadenza' => '2026-11-25',
        ]);

        $this->travelTo('2026-11-15 08:00:00'); // domenica
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(0, EmailQueue::allTenants()->count());

        $this->travelTo('2026-11-16 08:00:00'); // lunedì
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(1, EmailQueue::allTenants()->where('template_codice', 'scadenza_tessera')->count());
    }

    public function test_promemoria_rinnovo_saltato_nel_giorno_chiuso_e_recuperato_dopo(): void
    {
        Notification::fake();
        $this->usaCalendario(CalendarioChiusureFinto::chiusoLaDomenica());
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        Tessera::factory()->create([
            'socio_id' => $socio->id, 'associazione_id' => $this->associazione->id,
            'data_scadenza' => '2026-11-25',
        ]);

        $this->travelTo('2026-11-15 08:00:00');
        $this->artisan('rinnovi:promemoria')->assertSuccessful();
        Notification::assertNothingSent();

        $this->travelTo('2026-11-16 08:00:00');
        $this->artisan('rinnovi:promemoria')->assertSuccessful();
        Notification::assertSentTo($socio, PromemoriaRinnovoNotification::class);
    }

    private function chiusuraNatalizia(): void
    {
        Chiusura::create(['associazione_id' => $this->associazione->id, 'descrizione' => 'Chiusura natalizia', 'dal' => '2026-12-24', 'al' => '2027-01-06']);
    }

    public function test_inizio_chiusura_precedente(): void
    {
        $this->chiusuraNatalizia();
        $calendario = app(CalendarioAperture::class);

        $this->assertSame('2026-12-24', $calendario->inizioChiusuraPrecedente(CarbonImmutable::parse('2027-01-07 08:00'), null, $this->associazione->id)->toDateString());
        // Ieri aperto: si parte da oggi
        $this->assertSame('2026-12-23', $calendario->inizioChiusuraPrecedente(CarbonImmutable::parse('2026-12-23 08:00'), null, $this->associazione->id)->toDateString());
    }

    public function test_promemoria_rinnovo_recupera_le_tessere_scadute_durante_la_chiusura(): void
    {
        Notification::fake();
        $this->chiusuraNatalizia();
        $this->associazione->update(['promemoria_rinnovo_config' => [30, 7, 1]]);
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        $tessera = Tessera::factory()->create([
            'socio_id' => $socio->id, 'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva', 'data_scadenza' => '2026-12-31',
        ]);

        // 23/12: 8 giorni alla scadenza, parte lo step 30
        $this->travelTo('2026-12-23 08:00:00');
        $this->artisan('rinnovi:promemoria')->assertSuccessful();
        Notification::assertSentToTimes($socio, PromemoriaRinnovoNotification::class, 1);

        // 07/01: primo giorno aperto, la tessera è scaduta durante la chiusura
        $this->travelTo('2027-01-07 08:00:00');
        $this->artisan('rinnovi:promemoria')->assertSuccessful();
        Notification::assertSentToTimes($socio, PromemoriaRinnovoNotification::class, 2);
        Notification::assertSentTo($socio, PromemoriaRinnovoNotification::class, fn ($n) => $n->tessera->id === $tessera->id && $n->step === 1);
    }

    public function test_sollecito_tessera_recupera_le_scadenze_della_chiusura(): void
    {
        $this->chiusuraNatalizia();
        SmtpSetting::create([
            'associazione_id' => $this->associazione->id,
            'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente',
            'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls',
            'from_email' => 'noreply@example.com', 'from_name' => 'Associazione Test', 'max_per_hour' => 100,
        ]);
        DefaultEmailTemplates::seedFor($this->associazione->id);
        $durante = $this->creaSocio(['stato' => 'Attivo', 'email' => 'durante@example.com']);
        $prima = $this->creaSocio(['stato' => 'Attivo', 'email' => 'prima@example.com']);
        Tessera::factory()->create(['socio_id' => $durante->id, 'associazione_id' => $this->associazione->id, 'stato' => 'Attiva', 'data_scadenza' => '2026-12-31']);
        Tessera::factory()->create(['socio_id' => $prima->id, 'associazione_id' => $this->associazione->id, 'stato' => 'Attiva', 'data_scadenza' => '2026-12-20']);

        $this->travelTo('2027-01-07 08:00:00');
        $this->artisan('emails:send-reminders')->assertSuccessful();

        $destinatari = EmailQueue::allTenants()->where('template_codice', 'scadenza_tessera')->pluck('to_email')->all();
        $this->assertSame(['durante@example.com'], $destinatari);
    }

    public function test_data_manuale_resta_invariata_e_compare_l_avviso(): void
    {
        $this->travelTo('2026-11-10 09:00:00');
        $socio = $this->creaSocio(['stato' => 'Attivo']);

        $this->actingAs($this->admin)->post(route('quote.store'), [
            'socio_id' => $socio->id, 'anno' => 2026, 'importo' => '20.00',
            'data_scadenza' => '2026-12-25', 'tipo' => 'Quota Associativa',
        ])->assertRedirect(route('quote.index'))
            ->assertSessionHas('success')
            ->assertSessionHas('warning', fn (string $avviso) => str_contains($avviso, '25/12/2026') && str_contains($avviso, 'Natale') && str_contains($avviso, 'domenica 27 dicembre 2026'));

        $this->assertSame('2026-12-25', Quota::allTenants()->sole()->data_scadenza->toDateString());

        // Giorno aperto: nessun avviso
        $this->actingAs($this->admin)->post(route('quote.store'), [
            'socio_id' => $socio->id, 'anno' => 2027, 'importo' => '20.00',
            'data_scadenza' => '2027-01-15', 'tipo' => 'Quota Associativa',
        ])->assertSessionMissing('warning');
    }

    public function test_scadenzario_avvisa_senza_spostare_la_data(): void
    {
        $this->travelTo('2026-11-10 09:00:00');

        $this->actingAs($this->admin)->post(route('scadenze.store'), [
            'titolo' => 'Rendiconto', 'data_scadenza' => '2026-08-15',
            'tipo_scadenza' => 'Generale', 'priorita' => 'Media', 'stato' => Scadenza::STATO_ATTIVA, 'promemoria_giorni' => 7,
        ])->assertSessionHas('warning', fn (string $avviso) => str_contains($avviso, 'Ferragosto'));

        $this->assertSame('2026-08-15', Scadenza::allTenants()->sole()->data_scadenza->toDateString());
    }
}
