<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\Documento;
use App\Models\DocumentoSocio;
use App\Models\FirmaModulo;
use App\Models\IscrizioneDaConfermare;
use App\Models\Nucleo;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\Moduli\RegistroConsensi;
use App\Settings\AsdSettings;
use App\Settings\ModuliSettings;
use App\Support\Media\RiduciImmagine;
use App\Support\OraItaliana;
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
 * Issue #83, fase 8 — moduli pubblici: familiari iscritti con lo stesso
 * modulo dal sito (nucleo, tutore, firma e certificato di ciascuno),
 * codice fiscale del tutore e firma da tastiera. Con la modalità spenta o
 * l'impostazione a 0 il modulo resta per una persona sola.
 */
class ModuliFamiliariTest extends TestCase
{
    use AllegatiModuloAsd;
    use ConfermaIscrizioneOspite;
    use ModalitaAsd;
    use RefreshDatabase;

    private const CF_TUTORE = 'BNCNNA80A41H501R';

    private const CF_FIGLIO = 'RSSMRA85T10A562S';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-10 10:00:00');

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

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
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
            'data_nascita' => '1982-03-15',
            'privacy' => '1',
            // Informativa per i familiari minorenni (ignorata senza familiari)
            'privacy_familiari' => '1',
        ], $extra);
    }

    /**
     * @return array<string, mixed>
     */
    private function familiare(string $nome, string $email, string $nascita, array $extra = []): array
    {
        return array_merge(['nome' => $nome, 'cognome' => 'Neri', 'email' => $email, 'data_nascita' => $nascita], $extra);
    }

    private function socioPerEmail(string $email): Socio
    {
        return Socio::withoutGlobalScopes()->where('email', $email)->sole();
    }

    public function test_familiari_iscritti_con_lo_stesso_modulo(): void
    {
        $this->attivaAsd($this->associazione, [
            'familiari_modulo' => 3,
            'firma_modulo' => AsdSettings::MODULO_FACOLTATIVA,
            'certificato_modulo' => AsdSettings::MODULO_FACOLTATIVA,
        ]);

        $this->get('/a/polisportiva/iscriviti')->assertOk()
            ->assertSee('data-familiari-modulo', false)
            ->assertSee('Iscrivi anche dei familiari')
            ->assertSee('name="familiari[2][nome]"', false)
            ->assertDontSee('name="familiari[3][nome]"', false)
            ->assertSee('name="familiari[0][certificato_file]"', false);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite($this->campiFirma('Giulia Neri') + [
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01', ['codice_fiscale' => strtolower(self::CF_FIGLIO)] + $this->campiCertificato()),
                $this->familiare('Marco', 'marco@example.com', '1980-01-20'),
                // Riquadro lasciato vuoto: non conta
                ['nome' => '', 'cognome' => '', 'email' => '', 'data_nascita' => ''],
            ],
        ]))->assertSessionHasNoErrors();

        $giulia = $this->socioPerEmail('giulia@example.com');
        $luca = $this->socioPerEmail('luca@example.com');
        $marco = $this->socioPerEmail('marco@example.com');
        $this->assertSame(3, Socio::withoutGlobalScopes()->count());

        // Tutti nello stesso nucleo, con chi compila capofamiglia
        $nucleo = Nucleo::withoutGlobalScopes()->sole();
        $this->assertSame($giulia->id, $nucleo->capofamiglia_id);
        $this->assertSame('Famiglia Neri', $nucleo->nome);
        foreach ([$giulia, $luca, $marco] as $socio) {
            $this->assertSame($nucleo->id, $socio->fresh()->nucleo_id);
            $this->assertSame(Socio::STATO_IN_ATTESA, $socio->stato);
        }

        // Minorenne: tutore chi compila, codice fiscale normalizzato
        $this->assertSame('Giulia Neri', $luca->tutore_nome);
        $this->assertSame('giulia@example.com', $luca->tutore_email);
        $this->assertSame(self::CF_FIGLIO, $luca->codice_fiscale);
        $this->assertNull($marco->tutore_nome);

        // Una richiesta per ciascuno, collegata a chi compila
        $this->assertSame(3, RichiestaIscrizione::withoutGlobalScopes()->where('stato', RichiestaIscrizione::STATO_IN_ATTESA)->count());
        $richiestaLuca = RichiestaIscrizione::withoutGlobalScopes()->where('socio_id', $luca->id)->sole();
        $this->assertStringStartsWith('Giulia Neri (n. ', $richiestaLuca->dati_form['iscritto_con']);
        $this->assertNull($richiestaLuca->account_id);

        // La firma vale per il minorenne come tutore, non per il maggiorenne
        $firmaLuca = FirmaModulo::withoutGlobalScopes()->where('socio_id', $luca->id)->sole();
        $this->assertSame(FirmaModulo::IN_QUALITA_TUTORE, $firmaLuca->in_qualita_di);
        $this->assertSame('Giulia Neri', $firmaLuca->firmatario_nome);
        $this->assertSame(0, FirmaModulo::withoutGlobalScopes()->where('socio_id', $marco->id)->count());
        $this->assertSame(1, FirmaModulo::withoutGlobalScopes()->where('socio_id', $giulia->id)->count());

        // Certificato del familiare, da verificare
        $certificato = DocumentoSocio::withoutGlobalScopes()->where('socio_id', $luca->id)->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)->sole();
        $this->assertNull($certificato->verificato_at);
        $this->assertSame('non_agonistico', $certificato->sottotipo);
        $this->assertSame(0, DocumentoSocio::withoutGlobalScopes()->where('socio_id', $giulia->id)->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)->count());

        // I dati dei familiari stanno solo nelle loro domande; il parcheggio si svuota
        $datiGiulia = RichiestaIscrizione::withoutGlobalScopes()->where('socio_id', $giulia->id)->sole()->dati_form;
        $this->assertArrayNotHasKey('familiari', $datiGiulia);
        $this->assertSame('Luca', $richiestaLuca->dati_form['nome']);
        $this->assertArrayNotHasKey('certificato_file', $richiestaLuca->dati_form);
        $this->assertSame([], Storage::disk('local')->allFiles(IscrizioneDaConfermare::CARTELLA_ALLEGATI));
    }

    public function test_familiare_di_un_compilatore_minorenne_ha_lo_stesso_tutore(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 1, 'cf_tutore_modulo' => AsdSettings::MODULO_FACOLTATIVA]);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'nome' => 'Sara', 'email' => 'sara@example.com', 'data_nascita' => '2012-01-01',
            'tutore_nome' => 'Anna Bianchi', 'tutore_telefono' => '+39 333 1111111', 'tutore_email' => 'anna@example.com',
            'tutore_codice_fiscale' => strtolower(self::CF_TUTORE),
            'familiari' => [$this->familiare('Tommaso', 'tommaso@example.com', '2015-02-02')],
        ]))->assertSessionHasNoErrors();

        $tommaso = $this->socioPerEmail('tommaso@example.com');
        $this->assertSame('Anna Bianchi', $tommaso->tutore_nome);
        $this->assertSame('anna@example.com', $tommaso->tutore_email);
        $this->assertSame(self::CF_TUTORE, $tommaso->tutore_codice_fiscale);
    }

    public function test_nell_iscrizione_diretta_i_familiari_restano_da_approvare(): void
    {
        $this->associazione->update(['modalita_iscrizione' => 'diretta', 'costo_tessera' => 30]);
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                $this->familiare('Marco', 'marco@example.com', '1980-01-20'),
            ],
        ]))->assertSessionHasNoErrors();

        // Chi compila ha confermato la sua email ed è attivo; le email dei
        // familiari non le ha confermate nessuno: la segreteria le controlla
        $this->assertSame(Socio::STATO_ATTIVO, $this->socioPerEmail('giulia@example.com')->stato);
        foreach (['luca@example.com', 'marco@example.com'] as $email) {
            $familiare = $this->socioPerEmail($email);
            $this->assertSame(Socio::STATO_IN_ATTESA, $familiare->stato);
            $this->assertSame(RichiestaIscrizione::STATO_IN_ATTESA, RichiestaIscrizione::withoutGlobalScopes()->where('socio_id', $familiare->id)->sole()->stato);
            $this->assertSame(0, Quota::withoutGlobalScopes()->where('socio_id', $familiare->id)->count());
        }
        // L'informativa la accetta chi compila solo per il minorenne, come tutore
        $this->assertTrue($this->socioPerEmail('luca@example.com')->privacy_consenso);
        $this->assertFalse($this->socioPerEmail('marco@example.com')->privacy_consenso);
    }

    public function test_validazione_dei_familiari(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2, 'certificato_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);

        // Email uguale a quella di chi compila, dati mancanti, certificato obbligatorio
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($this->campiCertificato() + [
            'familiari' => [
                $this->familiare('Luca', 'GIULIA@example.com', '2016-05-01'),
                ['nome' => 'Marco', 'email' => 'non-una-email', 'data_nascita' => '2030-01-01', 'codice_fiscale' => 'XXXXXXXXXXXXXXXX'],
            ],
        ]))->assertSessionHasErrors([
            'familiari.0.email' => 'Ogni familiare ha bisogno di un\'email sua, diversa dalla tua.',
            'familiari.0.certificato_file',
            'familiari.1.cognome',
            'familiari.1.email',
            'familiari.1.data_nascita',
            'familiari.1.codice_fiscale',
        ]);

        // Oltre il massimo
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($this->campiCertificato() + [
            'familiari' => [
                $this->familiare('A', 'a@example.com', '2016-05-01', $this->campiCertificato()),
                $this->familiare('B', 'b@example.com', '2016-05-01', $this->campiCertificato()),
                $this->familiare('C', 'c@example.com', '2016-05-01', $this->campiCertificato()),
            ],
        ]))->assertSessionHasErrors('familiari');

        // Due familiari con la stessa email
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($this->campiCertificato() + [
            'familiari' => [
                $this->familiare('A', 'stessa@example.com', '2016-05-01', $this->campiCertificato()),
                $this->familiare('B', 'Stessa@example.com', '2017-05-01', $this->campiCertificato()),
            ],
        ]))->assertSessionHasErrors('familiari.1.email');

        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
    }

    public function test_un_familiare_gia_socio_si_salta_senza_dirlo(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'luca@example.com']);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                $this->familiare('Marco', 'marco@example.com', '2018-05-01'),
            ],
        ]))->assertSessionHasNoErrors()->assertRedirect('/a/polisportiva/iscriviti/ricevuta');

        $this->assertSame(1, Socio::withoutGlobalScopes()->where('email', 'luca@example.com')->count());
        $this->assertSame(Socio::STATO_IN_ATTESA, $this->socioPerEmail('marco@example.com')->stato);
        $this->assertSame(2, RichiestaIscrizione::withoutGlobalScopes()->count());
    }

    public function test_senza_modalita_o_con_zero_familiari_il_modulo_resta_per_una_persona(): void
    {
        // Impostazione a 0 (predefinita)
        $this->attivaAsd($this->associazione);
        $this->assertSame(0, $this->associazione->fresh()->asd()->familiari_modulo);
        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertDontSee('data-familiari-modulo', false);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [$this->familiare('Luca', 'luca@example.com', '2016-05-01')],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(1, Socio::withoutGlobalScopes()->count());
        $this->assertArrayNotHasKey('familiari', RichiestaIscrizione::withoutGlobalScopes()->sole()->dati_form);

        // Modalità spenta: l'impostazione salvata non vale
        $altra = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true, 'iscrizioni_socio_aperte' => true, 'modalita_iscrizione' => 'preiscrizione']);
        $altra->asd()->aggiorna(['attiva' => false, 'familiari_modulo' => 3]);
        $this->get('/a/circolo/iscriviti')->assertOk()->assertDontSee('data-familiari-modulo', false)->assertDontSee('name="tutore_codice_fiscale"', false);
    }

    public function test_codice_fiscale_del_tutore_nel_modulo_del_sito(): void
    {
        $minore = [
            'nome' => 'Sara', 'email' => 'sara@example.com', 'data_nascita' => '2012-01-01',
            'tutore_nome' => 'Anna Bianchi', 'tutore_telefono' => '+39 333 1111111', 'tutore_email' => 'anna@example.com',
        ];

        // Predefinito "Non richiesto": il campo non c'è e un valore inviato si ignora
        $this->attivaAsd($this->associazione);
        $this->assertSame(AsdSettings::MODULO_NO, $this->associazione->fresh()->asd()->cf_tutore_modulo);
        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertDontSee('name="tutore_codice_fiscale"', false);
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite(['email' => 'altra@example.com', 'tutore_codice_fiscale' => self::CF_TUTORE] + array_diff_key($minore, ['email' => 1])))
            ->assertSessionHasNoErrors();
        $this->assertNull($this->socioPerEmail('altra@example.com')->tutore_codice_fiscale);

        // Facoltativo: validato e normalizzato
        $this->associazione->asd()->aggiorna(['cf_tutore_modulo' => AsdSettings::MODULO_FACOLTATIVA]);
        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertSee('name="tutore_codice_fiscale"', false);
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($minore + ['tutore_codice_fiscale' => 'BNCNNA80A41H501X']))
            ->assertSessionHasErrors('tutore_codice_fiscale');
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite($minore + ['tutore_codice_fiscale' => ' '.strtolower(self::CF_TUTORE).' ']))
            ->assertSessionHasNoErrors();
        $this->assertSame(self::CF_TUTORE, $this->socioPerEmail('sara@example.com')->tutore_codice_fiscale);

        // Obbligatorio: solo per chi è minorenne
        $this->associazione->asd()->aggiorna(['cf_tutore_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['email' => 'terza@example.com'] + array_diff_key($minore, ['email' => 1])))
            ->assertSessionHasErrors('tutore_codice_fiscale');
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['email' => 'adulta@example.com']))
            ->assertSessionHasNoErrors();

        // Modalità spenta: l'impostazione salvata non vale
        $this->associazione->asd()->aggiorna(['attiva' => false]);
        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertDontSee('name="tutore_codice_fiscale"', false);
    }

    public function test_firma_da_tastiera_al_posto_del_riquadro(): void
    {
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);

        $this->get('/a/polisportiva/iscriviti')->assertOk()
            ->assertSee('name="firma_digitata"', false)
            ->assertSee('Firmo scrivendo il mio nome qui sopra');

        // La spunta senza il nome non basta
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['firma_digitata' => '1', 'firma_in_qualita_di' => 'interessato']))
            ->assertSessionHasErrors(['firma_nome' => 'Scrivi nome e cognome di chi firma.']);
        // Né disegno né spunta: serve una delle due
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['firma_png' => '', 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato']))
            ->assertSessionHasErrors('firma_png');
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['firma_digitata' => '0', 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato']))
            ->assertSessionHasErrors('firma_digitata');
        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());

        // Il form invia sempre firma_png, vuoto quando si firma da tastiera
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'firma_png' => '', 'firma_digitata' => '1', 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato',
        ]))->assertSessionHasNoErrors();

        $giulia = $this->socioPerEmail('giulia@example.com');
        $firma = FirmaModulo::withoutGlobalScopes()->where('socio_id', $giulia->id)->sole();
        $this->assertSame(FirmaModulo::MODALITA_DIGITATA, $firma->modalita);
        $this->assertSame('Giulia Neri', $firma->firmatario_nome);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $firma->testo_hash);

        // L'immagine è un PNG composto dal server
        $documento = DocumentoSocio::withoutGlobalScopes()->whereKey($firma->documento_socio_id)->sole();
        $png = Storage::disk('local')->get($documento->percorso_file);
        $info = getimagesizefromstring((string) $png);
        $this->assertSame(IMAGETYPE_PNG, $info[2]);
        $this->assertSame([900, 200], [$info[0], $info[1]]);
    }

    public function test_con_il_disegno_vale_il_disegno_anche_spuntando_la_tastiera(): void
    {
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_FACOLTATIVA]);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite($this->campiFirma('Giulia Neri') + ['firma_digitata' => '1']))
            ->assertSessionHasNoErrors();

        $this->assertSame(FirmaModulo::MODALITA_DISEGNATA, FirmaModulo::withoutGlobalScopes()->sole()->modalita);
    }

    public function test_firma_da_tastiera_anche_nella_preiscrizione(): void
    {
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);

        $this->get('/preiscrizione/'.$this->associazione->id)->assertOk()->assertSee('name="firma_digitata"', false);
        $this->post('/preiscrizione/'.$this->associazione->id, [
            'nome' => 'Giulia', 'cognome' => 'Neri', 'email' => 'giulia@example.com', 'privacy_consenso' => '1',
            'firma_png' => '', 'firma_digitata' => '1', 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato',
        ])->assertSessionHasNoErrors()->assertSessionHas('preiscrizione_inviata');

        $this->assertSame(FirmaModulo::MODALITA_DIGITATA, FirmaModulo::withoutGlobalScopes()->sole()->modalita);
    }

    public function test_immagine_della_firma_digitata_con_un_nome_lungo(): void
    {
        $png = app(AllegatiIscrizione::class)->firmaDigitata(str_repeat('Maria Antonietta ', 12));
        $info = getimagesizefromstring($png);

        $this->assertSame(IMAGETYPE_PNG, $info[2]);
        $this->assertNotNull(app(AllegatiIscrizione::class)->ricodificaFirma('data:image/png;base64,'.base64_encode($png)));

        // Tutto il nome, su più righe, ognuna dentro il riquadro
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSerif-Italic.ttf');
        $this->assertFileExists($font);
        $nome = trim(mb_substr(str_repeat('Maria Antonietta ', 12), 0, 150));
        [$corpo, $righe, $interlinea] = app(AllegatiIscrizione::class)->impaginaFirma($nome, $font, 840, 136);
        $this->assertGreaterThan(1, count($righe));
        $this->assertSame($nome, implode(' ', $righe));
        $this->assertLessThanOrEqual(136, count($righe) * $interlinea);
        foreach ($righe as $riga) {
            $riquadro = imagettfbbox($corpo, 0, $font, $riga);
            $this->assertLessThanOrEqual(840, $riquadro[2] - $riquadro[0]);
        }

        // Un nome corto resta su una riga, al corpo più grande
        $this->assertSame([54, ['Giulia Neri']], array_slice(app(AllegatiIscrizione::class)->impaginaFirma('Giulia Neri', $font, 840, 136), 0, 2));
        // Una parola più lunga della riga si spezza senza perdere lettere
        [, $spezzata] = app(AllegatiIscrizione::class)->impaginaFirma(str_repeat('W', 150), $font, 840, 136);
        $this->assertSame(str_repeat('W', 150), implode('', $spezzata));
    }

    public function test_configurazione_dei_familiari_e_pagina_delle_richieste(): void
    {
        $this->seed(RolesSeeder::class);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $admin->assignRole('admin_associazione');
        $this->attivaAsd($this->associazione, ['firma_modulo' => AsdSettings::MODULO_FACOLTATIVA]);
        $base = ['attiva' => '1', 'tipo_ente' => 'asd', 'certificato_blocco_checkin' => 'nessuno', 'certificato_eta_esenzione' => 6];

        $this->actingAs($admin)->get(route('configurazioni.index', ['section' => 'asd']))->assertOk()
            ->assertSee('name="familiari_modulo"', false)->assertSee('name="cf_tutore_modulo"', false);
        $this->post(route('configurazioni.asd'), $base + ['familiari_modulo' => 7])->assertSessionHasErrors('familiari_modulo');
        $this->post(route('configurazioni.asd'), $base + ['familiari_modulo' => 4, 'cf_tutore_modulo' => 'obbligatoria'])->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->familiari_modulo);
        $this->assertSame('obbligatoria', $this->associazione->fresh()->asd()->cf_tutore_modulo);
        $this->post(route('configurazioni.asd'), $base + ['cf_tutore_modulo' => 'sempre'])->assertSessionHasErrors('cf_tutore_modulo');
        // Assente dal form: resta quello salvato
        $this->post(route('configurazioni.asd'), $base)->assertSessionHasNoErrors();
        $this->assertSame(4, $this->associazione->fresh()->asd()->familiari_modulo);
        $this->assertSame('obbligatoria', $this->associazione->fresh()->asd()->cf_tutore_modulo);
        $this->assertSame(6, AsdSettings::FAMILIARI_MASSIMI);

        auth()->logout();
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'firma_digitata' => '1', 'firma_nome' => 'Giulia Neri', 'firma_in_qualita_di' => 'interessato',
            // Codice fiscale del tutore obbligatorio: chi compila è il tutore
            'codice_fiscale' => self::CF_TUTORE,
            'familiari' => [$this->familiare('Luca', 'luca@example.com', '2016-05-01')],
        ]))->assertSessionHasNoErrors();

        $this->actingAs($admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('richieste-iscrizione.index'))->assertOk()
            ->assertSee('Iscritto insieme a')
            ->assertSee('Firma da tastiera');
    }

    public function test_familiari_spenti_non_bloccano_chi_compila(): void
    {
        // Modulo aperto quando i familiari erano attivi, inviato dopo averli spenti
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 0]);

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [$this->familiare('Luca', 'giulia@example.com', '2016-05-01')],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(1, Socio::withoutGlobalScopes()->count());
    }

    public function test_familiari_solo_con_indici_interi(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                0 => $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                'abc' => $this->familiare('Marco', 'marco@example.com', '2018-05-01'),
            ],
        ]))->assertSessionHasErrors('familiari');

        // Indici sparsi restano validi
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                2 => $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                5 => $this->familiare('Marco', 'marco@example.com', '2018-05-01'),
            ],
        ]))->assertSessionHasNoErrors();
        $this->assertSame(3, Socio::withoutGlobalScopes()->count());
    }

    public function test_limite_ridotto_prima_della_conferma_non_perde_familiari(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                $this->familiare('Marco', 'marco@example.com', '2018-05-01'),
            ],
        ]))->assertSessionHasNoErrors();

        $this->associazione->asd()->aggiorna(['familiari_modulo' => 1]);
        $this->confermaIscrizioneOspite('giulia@example.com');

        $this->socioPerEmail('luca@example.com');
        $this->socioPerEmail('marco@example.com');
        $this->assertSame(2, RichiestaIscrizione::withoutGlobalScopes()->where('dati_form->iscritto_con', 'like', 'Giulia Neri%')->count());
    }

    public function test_foto_del_certificato_oltre_il_limite_di_pixel_si_rifiuta(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 1, 'certificato_modulo' => AsdSettings::MODULO_FACOLTATIVA]);

        // PNG di pochi byte che dichiara 8000x8000 pixel (64 MP): non si
        // ricodificherebbe e resterebbe con i suoi metadati
        $ihdr = 'IHDR'.pack('NNCCCCC', 8000, 8000, 8, 2, 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr)).pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $this->assertTrue(RiduciImmagine::oltreIlLimite(UploadedFile::fake()->createWithContent('a.png', $png)));
        $certificato = fn () => [
            'certificato_file' => UploadedFile::fake()->createWithContent('certificato.png', $png),
            'certificato_sottotipo' => 'non_agonistico',
            'certificato_scadenza' => OraItaliana::giorno()->addYear()->toDateString(),
        ];

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($certificato()))
            ->assertSessionHasErrors(['certificato_file' => 'La foto del certificato è troppo grande: scattala con una risoluzione più bassa o caricala in PDF.']);
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [$this->familiare('Luca', 'luca@example.com', '2016-05-01', $certificato())],
        ]))->assertSessionHasErrors('familiari.0.certificato_file');
        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());
    }

    public function test_tutore_dei_familiari_dai_dati_dell_invio(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 1]);

        $this->post('/a/polisportiva/iscriviti', $this->datiOspite([
            'nome' => 'Sara', 'email' => 'sara@example.com', 'data_nascita' => '2012-01-01',
            'tutore_nome' => 'Anna Bianchi', 'tutore_telefono' => '+39 333 1111111', 'tutore_email' => 'anna@example.com',
            'familiari' => [$this->familiare('Tommaso', 'tommaso@example.com', '2015-02-02')],
        ]))->assertSessionHasNoErrors();

        // La data di nascita sparisce dal modulo prima della conferma
        $this->associazione->update(['iscrizione_form_config' => ['campi_standard' => [
            ['campo' => 'telefono', 'visibile' => true, 'obbligatorio' => true],
            ['campo' => 'data_nascita', 'visibile' => false, 'obbligatorio' => false],
        ]]]);
        $this->confermaIscrizioneOspite('sara@example.com')->assertSessionHasNoErrors();

        $tommaso = $this->socioPerEmail('tommaso@example.com');
        $this->assertSame('Anna Bianchi', $tommaso->tutore_nome);
        $this->assertSame('anna@example.com', $tommaso->tutore_email);
    }

    public function test_informativa_dei_familiari_minorenni_accettata_esplicitamente(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);
        $senza = $this->datiOspite(['privacy_familiari' => null]);

        // Con un minorenne serve la spunta
        $this->post('/a/polisportiva/iscriviti', array_merge($senza, [
            'familiari' => [$this->familiare('Luca', 'luca@example.com', '2016-05-01')],
        ]))->assertSessionHasErrors(['privacy_familiari' => 'Per iscrivere un familiare minorenne dichiara di aver letto l\'informativa sulla privacy anche per lui, come genitore o tutore.']);
        $this->assertSame(0, IscrizioneDaConfermare::withoutGlobalScopes()->count());

        // Solo maggiorenni: non serve
        $this->post('/a/polisportiva/iscriviti', array_merge($senza, [
            'email' => 'altra@example.com',
            'familiari' => [$this->familiare('Marco', 'marco@example.com', '1980-01-20')],
        ]))->assertSessionHasNoErrors();

        // Con la spunta: l'informativa del minorenne è nel registro dei consensi
        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertSee('name="privacy_familiari"', false);
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                $this->familiare('Paolo', 'paolo@example.com', '1979-01-20'),
            ],
        ]))->assertSessionHasNoErrors();

        $luca = $this->socioPerEmail('luca@example.com');
        $this->assertTrue($luca->privacy_consenso);
        $this->assertSame(1, Consenso::withoutGlobalScopes()->where('socio_id', $luca->id)->where('chiave', Consenso::CHIAVE_PRIVACY)->where('accettato', true)->count());
        $paolo = $this->socioPerEmail('paolo@example.com');
        $this->assertFalse($paolo->privacy_consenso);
        $this->assertSame(0, Consenso::withoutGlobalScopes()->where('socio_id', $paolo->id)->count());
    }

    public function test_lo_statuto_accettato_vale_per_i_familiari_minorenni_e_non_per_i_maggiorenni(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 2]);
        Storage::disk('local')->put('prova/statuto.pdf', "%PDF-1.4\n");
        $statuto = Documento::query()->create(['associazione_id' => $this->associazione->id, 'nome_file' => 'statuto.pdf', 'percorso_file' => 'prova/statuto.pdf', 'pubblico' => true, 'categoria_pubblica' => 'statuto']);
        ModuliSettings::per($this->associazione)->aggiorna(['documento_statuto' => $statuto->id, 'accetta_statuto' => true]);

        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertSee('Vale anche per i familiari minorenni');
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'consensi' => [RegistroConsensi::CHIAVE_STATUTO => '1'],
            'familiari' => [
                $this->familiare('Luca', 'luca@example.com', '2016-05-01'),
                $this->familiare('Paolo', 'paolo@example.com', '1979-01-20'),
            ],
        ]))->assertSessionHasNoErrors();

        $statuti = Consenso::withoutGlobalScopes()->where('chiave', RegistroConsensi::CHIAVE_STATUTO)->where('accettato', true)->get();
        $this->assertCount(2, $statuti);
        $this->assertTrue($statuti->contains('socio_id', $this->socioPerEmail('luca@example.com')->id));
        $this->assertFalse($statuti->contains('socio_id', $this->socioPerEmail('paolo@example.com')->id));
        $this->assertSame(['statuto.pdf'], $statuti->pluck('documento_nome')->unique()->all());
    }

    public function test_codice_fiscale_del_tutore_anche_per_i_familiari_minorenni(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 1, 'cf_tutore_modulo' => AsdSettings::MODULO_OBBLIGATORIA]);
        $conMinore = ['familiari' => [$this->familiare('Luca', 'luca@example.com', '2016-05-01')]];

        $this->get('/a/polisportiva/iscriviti')->assertOk()->assertSee('Per i minorenni serve anche il codice fiscale del tutore');

        // Chi compila è il tutore: serve il suo codice fiscale
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite($conMinore))
            ->assertSessionHasErrors(['codice_fiscale' => 'Serve il tuo codice fiscale: sei il tutore dei familiari minorenni.']);
        // Con soli maggiorenni no
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['email' => 'altra@example.com', 'familiari' => [$this->familiare('Marco', 'marco@example.com', '1980-01-20')]]))
            ->assertSessionHasNoErrors();

        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite($conMinore + ['codice_fiscale' => self::CF_TUTORE]))
            ->assertSessionHasNoErrors();
        $this->assertSame(self::CF_TUTORE, $this->socioPerEmail('luca@example.com')->tutore_codice_fiscale);

        // Modulo senza codice fiscale: il familiare minorenne non si può iscrivere da qui
        $this->associazione->update(['iscrizione_form_config' => ['campi_standard' => [
            ['campo' => 'telefono', 'visibile' => true, 'obbligatorio' => true],
            ['campo' => 'data_nascita', 'visibile' => true, 'obbligatorio' => true],
            ['campo' => 'codice_fiscale', 'visibile' => false, 'obbligatorio' => false],
        ]]]);
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['email' => 'terza@example.com', 'familiari' => [$this->familiare('Ugo', 'ugo@example.com', '2016-05-01')]]))
            ->assertSessionHasErrors(['familiari' => 'Per iscrivere un familiare minorenne serve il codice fiscale del tutore, che questo modulo non chiede: rivolgiti alla segreteria.']);
    }

    public function test_il_titolare_dell_email_prende_il_posto_della_domanda_del_familiare(): void
    {
        $this->attivaAsd($this->associazione, ['familiari_modulo' => 1]);

        // Giulia iscrive Marco con l'email di lui
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'familiari' => [$this->familiare('Marco', 'marco@example.com', '1980-01-20')],
        ]))->assertSessionHasNoErrors();
        $vecchia = RichiestaIscrizione::withoutGlobalScopes()->where('socio_id', $this->socioPerEmail('marco@example.com')->id)->sole();

        // Marco, che possiede l'email, si iscrive da sé: riceve la conferma e
        // la sua domanda sostituisce quella fatta da Giulia
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'nome' => 'Marco', 'email' => 'marco@example.com', 'data_nascita' => '1980-01-20',
        ]))->assertSessionHasNoErrors();

        $marco = $this->socioPerEmail('marco@example.com');
        $this->assertNull($marco->nucleo_id);
        $nuova = RichiestaIscrizione::withoutGlobalScopes()->where('socio_id', $marco->id)->sole();
        $this->assertArrayNotHasKey('iscritto_con', $nuova->dati_form);
        $vecchia->refresh();
        $this->assertSame(RichiestaIscrizione::STATO_RIFIUTATA, $vecchia->stato);
        $this->assertNull($vecchia->socio_id);
        $this->assertSame('Sostituita dalla domanda inviata dal titolare dell\'email.', $vecchia->motivo_rifiuto);

        // Una domanda familiare già approvata resta: l'email è di un socio
        $this->inviaEConfermaIscrizioneOspite('/a/polisportiva/iscriviti', $this->datiOspite([
            'email' => 'zia@example.com',
            'familiari' => [$this->familiare('Lia', 'lia@example.com', '1975-01-20')],
        ]))->assertSessionHasNoErrors();
        $this->socioPerEmail('lia@example.com')->forceFill(['stato' => Socio::STATO_ATTIVO])->save();
        $prima = IscrizioneDaConfermare::withoutGlobalScopes()->count();
        $this->post('/a/polisportiva/iscriviti', $this->datiOspite(['nome' => 'Lia', 'email' => 'lia@example.com']))->assertSessionHasNoErrors();
        $this->assertSame($prima, IscrizioneDaConfermare::withoutGlobalScopes()->count());
        $this->assertSame(1, Socio::withoutGlobalScopes()->where('email', 'lia@example.com')->count());
    }

    public function test_schema_dell_installer(): void
    {
        $schema = (string) file_get_contents(database_path('installer/schema.sql'));

        $this->assertStringContainsString("`modalita` varchar(15) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'disegnata'", $schema);
        $this->assertStringContainsString("('2026_12_15_100100_add_modalita_to_firme_modulo', 1)", $schema);
    }
}
