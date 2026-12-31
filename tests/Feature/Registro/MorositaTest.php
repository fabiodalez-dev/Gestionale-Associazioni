<?php

namespace Tests\Feature\Registro;

use App\Models\Associazione;
use App\Models\Cessazione;
use App\Models\Lettera;
use App\Models\PromemoriaInviato;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Economia\SollecitoQuotaNotification;
use App\Notifications\Registro\PreavvisoDecadenzaNotification;
use App\Services\Economia\SollecitoQuoteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/**
 * Decadenza per morosità: sollecito, preavviso per email o lettera, chi paga
 * esce, delibera cumulativa, tutto o niente, minorenni e isolamento.
 */
class MorositaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-05-10 09:00:00');
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        Notification::fake();
    }

    /** @param array<string, mixed> $dati */
    private function regole(array $dati = []): TestResponse
    {
        return $this->put(route('morosita.regole'), $dati + ['attiva' => 1, 'articolo' => 'art. 7', 'giorni_ritardo' => 60, 'giorni_termine' => 30]);
    }

    /** @param array<string, mixed> $socio */
    private function morosa(string $cognome, array $socio = [], bool $sollecitata = true, string $scadenza = '2027-01-31'): Quota
    {
        // Cognomi che i dati casuali non usano: nome dell'associazione e dell'operatore stanno in ogni pagina
        $persona = $this->creaSocio($socio + ['cognome' => $cognome, 'stato' => Socio::STATO_ATTIVO, 'data_nascita' => '1980-01-01', 'email' => strtolower($cognome).'@example.test']);
        $quota = $this->creaQuota($persona, ['anno' => 2027, 'importo' => 30, 'data_scadenza' => $scadenza, 'data_pagamento' => null]);
        if ($sollecitata) {
            PromemoriaInviato::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $persona->id, 'tipo' => SollecitoQuoteService::TIPO_SOLLECITO_QUOTA, 'step' => 2027, 'inviato_at' => now()->subMonth()]);
        }

        return $quota;
    }

    public function test_e_spenta_e_per_accenderla_serve_l_articolo_dello_statuto(): void
    {
        $quota = $this->morosa('Biancospino');
        $this->get(route('morosita.index'))->assertOk()->assertDontSee('Da avvisare');
        $this->post(route('morosita.avvisa'), ['quote' => [$quota->id]])->assertNotFound();
        $this->regole(['articolo' => ''])->assertSessionHasErrors('articolo');
        $this->regole()->assertSessionHasNoErrors();
        $this->morosa('Mai', sollecitata: false);
        $this->morosa('Recente', scadenza: '2027-04-30');
        $this->get(route('morosita.index'))->assertOk()->assertSee('Biancospino')->assertDontSee('Mai, quota')->assertDontSee('Recente');
    }

    public function test_conta_solo_il_sollecito_di_quella_quota(): void
    {
        $this->regole();
        $quota = $this->morosa('Biancospino', sollecitata: false);
        $divisa = $this->creaQuota($quota->socio, ['anno' => 2027, 'importo' => 20, 'categoria' => Quota::CATEGORIA_ALTRO, 'tipo' => 'Divisa', 'data_scadenza' => '2027-01-31', 'data_pagamento' => null]);
        $sollecita = fn (Quota $q): bool => app(SollecitoQuoteService::class)->invia($q);
        $this->assertTrue($sollecita($divisa));
        $this->get(route('morosita.index'))->assertOk()->assertDontSee('Biancospino, quota');
        $this->post(route('morosita.avvisa'), ['quote' => [$quota->id]])->assertSessionHasErrors('quote');
        $this->assertTrue($sollecita($quota));
        $this->post(route('morosita.avvisa'), ['quote' => [$quota->id]])->assertSessionHasNoErrors();
        $this->assertNotNull($quota->fresh()->preavviso_decadenza_il);
    }

    public function test_dal_preavviso_alla_delibera(): void
    {
        $this->regole();
        $conEmail = $this->morosa('Biancospino');
        $senzaEmail = $this->morosa('Nerofumo', ['email' => null]);
        $minorenne = $this->morosa('Verdemare', ['data_nascita' => '2015-01-01', 'tutore_nome' => 'Anna Verdi', 'tutore_email' => 'anna@example.test']);
        $pagante = $this->morosa('Rossi');
        $tutte = [$conEmail->id, $senzaEmail->id, $minorenne->id, $pagante->id];

        $this->post(route('morosita.avvisa'), ['quote' => $tutte])->assertSessionHas('success');
        Notification::assertSentTo($conEmail->socio, PreavvisoDecadenzaNotification::class, function (PreavvisoDecadenzaNotification $n) use ($conEmail): bool {
            $testo = implode(' ', $n->toMail($conEmail->socio)->introLines);

            return str_contains($testo, '09/06/2027') && str_contains($testo, '30,00 €') && ! str_contains($testo, '{');
        });
        Notification::assertNotSentTo($minorenne->socio, PreavvisoDecadenzaNotification::class);
        Notification::assertSentTo(new AnonymousNotifiable, PreavvisoDecadenzaNotification::class, fn ($n, $c, AnonymousNotifiable $a) => $a->routes['mail'] === 'anna@example.test');
        $lettera = Lettera::query()->sole();
        $this->assertSame([$senzaEmail->socio_id], $lettera->destinatari()->pluck('socio_id')->all());
        $this->assertStringContainsString('09/06/2027', $lettera->testo);
        // Un secondo invio non trova più nessuno
        $this->post(route('morosita.avvisa'), ['quote' => $tutte])->assertSessionHasErrors('quote');

        $delibera = ['delibera_numero' => '12', 'delibera_data' => '2027-06-12', 'data' => '2027-06-12'];
        $this->travelTo('2027-06-09 09:00:00');
        $this->post(route('morosita.delibera'), ['quote' => [$conEmail->id], 'delibera_numero' => '12', 'delibera_data' => '2027-06-09', 'data' => '2027-06-09'])->assertSessionHasErrors('quote');

        // Una persona paga prima della delibera: l'elenco vecchio non passa
        $this->travelTo('2027-06-12 09:00:00');
        $this->get(route('morosita.bozza'))->assertOk()->assertHeader('content-type', 'application/pdf');
        $pagante->update(['data_pagamento' => '2027-06-11', 'stato' => Quota::STATO_PAGATA]);
        $this->post(route('morosita.delibera'), ['quote' => $tutte] + $delibera)->assertSessionHasErrors('quote');
        $this->assertSame(0, Cessazione::query()->count());

        $this->post(route('morosita.delibera'), ['quote' => [$conEmail->id, $senzaEmail->id, $minorenne->id]] + $delibera)->assertRedirect(route('cessazioni.index'));
        $this->assertSame(3, Cessazione::query()->where('tipo', Cessazione::TIPO_DECADENZA)->where('delibera_numero', '12')->count());
        $this->assertSame(Socio::STATO_RADIATO, $conEmail->socio->fresh()->stato);
        $this->assertSame(Socio::STATO_ATTIVO, $pagante->socio->fresh()->stato);
        $this->get(route('morosita.index'))->assertOk()->assertDontSee('Biancospino');
    }

    public function test_il_preavviso_si_ritira(): void
    {
        $this->regole();
        $quota = $this->morosa('Biancospino');
        $this->post(route('morosita.avvisa'), ['quote' => [$quota->id]]);
        $this->delete(route('morosita.ritira', $quota))->assertSessionHas('success');
        $this->assertNull($quota->fresh()->preavviso_decadenza_il);
    }

    public function test_permessi_e_isolamento(): void
    {
        $this->regole();
        $quota = $this->morosa('Biancospino');
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $estraneo->assignRole('admin_associazione');
        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id]);
        $this->regole();
        $this->get(route('morosita.index'))->assertOk()->assertDontSee('Biancospino');
        $this->post(route('morosita.avvisa'), ['quote' => [$quota->id]])->assertSessionHasErrors('quote');
        $this->delete(route('morosita.ritira', $quota))->assertNotFound();
        $this->assertNull($quota->fresh()->preavviso_decadenza_il);
    }

    public function test_i_solleciti_veri_portano_in_elenco_anche_chi_non_ha_email(): void
    {
        $this->regole();
        $senzaEmail = $this->morosa('Nerofumo', ['email' => null], sollecitata: false);
        $minorenne = $this->morosa('Verdemare', ['email' => null, 'data_nascita' => '2015-01-01', 'tutore_nome' => 'Anna Verdi', 'tutore_email' => 'anna@example.test'], sollecitata: false);
        $this->get(route('morosita.index'))->assertDontSee('Nerofumo')->assertDontSee('Verdemare');

        $this->post(route('solleciti-quote.invia', $minorenne))->assertSessionHas('success');
        Notification::assertSentTo(new AnonymousNotifiable, SollecitoQuotaNotification::class, fn (SollecitoQuotaNotification $n, array $canali, AnonymousNotifiable $a) => $canali === ['mail'] && $a->routes['mail'] === 'anna@example.test'
            && str_contains(implode(' ', $n->toMail($a)->introLines), $minorenne->socio->nome_completo));
        $this->post(route('lettere.store'), ['solleciti' => 2027, 'solo_senza_email' => '1', 'oggetto' => 'Quota', 'testo' => 'Gentile {NOME}'])->assertSessionHasNoErrors();
        $this->get(route('morosita.index'))->assertSee('Nerofumo')->assertSee('Verdemare');

        // Il link già mandato scade prima del termine: resta lo stesso e dura di più
        $minorenne->update(['payment_token' => str_repeat('ab12', 16), 'payment_token_expires' => now()->addDay()]);
        $this->post(route('morosita.avvisa'), ['quote' => [$senzaEmail->id, $minorenne->id]])->assertSessionHas('success');
        $this->assertSame(str_repeat('ab12', 16), $minorenne->fresh()->payment_token);
        $this->assertTrue($minorenne->fresh()->payment_token_expires->gt('2027-06-09 23:00:00'));
        $this->assertSame($senzaEmail->id, Lettera::query()->where('oggetto', 'like', '%decadenza%')->sole()->destinatari()->sole()->quota_id);
    }
}
