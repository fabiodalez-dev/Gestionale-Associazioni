<?php

namespace Tests\Feature\Tessere;

use App\Models\Associazione;
use App\Models\EmailLog;
use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TipoSocio;
use App\Services\Email\EmailService;
use App\Services\Email\TenantMailer;
use App\Services\Tessere\InvioTessere;
use App\Services\Tessere\TesseraPdfRenderer;
use App\Support\OraItaliana;
use Illuminate\Support\Str;
use Tests\Feature\Email\EmailTestCase;

class InvioTessereTest extends EmailTestCase
{
    /**
     * @param  array<string, mixed>  $socio
     * @param  array<string, mixed>  $tessera
     */
    private function tessera(array $socio = [], array $tessera = [], ?Associazione $associazione = null): Tessera
    {
        $id = ($associazione ?? $this->associazione)->id;

        return Tessera::factory()->create([
            'associazione_id' => $id,
            'socio_id' => Socio::factory()->create(['associazione_id' => $id, ...$socio])->id,
            'data_scadenza' => OraItaliana::giorno()->addMonths(3),
            ...$tessera,
        ]);
    }

    private function link(string $html, string $formato = 'pdf'): string
    {
        $this->assertSame(1, preg_match('#href="([^"]+/'.$formato.'\?[^"]+)"#', $html, $trovato), $html);

        return html_entity_decode($trovato[1]);
    }

    public function test_invio_singolo_con_link_al_solo_pdf_di_quella_tessera(): void
    {
        $this->configuraSmtp();
        // Email di servizio: parte anche a chi ha rifiutato le comunicazioni
        $tessera = $this->tessera(['nome' => 'Anna <b>', 'email' => 'anna@example.com', 'email_opt_out' => true]);

        $this->actingAs($this->admin)->from('/tessere')->post(route('tessere.invia', $tessera))
            ->assertRedirect('/tessere')->assertSessionHas('esito_tessere', ['in_coda' => 1, 'esclusi' => []]);

        $email = EmailQueue::query()->sole();
        $this->assertSame(['anna@example.com', InvioTessere::TEMPLATE, $tessera->id, EmailQueue::STATUS_PENDING], [$email->to_email, $email->template_codice, $email->tessera_id, $email->status]);
        $this->assertStringContainsString($tessera->numero_tessera, $email->body_html);
        $this->assertStringContainsString('Anna &lt;b&gt;', $email->body_html);
        $this->assertStringNotContainsString('{', strip_tags(preg_replace('#<style.*?</style>#s', '', $email->body_html)));
        $this->assertStringNotContainsString('Wallet', $email->body_html);
        $this->assertStringNotContainsString('<', str_replace('<b>', '', $email->subject));

        // In coda: la pagina lo dice, e la data si scrive solo quando parte
        $this->get('/tessere')->assertOk()->assertSee('1 tessera in coda')->assertSee('Email in coda');
        $this->assertNull($tessera->fresh()->inviata_il);
        $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andReturn(['success' => true, 'error' => null]);
        app(EmailService::class)->processQueue($this->associazione);
        $this->assertNotNull($tessera->fresh()->inviata_il);
        $this->get(route('soci.show', $tessera->socio_id))->assertOk()->assertSee('Inviata il '.now('Europe/Rome')->format('d/m/Y'))->assertSee(route('tessere.invia', $tessera), false);

        auth()->logout();
        $url = $this->link($email->body_html);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $altra = $this->tessera();
        $this->get(str_replace($tessera->id, $altra->id, $url))->assertForbidden()->assertSee('Link non più valido');
        $this->get(strtok($url, '?'))->assertForbidden();
        $this->travel(31)->days();
        $this->get($url)->assertForbidden()->assertSee('Link non più valido');
    }

    public function test_il_link_segue_la_tessera(): void
    {
        $tessera = $this->tessera();
        $url = InvioTessere::link($tessera);
        // Chi è collegato altrove apre lo stesso il suo link
        $this->actingAs($this->creaAdminPer(Associazione::factory()->create()))->get($url)->assertOk();

        foreach ([Tessera::STATO_SOSPESA, Tessera::STATO_ANNULLATA] as $stato) {
            $tessera->update(['stato' => $stato]);
            $this->get($url)->assertForbidden();
        }
        $tessera->update(['stato' => Tessera::STATO_ATTIVA]);
        $this->get($url)->assertOk();

        // Tessera passata a un altro socio: il link del primo non la mostra
        $intestatario = $tessera->socio_id;
        $tessera->update(['socio_id' => Socio::factory()->create(['associazione_id' => $this->associazione->id])->id]);
        $this->get($url)->assertForbidden();
        $tessera->update(['socio_id' => $intestatario]);
        Socio::allTenants()->findOrFail($intestatario)->update(['stato' => Socio::STATO_RADIATO]);
        $this->get($url)->assertForbidden();

        $tessera->delete();
        $this->get($url)->assertForbidden();
        $this->get(InvioTessere::link($this->tessera(), 'apple'))->assertNotFound();
    }

