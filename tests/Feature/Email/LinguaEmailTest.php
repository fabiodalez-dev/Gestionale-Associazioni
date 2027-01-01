<?php

namespace Tests\Feature\Email;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\EmailQueue;
use App\Models\EmailTemplate;
use App\Models\IscrizioneDaConfermare;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Notifications\Iscrizioni\ConfermaRichiestaInviataNotification;
use App\Notifications\Iscrizioni\IscrizioneRifiutataNotification;
use App\Notifications\Quote\BenvenutoSocioNotification;
use App\Notifications\Quote\PagamentoQuotaNotification;
use App\Notifications\Rinnovi\PromemoriaRinnovoNotification;
use App\Services\Email\DefaultEmailTemplates;
use App\Services\Email\EmailAnteprimaService;
use App\Services\Esportazione\PulisciImportati;
use App\Services\FrontendPubblico\LinguaSito;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Iscrizioni\AvvisiIscrizione;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Rinnovi\CampagnaRinnoviService;
use App\Services\Soci\EmailBenvenutoService;
use App\Services\Tessere\InvioTessere;
use App\Services\Tessere\TesseraIssuer;
use App\Settings\BonificoSettings;
use App\Settings\ModuliSettings;
use App\Support\OraItaliana;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Honeypot\ProtectAgainstSpam;

/** Email automatiche nella lingua del socio. */
class LinguaEmailTest extends EmailTestCase
{
    /** Avvisi ai soci e a chi prenota, dal catalogo delle anteprime. */
    private const AVVISI = [
        'conferma_richiesta_iscrizione', 'iscrizione_approvata', 'iscrizione_rifiutata', 'pagamento_quota', 'ricevuta_quota', 'benvenuto_socio',
        'prenotazione_confermata', 'prenotazione_in_approvazione', 'prenotazione_in_attesa_pagamento', 'prenotazione_in_lista_attesa', 'prenotazione_promossa',
        'prenotazione_promemoria', 'prenotazione_acconto', 'prenotazione_saldo', 'prenotazione_annullata', 'prenotazione_evento_rinviato', 'prenotazione_rifiutata',
        'prenotazione_pagamento_scaduto', 'prenotazione_pagamento_in_ritardo', 'benvenuto_account', 'verifica_email_account', 'reset_password_account',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 09:00:00');
        $this->associazione->update(['nome' => 'Circolo di prova', 'slug' => 'circolo', 'frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true]);
        $this->lingue('en', 'de', 'es', 'fr');
        $this->withoutMiddleware(ProtectAgainstSpam::class);
        config(['honeypot.enabled' => false]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function lingue(string ...$lingue): void
    {
        $this->associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => $lingue]);
        $this->associazione->refresh();
    }

    /** @param  array<string, mixed>  $dati */
    private function socio(array $dati = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Anna', 'cognome' => 'Rossi', 'email' => 'anna@example.com', 'stato' => Socio::STATO_ATTIVO, 'email_opt_out' => false, ...$dati]);
    }

    private function modelli(): void
    {
        $this->configuraSmtp()->forceFill(['auto_benvenuto' => true, 'auto_rinnovo_tessera' => true, 'auto_scadenza_tessera' => true, 'auto_scadenza_quota' => true])->save();
        DefaultEmailTemplates::seedFor($this->associazione->id);
    }

    private function modello(string $codice): EmailTemplate
    {
        return EmailTemplate::allTenants()->where('associazione_id', $this->associazione->id)->where('codice', $codice)->sole();
    }

    private function inCoda(string $codice): EmailQueue
    {
        return EmailQueue::allTenants()->where('template_codice', $codice)->latest('id')->firstOrFail();
    }

    /** @return array<string, array{string}> */
    public static function altreLingue(): array
    {
        return ['inglese' => ['en'], 'tedesco' => ['de'], 'spagnolo' => ['es'], 'francese' => ['fr']];
    }

    public function test_la_lingua_vale_finche_l_associazione_la_offre(): void
    {
        $socio = $this->socio(['lingua' => 'en']);
        $this->assertSame('en', $socio->preferredLocale());
        $this->assertSame('it', $this->socio(['email' => 'b@example.com'])->preferredLocale());

        $this->lingue('de');
        $this->assertSame('it', $socio->fresh()->preferredLocale());
        $this->lingue();
        $this->assertSame('it', $socio->fresh()->preferredLocale());
        $this->assertSame('it', LinguaSito::perEmail(null, 'en'));
        $this->assertSame('it', $this->admin->preferredLocale());
    }

    public function test_account_usa_la_lingua_del_socio_collegato_o_la_sua(): void
    {
        $account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id, 'preferenze' => ['lingua' => 'fr']]);
        $this->assertSame('fr', $account->preferredLocale());
        $socio = $this->socio();
        $account->forceFill(['socio_id' => $socio->id])->save();
        $this->assertSame('fr', $account->preferredLocale());
        $socio->update(['lingua' => 'de']);
        $this->assertSame('de', $account->preferredLocale());
        $account->forceFill(['socio_id' => null, 'preferenze' => null])->save();
        $this->assertSame('it', $account->preferredLocale());
    }

