<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Evento;
use App\Models\FirmaModulo;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\Asd\CertificatiMedici;
use App\Services\Iscrizioni\ApprovazioneIscrizioneService;
use App\Services\Tessere\IdentificaSocio;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Settings\AsdSettings;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\AllegatiModuloAsd;
use Tests\Concerns\ConfermaIscrizioneOspite;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 5 — certificato medico caricato dai moduli pubblici:
 * validazione del file, documento "da verificare" che non vale per il
 * controllo al check-in finché la segreteria non lo verifica, verifica
 * dalla pagina dei certificati e dalle richieste di iscrizione.
 */
class CertificatoModuloTest extends TestCase
{
    use AllegatiModuloAsd;
    use ConfermaIscrizioneOspite;
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');
        $this->seed(RolesSeeder::class);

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
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
        return array_merge(['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'privacy_consenso' => '1', 'data_nascita' => '1990-05-01'], $extra);
    }

    private function certificatoModulo(string $modalita, array $altre = []): void
    {
        $this->attivaAsd($this->associazione, ['certificato_modulo' => $modalita] + $altre);
    }

    private function certificatoCaricato(): DocumentoSocio
    {
        return DocumentoSocio::withoutGlobalScopes()->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)->sole();
    }

    private function stato(Socio $socio): string
    {
        $certificati = app(CertificatiMedici::class);
        $socio = $socio->fresh();

        return $certificati->valuta($socio, $certificati->documentoCorrente($socio), $this->associazione->fresh()->asd());
    }

    public function test_preiscrizione_con_certificato_obbligatorio(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_OBBLIGATORIA);