    public function test_dal_link_la_tessera_e_uguale_anche_per_chi_e_di_un_altra_associazione(): void
    {
        $tipo = TipoSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sostenitore', 'costo_tessera' => 77]);
        $tessera = $this->tessera(['tipo_socio_id' => $tipo->id]);
        $this->actingAs($this->creaAdminPer(Associazione::factory()->create()));

        $daLink = Tessera::senzaPerimetro($tessera->id);
        $this->assertSame('€ 77,00', app(TesseraPdfRenderer::class)->datiCard($daLink, $daLink->associazione)['costoStr']);
    }

    public function test_piu_tessere_con_minorenne_ed_esclusi(): void
    {
        $this->configuraSmtp();
        $normale = $this->tessera(['email' => 'uno@example.com']);
        $minore = $this->tessera(['email' => 'figlio@example.com', 'data_nascita' => OraItaliana::giorno()->subYears(10), 'tutore_nome' => 'Mamma Rossi', 'tutore_email' => 'mamma@example.com']);
        $senza = $this->tessera(['email' => null, 'cognome' => 'Senzamail']);
        $rotta = $this->tessera(['email' => 'rotta@example.com']);
        $rotta->socio->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->save();
        $annullata = $this->tessera([], ['stato' => Tessera::STATO_ANNULLATA]);
        $sospesa = $this->tessera([], ['stato' => Tessera::STATO_SOSPESA]);
        $scaduta = $this->tessera([], ['data_scadenza' => OraItaliana::giorno()->subDay()]);
        $cessato = $this->tessera(['stato' => Socio::STATO_RADIATO]);
        $estranea = $this->tessera([], [], Associazione::factory()->create());
        $tutte = [$normale, $minore, $senza, $rotta, $annullata, $sospesa, $scaduta, $cessato, $estranea];

        $this->actingAs($this->admin)->from('/tessere')->post(route('tessere.invia-scelte'), ['tessere' => array_column($tutte, 'id')])->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(['uno@example.com', 'mamma@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
        $this->assertSame('Mamma Rossi', EmailQueue::query()->where('to_email', 'mamma@example.com')->value('to_name'));
        $esito = session('esito_tessere');
        $this->assertSame(2, $esito['in_coda']);
        $this->assertEquals([
            $senza->id => InvioTessere::SENZA_EMAIL, $rotta->id => InvioTessere::SENZA_EMAIL, $annullata->id => 'tessera annullata',
            $sospesa->id => 'tessera sospesa', $scaduta->id => 'tessera scaduta', $cessato->id => 'socio non attivo',
        ], array_column($esito['esclusi'], 'motivo', 'tessera'));
        $this->get('/tessere')->assertSee('2 tessere in coda')->assertSee('Senzamail')->assertSee('Stampa le 2 tessere')->assertDontSee($estranea->id);
    }

    public function test_il_doppio_clic_non_manda_due_email(): void
    {
        $this->configuraSmtp();
        $tessera = $this->tessera();
        $invia = fn () => $this->actingAs($this->admin)->post(route('tessere.invia', $tessera));

        $invia();
        $invia()->assertSessionHas('esito_tessere', fn (array $e): bool => $e['in_coda'] === 0 && $e['esclusi'][0]['motivo'] === 'già in coda');
        $this->mock(TenantMailer::class)->shouldReceive('send')->andReturn(['success' => true, 'error' => null]);
        app(EmailService::class)->processQueue($this->associazione);
        $invia()->assertSessionHas('esito_tessere', fn (array $e): bool => $e['esclusi'][0]['motivo'] === 'già inviata pochi minuti fa');
        $this->assertSame(1, EmailQueue::query()->count());

        // Più tardi si può mandare di nuovo
        $this->travel(11)->minutes();
        $invia()->assertSessionHas('esito_tessere', fn (array $e): bool => $e['in_coda'] === 1);
    }

    public function test_tessera_annullata_o_eliminata_mentre_e_in_coda_non_parte(): void
    {
        $this->configuraSmtp();
        $annullata = $this->tessera();
        $eliminata = $this->tessera();
        $this->actingAs($this->admin)->post(route('tessere.invia-scelte'), ['tessere' => [$annullata->id, $eliminata->id]]);
        $annullata->update(['stato' => Tessera::STATO_ANNULLATA]);
        $eliminata->delete();

        $this->mock(TenantMailer::class)->shouldNotReceive('send');
        app(EmailService::class)->processQueue($this->associazione);
        $this->assertEqualsCanonicalizing(['Non inviata: tessera annullata.', 'Non inviata: tessera eliminata.'], EmailQueue::query()->where('status', EmailQueue::STATUS_CANCELLED)->pluck('error_message')->all());
    }

    public function test_il_registro_non_conserva_la_firma_del_link(): void
    {
        $this->configuraSmtp();
        $tessera = $this->tessera();
        $this->actingAs($this->admin)->post(route('tessere.invia', $tessera));
        $spedita = null;
        $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andReturnUsing(function (...$argomenti) use (&$spedita): array {
            $spedita = implode(' ', array_filter($argomenti, 'is_string'));

            return ['success' => true, 'error' => null];
        });
        app(EmailService::class)->processQueue($this->associazione);

        // L'email spedita e quella in coda, che serve ai reinvii, restano intere
        $this->assertStringContainsString('signature=', $spedita);
        $coda = EmailQueue::query()->sole();
        $this->get($this->link($coda->body_html))->assertOk();

        $lettore = $this->creaOperatore();
        $lettore->syncRoles([]);
        $lettore->givePermissionTo('email.view');
        $log = EmailLog::query()->sole();
        $senzaFirma = strtok(InvioTessere::link($tessera), '?');
        $controlla = function () use ($lettore, $log, $senzaFirma): void {
            $corpo = $this->actingAs($lettore)->getJson(route('email-log.show', $log))->assertOk()->json('log.body_html');
            $this->assertStringContainsString($senzaFirma.'"', $corpo);
            $this->assertStringNotContainsString('signature=', $corpo);
            $this->assertStringNotContainsString('expires=', $corpo);
        };
        $controlla();
        $this->assertStringNotContainsString('signature=', (string) $log->getRawOriginal('body_html'));
        $this->get(route('email-coda.index'))->assertOk()->assertDontSee('signature=', false);

        // Ripiego sulla coda per i registri senza corpo
        $coda->forceFill(['batch_id' => $lotto = (string) Str::uuid()])->save();
        $log->update(['body_html' => null, 'batch_id' => $lotto]);
        $controlla();
        $this->get($senzaFirma)->assertForbidden();
    }

    public function test_rispetta_il_limite_orario(): void
    {
        $this->configuraSmtp()->update(['max_per_hour' => 1]);
        $this->actingAs($this->admin)->post(route('tessere.invia-scelte'), ['tessere' => [$this->tessera()->id, $this->tessera()->id]]);
        $this->mock(TenantMailer::class)->shouldReceive('send')->once()->andReturn(['success' => true, 'error' => null]);

        $this->assertSame(['sent' => 1, 'failed' => 0, 'remaining' => 1], app(EmailService::class)->processQueue($this->associazione->fresh()));
    }

    public function test_senza_posta_o_con_il_modello_spento_lo_dice(): void
    {
        $tessera = $this->tessera();
        $this->actingAs($this->admin)->post(route('tessere.invia', $tessera))->assertSessionHas('danger', fn (string $m): bool => str_contains($m, 'La posta non è configurata'));

        $this->configuraSmtp();
        EmailTemplate::create(['associazione_id' => $this->associazione->id, 'codice' => InvioTessere::TEMPLATE, 'nome' => 'Tessera', 'oggetto' => 'Per te {LINK_TESSERA}{PULSANTI_TESSERA}', 'corpo_html' => '<p>Testo nostro</p>', 'attivo' => false]);
        $this->post(route('tessere.invia', $tessera))->assertSessionHas('danger', fn (string $m): bool => str_contains($m, 'è spento'));
        $this->assertSame(0, EmailQueue::query()->count());

        // Un modello riscritto senza il link lo riceve lo stesso
        EmailTemplate::query()->update(['attivo' => true]);
        $this->post(route('tessere.invia', $tessera));
        $email = EmailQueue::query()->sole();
        $this->assertSame('Per te ', $email->subject);
        $this->assertStringContainsString('Testo nostro', $email->body_html);
        $this->link($email->body_html);
    }

    public function test_dopo_l_emissione_di_massa_si_inviano_quelle_emesse_ora(): void
    {
        $vecchia = $this->tessera();
        Socio::factory()->count(2)->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->from('/tessere')->post('/tessere/genera-massivo', ['anno_validita' => (int) OraItaliana::oggi()->year]);
        $emesse = session('tessere_emesse');
        $this->assertSame([0, 2], [$emesse['da'], $emesse['quante']]);
        $this->assertSame(0, EmailQueue::query()->count());
        $this->get('/tessere')->assertSee('Invia a quelle emesse ora');

        // Senza posta non parte niente, ma il pulsante resta per dopo averla configurata
        $this->post(route('tessere.invia-scelte'), ['lotto' => $emesse['lotto'], 'da' => 0])->assertSessionHas('danger')->assertSessionHas('tessere_emesse', $emesse);
        $this->configuraSmtp();

        $this->post(route('tessere.invia-scelte'), ['lotto' => $emesse['lotto'], 'da' => 0])->assertSessionHas('esito_tessere', fn (array $e): bool => $e['in_coda'] === 2);
        $this->assertFalse(EmailQueue::query()->where('tessera_id', $vecchia->id)->exists());

        // Il lotto è di questa associazione e non dura per sempre
        $this->actingAs($this->creaAdminPer(Associazione::factory()->create()))->post(route('tessere.invia-scelte'), ['lotto' => $emesse['lotto']])->assertSessionHas('warning');
        $this->actingAs($this->admin)->post(route('tessere.invia-scelte'), ['lotto' => (string) Str::uuid()])->assertSessionHas('warning');
        $this->post(route('tessere.invia-scelte'), [])->assertSessionHasErrors('tessere');
    }

    public function test_dall_elenco_dei_soci(): void
    {
        $this->configuraSmtp();
        $con = $this->tessera();
        $prossima = $this->tessera(['cognome' => 'Futuro'], ['anno_validita' => (int) OraItaliana::oggi()->year + 1, 'data_scadenza' => OraItaliana::giorno()->addYear()]);
        $senza = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'cognome' => 'Senzatessera']);
        $estranea = $this->tessera([], [], Associazione::factory()->create());

        $this->actingAs($this->admin)->from('/soci')->post(route('soci.azioni-blocco'), [
            'azione' => 'invia_tessera', 'soci_ids' => [$con->socio_id, $prossima->socio_id, $senza->id, $estranea->socio_id],
        ])->assertRedirect('/soci')->assertSessionHasNoErrors();

        $this->assertSame($con->id, EmailQueue::allTenants()->sole()->tessera_id);
        $this->assertCount(2, session('esito_tessere')['esclusi']);
        $this->get('/soci')->assertOk()->assertSee('1 tessera in coda')->assertSee('nessuna tessera valida')->assertSee('Invia tessera per email');
    }

