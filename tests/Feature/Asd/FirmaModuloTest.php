<?php

namespace Tests\Feature\Asd;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\Privacy\DatiPersonali;
use App\Settings\AsdSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\Concerns\AllegatiModuloAsd;
use Tests\Concerns\ConfermaIscrizioneOspite;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 5 — firma tracciata nei moduli pubblici (pre-iscrizione
 * e iscrizione dal sito): facoltativa o obbligatoria, PNG ricodificato con
 * GD entro i limiti, documento privato del socio con le prove della firma
 * elettronica semplice, mai in dati_form.
 */
class FirmaModuloTest extends TestCase
{
    use AllegatiModuloAsd;
    use ConfermaIscrizioneOspite;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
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

    private function urlPreiscrizione(): string
    {
        return '/preiscrizione/'.$this->associazione->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function datiPreiscrizione(array $extra = []): array
    {
        return array_merge(['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'privacy_consenso' => '1'], $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function datiOspite(array $extra = []): array
    {
        return array_merge([
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => 'giulia@example.com',
            'telefono' => '+39 333 0000001',
            'data_nascita' => '1992-03-15',
            'privacy' => '1',
        ], $extra);
    }

    private function firma(string $modalita): void
    {
        $this->attivaAsd($this->associazione, ['firma_modulo' => $modalita]);
    }

    public function test_firma_obbligatoria_nella_preiscrizione_crea_documento_privato_e_prove(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        $this->get($this->urlPreiscrizione())->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('data-firma-canvas', false)
            ->assertSee('assets/js/firma-canvas.js', false)
            ->assertSee('Cancella')
            ->assertSee(app(AllegatiIscrizione::class)->testoFirma($this->associazione));

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione())
            ->assertSessionHasErrors(['firma_png' => 'Firma il modulo nel riquadro, oppure scrivi il tuo nome e spunta "Firmo scrivendo il mio nome".']);
        $this->assertSame(0, Socio::withoutGlobalScopes()->count());

        $this->withHeader('User-Agent', 'Browser di prova/1.0')
            ->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiFirma('Giulia Neri')))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('preiscrizione_inviata');

        $socio = Socio::withoutGlobalScopes()->where('email', 'giulia@example.com')->firstOrFail();
        $firma = FirmaModulo::withoutGlobalScopes()->where('socio_id', $socio->id)->firstOrFail();
        $this->assertSame('Giulia Neri', $firma->firmatario_nome);
        $this->assertSame('interessato', $firma->in_qualita_di);
        $this->assertSame('preiscrizione', $firma->origine);
        $this->assertSame('127.0.0.1', $firma->ip);
        $this->assertSame('Browser di prova/1.0', $firma->user_agent);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $firma->testo_hash);
        $this->assertNotNull($firma->firmata_at);

        $documento = DocumentoSocio::withoutGlobalScopes()->findOrFail($firma->documento_socio_id);
        $this->assertSame(DocumentoSocio::TIPO_FIRMA_MODULO, $documento->tipo_documento);
        $this->assertNull($documento->caricato_da);
        $this->assertNull($documento->verificato_at);
        $media = $documento->getFirstMedia(DocumentoSocio::COLLEZIONE_FILE);
        $this->assertNotNull($media);
        $this->assertSame('local', $media->disk);
        Storage::disk('local')->assertExists($documento->percorso_file);
        $this->assertSame([], Storage::disk('public')->allFiles(), 'Niente sul disco pubblico');
        $this->assertSame([], $this->fileIn('iscrizioni-in-sospeso'), 'Il parcheggio si svuota');
        $this->assertSame('image/png', getimagesizefromstring(Storage::disk('local')->get($documento->percorso_file))['mime']);
    }

