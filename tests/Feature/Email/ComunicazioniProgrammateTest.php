<?php

namespace Tests\Feature\Email;

use App\Models\Annuncio;
use App\Models\Associazione;
use App\Models\ComunicazioneProgrammata;
use App\Models\EmailQueue;
use App\Models\GruppoDinamico;
use App\Models\NewsletterInviata;
use App\Models\Sede;
use App\Models\Socio;
use App\Services\Email\InvioComunicazioni;
use App\Services\Esportazione\MappaDati;
use RuntimeException;

class ComunicazioniProgrammateTest extends EmailTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // In Italia sono le 9:00 (ora solare)
        $this->travelTo('2027-03-01 08:00:00');
        $this->configuraSmtp();
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(array $dati = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo', ...$dati]);
    }

    /** @param  array<string, mixed>  $dati */
    private function programma(string $quando = '2027-03-10T09:00', array $dati = []): ComunicazioneProgrammata
    {
        $this->actingAs($this->admin)->post(route('comunicazioni.store'), [
            'subject' => 'Ciao {NOME}', 'corpo_html' => '<p>Oggi è il {DATA_CORRENTE}</p>', 'recipient_type' => 'all', 'invia_dal' => $quando, ...$dati,
        ])->assertRedirect(route('programmate.index'))->assertSessionHasNoErrors();

        return ComunicazioneProgrammata::query()->latest('created_at')->orderByDesc('id')->firstOrFail();
    }

    private function giro(): void
    {
        auth()->logout();
        $this->artisan('comunicazioni:invia-programmate')->assertSuccessful();
    }

    public function test_parte_all_ora_italiana_con_i_destinatari_di_quel_momento(): void
    {
        $resta = $this->socio(['nome' => 'Anna', 'email' => 'anna@example.com']);
        $rifiuta = $this->socio();
        $cessa = $this->socio();
        $rotta = $this->socio();
        $riga = $this->programma();

        // Le 9 italiane sono le 8 in UTC; testo e oggetto restano da risolvere
        $this->assertSame('2027-03-10 08:00:00', $riga->getRawOriginal('invia_dal'));
        $this->assertSame(['Ciao {NOME}', $this->admin->id], [$riga->oggetto, $riga->creata_da]);
        $this->get(route('programmate.index'))->assertOk()->assertSeeInOrder(['Programmata', 'Ciao {NOME}', 'A partire dalle', '09:00', '10/03/2027'])->assertSee($this->admin->nome_completo);

        $rifiuta->update(['email_opt_out' => true]);
        $cessa->update(['stato' => Socio::STATO_RADIATO]);
        $rotta->forceFill(['email_errori' => Socio::EMAIL_ERRORI_MASSIMI])->save();
        $this->socio(['nome' => 'Nuovo', 'email' => 'nuovo@example.com']);

        $this->travelTo('2027-03-10 07:59:00');
        $this->giro();
        $this->assertSame(0, EmailQueue::allTenants()->count());

        $this->travelTo('2027-03-10 08:00:00');
        $this->giro();
        $this->giro();
        $email = EmailQueue::allTenants()->get();
        $this->assertEqualsCanonicalizing(['anna@example.com', 'nuovo@example.com'], $email->pluck('to_email')->all());
        $this->assertCount(1, $email->unique('batch_id'));
        $this->assertSame('Ciao Anna', $email->firstWhere('socio_id', $resta->id)->subject);
        $this->assertStringContainsString('10/03/2027', $email->first()->body_html);
        $riga->refresh();
        $this->assertSame([ComunicazioneProgrammata::STATO_ACCODATA, 2], [$riga->stato, $riga->destinatari]);
    }

    public function test_ora_legale_e_data_corrente_italiana(): void
    {
        $this->socio();
        $this->assertSame('2027-03-27 08:00:00', $this->programma('2027-03-27T09:00')->getRawOriginal('invia_dal'));
        $this->assertSame('2027-03-28 07:00:00', $this->programma('2027-03-28T09:00')->getRawOriginal('invia_dal'));

        ComunicazioneProgrammata::query()->delete();
        $riga = $this->programma('2027-06-01T00:30');
        $this->assertSame('2027-05-31 22:30:00', $riga->getRawOriginal('invia_dal'));
        $this->get(route('programmate.edit', $riga))->assertOk()->assertSee('value="2027-06-01T00:30"', false);
        $this->travelTo('2027-05-31 22:31:00');
        $this->giro();
        $this->assertStringContainsString('01/06/2027', EmailQueue::allTenants()->sole()->body_html);
    }

    public function test_un_errore_a_meta_non_lascia_email_e_non_ferma_le_altre(): void
    {
        $this->socio();
        $prima = $this->programma('2027-03-10T09:00', ['subject' => 'Rotta']);
        $seconda = $this->programma('2027-03-10T09:05', ['subject' => 'Buona']);
        $this->travelTo('2027-03-10 08:10:00');
        auth()->logout();

        ComunicazioneProgrammata::updating(function (ComunicazioneProgrammata $c): void {
            if ($c->oggetto === 'Rotta') {
                throw new RuntimeException('Errore di prova');
            }
        });
        $this->artisan('comunicazioni:invia-programmate')->assertFailed();

        $this->assertSame(['Buona'], EmailQueue::allTenants()->pluck('subject')->all());
        $this->assertSame(ComunicazioneProgrammata::STATO_PROGRAMMATA, $prima->fresh()->stato);
        $this->assertSame(ComunicazioneProgrammata::STATO_ACCODATA, $seconda->fresh()->stato);
    }

    public function test_un_secondo_processo_con_la_riga_gia_letta_non_accoda(): void
    {
        $this->socio();
        $letta = $this->programma();
        $this->travelTo('2027-03-10 08:00:00');
        $invio = app(InvioComunicazioni::class);

        $this->assertNotNull($invio->invia($letta));
        // $letta è ancora «programmata» in memoria: decide il database
        $this->assertNull($invio->invia($letta));
        $this->assertNull($invio->invia($letta, subito: true));
        $this->assertFalse($invio->annulla($letta));
        $this->assertSame(1, EmailQueue::allTenants()->count());
    }

    public function test_modifica_annulla_e_invia_subito(): void
    {
        $this->socio();
        $riga = $this->programma();
        $dati = ['subject' => 'Nuovo oggetto', 'corpo_html' => '<p>Nuovo <script>x</script>testo</p>', 'recipient_type' => 'all'];

        $this->get(route('programmate.edit', $riga))->assertOk()->assertSee('Modifica comunicazione programmata')->assertSee('Ciao {NOME}');
        $this->put(route('programmate.update', $riga), $dati)->assertSessionHasErrors('invia_dal');
        $this->put(route('programmate.update', $riga), [...$dati, 'invia_dal' => '2027-03-20T18:30'])->assertSessionHas('success');
        $riga->refresh();
        $this->assertSame(['Nuovo oggetto', '2027-03-20 17:30:00'], [$riga->oggetto, $riga->getRawOriginal('invia_dal')]);
        $this->assertStringNotContainsString('script', $riga->corpo_html);
        $this->travelTo('2027-03-10 09:00:00');
        $this->giro();
        $this->assertSame(0, EmailQueue::allTenants()->count());

        $this->actingAs($this->admin)->post(route('programmate.invia', $riga))->assertSessionHas('success', '1 email in coda di invio.');
        $this->post(route('programmate.invia', $riga))->assertSessionHas('warning');
        $this->post(route('programmate.annulla', $riga))->assertSessionHas('warning');
        $this->put(route('programmate.update', $riga), [...$dati, 'invia_dal' => '2027-03-21T18:30'])->assertSessionHas('warning');
        $this->get(route('programmate.edit', $riga))->assertRedirect(route('programmate.index'));
        $this->assertSame('Nuovo oggetto', EmailQueue::query()->sole()->subject);

        $altra = $this->programma('2027-03-20T18:30');
        $this->post(route('programmate.annulla', $altra))->assertSessionHas('success');
        $this->travelTo('2027-03-20 18:00:00');
        $this->giro();
        $this->assertSame(1, EmailQueue::allTenants()->count());
        $this->assertSame(ComunicazioneProgrammata::STATO_ANNULLATA, $altra->fresh()->stato);
    }

    public function test_se_non_puo_partire_l_elenco_dice_perche(): void
    {
        $gruppo = GruppoDinamico::create(['associazione_id' => $this->associazione->id, 'nome_gruppo' => 'Padovani', 'filtri_json' => ['citta' => 'Padova']]);
        $this->socio(['citta' => 'Padova']);
        $conGruppo = $this->programma('2027-03-10T09:00', ['recipient_type' => 'gruppo', 'recipient_filter_id' => $gruppo->id]);
        $this->get(route('programmate.index'))->assertSee('Gruppo: Padovani');
        $gruppo->delete();
        $this->travelTo('2027-03-10 08:01:00');
        $this->giro();
        $this->assertSame(ComunicazioneProgrammata::STATO_NON_INVIATA, $conGruppo->fresh()->stato);
        $this->actingAs($this->admin)->get(route('programmate.index'))->assertSee('Non inviata')->assertSee('il gruppo o l\'elenco scelto non esiste più');

        // Nessuno da raggiungere, poi senza SMTP
        Socio::query()->update(['email_opt_out' => true]);
        $riga = $this->programma('2027-03-11T09:00');
        $this->travelTo('2027-03-11 08:01:00');
        $this->giro();
        $this->assertStringContainsString('Nessun socio attivo', $riga->fresh()->motivo);
        Socio::allTenants()->update(['email_opt_out' => false]);
        $this->associazione->smtpSetting()->update(['smtp_host' => '']);
        $this->actingAs($this->admin)->post(route('programmate.invia', $riga))->assertSessionHas('danger', fn (string $m): bool => str_contains($m, 'SMTP'));
        $this->assertSame(0, EmailQueue::allTenants()->count());

        // Sistemata la posta, si riprogramma o si invia
        $this->associazione->smtpSetting()->update(['smtp_host' => 'smtp.example.com']);
        $this->put(route('programmate.update', $riga), ['subject' => 'Di nuovo', 'corpo_html' => '<p>x</p>', 'recipient_type' => 'all', 'invia_dal' => '2027-03-12T09:00']);
        $this->assertSame([ComunicazioneProgrammata::STATO_PROGRAMMATA, null], [$riga->fresh()->stato, $riga->fresh()->motivo]);

        // Cron fermo per giorni: non parte un messaggio ormai vecchio
        $this->travelTo('2027-03-15 08:00:00');
        $this->giro();
        $this->assertStringContainsString('più di un giorno', $riga->fresh()->motivo);
        $this->assertSame(0, EmailQueue::allTenants()->count());
    }

    public function test_orari_non_validi_e_doppio_clic(): void
    {
        $this->socio();
        $dati = ['subject' => 'Avviso', 'corpo_html' => '<p>x</p>', 'recipient_type' => 'all'];
        $this->actingAs($this->admin);
        foreach (['2027-03-01T08:59', '2029-01-01T09:00', '2027-13-40T09:00', 'domani'] as $orario) {
            $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => $orario])->assertSessionHasErrors('invia_dal');
        }
        $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => '2027-03-10T09:00', 'recipient_type' => 'tag', 'recipient_filter_id' => (string) $this->associazione->id])->assertSessionHasErrors('recipient_filter_id');
        $this->assertSame(0, ComunicazioneProgrammata::query()->count());

        $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasErrors('invia_dal');
        $this->assertSame(1, ComunicazioneProgrammata::query()->count());

        // Senza data parte subito, come prima
        $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => ''])->assertRedirect(route('comunicazioni.index'));
        $this->assertSame(1, EmailQueue::query()->count());
    }

    public function test_newsletter_programmata(): void
    {
        $this->socio();
        $resta = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa']);
        $ritirato = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Ritirato']);
        $this->actingAs($this->admin)->post(route('newsletter.store'), ['titolo' => 'Novità di marzo', 'annunci' => [$resta->id, $ritirato->id], 'invia_dal' => '2027-03-10T09:00'])->assertRedirect(route('programmate.index'));
        $riga = ComunicazioneProgrammata::query()->sole();
        $this->assertSame(0, NewsletterInviata::query()->count());
        $this->get(route('programmate.edit', $riga))->assertOk()->assertSee('Modifica newsletter programmata')->assertSee('Novità di marzo');
        $this->put(route('programmate.update', $riga), ['titolo' => 'Novità', 'annunci' => [$resta->id, $ritirato->id], 'invia_dal' => '2027-03-10T10:00'])->assertSessionHas('success');

        $ritirato->update(['pubblicato_al' => now()->addDay()]);
        $this->travelTo('2027-03-10 09:00:00');
        $this->giro();
        $email = EmailQueue::allTenants()->sole();
        $this->assertSame(['Novità', 'newsletter'], [$email->subject, $email->template_codice]);
        $this->assertStringContainsString('Festa', $email->body_html);
        $this->assertStringNotContainsString('Ritirato', $email->body_html);
        $storico = NewsletterInviata::allTenants()->sole();
        $this->assertSame([1, $this->admin->id], [$storico->inviata_a, $storico->inviata_da]);
    }

    public function test_chi_vede_una_sede_programma_solo_per_quella(): void
    {
        [$nord, $sud] = array_map(fn (string $n) => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Nord', 'Sud']);
        $this->socio(['sede_id' => $nord->id, 'email' => 'nord@example.com']);
        $this->socio(['sede_id' => $sud->id, 'email' => 'sud@example.com']);
        $perTutti = $this->programma('2027-03-20T09:00', ['subject' => 'Per tutti']);
        $limitato = $this->creaOperatore();
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $limitato->sedi()->sync([$nord->id]);
        $limitato->givePermissionTo(['email.view', 'email.create']);

        $this->actingAs($limitato)->post(route('comunicazioni.store'), ['subject' => 'Per Nord', 'corpo_html' => '<p>x</p>', 'recipient_type' => 'all', 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $this->get(route('programmate.index'))->assertOk()->assertSee('Per Nord')->assertDontSee('Per tutti');
        $this->post(route('programmate.invia', $perTutti))->assertForbidden();

        // Il comando non ha un utente collegato, e l'autore può non esserci più
        $limitato->delete();
        $this->travelTo('2027-03-10 08:00:00');
        $this->giro();
        $this->assertSame(['nord@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
    }

    public function test_chi_viene_limitato_dopo_non_scrive_piu_a_tutti(): void
    {
        [$nord, $sud] = array_map(fn (string $n) => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Nord', 'Sud']);
        $this->socio(['sede_id' => $nord->id, 'email' => 'nord@example.com']);
        $this->socio(['sede_id' => $sud->id, 'email' => 'sud@example.com']);
        $autore = $this->creaOperatore();
        $autore->givePermissionTo(['email.view', 'email.create']);
        $dati = ['subject' => 'Avviso', 'corpo_html' => '<p>x</p>', 'recipient_type' => 'all'];
        $this->actingAs($autore);
        foreach (['2027-03-10T09:00', '2027-03-11T09:00'] as $quando) {
            $this->post(route('comunicazioni.store'), [...$dati, 'invia_dal' => $quando])->assertSessionHasNoErrors();
        }
        [$modificata, $subito] = ComunicazioneProgrammata::query()->orderBy('invia_dal')->get()->all();
        $this->assertNull($modificata->sedi_ids);

        $limita = function (Sede $sede) use ($autore): void {
            $autore->forceFill(['limitato_sedi' => true])->save();
            $autore->sedi()->sync([$sede->id]);
            $this->actingAs($autore->fresh());
        };
        $limita($nord);
        $this->post(route('programmate.invia', $subito))->assertSessionHas('success', '1 email in coda di invio.');
        $this->assertSame(['nord@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
        $this->put(route('programmate.update', $modificata), [...$dati, 'invia_dal' => '2027-03-12T09:00'])->assertSessionHas('success');
        $this->assertSame([$nord->id], $modificata->fresh()->sedi_ids);

        // Chi vede tutto non toglie il limite dell'autore
        $this->actingAs($this->admin)->put(route('programmate.update', $modificata), [...$dati, 'invia_dal' => '2027-03-13T09:00'])->assertSessionHas('success');
        $this->assertSame([$nord->id], $modificata->fresh()->sedi_ids);

        // Passato a un'altra sede: l'intersezione è vuota, non si allarga a Sud
        $limita($sud);
        $this->post(route('programmate.invia', $modificata))->assertSessionHas('danger');
        $this->assertSame([], $modificata->fresh()->sedi_ids);
        $this->assertSame(1, EmailQueue::allTenants()->count());
    }

    public function test_anche_all_ora_prevista_vale_il_limite_di_sede_dell_autore(): void
    {
        [$nord, $sud] = array_map(fn (string $n) => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Nord', 'Sud']);
        $this->socio(['sede_id' => $nord->id, 'email' => 'nord@example.com']);
        $this->socio(['sede_id' => $sud->id, 'email' => 'sud@example.com']);
        $autore = $this->creaOperatore();
        $autore->givePermissionTo(['email.view', 'email.create']);
        $this->actingAs($autore)->post(route('comunicazioni.store'), [
            'subject' => 'Avviso', 'corpo_html' => '<p>x</p>', 'recipient_type' => 'all', 'invia_dal' => '2027-03-10T09:00',
        ])->assertSessionHasNoErrors();
        $programmata = ComunicazioneProgrammata::query()->sole();
        $this->assertNull($programmata->sedi_ids);

        $autore->assegnaSedi([$nord->id]);
        $this->travelTo('2027-03-10 08:05:00');
        $this->giro();

        $this->assertSame(['nord@example.com'], EmailQueue::allTenants()->pluck('to_email')->all());
        $this->assertSame(['accodata', 1, [$nord->id]], [$programmata->fresh()->stato, $programmata->fresh()->destinatari, $programmata->fresh()->sedi_ids]);
    }

    public function test_un_annuncio_scelto_resta_anche_se_non_e_piu_pubblicato(): void
    {
        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa']);
        $dati = ['titolo' => 'Novità', 'annunci' => [$annuncio->id]];
        $this->actingAs($this->admin)->post(route('newsletter.store'), [...$dati, 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $riga = ComunicazioneProgrammata::query()->sole();
        $annuncio->update(['pubblicato_dal' => null]);
        Annuncio::factory()->bozza()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Mai scelto']);

        // È l'unico annuncio: il modulo c'è lo stesso, con la casella scelta e l'avviso
        $pagina = $this->get(route('programmate.edit', $riga))->assertOk()->assertSee('Festa')->assertSee('Ora non è pubblicato')->assertDontSee('Mai scelto');
        $this->assertMatchesRegularExpression('/value="'.$annuncio->id.'"\s+checked/', $pagina->getContent());
        $this->put(route('programmate.update', $riga), [...$dati, 'invia_dal' => '2027-03-12T09:00'])->assertSessionHas('success');
        $this->assertSame([[$annuncio->id], '2027-03-12 08:00:00'], [$riga->fresh()->annunci_ids, $riga->fresh()->getRawOriginal('invia_dal')]);

        // In una newsletter nuova non si propone
        $this->get(route('newsletter.index'))->assertOk()->assertSee('Nessun annuncio attualmente pubblicato')->assertDontSee('Festa');
    }

    public function test_il_limite_del_testo_e_in_byte(): void
    {
        $this->socio();
        // 30.000 lettere, 60.000 byte
        $dati = ['subject' => 'Lungo', 'corpo_html' => '<p>'.str_repeat('à', 30000).'</p>', 'recipient_type' => 'all', 'invia_dal' => '2027-03-10T09:00'];
        $this->actingAs($this->admin)->post(route('comunicazioni.store'), $dati)->assertSessionHasErrors('corpo_html');
        $this->assertSame(0, ComunicazioneProgrammata::query()->count());
        $riga = $this->programma('2027-03-10T09:00', ['corpo_html' => '<p>'.str_repeat('à', 27000).'</p>']);
        $this->put(route('programmate.update', $riga), $dati)->assertSessionHasErrors('corpo_html');

        // La newsletter cresce con gli annunci: si scopre solo quando parte
        $annunci = Annuncio::factory()->count(2)->create(['associazione_id' => $this->associazione->id, 'corpo_html' => '<p>'.str_repeat('è', 17000).'</p>']);
        $lunga = ['titolo' => 'Troppi annunci', 'annunci' => $annunci->pluck('id')->all()];
        $this->post(route('newsletter.store'), [...$lunga, 'invia_dal' => '2027-03-10T09:00'])->assertSessionHasNoErrors();
        $this->travelTo('2027-03-10 08:00:00');
        $this->giro();

        $this->assertSame(ComunicazioneProgrammata::STATO_ACCODATA, $riga->fresh()->stato);
        $newsletter = ComunicazioneProgrammata::allTenants()->where('tipo', ComunicazioneProgrammata::TIPO_NEWSLETTER)->sole();
        $this->assertSame(ComunicazioneProgrammata::STATO_NON_INVIATA, $newsletter->stato);
        $this->assertStringContainsString('troppo lungo', $newsletter->motivo);
        $this->assertSame(['Ciao '.Socio::allTenants()->sole()->nome], EmailQueue::allTenants()->pluck('subject')->all());

        // Subito: lo stesso motivo, e nello storico non resta niente
        $this->actingAs($this->admin)->post(route('newsletter.store'), $lunga)->assertSessionHas('danger', fn (string $m): bool => str_contains($m, 'troppo lungo'));
        $this->assertSame(0, NewsletterInviata::query()->count());
    }

    public function test_con_una_data_i_pulsanti_parlano_di_programmare(): void
    {
        Annuncio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin);
        $this->get(route('newsletter.index'))->assertOk()
            ->assertSee('data-testo-programmato="Programma invio"', false)
            ->assertSee('data-conferma-programmato="Programmare la newsletter per la data scelta?"', false)
            ->assertSee("getElementById('invia_dal')", false);
        $this->get(route('comunicazioni.index'))->assertOk()
            ->assertSee('data-testo-programmato="Programma invio"', false)
            ->assertSee("getElementById('invia_dal')", false);
    }

    public function test_permessi_e_isolamento(): void
    {
        $this->socio();
        $riga = $this->programma();
        $altra = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $altra->id, 'stato' => 'Attivo']);

        $this->actingAs($this->creaAdminPer($altra));
        $this->get(route('programmate.index'))->assertOk()->assertDontSee('Ciao {NOME}');
        foreach (['annulla', 'invia'] as $azione) {
            $this->post(route("programmate.{$azione}", $riga))->assertNotFound();
        }
        $this->get(route('programmate.edit', $riga))->assertNotFound();

        $lettore = $this->creaOperatore();
        $lettore->syncRoles([]);
        $lettore->givePermissionTo('email.view');
        $this->actingAs($lettore)->get(route('programmate.index'))->assertOk()->assertSee('Ciao {NOME}')->assertDontSee(route('programmate.invia', $riga), false);
        foreach (['annulla', 'invia'] as $azione) {
            $this->post(route("programmate.{$azione}", $riga))->assertForbidden();
        }
        $lettore->syncPermissions(['soci.view']);
        $this->get(route('programmate.index'))->assertForbidden();

        $this->travelTo('2027-03-10 08:00:00');
        $this->giro();
        $this->assertSame([$this->associazione->id], EmailQueue::allTenants()->pluck('associazione_id')->all());
        $this->assertArrayHasKey('comunicazioni_programmate', MappaDati::ESCLUSE);
    }
}
