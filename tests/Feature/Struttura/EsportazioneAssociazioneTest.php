<?php

namespace Tests\Feature\Struttura;

use App\Models\Abilitazione;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\EmailLog;
use App\Models\Esportazione;
use App\Models\MandatoSepa;
use App\Models\Quota;
use App\Models\RispostaSondaggio;
use App\Models\Socio;
use App\Models\Sondaggio;
use App\Models\TipoAbilitazione;
use App\Models\Utente;
use App\Notifications\Struttura\EsportazioneNotification;
use App\Services\Esportazione\EsportaAssociazione;
use App\Services\Esportazione\MappaDati;
use App\Services\Sistema\CronDiRiserva;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Mockery\MockInterface;
use Tests\TestCase;
use ZipArchive;

/** Archivio completo dell'associazione: cosa contiene, chi lo chiede e quanto dura. */
class EsportazioneAssociazioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('local');
        Storage::fake('media_private');
        Notification::fake();
        $this->mock(TwoFactorAuthenticationProvider::class, fn (MockInterface $m) => $m->shouldReceive('verify')->andReturnUsing(fn (string $segreto, string $codice): bool => $codice === '123456'));
        $this->associazione = Associazione::factory()->create(['nome' => 'Gli Amici']);
        $this->admin = $this->utente('admin_associazione');
        $this->come($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function utente(string $ruolo): Utente
    {
        $fabbrica = $ruolo === 'admin_associazione' ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore();
        $utente = $fabbrica->create(['associazione_id' => $this->associazione->id, 'password_hash' => 'Password-di-prova-1']);
        $utente->forceFill(['two_factor_secret' => encrypt('SEGRETO'), 'two_factor_confirmed_at' => now()])->save();
        $utente->syncRoles([$ruolo]);

        return $utente;
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @var array{password: string, codice: string} */
    private const CONFERMA = ['password' => 'Password-di-prova-1', 'codice' => '123 456'];

    private function zip(): ZipArchive
    {
        $esportazione = Esportazione::query()->latest()->firstOrFail();
        $this->assertSame('pronta', $esportazione->stato);
        $risposta = $this->post(route('esportazione.scarica', $esportazione), self::CONFERMA)->assertOk();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($risposta->baseResponse->getFile()->getPathname()));

        return $zip;
    }

    /** @return list<array<string, mixed>> */
    private function righe(ZipArchive $zip, string $tabella): array
    {
        return array_map(fn (string $r): array => json_decode($r, true), array_filter(explode("\n", (string) $zip->getFromName("dati/{$tabella}.jsonl"))));
    }

    public function test_ogni_tabella_e_ogni_colonna_segreta_hanno_una_decisione(): void
    {
        $mappa = app(MappaDati::class);
        $this->assertSame([], $mappa->dimenticate(), 'Tabella nuova: aggiungila a COLLEGATE o a ESCLUSE con il motivo, oppure dalle associazione_id.');

        $innocue = ['consensi.chiave', 'documenti_verificabili.chiave_valida', 'carnet_movimenti.chiave_scalo', 'email_templates.default_hash', 'firme_modulo.testo_hash', 'prenotazioni.qr_token', 'moduli.invito', 'votazioni_riunione.segreta', 'riunioni.invito', 'rimborsi_prenotazioni.online_chiave', 'richieste_segreteria_messaggi.dalla_segreteria'];
        foreach ($mappa->tabelle() as $tabella) {
            foreach (Schema::getColumnListing($tabella) as $colonna) {
                if (preg_match('/password|token|secret|segret|_hash|chiave|_key|recovery|invito/', $colonna) === 1 && ! in_array($tabella.'.'.$colonna, $innocue, true)) {
                    $this->assertContains($colonna, MappaDati::SEGRETE[$tabella] ?? [], "{$tabella}.{$colonna}: è un segreto? Mettila in SEGRETE o tra le innocue.");
                }
            }
        }
        // Le impostazioni cifrate non hanno senso fuori da qui
        foreach (glob(app_path('Settings/*.php')) ?: [] as $file) {
            if (preg_match('/Crypt::encrypt|cifrat[ae]\b.*;/', (string) file_get_contents($file)) === 1) {
                preg_match("/return '(\w+)';/", (string) file_get_contents($file), $m);
                $this->assertContains($m[1], MappaDati::IMPOSTAZIONI_ESCLUSE, basename($file));
            }
        }
    }

    public function test_l_archivio_ha_tutto_e_solo_quello_dell_associazione(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => '=Anna', 'password_hash' => 'Password-di-prova-1']);
        $cestinato = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $cestinato->delete();
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id]);
        $documento = fn (Socio $s): DocumentoSocio => tap(DocumentoSocio::query()->withoutGlobalScopes()->create(['associazione_id' => $s->associazione_id, 'socio_id' => $s->id, 'nome_file' => 'carta.pdf', 'percorso_file' => '', 'tipo_documento' => 'Altro']), function (DocumentoSocio $d): void {
            $media = $d->addMedia(UploadedFile::fake()->createWithContent('carta.pdf', 'contenuto '.$d->id))->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);
            $d->forceFill(['percorso_file' => $media->getPathRelativeToRoot()])->save();
        });
        $mio = $documento($socio);
        $documento($estraneo);
        Storage::disk('local')->put('documenti/vecchio.pdf', 'vecchio');
        $legacy = DocumentoSocio::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome_file' => 'vecchio.pdf', 'percorso_file' => 'documenti/vecchio.pdf', 'tipo_documento' => 'Altro']);
        MandatoSepa::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'intestatario' => 'Anna', 'iban' => 'IT60X0542811101000000123456', 'riferimento' => 'M1', 'firmato_il' => '2027-01-01']);

        $quota = Quota::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id]);
        $quota->forceFill(['payment_token' => str_repeat('ab', 32)])->save();
        EmailLog::query()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'to_email' => 'anna@example.com', 'subject' => 'Rinnovo', 'body_html' => 'https://example.com/paga/'.$quota->payment_token, 'status' => 'sent', 'sent_at' => now()]);
        $sondaggio = Sondaggio::query()->create(['associazione_id' => $this->associazione->id, 'domanda' => 'Dove?', 'opzioni' => ['Mare', 'Monti']]);
        RispostaSondaggio::query()->forceCreate(['associazione_id' => $this->associazione->id, 'sondaggio_id' => $sondaggio->id, 'votante_type' => $cestinato->getMorphClass(), 'votante_id' => $cestinato->id, 'opzione' => 1]);

        $this->get(route('esportazione.index'))->assertOk()->assertSee('Prepara l\'archivio', false);
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors()->assertRedirect();
        $zip = $this->zip();

        foreach (app(MappaDati::class)->tabelle() as $tabella) {
            $this->assertNotFalse($zip->locateName("dati/{$tabella}.jsonl"), $tabella);
            foreach ($this->righe($zip, $tabella) as $riga) {
                $this->assertContains($riga['associazione_id'] ?? $this->associazione->id, [$this->associazione->id], $tabella);
            }
        }
        $tutto = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $tutto .= $zip->getFromIndex($i);
        }
        foreach ([$altra->id, $estraneo->id, $estraneo->email] as $altrui) {
            $this->assertStringNotContainsString($altrui, $tutto);
        }
        $this->assertSame([1, null], [$this->righe($zip, 'risposte_sondaggio')[0]['opzione'], $this->righe($zip, 'risposte_sondaggio')[0]['created_at']]);
        $this->assertNotSame($cestinato->id, $this->righe($zip, 'risposte_sondaggio')[0]['votante_id']);
        foreach ([$quota->payment_token, $socio->refresh()->password_hash, $this->admin->refresh()->password_hash, $this->admin->two_factor_secret] as $segreto) {
            $this->assertStringNotContainsString((string) $segreto, $tutto);
        }

        $soci = collect($this->righe($zip, 'soci'));
        $this->assertEqualsCanonicalizing([$socio->id, $cestinato->id], $soci->pluck('id')->all());
        $this->assertSame('=Anna', $soci->firstWhere('id', $socio->id)['nome']);
        $this->assertStringContainsString("'=Anna", (string) $zip->getFromName('csv/soci.csv'));
        $this->assertSame('IT60X0542811101000000123456', $this->righe($zip, 'mandati_sepa')[0]['iban']);
        $this->assertSame([['utente_id' => $this->admin->id, 'ruolo' => 'admin_associazione']], $this->righe($zip, 'utenti_ruoli'));
        $this->assertSame('contenuto '.$mio->id, $zip->getFromName('file/'.$mio->getFirstMedia(DocumentoSocio::COLLEZIONE_FILE)->disk.'/'.$mio->percorso_file));
        $this->assertSame('vecchio', $zip->getFromName('file/local/'.$legacy->percorso_file));
        $manifesto = json_decode((string) $zip->getFromName('manifesto.json'), true);
        $this->assertSame([1, 2, ['trovati' => 2, 'mancanti' => 0]], [$manifesto['formato'], $manifesto['righe']['soci'], $manifesto['file']]);
        $this->assertStringContainsString('Gli Amici', (string) $zip->getFromName('LEGGIMI.txt'));
        // Restano solo gli ZIP
        $this->assertSame([], Storage::disk('local')->directories(Esportazione::query()->sole()->cartella()));
        Notification::assertSentTo($this->admin, EsportazioneNotification::class, fn ($n): bool => $n->esito === 'pronta');
        $this->assertSame(2, DB::table('activity_log')->where('log_name', 'accessi')->whereIn('event', ['esportazione', 'scaricato'])->count());
    }

    public function test_servono_password_codice_e_verifica_in_due_passaggi(): void
    {
        $this->post(route('esportazione.store'), ['password' => 'sbagliata', 'codice' => '123456'])->assertSessionHasErrors('codice');
        $this->post(route('esportazione.store'), ['password' => 'Password-di-prova-1', 'codice' => '000000'])->assertSessionHasErrors('codice');
        for ($i = 0; $i < 3; $i++) {
            $this->post(route('esportazione.store'), ['password' => 'x', 'codice' => 'x']);
        }
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasErrors('codice');
        $this->travel(11)->minutes();
        $this->admin->forceFill(['two_factor_confirmed_at' => null])->save();
        $this->get(route('esportazione.index'))->assertOk()->assertSee('attivala dal tuo profilo');
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasErrors('codice');
        $this->assertSame(0, Esportazione::query()->count());
    }

    public function test_il_presidente_non_porta_via_le_schede_che_non_puo_leggere(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $abilitazione = fn (string $nome, bool $riservata): Abilitazione => Abilitazione::query()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'conseguita_il' => '2026-01-10', 'registrata_da' => 'Prova',
            'tipo_id' => TipoAbilitazione::query()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'riservata' => $riservata])->id,
        ]);
        $soccorso = $abilitazione('Primo soccorso', false);
        $abilitazione('Casellario', true);
        $presidente = $this->utente('presidente');
        $this->come($presidente);
        $this->get(route('esportazione.index'))->assertOk()->assertSee('alcune schede riservate');
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors();
        $zip = $this->zip();
        foreach (['sinistri', 'schede_minore', 'movimenti_ingresso'] as $tabella) {
            $this->assertFalse($zip->locateName("dati/{$tabella}.jsonl"), $tabella);
        }
        // Delle abilitazioni mancano solo i controlli riservati
        $this->assertSame([$soccorso->id], array_column($this->righe($zip, 'abilitazioni'), 'id'));
        $this->assertStringContainsString('abilitazioni riservate', (string) $zip->getFromName('LEGGIMI.txt'));
        $this->assertStringContainsString('sinistri', (string) $zip->getFromName('LEGGIMI.txt'));
        Notification::assertSentTo($this->admin, EsportazioneNotification::class, fn ($n): bool => $n->esito === 'chiesta' && $n->chi === $presidente->nome_completo);

        // Permessi tolti dopo la richiesta
        $presidente->syncRoles(['segretario']);
        $this->app['auth']->forgetGuards();
        $this->come($presidente->refresh());
        $this->post(route('esportazione.scarica', Esportazione::query()->sole()), self::CONFERMA)->assertForbidden();

        // Ogni archivio lo scarica solo chi l'ha chiesto
        $this->come($this->admin);
        $this->post(route('esportazione.scarica', Esportazione::query()->sole()), self::CONFERMA)->assertNotFound();
    }

    public function test_senza_posta_l_archivio_e_gli_avvisi_vanno_avanti(): void
    {
        $altri = [$this->utente('admin_associazione'), $this->utente('admin_associazione')];
        Notification::swap(new ChannelManager($this->app));
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors()->assertRedirect(route('esportazione.index'));
        $this->assertSame('pronta', Esportazione::query()->sole()->stato);
        foreach ([$this->admin, ...$altri] as $utente) {
            $this->assertSame(1, $utente->notifications()->count());
        }
    }

    public function test_senza_cron_non_si_mette_in_coda_un_archivio_che_non_partirebbe(): void
    {
        $this->partialMock(CronDiRiserva::class, fn (MockInterface $m) => $m->shouldReceive('necessario')->andReturn(true));
        $this->post(route('esportazione.store'), self::CONFERMA)->assertRedirect(route('esportazione.index'))->assertSessionHas('error');
        $this->assertSame(0, Esportazione::query()->count());
    }

    public function test_c_e_anche_il_logo_di_prima_della_libreria_dei_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('loghi/vecchio.png', 'logo');
        $this->associazione->forceFill(['logo_url' => '/loghi/vecchio.png'])->save();
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors();
        $zip = $this->zip();
        $this->assertSame('logo', $zip->getFromName('file/public/loghi/vecchio.png'));
        $this->assertSame(['trovati' => 1, 'mancanti' => 0], json_decode((string) $zip->getFromName('manifesto.json'), true)['file']);
    }

    public function test_dopo_un_giorno_sparisce_e_altri_non_lo_vedono(): void
    {
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors();
        $esportazione = Esportazione::query()->sole();
        $this->post(route('esportazione.scarica', $esportazione), ['parte' => 2] + self::CONFERMA)->assertNotFound();

        $limitato = $this->utente('presidente');
        $limitato->forceFill(['limitato_sedi' => true])->save();
        foreach ([$this->utente('segretario'), $limitato] as $utente) {
            $this->come($utente);
            $this->get(route('esportazione.index'))->assertForbidden();
            $this->post(route('esportazione.store'), self::CONFERMA)->assertForbidden();
        }
        $altro = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $altro->syncRoles(['admin_associazione']);
        $this->come($altro);
        $this->post(route('esportazione.scarica', $esportazione), self::CONFERMA)->assertNotFound();

        $this->come($this->admin);
        $this->travel(25)->hours();
        $this->post(route('esportazione.scarica', $esportazione), self::CONFERMA)->assertNotFound();
        Storage::disk('local')->put('esportazioni/orfana/x.zip', 'x');
        $this->artisan('esportazioni:pulisci')->assertSuccessful();
        $this->assertSame('scaduta', $esportazione->refresh()->stato);
        $this->assertSame([], Storage::disk('local')->allFiles('esportazioni'));

        // Fermo da un giorno: si dichiara fallito e se ne può chiedere un altro
        $fermo = Esportazione::query()->create(['associazione_id' => $this->associazione->id, 'utente_id' => $this->admin->id, 'richiesta_da' => 'X', 'stato' => 'in_corso']);
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasErrors('esportazione');
        $this->travel(25)->hours();
        app(EsportaAssociazione::class)->pulisci();
        $this->assertSame('errore', $fermo->refresh()->stato);
        $this->post(route('esportazione.store'), self::CONFERMA)->assertSessionHasNoErrors();
    }
}
