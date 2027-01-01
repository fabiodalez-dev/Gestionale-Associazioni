<?php

namespace Tests\Feature\Rinnovi;

use App\Models\Associazione;
use App\Models\Chiusura;
use App\Models\EmailQueue;
use App\Models\Quota;
use App\Models\Sede;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Quote\TermineQuota;
use App\Services\Rinnovi\AperturaAnnoService;
use App\Services\Rinnovi\RinnovoService;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;

/** Termini di pagamento della quota scelti dall'associazione (#286). */
class TermineQuotaTest extends RinnoviTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-10 10:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /** @param  array<string, mixed>  $scelte */
    private function termini(array $scelte): TermineQuota
    {
        $this->associazione->tesseramento()->aggiorna($scelte);

        return app(TermineQuota::class);
    }

    private function scadenza(Socio $socio, int $anno): string
    {
        return Quota::allTenants()->where('socio_id', $socio->id)->where('anno', $anno)->sole()->data_scadenza->toDateString();
    }

    public function test_senza_scelte_non_cambia_niente(): void
    {
        $termine = $this->termini([]);
        $this->assertNull($termine->ammissione($this->associazione));
        $this->assertNull($termine->rinnovo($this->associazione, 2027));
        $this->assertSame('31/12/2027', $termine->regolaRinnovo($this->associazione, 2027));
        $this->assertSame('la fine dell\'anno della quota', $termine->regolaAmmissione($this->associazione));
    }

    public function test_termine_dei_nuovi_soci(): void
    {
        $termine = $this->termini(['quota_giorni_ammissione' => 30]);
        $this->assertSame('2026-12-10', $termine->ammissione($this->associazione));
        $this->assertSame('2026-12-05', $termine->ammissione($this->associazione, null, '2026-11-05'));
        // Il termine contato dalla delibera è già passato: si riparte da oggi
        $this->assertSame('2026-12-10', $termine->ammissione($this->associazione, null, '2026-09-01'));

        // Data calcolata in un giorno chiuso per la sede: slitta
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        Chiusura::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'descrizione' => 'Inventario', 'dal' => '2026-12-10', 'al' => '2026-12-10']);
        $this->assertSame('2026-12-11', app(TermineQuota::class)->ammissione($this->associazione, $sede->id));
    }

    public function test_termine_dei_rinnovi_dentro_l_anno_sociale(): void
    {
        $termine = $this->termini(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 3]);
        $this->assertSame('2027-03-31', $termine->rinnovo($this->associazione, 2027));
        // Termine già passato e nessun termine per i nuovi soci: come sempre, fine dell'anno
        $this->assertNull($termine->rinnovo($this->associazione, 2026));
        $this->termini(['quota_giorni_ammissione' => 15]);
        $this->assertSame('2026-11-25', $termine->rinnovo($this->associazione, 2026));

        // Anno dal 15 ottobre: il 31 marzo cade nell'anno solare dopo, il 30 novembre no
        $this->termini(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_SOCIALE, 'anno_sociale_giorno' => 15, 'anno_sociale_mese' => 10]);
        $this->assertSame('2027-03-31', $termine->rinnovo($this->associazione, 2026));
        $this->termini(['quota_rinnovo_giorno' => 30, 'quota_rinnovo_mese' => 11]);
        $this->assertSame('2026-11-30', $termine->rinnovo($this->associazione, 2026));
    }

    public function test_apertura_anno_con_il_termine_o_con_una_data_scritta(): void
    {
        $this->termini(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 3]);
        $primo = $this->creaSocio(['stato' => 'Attivo']);
        $this->get(route('apertura-anno.index', ['anno' => 2027]))->assertOk()->assertSee('Se la lasci vuota: 31/03/2027');
        $this->post(route('apertura-anno.genera'), ['anno' => 2027, 'scadenza' => ''])->assertSessionHas('success')->assertSessionMissing('warning');
        $this->assertSame('2027-03-31', $this->scadenza($primo, 2027));

        $secondo = $this->creaSocio(['stato' => 'Attivo']);
        $this->post(route('apertura-anno.genera'), ['anno' => 2027, 'scadenza' => '2026-11-09'])->assertSessionHasErrors('scadenza');
        // Natale è chiuso: la data scritta resta, con l'avviso
        $this->post(route('apertura-anno.genera'), ['anno' => 2027, 'scadenza' => '2026-12-25'])->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertSame('2026-12-25', $this->scadenza($secondo, 2027));
    }

    public function test_il_comando_accetta_la_scadenza(): void
    {
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        $this->artisan('rinnovi:apri-anno', ['anno' => 2027, '--scadenza' => 'marzo'])->assertFailed();
        $this->artisan('rinnovi:apri-anno', ['anno' => 2027, '--scadenza' => '2026-01-01'])->assertFailed();
        $this->assertSame(0, Quota::allTenants()->count());
        $this->artisan('rinnovi:apri-anno', ['anno' => 2027, '--scadenza' => '2027-02-15'])->assertSuccessful();
        $this->assertSame('2027-02-15', $this->scadenza($socio, 2027));

        $this->termini(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 3]);
        $altro = $this->creaSocio(['stato' => 'Attivo']);
        $this->artisan('rinnovi:apri-anno', ['anno' => 2027])->assertSuccessful();
        $this->assertSame('2027-03-31', $this->scadenza($altro, 2027));
    }

    public function test_rinnovo_online_e_campagna_usano_lo_stesso_termine(): void
    {
        $this->termini(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 3, 'quota_giorni_ammissione' => 20]);
        $this->travelTo('2027-01-10 10:00:00');
        $puntuale = $this->creaSocio(['stato' => 'Attivo']);
        app(RinnovoService::class)->quotaPerRinnovo($puntuale, 2027);
        $this->assertSame('2027-03-31', $this->scadenza($puntuale, 2027));

        $this->travelTo('2027-04-10 10:00:00');
        $tardi = $this->creaSocio(['stato' => 'Attivo']);
        app(RinnovoService::class)->quotaPerRinnovo($tardi, 2027);
        $this->assertSame('2027-04-30', $this->scadenza($tardi, 2027));
    }

    public function test_conferma_del_pagamento_di_una_preiscrizione(): void
    {
        $this->termini(['quota_giorni_ammissione' => 30]);
        $socio = $this->creaSocio(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);
        $this->post(route('soci.conferma-pagamento', $socio), ['importo' => '20.00', 'metodo' => 'contanti', 'tipo' => 'Quota Associativa'])->assertSessionHas('success');
        $this->assertSame('2026-12-10', $this->scadenza($socio, 2026));
    }

    public function test_il_promemoria_non_segue_subito_il_benvenuto(): void
    {
        SmtpSetting::create(['associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente', 'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls', 'from_email' => 'noreply@example.com', 'from_name' => 'Associazione Test', 'max_per_hour' => 100]);
        DefaultEmailTemplates::seedFor($this->associazione->id);
        // Anche senza termini nelle impostazioni: la data si può scrivere a mano
        $quota = fn (int $giorni): Quota => Quota::factory()->create(['socio_id' => $this->creaSocio(['stato' => 'Attivo', 'email' => "entro{$giorni}@example.com"])->id, 'associazione_id' => $this->associazione->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays($giorni)->toDateString()]);
        $quota(28);
        $quota(5);
        $inviate = fn (): array => EmailQueue::allTenants()->where('template_codice', 'scadenza_quota')->orderBy('to_email')->pluck('to_email')->all();

        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(['entro5@example.com'], $inviate());

        // Si contano i giorni, non le ore: creata il 10 alle 10, il 17 alle 6 è passata una settimana
        $this->travelTo('2026-11-16 10:00:00');
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(['entro5@example.com'], $inviate());
        $this->travelTo('2026-11-17 06:00:00');
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(['entro28@example.com', 'entro5@example.com'], $inviate());
    }

    public function test_le_scelte_si_salvano_dalle_impostazioni(): void
    {
        $salva = fn (array $dati) => $this->post(route('configurazioni.tesseramento'), $dati + ['tipo_scadenza_default' => 'solare', 'giorni_notifica_scadenza' => 30]);
        $scelte = function (): array {
            $t = Associazione::query()->findOrFail($this->associazione->id)->tesseramento();

            return [$t->quota_giorni_ammissione, $t->quota_rinnovo_giorno, $t->quota_rinnovo_mese];
        };
        $this->assertSame([0, null, null], $scelte());
        $salva(['quota_giorni_ammissione' => 30, 'quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 3])->assertSessionHasNoErrors();
        $this->assertSame([30, 31, 3], $scelte());
        $this->get(route('configurazioni.index', ['section' => 'tesseramento']))->assertOk()->assertSee('Entro quando si paga la quota associativa');

        $salva(['quota_giorni_ammissione' => 400])->assertSessionHasErrors('quota_giorni_ammissione');
        $salva(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => ''])->assertSessionHasErrors('quota_rinnovo_mese');
        $salva(['quota_rinnovo_giorno' => '', 'quota_rinnovo_mese' => 3])->assertSessionHasErrors('quota_rinnovo_giorno');
        $salva(['quota_rinnovo_giorno' => 31, 'quota_rinnovo_mese' => 4])->assertSessionHasErrors('quota_rinnovo_giorno');
        // Chi salva senza questi campi non li perde; vuoti tornano a fine anno
        $salva([])->assertSessionHasNoErrors();
        $this->assertSame([30, 31, 3], $scelte());
        $salva(['quota_giorni_ammissione' => 0, 'quota_rinnovo_giorno' => '', 'quota_rinnovo_mese' => ''])->assertSessionHasNoErrors();
        $this->assertSame([0, null, null], $scelte());
    }

    public function test_apri_senza_termine_resta_a_fine_anno(): void
    {
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        $this->assertSame(1, app(AperturaAnnoService::class)->apri($this->associazione, 2027));
        $this->assertSame('2027-12-31', $this->scadenza($socio, 2027));
    }

    public function test_il_comando_rifiuta_un_anno_fuori_dai_limiti(): void
    {
        $this->creaSocio(['stato' => 'Attivo']);
        foreach ([1999, 2101] as $anno) {
            $this->artisan('rinnovi:apri-anno', ['anno' => $anno])->expectsOutputToContain("Anno non valido: {$anno}")->assertFailed();
        }
        $this->assertSame(0, Quota::allTenants()->count());
        foreach ([2000, 2100] as $anno) {
            $this->artisan('rinnovi:apri-anno', ['anno' => $anno, '--dry-run' => true])->assertSuccessful();
        }
    }

    public function test_senza_un_associazione_scelta_l_apertura_dell_anno_non_parte(): void
    {
        $super = Utente::factory()->superAdmin()->create();
        $this->flushSession();
        $this->actingAs($super);
        $this->get(route('apertura-anno.index'))->assertRedirect(route('dashboard'))->assertSessionHas('warning', 'Seleziona prima un\'associazione.');
        $this->post(route('apertura-anno.genera'), ['anno' => 2027])->assertRedirect(route('dashboard'))->assertSessionHas('warning');
        $this->assertSame(0, Quota::allTenants()->count());
    }

    public function test_il_29_febbraio_non_e_un_termine(): void
    {
        $dati = ['tipo_scadenza_default' => 'solare', 'giorni_notifica_scadenza' => 30];
        foreach ([[29, 2, 'Il 29 febbraio non si può scegliere: c\'è solo negli anni bisestili.'], [31, 4, 'Questo giorno non esiste nel mese scelto.']] as [$giorno, $mese, $messaggio]) {
            $this->post(route('configurazioni.tesseramento'), $dati + ['quota_rinnovo_giorno' => $giorno, 'quota_rinnovo_mese' => $mese])->assertSessionHasErrors(['quota_rinnovo_giorno' => $messaggio]);
        }
        $this->post(route('configurazioni.tesseramento'), $dati + ['quota_rinnovo_giorno' => 28, 'quota_rinnovo_mese' => 2])->assertSessionHasNoErrors();
        $this->assertSame([28, 2], [$this->associazione->fresh()->tesseramento()->quota_rinnovo_giorno, $this->associazione->fresh()->tesseramento()->quota_rinnovo_mese]);
    }

    public function test_il_pagamento_si_conferma_solo_a_chi_lo_aspetta(): void
    {
        $socio = $this->creaSocio(['stato' => 'Attivo']);
        $this->post(route('soci.conferma-pagamento', $socio), ['importo' => 25, 'metodo' => 'contanti'])->assertSessionHas('error', 'Socio non trovato o stato non valido.');
        $this->assertSame(0, Quota::allTenants()->count());
    }

    public function test_il_termine_si_spiega_in_ogni_caso(): void
    {
        $regola = fn (): string => app(TermineQuota::class)->regolaAmmissione(Associazione::query()->findOrFail($this->associazione->id));
        $this->termini(['tipo_scadenza_default' => 'annuale']);
        $this->assertSame('un anno da oggi', $regola());
        $this->termini(['quota_giorni_ammissione' => 1]);
        $this->assertStringStartsWith('un giorno dalla delibera', $regola());
        $this->termini(['quota_giorni_ammissione' => 2]);
        $this->assertStringStartsWith('2 giorni dalla delibera', $regola());
    }

    public function test_i_giorni_ai_bordi_dell_anno_e_una_data_a_meta(): void
    {
        $salva = fn (mixed $giorno, mixed $mese) => $this->post(route('configurazioni.tesseramento'), ['tipo_scadenza_default' => 'solare', 'giorni_notifica_scadenza' => 30, 'quota_rinnovo_giorno' => $giorno, 'quota_rinnovo_mese' => $mese]);
        foreach ([[1, 1], [31, 12], [31, 1]] as [$giorno, $mese]) {
            $salva($giorno, $mese)->assertSessionHasNoErrors();
        }
        foreach ([[32, 1], [0, 1]] as [$giorno, $mese]) {
            $salva($giorno, $mese)->assertSessionHasErrors('quota_rinnovo_giorno');
        }
        foreach ([[1, 13], [1, 0], [1, null]] as [$giorno, $mese]) {
            $salva($giorno, $mese)->assertSessionHasErrors('quota_rinnovo_mese');
        }
        $salva(null, 3)->assertSessionHasErrors('quota_rinnovo_giorno');
    }

    public function test_il_comando_accetta_oggi_ma_non_ieri(): void
    {
        $this->creaSocio(['stato' => 'Attivo']);
        $oggi = now('Europe/Rome');
        $apri = fn (string $data) => $this->artisan('rinnovi:apri-anno', ['anno' => 2027, '--associazione' => $this->associazione->id, '--scadenza' => $data]);
        $ieri = $oggi->copy()->subDay()->toDateString();
        $apri($ieri)->expectsOutput("Scadenza non valida: {$ieri}. Scrivila come 2027-03-31, da oggi in poi.")->assertFailed();
        $apri('31/03/2027')->assertFailed();
        $this->assertSame(0, Quota::allTenants()->count());
        $apri($oggi->toDateString())->assertSuccessful();
        $this->assertSame($oggi->toDateString(), Quota::allTenants()->sole()->data_scadenza->toDateString());
    }

    public function test_il_promemoria_subito_solo_entro_sette_giorni(): void
    {
        SmtpSetting::create(['associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.example.com', 'smtp_port' => 587, 'smtp_user' => 'utente', 'smtp_pass_encrypted' => 'segretissima', 'smtp_encryption' => 'tls', 'from_email' => 'noreply@example.com', 'from_name' => 'Associazione Test', 'max_per_hour' => 100]);
        DefaultEmailTemplates::seedFor($this->associazione->id);
        foreach ([7, 8] as $giorni) {
            Quota::factory()->create(['socio_id' => $this->creaSocio(['stato' => 'Attivo', 'email' => "entro{$giorni}@example.com"])->id, 'associazione_id' => $this->associazione->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays($giorni)->toDateString()]);
        }
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(['entro7@example.com'], EmailQueue::allTenants()->where('template_codice', 'scadenza_quota')->pluck('to_email')->all());
    }
}
