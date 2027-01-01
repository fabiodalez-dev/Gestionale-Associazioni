<?php

namespace Tests\Feature\Soci;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Soci\CalcoloCodiceFiscale;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\LuoghiNascita;
use App\Settings\ModuliSettings;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

/**
 * Issue #211: codice fiscale calcolato dai dati anagrafici nel pannello e nel
 * modulo pubblico, codice del luogo alla data di nascita, confronto di nome e
 * cognome. Il codice è una proposta: niente si salva e niente si blocca.
 */
class CalcoloCodiceFiscaleTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private const MARIO = [
        'nome' => 'Mario',
        'cognome' => 'Rossi',
        'data_nascita' => '1985-12-10',
        'sesso' => 'M',
        'luogo_nascita' => 'Roma',
        'provincia_nascita' => 'RM',
    ];

    private const CF_MARIO = 'RSSMRA85T10H501O';

    /** Lo stesso codice di NRELCU80E05F205Q con le cifre del comune omocodiche. */
    private const CF_OMOCODICO = 'NRELCU80E05FNLRL';

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');

        parent::tearDown();
    }

    /** @param  array<string, string>  $dati */
    private function calcola(array $dati): array
    {
        return app(CalcoloCodiceFiscale::class)->calcola($dati + self::MARIO);
    }

    // ------------------------------------------------------------------
    // Regole del DM 23 dicembre 1976
    // ------------------------------------------------------------------

    /** @return array<string, array{string, string, string}> */
    public static function nomi(): array
    {
        return [
            'tre consonanti e vocali' => ['Rossi', 'Mario', 'RSSMRA'],
            'nome con quattro consonanti: prima, terza e quarta' => ['Verdi', 'Gianfranco', 'VRDGFR'],
            'cognome con quattro consonanti: le prime tre' => ['Bianchi', 'Anna', 'BNCNNA'],
            'cognome e nome corti' => ['Fo', 'Li', 'FOXLIX'],
            'cognome di sole vocali' => ['Aiuo', 'Ea', 'AIUEAX'],
            'accento finale' => ['Alì', 'Niccolò', 'LAINCL'],
            'apostrofo e doppio nome' => ["D'Angelo", 'Anna Maria', 'DNGNMR'],
            'cognome composto e trattino' => ['De Rossi-Neri', 'Jean-Luc', 'DRSJLC'],
            'lettere straniere' => ['Müller', 'Çağla', 'MLLCGL'],
        ];
    }

    #[DataProvider('nomi')]
    public function test_lettere_di_cognome_e_nome(string $cognome, string $nome, string $lettere): void
    {
        $codice = $this->calcola(['cognome' => $cognome, 'nome' => $nome])['codice'];

        $this->assertSame($lettere, substr((string) $codice, 0, 6));
        // Il carattere di controllo torna: il lettore inverso accetta il codice
        $this->assertNotNull(app(CodiceFiscaleDecoder::class)->decodifica($codice));
    }

    public function test_codice_intero_per_uomo_e_donna(): void
    {
        $this->assertSame(self::CF_MARIO, $this->calcola([])['codice']);
        // Per le donne il giorno è aumentato di 40
        $this->assertSame('BNCNNA90C55F205O', $this->calcola([
            'nome' => 'Anna', 'cognome' => 'Bianchi', 'data_nascita' => '1990-03-15', 'sesso' => 'F', 'luogo_nascita' => 'milano', 'provincia_nascita' => 'mi',
        ])['codice']);
    }

    // ------------------------------------------------------------------
    // Luogo di nascita alla data
    // ------------------------------------------------------------------

    /** @return array<string, array{string, string, string, string}> */
    public static function luoghi(): array
    {
        return [
            'Stato estero' => ['Germania', '', '1980-01-20', 'Z112'],
            'Stato nato dopo, con il codice di oggi' => ['Georgia', 'EE', '1980-01-20', 'Z254'],
            'Stato, nome comune' => ['Sudafrica', '', '1980-01-20', 'Z347'],
            'Stato, altra grafia' => ['Azerbaijan', 'EE', '1980-01-20', 'Z253'],
            'Stato, nome per esteso' => ['Bosnia ed Erzegovina', '', '1980-01-20', 'Z153'],
            'Stato, nome italiano' => ['Malesia', '', '1980-01-20', 'Z247'],
            'omonimi: Brione bresciano' => ['Brione', 'BS', '1980-01-20', 'B184'],
            'omonimi: Brione trentino' => ['Brione', 'TN', '1980-01-20', 'B185'],
            'nome corrente' => ['Reggio Emilia', 'RE', '1980-01-20', 'H223'],
            'accento e apostrofo mancanti' => ['forli', '', '1980-01-20', 'D704'],
            'comune soppresso, quando c\'era ancora' => ['Abbadia Alpina', '', '1920-01-20', 'A003'],
            'comune nuovo' => ['Borgo Valbelluna', 'BL', '2020-01-20', 'M421'],
            'rifatto con un codice nuovo: nato prima' => ['Bellagio', 'CO', '2014-02-03', 'A744'],
            'rifatto con un codice nuovo: nato dopo' => ['Bellagio', 'CO', '2014-02-04', 'M335'],
            'omonimo soppresso escluso dalla data' => ['Prato', '', '1980-01-20', 'G999'],
            'provincia di allora' => ['Prato', 'FI', '1980-01-20', 'G999'],
            'omonimi: decide la provincia' => ['Castro', 'BG', '1980-01-20', 'C337'],
            'omonimi: provincia scritta nel luogo' => ['Castro (LE)', '', '1980-01-20', 'M261'],
            'comune o Stato con lo stesso nome' => ['Palau', 'EE', '1980-01-20', 'Z734'],
        ];
    }

    #[DataProvider('luoghi')]
    public function test_codice_del_luogo_alla_data_di_nascita(string $luogo, string $provincia, string $data, string $atteso): void
    {
        $esito = $this->calcola(['luogo_nascita' => $luogo, 'provincia_nascita' => $provincia, 'data_nascita' => $data]);

        $this->assertSame($atteso, substr((string) $esito['codice'], 11, 4), $esito['messaggio']);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function senzaProposta(): array
    {
        return [
            'nome sconosciuto' => [['luogo_nascita' => 'Paperopoli'], LuoghiNascita::SCONOSCIUTO],
            'omonimi senza provincia' => [['luogo_nascita' => 'Castro', 'provincia_nascita' => ''], LuoghiNascita::AMBIGUO],
            'provincia sbagliata' => [['provincia_nascita' => 'MI'], LuoghiNascita::ALTRA_PROVINCIA],
            'comune non ancora nato' => [['luogo_nascita' => 'Borgo Valbelluna', 'provincia_nascita' => 'BL'], LuoghiNascita::ALTRA_DATA],
            'Stato che non c\'è più' => [['luogo_nascita' => 'Unione Sovietica', 'provincia_nascita' => 'EE'], LuoghiNascita::ALTRA_DATA],
            'nome mancante' => [['nome' => ' '], CalcoloCodiceFiscale::MANCANO],
            'data impossibile' => [['data_nascita' => '1985-02-31'], CalcoloCodiceFiscale::MANCANO],
            'data futura' => [['data_nascita' => '2999-01-01'], CalcoloCodiceFiscale::MANCANO],
            'sesso non previsto' => [['sesso' => 'X'], CalcoloCodiceFiscale::MANCANO],
        ];
    }

    /** @param  array<string, string>  $dati */
    #[DataProvider('senzaProposta')]
    public function test_nel_dubbio_non_propone_e_dice_perche(array $dati, string $motivo): void
    {
        $esito = $this->calcola($dati);

        $this->assertNull($esito['codice']);
        $this->assertSame($motivo, $esito['motivo']);
        $this->assertNotSame('', $esito['messaggio']);
    }

    // ------------------------------------------------------------------
    // Controllo di un codice già scritto
    // ------------------------------------------------------------------

    public function test_controllo_del_codice_scritto_a_mano(): void
    {
        $calcolo = app(CalcoloCodiceFiscale::class);

        $this->assertNull($calcolo->controlla('RSSMRA85', self::MARIO));
        $this->assertSame('non_valido', $calcolo->controlla('RSSMRA85T10H501A', self::MARIO)['esito']);
        $this->assertSame('coerente', $calcolo->controlla(strtolower(self::CF_MARIO), self::MARIO)['esito']);
        // I dati non ancora scritti non sono un errore
        $this->assertSame('coerente', $calcolo->controlla(self::CF_MARIO, ['nome' => 'Mario'])['esito']);

        $diverso = $calcolo->controlla(self::CF_MARIO, ['nome' => 'Luca', 'sesso' => 'F'] + self::MARIO);
        $this->assertSame('diverso', $diverso['esito']);
        $this->assertStringContainsString('Nome, Sesso', $diverso['messaggio']);
        $this->assertStringNotContainsString('Cognome', $diverso['messaggio']);
    }

    public function test_un_codice_omocodico_e_valido_e_coerente(): void
    {
        $luca = ['nome' => 'Luca', 'cognome' => 'Neri', 'data_nascita' => '1980-05-05', 'sesso' => 'M', 'luogo_nascita' => 'Milano', 'provincia_nascita' => 'MI'];

        $this->assertSame('NRELCU80E05F205Q', $this->calcola($luca)['codice']);
        $this->assertSame('coerente', app(CalcoloCodiceFiscale::class)->controlla(self::CF_OMOCODICO, $luca)['esito']);
    }

    public function test_provincia_di_allora_e_altro_nome_non_sono_incoerenze(): void
    {
        $decoder = app(CodiceFiscaleDecoder::class);
        $prato = $this->calcola(['luogo_nascita' => 'Prato', 'provincia_nascita' => 'FI'])['codice'];
        $reggio = $this->calcola(['luogo_nascita' => 'Reggio Emilia', 'provincia_nascita' => 'RE'])['codice'];

        $this->assertSame([], $decoder->incoerenze(['codice_fiscale' => $prato, 'luogo_nascita' => 'Prato', 'provincia_nascita' => 'FI']));
        $this->assertSame([], $decoder->incoerenze(['codice_fiscale' => $reggio, 'luogo_nascita' => 'Reggio Emilia']));
        $this->assertCount(1, $decoder->incoerenze(['codice_fiscale' => $prato, 'provincia_nascita' => 'MI']));
    }

    // ------------------------------------------------------------------
    // Pannello
    // ------------------------------------------------------------------

    /** @param  list<string>  $permessi */
    private function entra(Associazione $associazione, array $permessi = []): Utente
    {
        $this->seed(RolesSeeder::class);

        if ($permessi === []) {
            $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
            $utente->assignRole(Utente::RUOLO_ADMIN_ASSOCIAZIONE);
        } else {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
            $utente->givePermissionTo($permessi);
        }

        $this->actingAs($utente)->withSession(['associazione_id' => $associazione->id]);

        return $utente;
    }

    public function test_pannello_propone_il_codice_e_confronta_nome_e_cognome(): void
    {
        $this->entra(Associazione::factory()->create());

        $this->postJson(route('soci.calcolo-codice-fiscale'), self::MARIO)
            ->assertOk()
            ->assertJsonPath('codice', self::CF_MARIO)
            ->assertJsonPath('controllo', null);

        $this->postJson(route('soci.calcolo-codice-fiscale'), ['cognome' => 'Verdi', 'codice_fiscale' => self::CF_MARIO] + self::MARIO)
            ->assertOk()
            ->assertJsonPath('controllo.esito', 'diverso');
    }

    public function test_pannello_solo_a_chi_inserisce_o_modifica_i_soci(): void
    {
        $associazione = Associazione::factory()->create();

        $this->postJson(route('soci.calcolo-codice-fiscale'), self::MARIO)->assertRedirect(route('login'));

        $this->entra($associazione, ['soci.view']);
        $this->postJson(route('soci.calcolo-codice-fiscale'), self::MARIO)->assertForbidden();

        $this->entra($associazione, ['soci.view', 'soci.update']);
        $this->postJson(route('soci.calcolo-codice-fiscale'), self::MARIO)->assertOk();
    }

    public function test_moduli_del_pannello_agganciati_al_calcolo(): void
    {
        $associazione = Associazione::factory()->create();
        $this->entra($associazione);
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);

        foreach ([route('soci.create'), route('soci.edit', $socio)] as $pagina) {
            $this->get($pagina)
                ->assertOk()
                ->assertSee('data-calcolo-cf="'.route('soci.calcolo-codice-fiscale').'" data-calcolo-cf-auto', false)
                ->assertSee('data-calcolo-cf-messaggio', false)
                ->assertSee('assets/js/calcolo-codice-fiscale.js', false);
        }
    }

    public function test_verifica_dati_elenca_nomi_e_province_accettati(): void
    {
        $this->entra(Associazione::factory()->create());
        $prato = $this->calcola(['luogo_nascita' => 'Prato', 'provincia_nascita' => 'FI'])['codice'];

        $province = $this->getJson(route('soci.verifica-dati', ['codice_fiscale' => $prato]))->assertOk()->json('codice_fiscale.province_luogo');
        $this->assertEqualsCanonicalizing(['PO', 'FI'], $province);
    }

    public function test_salvataggio_con_nome_incoerente_avvisa_e_non_blocca(): void
    {
        $associazione = Associazione::factory()->create();
        $this->entra($associazione);

        $this->post(route('soci.store'), [
            'nome' => 'Luca',
            'cognome' => 'Rossi',
            'email' => 'luca@example.com',
            'codice_fiscale' => self::CF_MARIO,
            'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            'stato' => Socio::STATO_ATTIVO,
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn (string $avviso) => str_contains($avviso, 'Il nome (Luca)') && ! str_contains($avviso, 'Il cognome'));

        $this->assertSame(self::CF_MARIO, Socio::query()->where('email', 'luca@example.com')->sole()->codice_fiscale);
    }

    public function test_import_segnala_il_nome_incoerente_e_importa(): void
    {
        $this->entra(Associazione::factory()->create());

        $csv = "nome,cognome,email,codice_fiscale\nMario,Rossi,mario@example.com,".self::CF_MARIO."\nLuca,Neri,luca@example.com,BNCNNA90C55F205O\n";
        $this->importaSoci(UploadedFile::fake()->createWithContent('soci.csv', $csv))->assertRedirect(route('soci.import'));

        $report = session('import_report');
        $this->assertSame(2, $report['creati']);
        $this->assertSame([3], array_column($report['avvisi'], 'riga'));
        $this->assertCount(2, $report['avvisi'][0]['avvisi']); // cognome e nome
    }

    // ------------------------------------------------------------------
    // Modulo pubblico
    // ------------------------------------------------------------------

    /** @param  list<string>  $campi  campi visibili nel modulo */
    private function associazionePubblica(array $campi = ['codice_fiscale', 'data_nascita', 'sesso', 'luogo_nascita']): Associazione
    {
        return Associazione::factory()->create([
            'frontend_pubblico_attivo' => true,
            'iscrizione_form_config' => ['campi_standard' => array_map(fn (string $campo) => ['campo' => $campo, 'visibile' => true, 'obbligatorio' => false], $campi)],
        ]);
    }

    /** @param  array<string, string>  $dati */
    private function chiedi(Associazione $associazione, array $dati): TestResponse
    {
        return $this->postJson(route('pubblico.iscriviti.codice-fiscale', $associazione->slug), $dati);
    }

    public function test_pubblico_propone_il_codice_e_invita_a_confrontarlo(): void
    {
        $risposta = $this->chiedi($this->associazionePubblica(), self::MARIO)->assertOk()->assertJsonPath('codice', self::CF_MARIO);

        $this->assertStringContainsString('tessera sanitaria', $risposta->json('messaggio'));
    }

    public function test_pubblico_non_dice_se_la_persona_esiste_e_non_scrive(): void
    {
        $associazione = $this->associazionePubblica();
        $dati = ['codice_fiscale' => self::CF_MARIO] + self::MARIO;
        $prima = $this->chiedi($associazione, $dati)->assertOk()->json();

        Socio::factory()->create(['associazione_id' => $associazione->id, 'codice_fiscale' => self::CF_MARIO]);

        DB::enableQueryLog();
        $dopo = $this->chiedi($associazione, $dati)->assertOk()->json();
        $query = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();

        $this->assertSame($prima, $dopo);
        $this->assertSame(['codice', 'motivo', 'messaggio', 'controllo'], array_keys($dopo));
        $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete)\b|"soci"/i', $query);
    }

    public function test_pubblico_non_sostituisce_il_codice_scritto(): void
    {
        $risposta = $this->chiedi($this->associazionePubblica(), ['codice_fiscale' => 'BNCNNA90C55F205O'] + self::MARIO)->assertOk();

        $risposta->assertJsonPath('controllo.esito', 'diverso');
        $this->assertStringContainsString("resta com'è", $risposta->json('messaggio'));
    }

    public function test_pubblico_con_account_usa_il_nome_dell_account(): void
    {
        $associazione = $this->associazionePubblica();
        $account = Account::factory()->verificato()->create(['associazione_id' => $associazione->id, 'nome' => 'Mario', 'cognome' => 'Rossi']);
        $this->actingAs($account, 'account');

        // Un nome mandato a mano non conta: il modulo non lo chiede
        $risposta = $this->chiedi($associazione, ['nome' => 'Luca', 'cognome' => 'Verdi'] + self::MARIO)
            ->assertOk()->assertJsonPath('codice', self::CF_MARIO);
        $this->assertStringContainsString('Mario Rossi', $risposta->json('messaggio'));
    }

    public function test_pubblico_per_un_minorenne_mai_i_dati_del_genitore(): void
    {
        $associazione = $this->associazionePubblica();
        $nascita = OraItaliana::giorno()->subYears(10)->toDateString();
        $figlio = ['nome' => 'Luca', 'data_nascita' => $nascita] + self::MARIO;

        // Ospite: il nome del modulo è quello di chi si iscrive, il tutore non entra
        $conTutore = $this->chiedi($associazione, ['tutore_nome' => 'Anna Bianchi', 'tutore_codice_fiscale' => 'BNCNNA90C55F205O'] + $figlio)->assertOk()->json('codice');
        $this->assertStringStartsWith('RSSLCU', $conTutore);

        // Con un account il nome può essere quello del genitore: nessuna proposta
        $account = Account::factory()->verificato()->create(['associazione_id' => $associazione->id, 'nome' => 'Mario', 'cognome' => 'Rossi']);
        $this->actingAs($account, 'account');
        $this->chiedi($associazione, ['codice_fiscale' => $conTutore] + $figlio)
            ->assertOk()
            ->assertJsonPath('codice', null)
            ->assertJsonPath('motivo', 'minorenne')
            // Il codice del figlio non viene confrontato con il nome del genitore
            ->assertJsonPath('controllo.esito', 'coerente');
    }

    public function test_pubblico_pulsante_solo_se_il_modulo_chiede_tutti_i_dati(): void
    {
        $completo = $this->associazionePubblica();
        $this->get(route('pubblico.iscriviti', $completo->slug))
            ->assertOk()
            ->assertSee('data-calcolo-cf-pulsante', false)
            ->assertSee(route('pubblico.iscriviti.codice-fiscale', $completo->slug), false);

        $senzaLuogo = $this->associazionePubblica(['codice_fiscale', 'data_nascita', 'sesso']);
        $this->get(route('pubblico.iscriviti', $senzaLuogo->slug))
            ->assertOk()
            ->assertDontSee('data-calcolo-cf-pulsante', false)
            ->assertSee('data-calcolo-cf-messaggio', false);
    }

    public function test_pubblico_chiuso_con_le_iscrizioni_chiuse(): void
    {
        $associazione = $this->associazionePubblica();
        $associazione->update(['iscrizioni_socio_aperte' => false]);

        $this->chiedi($associazione, self::MARIO)->assertNotFound();
    }

    public function test_pubblico_ha_un_limite_suo(): void
    {
        config(['honeypot.enabled' => false]);
        $associazione = $this->associazionePubblica();

        for ($i = 0; $i < 30; $i++) {
            $this->chiedi($associazione, [])->assertOk();
        }
        $this->chiedi($associazione, [])->assertTooManyRequests();

        // I calcoli non consumano i tentativi di invio del modulo
        $this->post(route('pubblico.iscriviti.store', $associazione->slug), [])->assertRedirect();
    }

    public function test_pubblico_risponde_nella_lingua_del_sito(): void
    {
        $associazione = $this->associazionePubblica();
        $associazione->impostazioni(ModuliSettings::class)->aggiorna(['lingue' => ['en']]);

        $this->get(route('pubblico.iscriviti', [$associazione->slug, 'lang' => 'en']))->assertOk()->assertSee('Calculate from my details');
        $this->assertStringContainsString('health card', $this->chiedi($associazione, self::MARIO)->assertOk()->json('messaggio'));
    }

    public function test_messaggi_tradotti_in_tutte_le_lingue(): void
    {
        $sorgenti = file_get_contents(app_path('Services/Soci/CalcoloCodiceFiscale.php'))
            .file_get_contents(app_path('Http/Controllers/Soci/CalcoloCodiceFiscaleController.php'));
        preg_match_all("/__\('((?:[^'\\\\]|\\\\.)+)'/", $sorgenti, $trovate);
        $testi = array_map(stripslashes(...), $trovate[1]);
        $this->assertGreaterThan(10, count($testi));

        foreach (['en', 'de', 'es', 'fr'] as $lingua) {
            foreach ([...$testi, 'Calcola dai dati', 'Calcolo non riuscito: riprova tra poco o scrivi il codice a mano.'] as $testo) {
                $this->assertNotSame($testo, __($testo, [], $lingua), "$lingua: $testo");
            }
        }
    }
}
