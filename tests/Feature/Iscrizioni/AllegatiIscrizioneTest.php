<?php

namespace Tests\Feature\Iscrizioni;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\IscrizioneDaConfermare;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Iscrizioni\ConfermaEmailIscrizioneNotification;
use App\Services\Iscrizioni\AllegatiIscrizione;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Privacy\ArchivioDatiPersonali;
use App\Settings\ModuliSettings;
use App\Support\Media\RiduciImmagine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;
use Tests\TestCase;
use ZipArchive;

/**
 * Certificato medico e firma tracciata a schermo nel modulo di iscrizione
 * del sito (issue #104): opzioni in Moduli pubblici, validazione del file e
 * della firma, archiviazione sul disco privato, passaggio del certificato
 * tra i documenti del socio all'approvazione, firma visibile solo alla
 * segreteria della stessa associazione, pulizia dei file al rifiuto e alla
 * scadenza della conferma di un ospite.
 */
class AllegatiIscrizioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Account $account;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['honeypot.enabled' => false]);
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        // Più invii dello stesso modulo per test: il limite 5/minuto non c'entra
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->associazione = Associazione::factory()->create([
            'frontend_pubblico_attivo' => true,
            'iscrizioni_socio_aperte' => true,
            'modalita_iscrizione' => Associazione::MODALITA_PREISCRIZIONE,
        ]);
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    private function imposta(string $certificato, string $firma): void
    {
        ModuliSettings::per($this->associazione)->aggiorna([
            'certificato_iscrizione' => $certificato,
            'firma_iscrizione' => $firma,
        ]);
    }

    private function url(): string
    {
        return '/a/'.$this->associazione->slug.'/iscriviti';
    }

    /** PNG con un tratto nero su sfondo trasparente, come lo produce il canvas. */
    private function firmaValida(int $larghezza = 600, int $altezza = 200): string
    {
        $img = imagecreatetruecolor($larghezza, $altezza);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagesetthickness($img, 4);
        imageline($img, 20, 150, (int) ($larghezza * 0.8), 40, imagecolorallocate($img, 17, 17, 17));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    private function firmaVuota(): string
    {
        $img = imagecreatetruecolor(600, 200);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        imagedestroy($img);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /** @return array<string, mixed> */
    private function dati(array $extra = []): array
    {
        return array_merge([
            'telefono' => '3331234567',
            'data_nascita' => '1990-05-10',
            'citta' => 'Milano',
        ], $extra);
    }

    private function invia(array $extra = []): TestResponse
    {
        return $this->actingAs($this->account, 'account')->post($this->url(), $this->dati($extra));
    }

    private function certificatoPdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('certificato.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    private function scadenza(): string
    {
        return now()->addYear()->toDateString();
    }

    private function ultimaRichiesta(): RichiestaIscrizione
    {
        return RichiestaIscrizione::withoutGlobalScopes()->latest()->firstOrFail();
    }

    // ── Modulo ────────────────────────────────────────────────────────

    public function test_con_le_opzioni_spente_il_modulo_resta_quello_di_prima(): void
    {
        $this->actingAs($this->account, 'account')->get($this->url())
            ->assertOk()
            ->assertDontSee('data-firma-canvas', false)
            ->assertDontSee('name="certificato"', false)
            ->assertDontSee('multipart/form-data', false)
            ->assertDontSee('firma-canvas.js', false);

        $this->invia()->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $this->assertNull($richiesta->firma_percorso);
        $this->assertNull($richiesta->certificato_percorso);
    }

    public function test_con_le_opzioni_attive_il_modulo_mostra_canvas_e_certificato(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_FACOLTATIVO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->actingAs($this->account, 'account')->get($this->url())
            ->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="certificato"', false)
            ->assertSee('name="certificato_scadenza"', false)
            ->assertSee('data-firma-canvas', false)
            ->assertSee('aria-label="Riquadro della firma"', false)
            ->assertSee('assets/js/firma-canvas.js', false);
    }

    public function test_le_impostazioni_si_salvano_dalla_pagina_moduli(): void
    {
        $this->actingAs($this->admin)->post(route('configurazioni.moduli'), [
            'colore_primario' => '#0D9488',
            'certificato_iscrizione' => ModuliSettings::ALLEGATO_OBBLIGATORIO,
            'firma_iscrizione' => ModuliSettings::ALLEGATO_OBBLIGATORIO,
        ])->assertSessionHasNoErrors();

        $moduli = ModuliSettings::per($this->associazione->fresh());
        $this->assertSame(ModuliSettings::ALLEGATO_OBBLIGATORIO, $moduli->certificato_iscrizione);
        $this->assertSame(ModuliSettings::ALLEGATO_OBBLIGATORIO, $moduli->firma_iscrizione);

        // La firma non può essere "facoltativa"
        $this->actingAs($this->admin)->post(route('configurazioni.moduli'), [
            'colore_primario' => '#0D9488',
            'firma_iscrizione' => ModuliSettings::ALLEGATO_FACOLTATIVO,
        ])->assertSessionHasErrors('firma_iscrizione');
    }

    // ── Certificato ───────────────────────────────────────────────────

    public function test_certificato_facoltativo_si_puo_omettere(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_FACOLTATIVO, ModuliSettings::ALLEGATO_NO);

        $this->invia()->assertSessionHasNoErrors();

        $this->assertNull($this->ultimaRichiesta()->certificato_percorso);
    }

    public function test_certificato_facoltativo_caricato_resta_privato_con_la_richiesta(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_FACOLTATIVO, ModuliSettings::ALLEGATO_NO);

        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico_agonistico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();

        $richiesta = $this->ultimaRichiesta();
        $this->assertNotNull($richiesta->certificato_percorso);
        $this->assertStringStartsWith('iscrizioni/'.$this->associazione->id.'/', $richiesta->certificato_percorso);
        Storage::disk('local')->assertExists($richiesta->certificato_percorso);
        $this->assertSame('certificato.pdf', $richiesta->certificato_nome_file);
        $this->assertSame('certificato_medico_agonistico', $richiesta->certificato_tipo);
        $this->assertSame($this->scadenza(), $richiesta->certificato_scadenza?->toDateString());
        // Nulla degli allegati nello snapshot del modulo
        $this->assertArrayNotHasKey('certificato', $richiesta->dati_form);
        $this->assertArrayNotHasKey('certificato_scadenza', $richiesta->dati_form);
    }

    public function test_certificato_obbligatorio_mancante_blocca_l_invio(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);

        $this->invia()->assertSessionHasErrors('certificato');

        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
    }

    public function test_certificato_con_file_non_ammesso_o_troppo_grande_viene_rifiutato(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);

        $this->invia([
            'certificato' => UploadedFile::fake()->createWithContent('certificato.html', '<script>alert(1)</script>'),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasErrors('certificato');

        // Estensione .pdf ma contenuto HTML: il MIME letto dal contenuto non
        // è ammesso (file vero: quelli finti di UploadedFile::fake() danno il
        // MIME dal nome)
        $html = tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($html, '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
        $this->invia([
            'certificato' => new UploadedFile($html, 'certificato.pdf', null, null, true),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasErrors('certificato');

        $this->invia([
            'certificato' => UploadedFile::fake()->create('certificato.pdf', AllegatiIscrizione::CERTIFICATO_KB_MASSIMI + 1, 'application/pdf'),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasErrors('certificato');

        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_certificato_scaduto_o_senza_scadenza_viene_rifiutato(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);

        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => now()->subDay()->toDateString(),
        ])->assertSessionHasErrors('certificato_scadenza');

        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
        ])->assertSessionHasErrors('certificato_scadenza');

        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'documento_identita',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasErrors('certificato_tipo');
    }

    public function test_foto_del_certificato_con_troppi_pixel_viene_rifiutata(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);

        // Solo l'intestazione PNG: 10000x6000 (60 MP) oltre la soglia di
        // RiduciImmagine, che la lascerebbe com'è con l'EXIF
        $larghezza = 10000;
        $altezza = 6000;
        $this->assertGreaterThan(RiduciImmagine::PIXEL_MASSIMI, $larghezza * $altezza);
        $ihdr = pack('NNCCCCC', $larghezza, $altezza, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));
        $file = tempnam(sys_get_temp_dir(), 'cert');
        file_put_contents($file, $png);

        $this->invia([
            'certificato' => new UploadedFile($file, 'certificato.png', null, null, true),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasErrors('certificato');

        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    // ── Firma ─────────────────────────────────────────────────────────

    public function test_firma_valida_viene_salvata_ricodificata_sul_disco_privato(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->invia(['firma' => $this->firmaValida()])->assertSessionHasNoErrors();

        $richiesta = $this->ultimaRichiesta();
        $this->assertNotNull($richiesta->firma_percorso);
        $this->assertNotNull($richiesta->firmata_at);
        Storage::disk('local')->assertExists($richiesta->firma_percorso);
        Storage::disk('public')->assertMissing($richiesta->firma_percorso);
        $info = getimagesizefromstring((string) Storage::disk('local')->get($richiesta->firma_percorso));
        $this->assertSame(IMAGETYPE_PNG, $info[2]);
        $this->assertArrayNotHasKey('firma', $richiesta->dati_form);
    }

    public function test_firma_obbligatoria_mancante_o_non_valida_viene_rifiutata(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->invia()->assertSessionHasErrors('firma');
        $this->invia(['firma' => 'non una firma'])->assertSessionHasErrors('firma');
        // Prefisso giusto ma contenuto non PNG
        $this->invia(['firma' => 'data:image/png;base64,'.base64_encode('<svg onload="alert(1)"></svg>')])->assertSessionHasErrors('firma');
        // JPEG travestito da PNG
        $jpeg = imagecreatetruecolor(50, 50);
        ob_start();
        imagejpeg($jpeg);
        $byte = (string) ob_get_clean();
        imagedestroy($jpeg);
        $this->invia(['firma' => 'data:image/png;base64,'.base64_encode($byte)])->assertSessionHasErrors('firma');
        // Canvas mai toccato: PNG valido ma senza tratti
        $this->invia(['firma' => $this->firmaVuota()])->assertSessionHasErrors('firma');
        // base64 non valido
        $this->invia(['firma' => 'data:image/png;base64,@@@@'])->assertSessionHasErrors('firma');

        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_firma_troppo_pesante_o_troppo_grande_viene_rifiutata(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        // Oltre il peso massimo: rumore casuale, che il PNG non comprime
        $img = imagecreatetruecolor(400, 400);
        for ($y = 0; $y < 400; $y++) {
            for ($x = 0; $x < 400; $x++) {
                imagesetpixel($img, $x, $y, random_int(0, 0xFFFFFF));
            }
        }
        ob_start();
        imagepng($img, null, 0);
        $pesante = (string) ob_get_clean();
        imagedestroy($img);
        $this->assertGreaterThan(AllegatiIscrizione::FIRMA_BYTE_MASSIMI, strlen($pesante));
        $this->invia(['firma' => 'data:image/png;base64,'.base64_encode($pesante)])->assertSessionHasErrors('firma');

        // Dimensioni oltre il limite, anche se leggero
        $this->invia(['firma' => $this->firmaValida(AllegatiIscrizione::FIRMA_LARGHEZZA_MASSIMA + 10, 100)])->assertSessionHasErrors('firma');

        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());
    }

    public function test_la_firma_non_finisce_in_sessione_dopo_un_errore(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->invia(['firma' => $this->firmaValida()])
            ->assertSessionHasErrors('certificato')
            ->assertSessionMissing('_old_input.firma');
    }

    // ── Firma: consultazione della segreteria ─────────────────────────

    public function test_la_segreteria_vede_firma_e_certificato_nella_pagina_delle_richieste(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_FACOLTATIVO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia([
            'firma' => $this->firmaValida(),
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();

        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))
            ->assertOk()
            ->assertSee(route('richieste-iscrizione.firma', $richiesta), false)
            ->assertSee(route('richieste-iscrizione.certificato', $richiesta), false);

        $risposta = $this->actingAs($this->admin)->get(route('richieste-iscrizione.firma', $richiesta));
        $risposta->assertOk();
        $this->assertSame('image/png', $risposta->headers->get('Content-Type'));
        $this->assertSame('nosniff', $risposta->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $risposta->headers->get('Cache-Control'));

        $this->actingAs($this->admin)->get(route('richieste-iscrizione.certificato', $richiesta))->assertOk();
    }

    public function test_la_firma_non_e_visibile_fuori_dalla_segreteria_dell_associazione(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia(['firma' => $this->firmaValida()])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $url = route('richieste-iscrizione.firma', $richiesta);

        // Ospite (e account del sito pubblico): al login del back office
        auth('account')->logout();
        $this->get($url)->assertRedirect('/login');

        // Segreteria di un'altra associazione: la richiesta non esiste per lei
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $this->actingAs($estraneo)->get($url)->assertNotFound();
        $this->actingAs($estraneo)->get(route('richieste-iscrizione.certificato', $richiesta))->assertNotFound();

        // Nessun URL pubblico: il file non sta sul disco public
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    // ── Esito ─────────────────────────────────────────────────────────

    public function test_all_approvazione_il_certificato_diventa_un_documento_del_socio(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia([
            'firma' => $this->firmaValida(),
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico_agonistico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $percorsoCertificato = $richiesta->certificato_percorso;

        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.approva', $richiesta), ['genera_quota' => '0'])
            ->assertSessionHas('success');

        $richiesta->refresh();
        $documento = DocumentoSocio::withoutGlobalScopes()->where('socio_id', $richiesta->socio_id)->sole();
        $this->assertSame('certificato_medico_agonistico', $documento->tipo_documento);
        $this->assertSame($this->scadenza(), $documento->data_scadenza?->toDateString());
        $this->assertSame('certificato.pdf', $documento->nome_file);
        $this->assertSame($this->admin->id, $documento->caricato_da);
        Storage::disk('local')->assertExists($documento->percorso_file);

        // La richiesta punta al documento; il file della richiesta non c'è più
        $this->assertSame($documento->id, $richiesta->certificato_documento_id);
        $this->assertNull($richiesta->certificato_percorso);
        Storage::disk('local')->assertMissing($percorsoCertificato);

        // La firma resta con la richiesta, consultabile
        Storage::disk('local')->assertExists($richiesta->firma_percorso);
        $this->actingAs($this->admin)->get(route('richieste-iscrizione.firma', $richiesta))->assertOk();

        // Il socio ora scarica il certificato dalla sua scheda
        $this->actingAs($this->admin)
            ->get(route('soci.documenti.download', [$richiesta->socio_id, $documento->id]))
            ->assertOk();
    }

    private function richiestaConCertificato(): RichiestaIscrizione
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);
        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();

        return $this->ultimaRichiesta();
    }

    public function test_approvazione_con_il_file_del_certificato_sparito_non_viene_salvata(): void
    {
        $richiesta = $this->richiestaConCertificato();
        Storage::disk('local')->delete($richiesta->certificato_percorso);

        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.approva', $richiesta), ['genera_quota' => '0'])
            ->assertSessionHas('error');

        $richiesta->refresh();
        $this->assertTrue($richiesta->isInAttesa());
        $this->assertNotNull($richiesta->certificato_percorso);
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
    }

    public function test_copia_del_certificato_non_riuscita_lascia_l_originale(): void
    {
        $richiesta = $this->richiestaConCertificato();
        $percorso = $richiesta->certificato_percorso;

        // Il disco local non lancia eccezioni: una copia fallita si vede solo
        // dal file che manca
        Event::listen(MediaHasBeenAddedEvent::class, function (MediaHasBeenAddedEvent $evento): void {
            Storage::disk('local')->delete($evento->media->getPathRelativeToRoot());
        });

        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.approva', $richiesta), ['genera_quota' => '0'])
            ->assertSessionHas('error');

        $richiesta->refresh();
        $this->assertTrue($richiesta->isInAttesa());
        $this->assertSame($percorso, $richiesta->certificato_percorso);
        $this->assertNull($richiesta->certificato_documento_id);
        Storage::disk('local')->assertExists($percorso);
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        // Nessun resto della copia
        $this->assertSame([$percorso], Storage::disk('local')->allFiles());
    }

    public function test_l_archivio_dell_account_contiene_il_certificato_registrato(): void
    {
        $richiesta = $this->richiestaConCertificato();
        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.approva', $richiesta), ['genera_quota' => '0'])
            ->assertSessionHas('success');

        $documento = DocumentoSocio::withoutGlobalScopes()->sole();
        $account = $this->account->fresh();
        $this->assertSame($richiesta->refresh()->socio_id, $account->socio_id);

        [$zip, $cartella] = app(ArchivioDatiPersonali::class)->creaOra($account);
        $archivio = new ZipArchive;
        $this->assertTrue($archivio->open($zip) === true);
        $nomi = [];
        for ($i = 0; $i < $archivio->numFiles; $i++) {
            $nomi[] = (string) $archivio->getNameIndex($i);
        }
        $contenuto = $archivio->getFromName('documenti/'.$documento->id.'-certificato.pdf');
        $archivio->close();
        $cartella->delete();

        $this->assertContains('documenti/'.$documento->id.'-certificato.pdf', $nomi);
        $this->assertSame((string) Storage::disk('local')->get($documento->percorso_file), $contenuto);
    }

    public function test_al_rifiuto_firma_e_certificato_vengono_cancellati(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia([
            'firma' => $this->firmaValida(),
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $firma = $richiesta->firma_percorso;
        $certificato = $richiesta->certificato_percorso;

        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.rifiuta', $richiesta), ['motivo' => 'Dati incompleti'])
            ->assertSessionHas('success');

        $richiesta->refresh();
        $this->assertNull($richiesta->firma_percorso);
        $this->assertNull($richiesta->certificato_percorso);
        Storage::disk('local')->assertMissing($firma);
        Storage::disk('local')->assertMissing($certificato);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
    }

    public function test_eliminando_la_richiesta_o_il_socio_i_file_vanno_via(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia(['firma' => $this->firmaValida()])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $firma = $richiesta->firma_percorso;

        // Eliminazione definitiva del socio (diritto all'oblio)
        Socio::withoutGlobalScopes()->findOrFail($richiesta->socio_id)->forceDelete();
        Storage::disk('local')->assertMissing($firma);
        $this->assertNull($richiesta->refresh()->firma_percorso);

        // Eliminazione della richiesta
        $this->account = Account::factory()->verificato()->create(['associazione_id' => $this->associazione->id]);
        $this->invia(['firma' => $this->firmaValida()])->assertSessionHasNoErrors();
        $seconda = RichiestaIscrizione::withoutGlobalScopes()->where('account_id', $this->account->id)->sole();
        $firma = $seconda->firma_percorso;
        Storage::disk('local')->assertExists($firma);
        $seconda->delete();
        Storage::disk('local')->assertMissing($firma);
    }

    public function test_se_l_eliminazione_del_socio_fallisce_i_file_restano(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        $this->invia(['firma' => $this->firmaValida()])->assertSessionHasNoErrors();
        $richiesta = $this->ultimaRichiesta();
        $firma = $richiesta->firma_percorso;

        // Un altro listener fallisce prima del DELETE, fuori da una transazione
        Socio::forceDeleting(fn () => throw new RuntimeException('DELETE non riuscito'));

        try {
            Socio::withoutGlobalScopes()->findOrFail($richiesta->socio_id)->forceDelete();
            $this->fail('Il forceDelete doveva fallire.');
        } catch (RuntimeException $e) {
            $this->assertSame('DELETE non riuscito', $e->getMessage());
        }

        $this->assertNotNull(Socio::withoutGlobalScopes()->find($richiesta->socio_id));
        Storage::disk('local')->assertExists($firma);
        $this->assertSame($firma, $richiesta->refresh()->firma_percorso);
    }

    public function test_iscrizione_diretta_il_certificato_aspetta_il_controllo_della_segreteria(): void
    {
        $this->associazione->update(['modalita_iscrizione' => Associazione::MODALITA_DIRETTA]);
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_NO);

        $this->invia([
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ])->assertSessionHasNoErrors();

        $richiesta = $this->ultimaRichiesta();
        $this->assertTrue($richiesta->isApprovata());
        // Nessun documento: al check-in il certificato non vale finché nessuno lo guarda
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
        $this->assertTrue($richiesta->haCertificatoDaRegistrare());

        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))
            ->assertOk()
            ->assertSee(route('richieste-iscrizione.certificato.registra', $richiesta), false);

        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.certificato.registra', $richiesta))
            ->assertSessionHas('success');

        $documento = DocumentoSocio::withoutGlobalScopes()->where('socio_id', $richiesta->socio_id)->sole();
        $this->assertSame('certificato_medico', $documento->tipo_documento);
        $this->assertFalse($richiesta->refresh()->haCertificatoDaRegistrare());

        // Una seconda volta non c'è più nulla da registrare
        $this->actingAs($this->admin)
            ->post(route('richieste-iscrizione.certificato.registra', $richiesta))
            ->assertSessionHas('error');
        $this->assertSame(1, DocumentoSocio::withoutGlobalScopes()->count());
    }

    // ── Ospiti ────────────────────────────────────────────────────────

    public function test_ospite_gli_allegati_aspettano_la_conferma_dell_email(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_OBBLIGATORIO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->post($this->url(), $this->dati([
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => 'giulia.neri@example.com',
            'privacy' => '1',
            'firma' => $this->firmaValida(),
            'certificato' => $this->certificatoPdf(),
            'certificato_tipo' => 'certificato_medico',
            'certificato_scadenza' => $this->scadenza(),
        ]))->assertSessionHasNoErrors();

        $pendente = IscrizioneDaConfermare::withoutGlobalScopes()->sole();
        $this->assertArrayNotHasKey('firma', $pendente->dati_form);
        $this->assertArrayNotHasKey('certificato', $pendente->dati_form);
        $firma = $pendente->allegati['firma']['percorso'];
        Storage::disk('local')->assertExists($firma);
        $this->assertSame(0, RichiestaIscrizione::withoutGlobalScopes()->count());

        $url = null;
        Notification::assertSentOnDemand(ConfermaEmailIscrizioneNotification::class, function (ConfermaEmailIscrizioneNotification $n, array $c, AnonymousNotifiable $d) use (&$url): bool {
            $url = $n->url;

            return true;
        });
        $this->get((string) $url)->assertSessionHas('success');

        $richiesta = $this->ultimaRichiesta();
        $this->assertSame($firma, $richiesta->firma_percorso);
        Storage::disk('local')->assertExists($firma);
        Storage::disk('local')->assertExists($richiesta->certificato_percorso);
    }

    public function test_ospite_conferma_scaduta_i_file_vengono_cancellati(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->post($this->url(), $this->dati([
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => 'giulia.neri@example.com',
            'privacy' => '1',
            'firma' => $this->firmaValida(),
        ]))->assertSessionHasNoErrors();

        $pendente = IscrizioneDaConfermare::withoutGlobalScopes()->sole();
        $firma = $pendente->allegati['firma']['percorso'];
        Storage::disk('local')->assertExists($firma);

        $this->travel(FormIscrizioneService::ORE_VALIDITA_CONFERMA + 1)->hours();
        $this->artisan('model:prune', ['--model' => IscrizioneDaConfermare::class])->assertSuccessful();

        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
        Storage::disk('local')->assertMissing($firma);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_ospite_la_pulizia_delle_scadute_non_tocca_i_file_di_una_conferma_appena_riuscita(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);

        $this->post($this->url(), $this->dati([
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => 'giulia.neri@example.com',
            'privacy' => '1',
            'firma' => $this->firmaValida(),
        ]))->assertSessionHasNoErrors();

        // La pulizia legge la riga; nel frattempo la conferma la consuma con
        // una query diretta e i file passano alla richiesta
        $letta = IscrizioneDaConfermare::withoutGlobalScopes()->sole();
        $firma = $letta->allegati['firma']['percorso'];
        $this->assertSame(1, IscrizioneDaConfermare::withoutGlobalScopes()->whereKey($letta->id)->delete());

        // Il DELETE della pulizia non trova più nulla: i file restano
        $letta->delete();
        Storage::disk('local')->assertExists($firma);
    }

    public function test_ospite_gia_socio_nessun_file_resta_sul_disco(): void
    {
        $this->imposta(ModuliSettings::ALLEGATO_NO, ModuliSettings::ALLEGATO_OBBLIGATORIO);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'giulia.neri@example.com']);

        // Risposta identica (niente oracolo), ma i file non restano
        $this->post($this->url(), $this->dati([
            'nome' => 'Giulia',
            'cognome' => 'Neri',
            'email' => 'giulia.neri@example.com',
            'privacy' => '1',
            'firma' => $this->firmaValida(),
        ]))->assertSessionHas('success');

        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