        $this->get($this->urlPreiscrizione())->assertOk()
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="certificato_file"', false)
            ->assertSee('accept="application/pdf,image/jpeg,image/png,image/webp"', false)
            ->assertDontSee('data-firma-canvas', false)
            ->assertDontSee('assets/js/firma-canvas.js', false);

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione())
            ->assertSessionHasErrors(['certificato_file' => 'Carica il certificato medico.']);

        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiCertificato()))->assertSessionHasNoErrors();

        $socio = Socio::withoutGlobalScopes()->where('email', 'giulia@example.com')->firstOrFail();
        $documento = $this->certificatoCaricato();
        $this->assertSame($socio->id, $documento->socio_id);
        $this->assertSame('non_agonistico', $documento->sottotipo);
        $this->assertSame('2027-12-10', $documento->data_scadenza->toDateString());
        $this->assertSame('2026-11-10', $documento->data_rilascio->toDateString());
        $this->assertSame('certificato.pdf', $documento->nome_file);
        $this->assertNull($documento->caricato_da);
        $this->assertNull($documento->verificato_at);
        $this->assertFalse($documento->isVerificato());
        $this->assertStringEndsWith('.pdf', $documento->percorso_file);
        Storage::disk('local')->assertExists($documento->percorso_file);
        $this->assertSame([], $this->fileIn('iscrizioni-in-sospeso'));
    }

    public function test_file_non_ammessi_rifiutati(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_FACOLTATIVA);

        $casi = [
            'testo travestito da pdf' => $this->fileReale('certificato.pdf', 'solo testo, nessun PDF'),
            'html travestito da pdf' => $this->fileReale('certificato.pdf', '<html><body><script>alert(1)</script></body></html>'),
            'troppo grande' => UploadedFile::fake()->create('certificato.pdf', AllegatiIscrizione::CERTIFICATO_KB_MASSIMI + 1, 'application/pdf'),
            'gif' => UploadedFile::fake()->image('certificato.gif'),
        ];

        foreach ($casi as $caso => $file) {
            $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiCertificato($file)))
                ->assertSessionHasErrors('certificato_file', $caso);
        }

        // Scaduto, senza tipo o senza scadenza
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['certificato_scadenza' => '2026-12-09'] + $this->campiCertificato()))
            ->assertSessionHasErrors(['certificato_scadenza' => 'Il certificato medico è già scaduto: carica quello in corso di validità.']);
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['certificato_sottotipo' => ''] + $this->campiCertificato()))
            ->assertSessionHasErrors('certificato_sottotipo');
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['certificato_scadenza' => ''] + $this->campiCertificato()))
            ->assertSessionHasErrors('certificato_scadenza');
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione(['certificato_rilascio' => '2026-12-11'] + $this->campiCertificato()))
            ->assertSessionHasErrors('certificato_rilascio');

        $this->assertSame(0, Socio::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());

        // Facoltativo: senza file la pre-iscrizione passa
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione())->assertSessionHasNoErrors();
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->count());
    }

    public function test_foto_del_certificato_ridotta_e_con_nome_sicuro(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_OBBLIGATORIA);

        $foto = UploadedFile::fake()->image('foto del certificato.jpg', 2600, 1400);
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiCertificato($foto)))->assertSessionHasNoErrors();

        $documento = $this->certificatoCaricato();
        $this->assertSame('foto del certificato.jpg', $documento->nome_file);
        $this->assertMatchesRegularExpression('#/certificato-[0-9a-f]{24}\.jpg$#', $documento->percorso_file);
        $info = getimagesizefromstring((string) Storage::disk('local')->get($documento->percorso_file));
        $this->assertSame(2000, $info[0], 'Lato lungo ridotto da RiduciImmagine');
    }

    public function test_ospite_con_certificato_nella_iscrizione_dal_sito(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_OBBLIGATORIA);

        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertSee('name="certificato_file"', false);

        $dati = ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'telefono' => '+39 333 0000001', 'data_nascita' => '1990-05-01', 'privacy' => '1'];
        $this->post('/a/polisportiva/iscriviti', $dati)->assertSessionHasErrors('certificato_file');

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $dati + $this->campiCertificato())->assertSessionHasNoErrors();

        $richiesta = RichiestaIscrizione::withoutGlobalScopes()->sole();
        $documento = $this->certificatoCaricato();
        $this->assertSame($richiesta->socio_id, $documento->socio_id);
        $this->assertNull($documento->verificato_at);
        $this->assertArrayNotHasKey('certificato_scadenza', $richiesta->dati_form);
        $this->assertArrayNotHasKey('certificato_file', $richiesta->dati_form);
    }

    public function test_da_verificare_non_vale_per_il_blocco_al_check_in_finche_non_e_verificato(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_OBBLIGATORIA, ['certificato_blocco_checkin' => AsdSettings::CHECKIN_BLOCCO]);
        $this->post($this->urlPreiscrizione(), $this->datiPreiscrizione($this->campiCertificato()))->assertSessionHasNoErrors();

        $socio = Socio::withoutGlobalScopes()->where('email', 'giulia@example.com')->firstOrFail();
        $socio->forceFill(['stato' => Socio::STATO_ATTIVO])->save();
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id]);
        $this->assertSame(CertificatiMedici::STATO_DA_VERIFICARE, $this->stato($socio));

        $identifica = app(IdentificaSocio::class);
        try {
            $identifica->controllaCertificato($socio->fresh());
            $this->fail('Il certificato da verificare non deve sbloccare il check-in');
        } catch (SocioNonAmmessoException $e) {
            $this->assertSame(SocioNonAmmessoException::CERTIFICATO_NON_VALIDO, $e->codice);
            $this->assertStringContainsString('da verificare', $e->getMessage());
        }

        // Anche dallo scanner degli eventi
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->postJson('/tessere/checkin', ['evento_id' => $evento->id, 'numero_tessera' => $tessera->numero_tessera])
            ->assertStatus(400)
            ->assertJsonPath('code', SocioNonAmmessoException::CERTIFICATO_NON_VALIDO);

        // Verificato dalla segreteria: ora vale
        $documento = $this->certificatoCaricato();
        $this->actingAs($this->admin)->from('/certificati-medici')
            ->post(route('certificati-medici.verifica', $documento))
            ->assertRedirect('/certificati-medici')
            ->assertSessionHas('success', 'Certificato verificato: ora vale per il controllo al check-in.');

        $documento->refresh();
        $this->assertNotNull($documento->verificato_at);
        $this->assertSame($this->admin->id, $documento->verificato_da);
        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($socio));
        $identifica->controllaCertificato($socio->fresh());

        // Seconda verifica: nessun cambio
        $prima = $documento->verificato_at;
        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $documento))
            ->assertSessionHas('success', 'Il certificato era già verificato.');
        $this->assertEquals($prima, $documento->fresh()->verificato_at);
    }

    public function test_un_verificato_valido_resta_il_corrente_anche_con_uno_nuovo_da_verificare(): void
    {
        $this->attivaAsd($this->associazione, ['certificato_blocco_checkin' => AsdSettings::CHECKIN_BLOCCO]);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-05-01', 'stato' => Socio::STATO_ATTIVO]);
        $verificato = $this->certificato($socio, ['data_scadenza' => '2027-03-01']);
        $nuovo = $this->certificato($socio, ['data_scadenza' => '2027-12-01', 'verificato_at' => null]);
        $this->assertNotNull($verificato->fresh()->verificato_at, 'Senza verificato_at esplicito il documento nasce verificato');

        $certificati = app(CertificatiMedici::class);
        $this->assertSame($verificato->id, $certificati->documentoCorrente($socio)->id);
        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($socio));

        // Scaduto il verificato, il corrente è quello da verificare
        Carbon::setTestNow('2027-03-05 10:00:00');
        $this->assertSame($nuovo->id, $certificati->documentoCorrente($socio)->id);
        $this->assertSame(CertificatiMedici::STATO_DA_VERIFICARE, $this->stato($socio));
        $this->assertSame('Certificato medico caricato dal modulo pubblico, da verificare.', $certificati->descrizione(CertificatiMedici::STATO_DA_VERIFICARE, $nuovo));
        $this->assertContains(CertificatiMedici::STATO_DA_VERIFICARE, CertificatiMedici::STATI_NON_VALIDI);

        // L'elenco sceglie allo stesso modo
        $riga = $certificati->elenco($this->associazione->fresh()->asd())->firstWhere('socio.id', $socio->id);
        $this->assertSame($nuovo->id, $riga->documento->id);
        $this->assertSame(CertificatiMedici::STATO_DA_VERIFICARE, $riga->stato);

        // Scaduto anche quello da verificare: scaduto
        Carbon::setTestNow('2027-12-05 10:00:00');
        $this->assertSame(CertificatiMedici::STATO_SCADUTO, $this->stato($socio));
    }

    public function test_pagina_certificati_filtro_e_pulsante_di_verifica(): void
    {
        $this->attivaAsd($this->associazione);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Dora', 'cognome' => 'Daverificare', 'data_nascita' => '1990-05-01', 'stato' => Socio::STATO_ATTIVO]);
        $documento = $this->certificato($socio, ['verificato_at' => null]);

        $this->actingAs($this->admin)->get('/certificati-medici?stato=da_verificare')->assertOk()
            ->assertSee('data-stato="da_verificare"', false)
            ->assertSee('Dora')
            ->assertSee(route('certificati-medici.verifica', $documento), false)
            ->assertSee('data-verifica-certificato', false);

        $this->actingAs($this->admin)->get('/dashboard')->assertOk()
            ->assertSee('data-conteggio="da_verificare"', false)
            ->assertSee('Da verificare: 1');

        // Dopo la verifica la pagina mostra il messaggio
        $this->actingAs($this->admin)->from('/certificati-medici')->followingRedirects()
            ->post(route('certificati-medici.verifica', $documento))
            ->assertOk()
            ->assertSee('Certificato verificato: ora vale per il controllo al check-in.');
    }

    public function test_verifica_solo_per_chi_carica_documenti_e_solo_certificati_del_proprio_tenant(): void
    {
        $this->attivaAsd($this->associazione);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $documento = $this->certificato($socio, ['verificato_at' => null]);

        // Tesoriere: vede i documenti ma non ne carica
        $tesoriere = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $tesoriere->syncRoles(['tesoriere']);
        $this->assertTrue($tesoriere->can('viewAny', DocumentoSocio::class));
        $this->actingAs($tesoriere)->post(route('certificati-medici.verifica', $documento))->assertForbidden();
        $this->assertNull($documento->fresh()->verificato_at);
        $volontario = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $volontario->syncRoles(['volontario']);
        $this->actingAs($volontario)->post(route('certificati-medici.verifica', $documento))->assertForbidden();

        // Altro documento: 404
        $altro = $this->certificato($socio, ['tipo_documento' => 'documento_identita', 'verificato_at' => null]);
        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $altro))->assertNotFound();

        // Altra associazione: 404
        $altraAssociazione = Associazione::factory()->create();
        $this->attivaAsd($altraAssociazione);
        $estraneo = $this->certificato(Socio::factory()->create(['associazione_id' => $altraAssociazione->id]), ['verificato_at' => null]);
        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $estraneo))->assertNotFound();
        $this->assertNull($estraneo->fresh()->verificato_at);

        // Modalità spenta: la rotta non esiste
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->actingAs($this->admin)->post(route('certificati-medici.verifica', $documento))->assertNotFound();
        $this->assertNull($documento->fresh()->verificato_at);
    }

    public function test_documento_caricato_dalla_segreteria_nasce_verificato(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);

        $this->actingAs($this->admin)->post(route('soci.documenti.store', $socio), [
            'file' => $this->certificatoPdf(),
            'tipo_documento' => 'certificato_medico',
            'data_scadenza' => '2027-06-01',
        ])->assertRedirect();

        $documento = DocumentoSocio::withoutGlobalScopes()->sole();
        $this->assertNotNull($documento->verificato_at);
        $this->assertSame($this->admin->id, $documento->verificato_da);
        $this->assertSame($this->admin->id, $documento->verificatoDa?->id);
    }

    public function test_richieste_iscrizione_mostrano_firma_e_certificato_da_verificare(): void
    {
        $this->certificatoModulo(AsdSettings::MODULO_OBBLIGATORIA, ['firma_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);
        $dati = ['nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'telefono' => '+39 333 0000001', 'data_nascita' => '1990-05-01', 'privacy' => '1'];
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $dati + $this->campiCertificato() + $this->campiFirma('Giulia Neri'))
            ->assertSessionHasNoErrors();

        $firma = FirmaModulo::withoutGlobalScopes()->sole();
        $documento = $this->certificatoCaricato();
        $socio = Socio::withoutGlobalScopes()->findOrFail($documento->socio_id);

        $this->actingAs($this->admin)->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('data-firma-richiesta', false)
            ->assertSee('Firmato da Giulia Neri')
            ->assertSee('(interessato)')
            ->assertSee(route('soci.documenti.download', [$socio, $firma->documento_socio_id]), false)
            ->assertSee('data-certificato-richiesta', false)
            ->assertSee('Certificato medico non agonistico')
            ->assertSee('Da verificare')
            ->assertSee(route('certificati-medici.verifica', $documento), false);

        // Senza permesso sui documenti il certificato (dato sanitario) non compare
        $lettore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $lettore->syncRoles([]);
        $lettore->givePermissionTo(['iscrizioni.view', 'soci.view']);
        $this->assertFalse($lettore->can('viewAny', DocumentoSocio::class));
        $this->actingAs($lettore)->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('Firmato da Giulia Neri')
            ->assertDontSee('data-certificato-richiesta', false);

        // Rifiutata: socio, documenti e file spariscono
        app(ApprovazioneIscrizioneService::class)->rifiuta(RichiestaIscrizione::withoutGlobalScopes()->sole(), $this->admin, 'Dati incompleti');
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->withTrashed()->count());
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * Pullfrog su #84: il certificato medico (dato sanitario) si scarica
     * solo con l'accesso ai documenti; con il solo soci.view gli altri
     * documenti restano scaricabili e il link del certificato non compare.
     */
    public function test_download_del_certificato_richiede_l_accesso_ai_documenti(): void
    {
        $this->attivaAsd($this->associazione);
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $certificato = $this->certificato($socio);
        Storage::disk('local')->put($certificato->percorso_file, 'pdf');
        $altro = DocumentoSocio::withoutGlobalScopes()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'nome_file' => 'privacy.pdf',
            'percorso_file' => 'documenti-soci/test/privacy.pdf', 'tipo_documento' => 'altro',
        ]);
        Storage::disk('local')->put($altro->percorso_file, 'pdf');

        $lettore = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $lettore->syncRoles([]);
        $lettore->givePermissionTo(['soci.view']);
        $sessione = fn (Utente $u) => $this->actingAs($u)->withSession(['associazione_id' => $this->associazione->id]);

        $sessione($lettore)->get(route('soci.documenti.download', [$socio, $certificato]))->assertForbidden();
        $sessione($lettore)->get(route('soci.documenti.download', [$socio, $altro]))->assertOk();
        $sessione($lettore)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertDontSee(route('soci.documenti.download', [$socio, $certificato]), false)
            ->assertSee(route('soci.documenti.download', [$socio, $altro]), false);

        $sessione($this->admin)->get(route('soci.documenti.download', [$socio, $certificato]))->assertOk();
        $sessione($this->admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertSee(route('soci.documenti.download', [$socio, $certificato]), false);
    }
}
