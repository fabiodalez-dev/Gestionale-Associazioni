<?php

namespace Tests\Feature\Email;

use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Email\DefaultEmailTemplates;
use App\Settings\BonificoSettings;
use App\Support\OraItaliana;

class EmailRemindersTest extends EmailTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Un martedì feriale fisso: nei giorni chiusi i promemoria non partono (#35)
        $this->travelTo('2026-11-10 09:00:00');
    }

    private function preparaTenant(): Socio
    {
        $this->configuraSmtp();
        DefaultEmailTemplates::seedFor($this->associazione->id);

        return Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'stato' => 'Attivo',
            'email' => 'socio@example.com',
        ]);
    }

    public function test_accoda_promemoria_per_tessera_in_scadenza_con_link_rinnovo(): void
    {
        $socio = $this->preparaTenant();

        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva',
            'data_scadenza' => OraItaliana::giorno()->addDays(10)->toDateString(),
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();

        $item = EmailQueue::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->where('template_codice', 'scadenza_tessera')
            ->first();

        $this->assertNotNull($item);
        $this->assertSame('socio@example.com', $item->to_email);
        // Data formattata d/m/Y nel corpo (uniformata rispetto al legacy)
        $this->assertStringContainsString(OraItaliana::giorno()->addDays(10)->format('d/m/Y'), $item->body_html);

        // Token di rinnovo generato con scadenza a 30 giorni
        $socio->refresh();
        $this->assertNotNull($socio->rinnovo_token);
        $this->assertNotNull($socio->rinnovo_token_expires);
    }

    public function test_non_accoda_duplicati_se_gia_in_coda_pending(): void
    {
        $socio = $this->preparaTenant();

        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva',
            'data_scadenza' => OraItaliana::giorno()->addDays(10)->toDateString(),
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->artisan('emails:send-reminders')->assertSuccessful();

        $this->assertSame(
            1,
            EmailQueue::allTenants()
                ->where('associazione_id', $this->associazione->id)
                ->where('template_codice', 'scadenza_tessera')
                ->count()
        );
    }

    public function test_accoda_promemoria_per_quota_non_pagata(): void
    {
        $socio = $this->preparaTenant();

        Quota::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'data_pagamento' => null,
            'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString(),
            'importo' => 25.50,
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();

        $item = EmailQueue::allTenants()
            ->where('associazione_id', $this->associazione->id)
            ->where('template_codice', 'scadenza_quota')
            ->first();

        $this->assertNotNull($item);
        $this->assertStringContainsString('25,50', $item->body_html);
        $this->assertStringNotContainsString('IBAN', $item->body_html);
    }

    public function test_il_promemoria_predefinito_dice_come_fare_il_bonifico(): void
    {
        $socio = $this->preparaTenant();
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456']);
        $quota = Quota::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString(), 'importo' => 25]);

        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertStringContainsString($quota->fresh()->codicePagamento(), EmailQueue::allTenants()->where('template_codice', 'scadenza_quota')->sole()->body_html);
    }

    public function test_quota_di_un_corso_non_genera_il_promemoria_della_quota(): void
    {
        $socio = $this->preparaTenant();

        // Modalità ASD (issue #83): corsi e carnet non sono la quota sociale
        Quota::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'data_pagamento' => null,
            'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString(),
            'importo' => 80,
            'categoria' => Quota::CATEGORIA_CORSO,
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();

        $this->assertSame(0, EmailQueue::allTenants()->where('template_codice', 'scadenza_quota')->count());
    }

    public function test_socio_opt_out_non_riceve_promemoria(): void
    {
        $socio = $this->preparaTenant();
        $socio->forceFill(['email_opt_out' => true])->save();

        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva',
            'data_scadenza' => OraItaliana::giorno()->addDays(10)->toDateString(),
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();

        $this->assertSame(0, EmailQueue::allTenants()->count());
    }

    public function test_toggle_disattivato_non_accoda_nulla(): void
    {
        $socio = $this->preparaTenant();
        $this->associazione->smtpSetting->update(['auto_scadenza_tessera' => false]);

        Tessera::factory()->create([
            'socio_id' => $socio->id,
            'associazione_id' => $this->associazione->id,
            'stato' => 'Attiva',
            'data_scadenza' => OraItaliana::giorno()->addDays(10)->toDateString(),
        ]);

        $this->artisan('emails:send-reminders')->assertSuccessful();

        $this->assertSame(0, EmailQueue::allTenants()->where('template_codice', 'scadenza_tessera')->count());
    }

    public function test_promemoria_delle_quote_spento_o_con_il_modello_disattivato(): void
    {
        $socio = $this->preparaTenant();
        Quota::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays(5)->toDateString()]);
        $accodate = function (): int {
            $this->artisan('emails:send-reminders')->assertSuccessful();

            return EmailQueue::allTenants()->where('template_codice', 'scadenza_quota')->count();
        };

        $this->associazione->smtpSetting->update(['auto_scadenza_quota' => false]);
        $this->assertSame(0, $accodate());
        $this->associazione->smtpSetting->update(['auto_scadenza_quota' => true]);
        $modello = EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->where('codice', 'scadenza_quota')->sole();
        $modello->update(['attivo' => false]);
        $this->assertSame(0, $accodate());
        $modello->update(['attivo' => true]);
        $this->assertSame(1, $accodate());
    }
}
