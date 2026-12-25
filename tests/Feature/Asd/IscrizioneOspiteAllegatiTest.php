<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Iscrizioni\IscrizioneException;
use App\Services\Moduli\RegistroConsensi;
use App\Settings\AsdSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Tests\Concerns\AllegatiModuloAsd;
use Tests\Concerns\ConfermaIscrizioneOspite;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 5 — allegati dell'iscrizione da ospite: firma e
 * certificato parcheggiati su disco privato con la riga in attesa di
 * conferma, spostati al socio alla conferma, eliminati alla scadenza, al
 * prune e sul percorso neutro dei duplicati, mai lasciati su disco da una
 * transazione fallita. Con la modalità spenta o le impostazioni a "no" i
 * due moduli restano quelli di prima.
 */
class IscrizioneOspiteAllegatiTest extends TestCase
{
    use AllegatiModuloAsd;
    use ConfermaIscrizioneOspite;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');

        Storage::fake('local');
        Notification::fake();
        config(['honeypot.enabled' => false]);
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->associazione = Associazione::factory()->create([
            'slug' => 'polisportiva',
            'frontend_pubblico_attivo' => true,
            'iscrizioni_socio_aperte' => true,
            'modalita_iscrizione' => 'preiscrizione',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array<string, mixed>
     */
    private function datiOspite(string $email = 'giulia@example.com'): array
    {
        return [
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => $email,
            'telefono' => '+39 333 0000001',
            'data_nascita' => '1992-03-15',
            'privacy' => '1',
        ];
    }

    private function attivaAllegati(): void
    {
        $this->attivaAsd($this->associazione, [
            'firma_modulo' => AsdSettings::MODULO_FACOLTATIVA,
            'certificato_modulo' => AsdSettings::MODULO_FACOLTATIVA,
        ]);
    }

    private function inviaConAllegati(string $email = 'giulia@example.com'): IscrizioneDaConfermare
    {
        $this->withHeader('User-Agent', 'Telefono di Giulia')
            ->post('/a/polisportiva/iscriviti', $this->datiOspite($email) + $this->campiFirma() + $this->campiCertificato())
            ->assertSessionHasNoErrors()
            ->assertRedirect('/a/polisportiva/iscriviti/inviata');

        return IscrizioneDaConfermare::withoutGlobalScopes()->where('email', $email)->sole();
    }

    /**
     * File del disco privato fuori dal parcheggio (i media dei documenti).
     *
     * @return list<string>
     */
    private function fileDeiDocumenti(): array
    {
        return array_values(array_filter(
            Storage::disk('local')->allFiles(),
            fn (string $file) => ! str_starts_with($file, IscrizioneDaConfermare::CARTELLA_ALLEGATI.'/'),
        ));
    }

    public function test_allegati_parcheggiati_e_spostati_al_socio_alla_conferma(): void
    {
        $this->attivaAllegati();
        $pendente = $this->inviaConAllegati();

        $cartella = 'iscrizioni-in-sospeso/'.$this->associazione->id.'/'.$pendente->id;
        $this->assertSame($cartella, $pendente->cartella());
        $this->assertCount(2, $this->fileIn($cartella));
        $this->assertSame($cartella.'/firma.png', $pendente->allegati['firma']['percorso']);
        $this->assertStringStartsWith($cartella.'/certificato-', $pendente->allegati['certificato']['percorso']);
        $this->assertSame('non_agonistico', $pendente->allegati['certificato']['sottotipo']);
        $this->assertSame('Telefono di Giulia', $pendente->allegati['firma']['user_agent']);
        // Cifrati come dati_form: nel database non si legge nulla
        $grezzo = (string) DB::table('iscrizioni_da_confermare')->where('id', $pendente->id)->value('allegati');
        $this->assertStringNotContainsString('firma.png', $grezzo);
        $this->assertStringNotContainsString('Giulia', $grezzo);
        $this->assertSame([], $this->fileDeiDocumenti());

        $this->withHeader('User-Agent', 'Computer di casa')
            ->get(app(FormIscrizioneService::class)->linkConferma($pendente, $this->associazione))
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->fileIn('iscrizioni-in-sospeso'), 'Parcheggio svuotato dopo il commit');
        $richiesta = RichiestaIscrizione::withoutGlobalScopes()->sole();
        $documenti = DocumentoSocio::withoutGlobalScopes()->where('socio_id', $richiesta->socio_id)->get();
        $this->assertEqualsCanonicalizing(['certificato_medico', 'firma_modulo'], $documenti->pluck('tipo_documento')->all());
        foreach ($documenti as $documento) {
            Storage::disk('local')->assertExists($documento->percorso_file);
        }
        $this->assertCount(2, $this->fileDeiDocumenti());

        // Le prove della firma sono quelle dell'invio del modulo, non del clic
        $firma = FirmaModulo::withoutGlobalScopes()->sole();
        $this->assertSame('Telefono di Giulia', $firma->user_agent);
        $this->assertSame('2026-12-10 10:00:00', $firma->firmata_at->format('Y-m-d H:i:s'));
    }

    public function test_conferme_scadute_eliminate_con_i_loro_file_al_prossimo_invio(): void
    {
        $this->attivaAllegati();
        $scaduta = $this->inviaConAllegati('prima@example.com');
        $this->assertCount(2, $this->fileIn($scaduta->cartella()));

        Carbon::setTestNow('2026-12-12 11:00:00');
        $nuova = $this->inviaConAllegati('seconda@example.com');

        $this->assertNull(IscrizioneDaConfermare::withoutGlobalScopes()->find($scaduta->id));
        $this->assertSame([], $this->fileIn($scaduta->cartella()));
        $this->assertCount(2, $this->fileIn($nuova->cartella()));
    }

    public function test_prune_elimina_i_file_parcheggiati(): void
    {
        $this->attivaAllegati();
        $scaduta = $this->inviaConAllegati();

        Carbon::setTestNow('2026-12-12 11:00:00');
        $this->artisan('model:prune', ['--model' => [IscrizioneDaConfermare::class]])->assertSuccessful();

        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
        $this->assertSame([], $this->fileIn($scaduta->cartella()));
    }

    public function test_email_gia_di_un_socio_risposta_neutra_e_nessun_file_salvato(): void
    {
        $this->attivaAllegati();
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'giulia@example.com']);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite() + $this->campiFirma() + $this->campiCertificato())
            ->assertSessionHasNoErrors()
            ->assertRedirect('/a/polisportiva/iscriviti/inviata');

        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
    }

    public function test_conferma_fallita_non_lascia_file_e_si_puo_riprovare(): void
    {
        $this->attivaAllegati();
        $pendente = $this->inviaConAllegati();

        // I consensi si registrano dopo i documenti, nella stessa transazione
        $consensi = $this->mock(RegistroConsensi::class);
        $consensi->shouldReceive('regole')->andReturn([]);
        $consensi->shouldReceive('registra')->andThrow(new RuntimeException('database non disponibile'));

        try {
            app(FormIscrizioneService::class)->confermaOspite($pendente->id, $this->associazione);
            $this->fail('La conferma doveva fallire');
        } catch (RuntimeException $e) {
            $this->assertSame('database non disponibile', $e->getMessage());
        }

        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame([], $this->fileDeiDocumenti(), 'I file copiati vanno via con il rollback');
        $this->assertCount(2, $this->fileIn($pendente->cartella()), 'Il parcheggio resta per un nuovo tentativo');
        $this->assertNotNull(IscrizioneDaConfermare::withoutGlobalScopes()->find($pendente->id));
    }

    public function test_file_parcheggiato_mancante_ferma_la_conferma_con_un_errore_chiaro(): void
    {
        $this->attivaAllegati();
        $pendente = $this->inviaConAllegati();

        // Il certificato sparisce dal parcheggio prima del clic sul link
        Storage::disk('local')->delete($pendente->allegati['certificato']['percorso']);

        $this->get(app(FormIscrizioneService::class)->linkConferma($pendente, $this->associazione))
            ->assertRedirect()
            ->assertSessionHasErrors(['iscrizione' => IscrizioneException::allegatoNonDisponibile()->getMessage()]);

        // Nessun socio senza il certificato inviato, niente file orfani
        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());
        $this->assertSame([], $this->fileDeiDocumenti());
    }

    public function test_copia_incompleta_del_file_ferma_la_conferma(): void
    {
        $this->attivaAllegati();
        $pendente = $this->inviaConAllegati();

        // La copia tra i documenti del socio si interrompe a metà
        Event::listen(MediaHasBeenAddedEvent::class, function (MediaHasBeenAddedEvent $evento): void {
            Storage::disk('local')->put($evento->media->getPathRelativeToRoot(), 'x');
        });

        try {
            app(FormIscrizioneService::class)->confermaOspite($pendente->id, $this->associazione);
            $this->fail('La conferma doveva fallire');
        } catch (IscrizioneException $e) {
            $this->assertSame(IscrizioneException::allegatoNonDisponibile()->getMessage(), $e->getMessage());
        }

        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertSame([], $this->fileDeiDocumenti(), 'La copia incompleta va via con il rollback');
        $this->assertCount(2, $this->fileIn($pendente->cartella()), 'Il parcheggio resta');
    }

    public function test_salvataggio_della_riga_fallito_non_lascia_file_parcheggiati(): void
    {
        $this->attivaAllegati();
        IscrizioneDaConfermare::saving(fn () => throw new RuntimeException('disco pieno'));

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite() + $this->campiFirma() + $this->campiCertificato())
            ->assertServerError();

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_preiscrizione_fallita_non_lascia_file(): void
    {
        $this->attivaAllegati();
        $consensi = $this->mock(RegistroConsensi::class);
        $consensi->shouldReceive('regole')->andReturn([]);
        $consensi->shouldReceive('messaggi')->andReturn([]);
        $consensi->shouldReceive('registra')->andThrow(new RuntimeException('database non disponibile'));

        $this->from('/preiscrizione/'.$this->associazione->id)
            ->post('/preiscrizione/'.$this->associazione->id, ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'privacy_consenso' => '1'] + $this->campiFirma() + $this->campiCertificato())
            ->assertSessionHas('error');

        $this->assertNull(session()->getOldInput('firma_png'), 'La firma non torna in sessione');
        $this->assertSame('Giulia', session()->getOldInput('nome'));
        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_preiscrizione_duplicata_scarta_gli_allegati(): void
    {
        $this->attivaAllegati();
        $esistente = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'giulia@example.com']);

        $this->post('/preiscrizione/'.$this->associazione->id, ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'privacy_consenso' => '1'] + $this->campiFirma() + $this->campiCertificato())
            ->assertSessionHas('preiscrizione_inviata');

        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->where('socio_id', $esistente->id)->count());
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Con la modalità spenta (anche con le impostazioni salvate) o con
     * "no": stessi campi, nessun multipart, stessi dati_form di prima, e
     * firma o file inviati comunque vengono ignorati.
     */
    public function test_modalita_spenta_o_impostazioni_a_no_moduli_come_prima(): void
    {
        $scenari = [
            'spenta con impostazioni salvate' => fn () => $this->associazione->asd()->aggiorna([
                'attiva' => false, 'firma_modulo' => AsdSettings::MODULO_OBBLIGATORIA, 'certificato_modulo' => AsdSettings::MODULO_OBBLIGATORIA,
            ]),
            'attiva con no' => fn () => $this->attivaAsd($this->associazione, [
                'firma_modulo' => AsdSettings::MODULO_NO, 'certificato_modulo' => AsdSettings::MODULO_NO,
            ]),
        ];

        $pagine = [];
        $indice = 0;
        foreach ($scenari as $scenario => $configura) {
            $configura();
            $indice++;

            foreach (['/a/polisportiva/iscriviti', '/preiscrizione/'.$this->associazione->id] as $url) {
                $this->flushSession();
                $html = (string) $this->get($url)->assertOk()->getContent();
                foreach (['enctype=', 'firma_png', 'firma_nome', 'certificato_file', 'certificato_scadenza', 'data-firma-modulo', 'firma-canvas.js'] as $assente) {
                    $this->assertStringNotContainsString($assente, $html, "{$scenario}: {$url} non deve contenere {$assente}");
                }
                // Il token CSRF cambia con la sessione
                $pagine[$url][] = (string) preg_replace('/(name="_token" value="|name="csrf-token" content=")[^"]+/', '$1', $html);
            }

            // Iscrizione da ospite: dati_form identico ai campi del modulo
            $email = "ospite{$indice}@example.com";
            $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite($email) + $this->campiFirma() + $this->campiCertificato())
                ->assertSessionHasNoErrors();
            $richiesta = RichiestaIscrizione::withoutGlobalScopes()->whereHas('socio', fn ($q) => $q->withoutGlobalScopes()->where('email', $email))->sole();
            $this->assertEqualsCanonicalizing($this->datiOspite($email), $richiesta->dati_form, $scenario);

            // Pre-iscrizione
            $this->post('/preiscrizione/'.$this->associazione->id, ['nome' => 'Pre', 'cognome' => 'Iscritto', 'email' => "pre{$indice}@example.com", 'privacy_consenso' => '1'] + $this->campiFirma() + $this->campiCertificato())
                ->assertSessionHasNoErrors()
                ->assertSessionHas('preiscrizione_inviata');
        }

        // Account: anche salva() ignora firma e file
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'account@example.com']);
        $this->actingAs($account, 'account')
            ->post('/a/polisportiva/iscriviti', ['telefono' => '+39 333 0000003', 'data_nascita' => '1990-01-01'] + $this->campiFirma() + $this->campiCertificato())
            ->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing(['telefono' => '+39 333 0000003', 'data_nascita' => '1990-01-01'], RichiestaIscrizione::withoutGlobalScopes()->where('account_id', $account->id)->sole()->dati_form);

        // Le due configurazioni danno la stessa pagina
        foreach ($pagine as $url => [$spenta, $attivaConNo]) {
            $this->assertSame($spenta, $attivaConNo, $url);
        }

        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertNull(IscrizioneDaConfermare::withoutGlobalScopes()->first()?->allegati);
    }
}