    #[DataProvider('altreLingue')]
    public function test_ogni_avviso_e_tradotto(string $lingua): void
    {
        $mancanti = [];
        Lang::handleMissingKeysUsing(function (string $chiave) use (&$mancanti): string {
            $mancanti[] = $chiave;

            return $chiave;
        });
        $anteprime = app(EmailAnteprimaService::class);
        foreach (self::AVVISI as $codice) {
            app()->setLocale('it');
            $italiano = $anteprime->mailMessage($codice, $this->associazione);
            $mancanti = [];
            app()->setLocale($lingua);
            $tradotto = $anteprime->mailMessage($codice, $this->associazione);
            $html = (string) $tradotto->render();
            $this->assertSame([], array_values(array_diff($mancanti, ['Tipo quota'])), "{$codice}: senza traduzione");
            $this->assertNotSame($italiano->subject, $tradotto->subject, $codice);
            $this->assertNotSame($italiano->salutation, $tradotto->salutation, $codice);
            $this->assertNotSame($italiano->greeting, $tradotto->greeting, $codice);
            $this->assertStringContainsString('<html lang="'.$lingua.'">', $html);
            // Un segnaposto dimenticato si vedrebbe nell'email
            $this->assertDoesNotMatchRegularExpression('/(?<![\w"]):(codice|titolo|data|posti|importo|associazione|nome|numero|entro|scadenza|motivo|saldo)\b/', strip_tags($html), $codice);
        }
        Lang::handleMissingKeysUsing(null);
        app()->setLocale('it');
    }

    #[DataProvider('altreLingue')]
    public function test_i_modelli_tradotti_hanno_gli_stessi_segnaposti(string $lingua): void
    {
        $segnaposti = function (string $testo): array {
            preg_match_all('/\{[A-Z_]+\}/', $testo, $m);
            $trovati = array_unique($m[0]);
            sort($trovati);

            return $trovati;
        };
        foreach (DefaultEmailTemplates::TRADUCIBILI as $codice) {
            $italiano = DefaultEmailTemplates::all()[$codice];
            $tradotto = DefaultEmailTemplates::tradotto($codice, $lingua);
            $this->assertNotNull($tradotto, $codice);
            foreach (['oggetto', 'corpo_html'] as $campo) {
                $this->assertSame($segnaposti($italiano[$campo]), $segnaposti($tradotto[$campo]), "{$codice} {$campo}");
                $this->assertNotSame($italiano[$campo], $tradotto[$campo]);
            }
        }
        $this->assertNull(DefaultEmailTemplates::tradotto('comunicazione', $lingua));
        $this->assertNull(DefaultEmailTemplates::tradotto('benvenuto', 'it'));
        $this->assertNull(DefaultEmailTemplates::tradotto('benvenuto', 'pt'));
    }