    public function test_permessi_associazione_e_sede(): void
    {
        $this->configuraSmtp();
        $estranea = $this->tessera([], [], Associazione::factory()->create());
        $this->actingAs($this->admin)->post(route('tessere.invia', $estranea))->assertNotFound();

        $sedi = collect(['Nord', 'Sud'])->map(fn (string $nome) => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $nome]));
        $nord = $this->tessera(['sede_id' => $sedi[0]->id]);
        $sud = $this->tessera(['sede_id' => $sedi[1]->id]);
        $responsabile = $this->creaOperatore();
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->forceFill(['limitato_sedi' => true])->save();
        $responsabile->sedi()->sync([$sedi[0]->id]);
        $this->actingAs($responsabile)->post(route('tessere.invia-scelte'), ['tessere' => [$nord->id, $sud->id]]);
        $this->assertSame([$nord->id], EmailQueue::query()->pluck('tessera_id')->all());

        $soloLettura = $this->creaOperatore();
        $soloLettura->syncRoles([]);
        $soloLettura->givePermissionTo(['tessere.view', 'soci.view']);
        $this->actingAs($soloLettura)->post(route('tessere.invia', $nord))->assertForbidden();
        $this->post(route('tessere.invia-scelte'), ['tessere' => [$nord->id]])->assertForbidden();
        $this->post(route('soci.azioni-blocco'), ['azione' => 'invia_tessera', 'soci_ids' => [$nord->socio_id]])->assertForbidden();
        $this->get('/tessere')->assertOk()->assertDontSee('tessera-check"', false)->assertDontSee(route('tessere.invia', $nord), false);
    }

    public function test_chi_ha_gia_i_template_riceve_solo_quello_nuovo(): void
    {
        EmailTemplate::create(['associazione_id' => $this->associazione->id, 'codice' => 'comunicazione', 'nome' => 'C', 'oggetto' => 'O', 'corpo_html' => '<p>x</p>', 'attivo' => true]);
        $this->actingAs($this->admin)->get(route('email-templates.index', ['t' => InvioTessere::TEMPLATE]))->assertOk()->assertSee('{PULSANTI_TESSERA}');
        $this->assertEqualsCanonicalizing(['comunicazione', InvioTessere::TEMPLATE], EmailTemplate::query()->pluck('codice')->all());
    }
}