    public function test_firma_facoltativa_si_puo_omettere_e_la_veste_di_tutore_resta(): void
    {
        $this->firma(AsdSettings::MODULO_FACOLTATIVA);

        $this->get($this->urlPreiscrizione())->assertOk()->assertSee('(facoltativa)');

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione())->assertSessionHasNoErrors();
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['email' => 'luca@example.com'] + $this->campiFirma('Anna Neri', 'tutore')))
            ->assertSessionHasNoErrors();
        $this->assertSame('tutore', FirmaModulo::withoutGlobalScopes()->sole()->in_qualita_di);

        // Firma senza nome di chi firma né veste: rifiutata
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['email' => 'eva@example.com', 'firma_png' => $this->firmaPng()]))
            ->assertSessionHasErrors(['firma_nome', 'firma_in_qualita_di']);
    }

    public function test_data_url_non_valido_o_troppo_grande_rifiutato(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        $casi = [
            'non è un data URL' => 'ciao',
            'jpeg' => 'data:image/jpeg;base64,'.base64_encode('ffd8ffe0'),
            'base64 non valido' => 'data:image/png;base64,%%%%',
            'non è un PNG' => 'data:image/png;base64,'.base64_encode('testo qualsiasi'),
            'troppo largo' => $this->firmaPng(AllegatiIscrizione::FIRMA_LARGHEZZA_MASSIMA + 1, 100),
            'troppo alto' => $this->firmaPng(300, AllegatiIscrizione::FIRMA_ALTEZZA_MASSIMA + 1),
            'troppo lungo' => 'data:image/png;base64,'.str_repeat('A', AllegatiIscrizione::FIRMA_LUNGHEZZA_MASSIMA),
        ];

        foreach ($casi as $caso => $valore) {
            $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['firma_png' => $valore, 'firma_nome' => 'Giulia', 'firma_in_qualita_di' => 'interessato']))
                ->assertSessionHasErrors('firma_png', $caso);
        }

        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_firma_vuota_rifiutata_dal_server(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        $vuota = function (bool $trasparente): string {
            $immagine = imagecreatetruecolor(600, 180);
            imagealphablending($immagine, false);
            imagesavealpha($immagine, true);
            imagefilledrectangle($immagine, 0, 0, 599, 179, $trasparente
                ? (int) imagecolorallocatealpha($immagine, 255, 255, 255, 127)
                : (int) imagecolorallocate($immagine, 255, 255, 255));
            ob_start();
            imagepng($immagine);
            $png = (string) ob_get_clean();
            imagedestroy($immagine);

            return 'data:image/png;base64,'.base64_encode($png);
        };

        foreach (['trasparente (canvas mai toccato)' => $vuota(true), 'tutta bianca' => $vuota(false)] as $caso => $valore) {
            $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['firma_png' => $valore, 'firma_nome' => 'Giulia', 'firma_in_qualita_di' => 'interessato']))
                ->assertSessionHasErrors(['firma_png' => 'La firma è vuota o non è valida: cancellala e firma di nuovo nel riquadro.'], null, 'default');
            $this->assertNull(app(AllegatiIscrizione::class)->ricodificaFirma($valore), $caso);
        }

        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // Un solo tratto basta
        $this->assertNotNull(app(AllegatiIscrizione::class)->ricodificaFirma($this->firmaPng()));
    }

    public function test_il_png_viene_ricodificato_senza_dati_estranei(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        // Chunk di testo inserito prima di IEND: non deve arrivare su disco
        $png = $this->pngGrezzo();
        $testo = 'tEXt'.'Comment'."\0".'<script>alert(1)</script>';
        $chunk = pack('N', strlen($testo) - 4).$testo.pack('N', crc32($testo));
        $png = substr($png, 0, -12).$chunk.substr($png, -12);

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione([
            'firma_png' => 'data:image/png;base64,'.base64_encode($png),
            'firma_nome' => 'Giulia Neri',
            'firma_in_qualita_di' => 'interessato',
        ]))->assertSessionHasNoErrors();

        $documento = DocumentoSocio::withoutGlobalScopes()->where('tipo_documento', DocumentoSocio::TIPO_FIRMA_MODULO)->sole();
        $salvato = Storage::disk('local')->get($documento->percorso_file);
        $this->assertStringNotContainsString('<script>', (string) $salvato);
        $this->assertStringNotContainsString('tEXt', (string) $salvato);
    }

    public function test_la_firma_non_finisce_in_sessione_dopo_un_errore_di_validazione(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        $this->from($this->urlPreiscrizione())
            ->post($this->urlPreiscrizione(), ['nome' => 'Giulia'] + $this->campiFirma())
            ->assertSessionHasErrors('email');

        $this->assertSame('Giulia', session()->getOldInput('nome'));
        $this->assertNull(session()->getOldInput('firma_png'));
        $this->assertSame('Giulia Neri', session()->getOldInput('firma_nome'));
    }

    public function test_ospite_firma_fuori_da_dati_form_in_entrambe_le_tabelle(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);

        $this->get('/a/polisportiva/iscriviti')->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('data-firma-canvas', false)
            ->assertSee('assets/js/firma-canvas.js', false);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite())
            ->assertSessionHasErrors(['firma_png' => 'Firma il modulo nel riquadro, oppure scrivi il tuo nome e spunta "Firmo scrivendo il mio nome".']);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($this->campiFirma()))->assertSessionHasNoErrors();
        $pendente = IscrizioneDaConfermare::withoutGlobalScopes()->sole();
        foreach (AllegatiIscrizione::CAMPI as $campo) {
            $this->assertArrayNotHasKey($campo, $pendente->dati_form);
        }

        $this->confermaIscrizioneOspite('giulia@example.com')->assertSessionHasNoErrors();

        $richiesta = RichiestaIscrizione::withoutGlobalScopes()->sole();
        foreach (AllegatiIscrizione::CAMPI as $campo) {
            $this->assertArrayNotHasKey($campo, $richiesta->dati_form);
        }
        $firma = FirmaModulo::withoutGlobalScopes()->sole();
        $this->assertSame($richiesta->socio_id, $firma->socio_id);
        $this->assertSame('iscrizione_online', $firma->origine);
    }

    public function test_iscrizione_con_account_salva_la_firma_senza_metterla_in_dati_form(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Marco', 'cognome' => 'Blu', 'email' => 'marco@example.com']);

        $this->actingAs($account, 'account')->get('/a/polisportiva/iscriviti')->assertOk()
            ->assertSee('value="Marco Blu"', false);

        $this->actingAs($account, 'account')
            ->post('/a/polisportiva/iscriviti', ['telefono' => '+39 333 0000002', 'data_nascita' => '1990-01-01'] + $this->campiFirma('Marco Blu'))
            ->assertSessionHasNoErrors();

        $richiesta = RichiestaIscrizione::withoutGlobalScopes()->sole();
        $this->assertArrayNotHasKey('firma_png', $richiesta->dati_form);
        $this->assertArrayNotHasKey('firma_nome', $richiesta->dati_form);
        $this->assertSame('Marco Blu', FirmaModulo::withoutGlobalScopes()->sole()->firmatario_nome);
        $this->assertSame([], $this->fileIn('iscrizioni-in-sospeso'));
    }

    public function test_rinnovo_dati_con_firma(): void
    {
        $this->firma(AsdSettings::MODULO_FACOLTATIVA);
        $token = str_repeat('a', 64);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'giulia@example.com']);
        $socio->forceFill(['rinnovo_token' => $token, 'rinnovo_token_expires' => now()->addDay()])->save();

        $this->get($this->urlPreiscrizione().'?token='.$token)->assertOk()
            ->assertSee('value="'.e($socio->nome.' '.$socio->cognome).'"', false);

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['renewal_token' => $token] + $this->campiFirma()))
            ->assertSessionHasNoErrors();

        $firma = FirmaModulo::withoutGlobalScopes()->sole();
        $this->assertSame($socio->id, $firma->socio_id);
        $this->assertSame('rinnovo_dati', $firma->origine);
    }

    public function test_tipo_documento_firma_e_impronta_del_testo(): void
    {
        $this->assertArrayHasKey(DocumentoSocio::TIPO_FIRMA_MODULO, DocumentoSocio::TIPI_DOCUMENTO);

        $allegati = app(AllegatiIscrizione::class);
        $a = $allegati->impronta($this->associazione, ['nome' => 'Giulia', 'custom_field' => ['b' => 2, 'a' => 1], 'firma_png' => 'x']);
        $b = $allegati->impronta($this->associazione, ['custom_field' => ['a' => 1, 'b' => 2], 'nome' => 'Giulia', 'renewal_token' => 'segreto']);
        $this->assertSame($a, $b, 'Stessi dati in ordine diverso, senza allegati né token: stessa impronta');
        $this->assertNotSame($a, $allegati->impronta($this->associazione, ['nome' => 'Giulio']));
    }

    public function test_merge_e_export_gdpr_includono_le_firme(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiFirma()))->assertSessionHasNoErrors();
        $duplicato = Socio::withoutGlobalScopes()->where('email', 'giulia@example.com')->firstOrFail();
        $principale = Socio::factory()->create(['associazione_id' => $this->associazione->id]);

        $export = app(DatiPersonali::class)->socio($duplicato);
        $this->assertCount(1, $export['firme_modulo']);
        $this->assertSame('Giulia Neri', $export['firme_modulo'][0]['firmatario_nome']);

        $esito = app(MergeSociService::class)->merge($principale, $duplicato);
        $this->assertSame(1, $esito['firme_modulo']);
        $this->assertSame($principale->id, FirmaModulo::withoutGlobalScopes()->sole()->socio_id);
    }

    public function test_export_collega_la_firma_al_file_e_l_eliminazione_porta_via_tutto(): void
    {
        $this->firma(AsdSettings::MODULO_OBBLIGATORIA);
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiFirma()))->assertSessionHasNoErrors();
        $socio = Socio::withoutGlobalScopes()->where('email', 'giulia@example.com')->firstOrFail();
        $firma = FirmaModulo::withoutGlobalScopes()->sole();

        // Export: la riga della firma dice quale file dell'archivio è l'immagine
        $export = app(DatiPersonali::class)->socio($socio);
        $fileFirma = $export['firme_modulo'][0]['file_nell_archivio'];
        $this->assertNotNull($fileFirma);
        $this->assertContains($fileFirma, array_column($export['documenti'], 'file_nell_archivio'));
        $this->assertSame('127.0.0.1', $export['firme_modulo'][0]['ip'], 'Le prove della firma sono dati dell\'interessato');

        // Il registro attività non copia IP e user agent della firma
        $registro = Activity::query()->where('subject_type', $firma->getMorphClass())->where('subject_id', $firma->id)->get();
        $this->assertNotEmpty($registro);
        foreach ($registro as $voce) {
            $json = json_encode([$voce->properties, $voce->attribute_changes]);
            $this->assertStringNotContainsString('127.0.0.1', (string) $json);
            $this->assertStringNotContainsString('user_agent', (string) $json);
        }

        // Eliminazione definitiva del socio: firma, documento e file vanno via
        $percorso = DocumentoSocio::withoutGlobalScopes()->findOrFail($firma->documento_socio_id)->percorso_file;
        Storage::disk('local')->assertExists($percorso);
        $socio->forceDelete();
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->withTrashed()->count());
        Storage::disk('local')->assertMissing($percorso);
    }

    public function test_configurazione_salva_le_modalita_e_spiega_la_firma_semplice(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione);

        $this->actingAs($admin)->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('name="firma_modulo"', false)
            ->assertSee('name="certificato_modulo"', false)
            ->assertSee('firma elettronica semplice');

        $this->actingAs($admin)->post(route('configurazioni.asd'), [
            'attiva' => '1',
            'tipo_ente' => 'asd',
            'certificato_blocco_checkin' => 'nessuno',
            'certificato_eta_esenzione' => 6,
            'firma_modulo' => 'obbligatoria',
            'certificato_modulo' => 'facoltativa',
        ])->assertSessionHasNoErrors();

        $asd = $this->associazione->fresh()->asd();
        $this->assertSame('obbligatoria', $asd->firma_modulo);
        $this->assertSame('facoltativa', $asd->certificato_modulo);

        // Form di una versione precedente (campi assenti): restano quelli salvati
        $this->actingAs($admin)->post(route('configurazioni.asd'), [
            'attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6,
        ])->assertSessionHasNoErrors();
        $this->assertSame('obbligatoria', $this->associazione->fresh()->asd()->firma_modulo);

        $this->actingAs($admin)->post(route('configurazioni.asd'), [
            'attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6,
            'firma_modulo' => 'sempre',
        ])->assertSessionHasErrors('firma_modulo');
    }

    public function test_impostazioni_di_default_e_normalizzazione(): void
    {
        $asd = $this->associazione->asd();
        $this->assertSame(AsdSettings::MODULO_NO, $asd->firma_modulo);
        $this->assertSame(AsdSettings::MODULO_NO, $asd->certificato_modulo);

        $asd->aggiorna(['firma_modulo' => 'qualcosa', 'certificato_modulo' => 'obbligatoria']);
        $asd = $this->associazione->fresh()->asd();
        $this->assertSame(AsdSettings::MODULO_NO, $asd->firma_modulo);
        $this->assertSame(AsdSettings::MODULO_OBBLIGATORIA, $asd->certificato_modulo);
    }
}