    #[DataProvider('altreLingue')]
    public function test_le_email_dei_modelli_partono_nella_lingua_del_socio(string $lingua): void
    {
        $this->modelli();
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456']);
        $socio = $this->socio(['lingua' => $lingua]);
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'stato' => 'Attiva', 'data_scadenza' => OraItaliana::giorno()->addDays(10)]);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays(5), 'importo' => 25]);

        $this->assertTrue(app(EmailBenvenutoService::class)->accoda($socio));
        app(TesseraIssuer::class)->accodaEmailRinnovo($tessera);
        app(InvioTessere::class)->invia($this->associazione, Tessera::allTenants()->with('socio')->get());
        $this->artisan('emails:send-reminders')->assertSuccessful();

        foreach (DefaultEmailTemplates::TRADUCIBILI as $codice) {
            $email = $this->inCoda($codice);
            $atteso = DefaultEmailTemplates::tradotto($codice, $lingua)['oggetto'];
            $inizio = strtok($atteso, '{');
            $this->assertStringContainsString(trim((string) $inizio), $email->subject, $codice);
            $this->assertStringNotContainsString('{', $email->subject);
        }
        $this->assertStringContainsString(__('Scarica la tessera (PDF)', [], $lingua), $this->inCoda('invio_tessera')->body_html);
        $quota = $this->inCoda('scadenza_quota')->body_html;
        $this->assertStringContainsString(__('Disiscriviti dalle email', [], $lingua), html_entity_decode($quota, ENT_QUOTES));
        $this->assertStringContainsString('<html lang="'.$lingua.'">', $quota);
        $this->assertStringContainsString(explode(' :', __('Bonifico a :intestatario, IBAN :iban, causale: :causale', [], $lingua))[0], $quota);
        $this->assertStringNotContainsString('causale', $quota);
        // La lingua del processo non cambia
        $this->assertSame('it', app()->getLocale());
    }

    public function test_senza_lingua_tutto_resta_in_italiano(): void
    {
        $this->modelli();
        $socio = $this->socio();
        // Anche se l'email nasce da una pagina aperta in un'altra lingua
        app()->setLocale('de');
        app(EmailBenvenutoService::class)->accoda($socio);
        app()->setLocale('it');
        $this->assertSame('Benvenuto in Circolo di prova, Anna!', $this->inCoda('benvenuto')->subject);
    }

    public function test_modello_modificato_resta_in_italiano_finche_non_si_traduce(): void
    {
        $this->modelli();
        $socio = $this->socio(['lingua' => 'en']);
        $this->modello('benvenuto')->update(['oggetto' => 'Ciao {NOME}!', 'corpo_html' => '<p>Testo nostro</p>']);
        app(EmailBenvenutoService::class)->accoda($socio);
        $this->assertSame('Ciao Anna!', $this->inCoda('benvenuto')->subject);
        $this->assertSame('it', $this->modello('benvenuto')->nella('en')['lingua']);

        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('email-templates.index', ['t' => 'benvenuto', 'lingua' => 'en']))->assertOk()->assertSee('Manca la traduzione')->assertSee('Ciao {NOME}!');
        $this->put(route('email-templates.update', 'benvenuto'), ['lingua' => 'en', 'oggetto' => 'Hi {NOME}!', 'corpo_html' => '<p>Our text</p><script>alert(1)</script>'])
            ->assertRedirect(route('email-templates.index', ['t' => 'benvenuto', 'lingua' => 'en']));

        $modello = $this->modello('benvenuto');
        // L'italiano e lo stato non cambiano
        $this->assertSame(['Ciao {NOME}!', true], [$modello->oggetto, $modello->attivo]);
        $this->assertStringNotContainsString('script', $modello->traduzioni['en']['corpo_html']);
        EmailQueue::allTenants()->delete();
        app(EmailBenvenutoService::class)->accoda($socio);
        $this->assertSame('Hi Anna!', $this->inCoda('benvenuto')->subject);
        $this->assertStringContainsString('Our text', $this->inCoda('benvenuto')->body_html);
        $this->assertSame('it', $modello->nella('fr')['lingua']);

        $this->get(route('email-templates.index', ['t' => 'benvenuto', 'lingua' => 'en']))->assertSee('Hi {NOME}!')->assertSee('Togli la traduzione');
        $this->delete(route('email-templates.traduzione.togli', ['benvenuto', 'en']))->assertSessionHas('success');
        $this->assertNull($this->modello('benvenuto')->traduzioni);
        $this->delete(route('email-templates.traduzione.togli', ['benvenuto', 'en']))->assertNotFound();
    }

    public function test_editor_delle_traduzioni_limiti_e_permessi(): void
    {
        $this->modelli();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        $this->get(route('email-templates.index', ['t' => 'benvenuto', 'lingua' => 'de']))->assertSee('Willkommen bei')->assertSee('traduzione del programma');
        // Le comunicazioni le scrive l'associazione: niente lingue
        $this->get(route('email-templates.index', ['t' => 'comunicazione', 'lingua' => 'de']))->assertDontSee('Deutsch');
        $this->put(route('email-templates.update', 'comunicazione'), ['lingua' => 'de', 'oggetto' => 'x', 'corpo_html' => '<p>x</p>'])->assertNotFound();
        $this->put(route('email-templates.update', 'benvenuto'), ['lingua' => 'pt', 'oggetto' => 'x', 'corpo_html' => '<p>x</p>'])->assertSessionHasErrors('lingua');

        $this->lingue();
        $this->get(route('email-templates.index', ['t' => 'benvenuto', 'lingua' => 'de']))->assertDontSee('Deutsch')->assertDontSee('Willkommen bei');
        $this->put(route('email-templates.update', 'benvenuto'), ['lingua' => 'de', 'oggetto' => 'x', 'corpo_html' => '<p>x</p>'])->assertSessionHasErrors('lingua');

        // Un operatore legge ma non traduce, e un'altra associazione non tocca i modelli di questa
        $this->lingue('de');
        $this->modello('benvenuto')->update(['traduzioni' => ['de' => ['oggetto' => 'Hallo', 'corpo_html' => '<p>Hallo</p>', 'corpo_json' => null]]]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->creaOperatore())->withSession(['associazione_id' => $this->associazione->id])
            ->delete(route('email-templates.traduzione.togli', ['benvenuto', 'de']))->assertForbidden();
        $altra = Associazione::factory()->create();
        DefaultEmailTemplates::seedFor($altra->id);
        $this->app['auth']->forgetGuards();
        $this->actingAs($this->creaAdminPer($altra))->withSession(['associazione_id' => $altra->id])
            ->delete(route('email-templates.traduzione.togli', ['benvenuto', 'de']))->assertNotFound();
        $this->assertSame('Hallo', $this->modello('benvenuto')->traduzioni['de']['oggetto']);
    }

    public function test_traduzione_propria_con_il_bonifico_non_lo_ripete(): void
    {
        $this->modelli();
        $this->associazione->impostazioni(BonificoSettings::class)->aggiorna(['attivo' => true, 'iban' => 'IT60X0542811101000000123456']);
        $this->modello('scadenza_quota')->update(['traduzioni' => ['en' => ['oggetto' => 'Fee', 'corpo_html' => '<p>{BONIFICO}</p>', 'corpo_json' => null]]]);
        Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio(['lingua' => 'en'])->id, 'data_pagamento' => null, 'data_scadenza' => OraItaliana::giorno()->addDays(5), 'importo' => 25]);
        $this->artisan('emails:send-reminders')->assertSuccessful();
        $this->assertSame(1, substr_count($this->inCoda('scadenza_quota')->body_html, 'Bank transfer to'));
    }

    public function test_un_avviso_vero_arriva_nella_lingua_del_socio(): void
    {
        $socio = $this->socio(['lingua' => 'en']);
        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'tipo' => 'Ordinaria', 'data_pagamento' => OraItaliana::giorno(), 'importo' => 25, 'anno' => 2027]);
        $tessera = Tessera::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'data_scadenza' => OraItaliana::giorno()->addDays(15)]);
        $socio->notify(new PagamentoQuotaNotification($quota));
        $socio->notify(new PromemoriaRinnovoNotification($tessera, 15));

        $messaggi = Mail::mailer('array')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage());
        $this->assertSame(['Fee payment confirmed 2027', 'Your membership card expires on 16/03/2027 — renew now'], $messaggi->map->getSubject()->all());
        $this->assertStringContainsString('Unsubscribe from emails', $messaggi[0]->getHtmlBody());
        $this->assertStringContainsString('in 15 days', $messaggi[1]->getTextBody() ?? $messaggi[1]->getHtmlBody());
        $this->assertSame('it', app()->getLocale());

        // Chi non ha scelto riceve l'italiano anche da una pagina aperta in un'altra lingua
        app()->setLocale('de');
        $bruno = $this->socio(['email' => 'bruno@example.com']);
        $bruno->notify(new BenvenutoSocioNotification($bruno));
        app()->setLocale('it');
        $this->assertSame('Benvenuto in Circolo di prova!', Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getSubject());
    }

    public function test_campagna_rinnovi_nella_lingua(): void
    {
        $this->configuraSmtp();
        $this->associazione->update(['costo_tessera' => 20]);
        $anna = $this->socio(['lingua' => 'es', 'nome' => 'Ana <b>']);
        $bruno = $this->socio(['email' => 'bruno@example.com', 'nome' => 'Bruno']);
        $esito = app(CampagnaRinnoviService::class)->inviaMassivo($this->associazione, 2027, [$anna->id, $bruno->id]);
        $this->assertSame(2, $esito['accodate']);
        [$sua, $italiana] = [EmailQueue::allTenants()->where('socio_id', $anna->id)->sole(), EmailQueue::allTenants()->where('socio_id', $bruno->id)->sole()];
        $this->assertSame('Renovación de la inscripción 2027 — Circolo di prova', $sua->subject);
        $this->assertStringContainsString('Ana &lt;b&gt;', $sua->body_html);
        $this->assertStringContainsString('<strong>2027</strong>', $sua->body_html);
        $this->assertSame('Rinnovo tesseramento 2027 — Circolo di prova', $italiana->subject);
        $this->assertStringContainsString('per <strong>l&#039;anno 2027</strong>', $italiana->body_html);
        $this->assertStringContainsString('Quota di rinnovo: <strong>&euro; 20,00</strong>', $italiana->body_html);
    }

    public function test_lingua_dal_modulo_di_iscrizione_fino_all_esito(): void
    {
        Notification::fake();
        $dati = ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'telefono' => '+39 333 0000001', 'data_nascita' => '1992-03-15', 'privacy' => '1'];
        $this->get('/a/circolo/iscriviti?lang=de')->assertOk();
        $this->post('/a/circolo/iscriviti', $dati)->assertRedirect();
        $url = '';
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, function ($n, $canali, $a, $lingua) use (&$url): bool {
            $url = $n->url;

            return $lingua === 'de';
        });
        $this->assertSame('de', IscrizioneDaConfermare::query()->withoutGlobalScopes()->sole()->dati_form['lingua']);

        // Il link si apre su un altro dispositivo, senza la sessione in tedesco
        $this->flushSession();
        app()->setLocale('it');
        $this->get($url)->assertRedirect();
        $socio = Socio::allTenants()->where('email', 'giulia@example.com')->sole();
        $this->assertSame('de', $socio->lingua);
        $richiesta = RichiestaIscrizione::allTenants()->where('socio_id', $socio->id)->sole();
        $this->assertArrayNotHasKey('lingua', $richiesta->dati_form);
        Notification::assertSentOnDemand(ConfermaRichiestaInviataNotification::class, fn ($n, $c, $a, $lingua): bool => $lingua === 'de');

        // Il rifiuto cancella i dati, ma l'esito arriva nella sua lingua
        app(ApprovazioneIscrizioneService::class)->rifiuta($richiesta, $this->admin, 'Prova');
        Notification::assertSentOnDemand(IscrizioneRifiutataNotification::class, fn ($n, $c, $a, $lingua): bool => $lingua === 'de' && $a->routes['mail'] === 'giulia@example.com');
    }

    public function test_senza_altre_lingue_il_modulo_non_scrive_niente(): void
    {
        $this->lingue();
        Notification::fake();
        $this->post('/a/circolo/iscriviti?lang=de', ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'telefono' => '+39 333 0000001', 'data_nascita' => '1992-03-15', 'privacy' => '1'])->assertRedirect();
        $pendente = IscrizioneDaConfermare::query()->withoutGlobalScopes()->sole();
        $this->assertNull($pendente->dati_form['lingua']);
        app(AvvisiIscrizione::class)->conferma($pendente, $this->associazione, 'https://example.com');
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, fn ($n, $c, $a, $lingua): bool => $lingua === 'it');
    }

    public function test_lingua_dalla_registrazione_e_dalle_preferenze(): void
    {
        Notification::fake();
        $this->get(route('pubblico.registrazione', ['circolo', 'lang' => 'fr']))->assertOk();
        $this->post(route('pubblico.registrazione.store', 'circolo'), ['nome' => 'Luc', 'cognome' => 'Blanc', 'email' => 'luc@example.com', 'password' => 'Fenicottero-Rosa-82!', 'password_confirmation' => 'Fenicottero-Rosa-82!', 'privacy' => '1'])->assertSessionHasNoErrors();
        $account = Account::query()->withoutGlobalScopes()->where('email', 'luc@example.com')->sole();
        $this->assertSame('fr', $account->preferredLocale());

        $socio = $this->socio();
        $account->forceFill(['socio_id' => $socio->id, 'email_verified_at' => now()])->save();
        $this->flushSession();
        $pagina = route('pubblico.account.preferenze', 'circolo');
        $this->actingAs($account, 'account')->get($pagina)->assertOk()->assertSee('Lingua delle email');
        $this->patch(route('pubblico.account.preferenze.aggiorna', 'circolo'), ['newsletter' => '1', 'lingua' => 'es'])->assertSessionHasNoErrors();
        $this->assertSame(['es', 'es', true], [$account->fresh()->preferenze['lingua'], $socio->fresh()->lingua, $account->fresh()->preferenze['newsletter']]);
        $this->patch(route('pubblico.account.preferenze.aggiorna', 'circolo'), ['lingua' => 'pt'])->assertSessionHasErrors('lingua');
        // Un modulo senza il campo non cancella la scelta
        $this->patch(route('pubblico.account.preferenze.aggiorna', 'circolo'), ['newsletter' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('es', $socio->fresh()->lingua);

        $this->lingue();
        $this->get($pagina)->assertDontSee('Lingua delle email');
    }

    public function test_cambio_dall_area_soci(): void
    {
        $socio = $this->socio(['telefono' => '333 1', 'password_hash' => bcrypt('Password-di-prova-1')]);
        $this->actingAs($socio, 'socio')->get(route('area-soci.profilo'))->assertOk()->assertSee('Lingua delle email')->assertSee('Français');
        $this->patch(route('area-soci.profilo.update'), ['telefono' => '333 2', 'lingua' => 'fr'])->assertSessionHasNoErrors();
        $this->assertSame(['fr', '333 2'], [$socio->fresh()->lingua, $socio->fresh()->telefono]);
        $this->patch(route('area-soci.profilo.update'), ['telefono' => '333 3'])->assertSessionHasNoErrors();
        $this->assertSame('fr', $socio->fresh()->lingua);
        $this->patch(route('area-soci.profilo.update'), ['lingua' => 'pt'])->assertSessionHasErrors('lingua');
        // Tornare all'italiano è una scelta come le altre
        $this->patch(route('area-soci.profilo.update'), ['lingua' => 'it'])->assertSessionHasNoErrors();
        $this->assertSame('it', $socio->fresh()->preferredLocale());
    }

    public function test_traduzioni_importate_da_un_archivio_si_ripuliscono(): void
    {
        $riga = fn (mixed $traduzioni): ?string => app(PulisciImportati::class)->riga('email_templates', ['traduzioni' => is_string($traduzioni) ? $traduzioni : json_encode($traduzioni)])['traduzioni'];

        $pulite = json_decode((string) $riga([
            'en' => ['oggetto' => 'Hi', 'corpo_html' => '<p>Hello</p><script>alert(1)</script><img src=x onerror=alert(2)>', 'corpo_json' => '{"pages":[]}'],
            'xx' => ['oggetto' => 'x', 'corpo_html' => '<p>x</p>'],
            'de' => ['oggetto' => ['x'], 'corpo_html' => '<p>x</p>'],
            'fr' => '<script>alert(3)</script>',
        ]), true);
        $this->assertSame(['en'], array_keys($pulite));
        $this->assertStringContainsString('Hello', $pulite['en']['corpo_html']);
        $this->assertStringNotContainsString('script', $pulite['en']['corpo_html']);
        $this->assertStringNotContainsString('onerror', $pulite['en']['corpo_html']);
        $this->assertNull($pulite['en']['corpo_json']);
        $this->assertNull($riga('non è json'));
        $this->assertNull($riga([]));
    }

    public function test_dati_ridotti_non_tengono_la_lingua(): void
    {
        $socio = $this->socio(['lingua' => 'en', 'stato' => Socio::STATO_RADIATO]);
        app(AnonimizzaSocio::class)->riduci($socio);
        $this->assertNull(Socio::allTenants()->withTrashed()->find($socio->id)->lingua);
    }
}
