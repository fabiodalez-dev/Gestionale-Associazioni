<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\CategoriaSocio;
use App\Models\Consenso;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Tag;
use App\Models\TipoSocio;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use App\Support\OraItaliana;
use Dedoc\Scramble\Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** Tutti i campi della scheda via API v1, in lettura e in scrittura (#325). */
class SociApiCampiTest extends TestCase
{
    use RefreshDatabase;

    /** Nato il 10/12/1985 ad Aosta. */
    private const CODICE_FISCALE = 'RSSMRA85T10A326S';

    private Associazione $associazione;

    private Associazione $altra;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo', 'data_nascita' => '1980-01-02', 'codice_fiscale' => null, 'sesso' => null, 'luogo_nascita' => null, 'provincia_nascita' => null, 'email_opt_out' => false]);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'Sito', 'permessi' => ['soci:read', 'soci:write'], 'attiva' => true]);
    }

    /** @param array<string, mixed> $dati */
    private function modifica(array $dati): TestResponse
    {
        return $this->putJson('/api/v1/soci/'.$this->socio->id, $dati, ['X-API-Key' => 'prova']);
    }

    /** @return array<string, mixed> */
    private function scheda(): array
    {
        return $this->getJson('/api/v1/soci/'.$this->socio->id, ['X-API-Key' => 'prova'])->assertOk()->json('socio');
    }

    private function campo(string $nome, string $tipo, ?Associazione $di = null, bool $obbligatorio = false, ?string $opzioni = null): CampoPersonalizzato
    {
        return CampoPersonalizzato::create(['associazione_id' => ($di ?? $this->associazione)->id, 'nome_campo' => $nome, 'tipo_campo' => $tipo, 'obbligatorio' => $obbligatorio, 'opzioni' => $opzioni, 'ordine' => 0]);
    }

    /** @return array<string, string|null> */
    private function valori(): array
    {
        return ValoreCampoPersonalizzato::query()->withoutGlobalScopes()->where('socio_id', $this->socio->id)->pluck('valore', 'campo_id')->all();
    }

    public function test_schema_con_gli_identificativi_da_scrivere(): void
    {
        $tipo = TipoSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Ordinario']);
        $categoria = CategoriaSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Fondatori']);
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $tag = Tag::create(['associazione_id' => $this->associazione->id, 'nome_tag' => 'Coro', 'colore' => '#112233']);
        $campo = $this->campo('Taglia', 'select', obbligatorio: true, opzioni: "S\nM");
        TipoSocio::create(['associazione_id' => $this->altra->id, 'nome' => 'Di altri']);
        Tag::create(['associazione_id' => $this->altra->id, 'nome_tag' => 'Di altri', 'colore' => '#112233']);
        $this->campo('Di altri', 'text', $this->altra);
        $leggi = fn (string $chiave, string $query = ''): TestResponse => $this->getJson('/api/v1/soci/schema'.$query, ['X-API-Key' => $chiave]);

        $schema = $leggi('prova')->assertOk()->json('schema');
        $this->assertSame(['Attivo', 'Sospeso', 'Radiato', 'Deceduto', 'Trasferito'], $schema['stati']);
        $this->assertContains(['id' => $tipo->id, 'nome' => 'Ordinario'], $schema['tipi_socio']);
        $this->assertNotContains('Di altri', array_column($schema['tipi_socio'], 'nome'));
        $this->assertContains(['id' => $categoria->id, 'nome' => 'Fondatori'], $schema['categorie_socio']);
        $this->assertSame([['id' => $sede->id, 'nome' => 'Centro']], $schema['sedi']);
        $this->assertSame([['id' => $tag->id, 'nome_tag' => 'Coro']], $schema['tags']);
        $this->assertSame([['id' => $campo->id, 'nome' => 'Taglia', 'tipo' => 'select', 'opzioni' => ['S', 'M'], 'obbligatorio' => true]], $schema['campi_personalizzati']);

        // Con ciò che dice lo schema il PUT funziona
        $this->modifica(['tipo_socio_id' => $schema['tipi_socio'][0]['id'], 'tag_ids' => [$tag->id], 'custom_field' => [$campo->id => 'M']])->assertOk();

        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'scrive', 'nome' => 'Sito', 'permessi' => ['soci:write'], 'attiva' => true]);
        $leggi('scrive')->assertOk();
        $this->getJson('/api/v1/soci', ['X-API-Key' => 'scrive'])->assertForbidden();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'altro', 'nome' => 'Sito', 'permessi' => ['quote:read'], 'attiva' => true]);
        $leggi('altro')->assertForbidden();
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Rete', 'permessi' => ['soci:read'], 'attiva' => true]);
        $leggi('globale')->assertStatus(400)->assertJsonPath('code', 'missing_association');
        $this->assertSame(['Di altri'], array_column($leggi('globale', '?associazione_id='.$this->altra->id)->assertOk()->json('schema.tags'), 'nome_tag'));
    }

    public function test_la_documentazione_descrive_i_campi_del_put(): void
    {
        $documento = app(Generator::class)();
        $corpo = json_encode($documento['paths']['/v1/soci/{id}']['put']['requestBody'] ?? $documento['paths']['/soci/{id}']['put']['requestBody'] ?? null, JSON_THROW_ON_ERROR);
        // I campi possono stare in uno schema a parte
        $tutto = $corpo.json_encode($documento['components']['schemas']['UpdateSocioApiRequest'] ?? null, JSON_THROW_ON_ERROR);

        $this->assertNotSame('null', $corpo);
        foreach (['data_nascita', 'tag_ids', 'tutore_email', 'custom_field'] as $campo) {
            $this->assertStringContainsString('"'.$campo.'"', $tutto);
        }
    }

    public function test_si_scrive_e_si_rilegge_tutto(): void
    {
        $tipo = TipoSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Ordinario']);
        $categoria = CategoriaSocio::create(['associazione_id' => $this->associazione->id, 'nome' => 'Fondatori']);
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $tag = Tag::create(['associazione_id' => $this->associazione->id, 'nome_tag' => 'Coro', 'colore' => '#112233']);
        $taglia = $this->campo('Taglia', 'select', opzioni: "S\nM");
        $scalari = [
            'data_nascita' => '1981-03-04', 'sesso' => 'F', 'luogo_nascita' => 'Padova', 'provincia_nascita' => 'PD',
            'tipo_socio_id' => $tipo->id, 'categoria_socio_id' => $categoria->id, 'sede_id' => $sede->id,
            'tutore_nome' => 'Rita', 'tutore_telefono' => '3331234567', 'tutore_email' => 'rita@example.com', 'tutore_codice_fiscale' => self::CODICE_FISCALE,
            'volontario_attivo' => true, 'email_opt_out' => true,
        ];

        $this->modifica($scalari + ['tag_ids' => [$tag->id], 'custom_field' => [$taglia->id => 'M']])->assertOk();

        $scheda = $this->scheda();
        $this->assertEquals($scalari, array_intersect_key($scheda, $scalari));
        // Come prima: il nome in chiaro, l'identificativo a parte
        $this->assertSame(['Ordinario', 'Fondatori', 'Centro'], [$scheda['tipo_socio'], $scheda['categoria_socio'], $scheda['sede']]);
        $this->assertSame([['id' => $tag->id, 'nome_tag' => 'Coro', 'colore' => '#112233']], $scheda['tags']);
        $this->assertSame([['id' => $taglia->id, 'nome' => 'Taglia', 'tipo' => 'select', 'valore' => 'M']], $scheda['campi_personalizzati']);
        $this->assertSame($this->socio->codice_referral, $scheda['codice_referral']);
    }

    public function test_cio_che_non_si_manda_resta_com_era(): void
    {
        $tag = Tag::create(['associazione_id' => $this->associazione->id, 'nome_tag' => 'Coro', 'colore' => '#112233']);
        $casella = $this->campo('Giornale', 'checkbox');
        $testo = $this->campo('Nota', 'text');
        $this->modifica(['tag_ids' => [$tag->id], 'volontario_attivo' => true, 'custom_field' => [$casella->id => true, $testo->id => 'ciao']])->assertOk();

        $this->modifica(['citta' => 'Bologna'])->assertOk();
        $this->modifica(['custom_field' => [$testo->id => 'nuovo']])->assertOk();

        $this->assertEquals([$casella->id => '1', $testo->id => 'nuovo'], $this->valori());
        $this->assertSame([$tag->id], $this->socio->tags()->pluck('tags.id')->all());
        $this->assertTrue($this->socio->refresh()->volontario_attivo);

        // Mandati vuoti, si svuotano
        $this->modifica(['tag_ids' => [], 'custom_field' => [$casella->id => false, $testo->id => '']])->assertOk();
        $this->assertEquals([$casella->id => '0', $testo->id => null], $this->valori());
        $this->assertSame(0, $this->socio->tags()->count());
    }

    /** @return array<string, array{mixed, string}> */
    public static function caselle(): array
    {
        return ['vero' => [true, '1'], 'uno' => [1, '1'], 'falso' => [false, '0'], 'zero' => [0, '0'], 'zero scritto' => ['0', '0'], 'vuoto' => [null, '0']];
    }

    #[DataProvider('caselle')]
    public function test_caselle_personalizzate(mixed $valore, string $atteso): void
    {
        $casella = $this->campo('Giornale', 'checkbox');

        $this->modifica(['custom_field' => [$casella->id => $valore]])->assertOk();

        $this->assertSame([$casella->id => $atteso], $this->valori());
    }

    public function test_dal_codice_fiscale_si_ricavano_solo_i_dati_mancanti(): void
    {
        $this->modifica(['codice_fiscale' => strtolower(self::CODICE_FISCALE)])->assertOk();

        $this->socio->refresh();
        $this->assertSame([self::CODICE_FISCALE, 'M', 'A326', '1980-01-02'], [$this->socio->codice_fiscale, $this->socio->sesso, $this->socio->codice_catastale_nascita, $this->socio->data_nascita?->toDateString()]);
        $this->assertSame('AO', $this->socio->provincia_nascita);
    }

    public function test_codice_fiscale_di_un_altro_socio(): void
    {
        Socio::factory()->create(['associazione_id' => $this->altra->id, 'codice_fiscale' => self::CODICE_FISCALE]);
        $this->modifica(['codice_fiscale' => self::CODICE_FISCALE])->assertOk();
        $this->modifica(['codice_fiscale' => self::CODICE_FISCALE])->assertOk();

        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'codice_fiscale' => 'VRDLGU80A01H501Q']);
        $this->modifica(['codice_fiscale' => 'VRDLGU80A01H501Q'])->assertStatus(409)->assertJsonPath('code', 'duplicate_codice_fiscale');
    }

    public function test_dati_di_un_altra_associazione_non_si_usano(): void
    {
        $tag = Tag::create(['associazione_id' => $this->altra->id, 'nome_tag' => 'Altrui', 'colore' => '#112233']);
        $vietati = [
            ['tipo_socio_id' => TipoSocio::create(['associazione_id' => $this->altra->id, 'nome' => 'Altrui'])->id],
            ['categoria_socio_id' => CategoriaSocio::create(['associazione_id' => $this->altra->id, 'nome' => 'Altrui'])->id],
            ['sede_id' => Sede::create(['associazione_id' => $this->altra->id, 'nome' => 'Altrui'])->id],
            ['tag_ids' => [$tag->id]],
            ['custom_field' => [$this->campo('Altrui', 'text', $this->altra)->id => 'x']],
        ];

        foreach ($vietati as $dati) {
            $this->modifica($dati)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        $this->assertSame(0, $this->socio->tags()->count());
        $this->assertSame([], $this->valori());
    }

    public function test_valori_non_validi(): void
    {
        $numero = $this->campo('Anni', 'number', obbligatorio: true);
        foreach ([['sesso' => 'X'], ['data_nascita' => OraItaliana::giorno()->addDay()->toDateString()], ['data_nascita' => (int) now()->subYears(10)->format('Ymd')], ['provincia_nascita' => 'Padova'], ['codice_fiscale' => 'ABC'], ['tutore_telefono' => '12'], ['volontario_attivo' => null], ['tag_ids' => 'x'], ['custom_field' => 'x'], ['custom_field' => [$numero->id => 'tre']], ['custom_field' => [$numero->id => null]]] as $dati) {
            $this->modifica($dati)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
    }

    public function test_un_opzione_tolta_dall_elenco_resta_valida_per_chi_l_aveva(): void
    {
        $taglia = $this->campo('Taglia', 'select', opzioni: "S\nM");
        ValoreCampoPersonalizzato::create(['socio_id' => $this->socio->id, 'campo_id' => $taglia->id, 'valore' => 'XL']);

        $this->modifica(['custom_field' => [$taglia->id => 'XL']])->assertOk();
        $this->modifica(['custom_field' => [$taglia->id => 'XXL']])->assertStatus(400);
    }

    public function test_le_email_si_possono_solo_disattivare(): void
    {
        $this->modifica(['email_opt_out' => true])->assertOk();
        $this->assertStringContainsString('decide il socio', (string) $this->modifica(['email_opt_out' => false])->assertStatus(400)->json('error'));

        $this->assertTrue($this->socio->refresh()->email_opt_out);
    }

    public function test_un_minorenne_non_resta_senza_tutore(): void
    {
        $nascita = OraItaliana::giorno()->subYears(10)->toDateString();
        $tutore = ['tutore_nome' => 'Rita', 'tutore_telefono' => '3331234567', 'tutore_email' => 'rita@example.com'];

        $this->modifica(['data_nascita' => $nascita])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        $this->modifica(['data_nascita' => $nascita] + $tutore)->assertOk();
        $this->modifica(['tutore_email' => null])->assertStatus(400);
        $this->assertSame('rita@example.com', $this->socio->refresh()->tutore_email);
        // Chi non tocca nascita o tutore non viene fermato
        $this->socio->forceFill(['tutore_nome' => null])->save();
        $this->modifica(['citta' => 'Bologna'])->assertOk();
    }

    #[TestWith([Socio::STATO_IN_ATTESA])]
    #[TestWith([Socio::STATO_IN_ATTESA_DI_PAGAMENTO])]
    #[TestWith([Socio::STATO_NON_AMMESSO])]
    #[TestWith([Socio::STATO_SOSPESO])]
    public function test_un_minorenne_non_diventa_attivo_senza_tutore(string $stato): void
    {
        $this->socio->forceFill(['stato' => $stato, 'data_nascita' => now()->subYears(10)])->save();

        $this->modifica(['stato' => 'Attivo'])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        $this->assertSame($stato, $this->socio->refresh()->stato);
        $this->modifica(['stato' => 'Attivo', 'tutore_nome' => 'Rita', 'tutore_telefono' => '3331234567', 'tutore_email' => 'rita@example.com'])->assertOk();
    }

    /** @param array<string, mixed> $dati */
    #[DataProvider('tipiSbagliati')]
    public function test_un_tipo_sbagliato_e_un_errore_di_chi_chiama(array $dati, string $campo): void
    {
        $this->modifica($dati + ['nome' => ''])->assertStatus(400)->assertJsonPath('code', 'invalid_field')
            ->assertJsonStructure(['campi' => [$campo, 'nome']]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function tipiSbagliati(): array
    {
        return [
            'elenco al posto del codice fiscale' => [['codice_fiscale' => ['x']], 'codice_fiscale'],
            'elenco al posto di quello del tutore' => [['tutore_codice_fiscale' => ['x']], 'tutore_codice_fiscale'],
            'testo al posto di vero o falso' => [['email_opt_out' => 'yes'], 'email_opt_out'],
        ];
    }

    public function test_campi_personalizzati_uguali_non_riempiono_lo_storico(): void
    {
        $taglia = $this->campo('Taglia', 'text');
        $casella = $this->campo('Coro', 'checkbox');
        $righe = fn (): int => StoricoAttivitaSocio::query()->withoutGlobalScopes()->count();

        $this->modifica(['custom_field' => [$taglia->id => null, $casella->id => false]])->assertOk();
        $this->assertSame(0, $righe());
        $this->modifica(['custom_field' => [$taglia->id => 'M', $casella->id => true]])->assertOk();
        $this->assertSame(1, $righe());
        $this->modifica(['custom_field' => [$taglia->id => 'M', $casella->id => true]])->assertOk();
        $this->assertSame(1, $righe());
        $this->modifica(['custom_field' => [$casella->id => false]])->assertOk();
        $this->assertSame(2, $righe());
    }

    public function test_campi_vietati_ignorati(): void
    {
        $prima = $this->socio->only(['password_hash', 'numero_socio', 'associazione_id', 'codice_referral', 'privacy_consenso']);

        $this->modifica(['password_hash' => 'x', 'numero_socio' => '999', 'associazione_id' => $this->altra->id, 'codice_referral' => 'X', 'privacy_consenso' => false])->assertStatus(400)->assertJsonPath('code', 'no_valid_fields');
        $this->modifica(['stato' => 'Non ammesso'])->assertStatus(400)->assertJsonPath('code', 'invalid_stato');

        $this->assertSame($prima, $this->socio->refresh()->only(array_keys($prima)));
    }

    public function test_i_segreti_non_escono_e_i_consensi_riportano_l_ultima_risposta(): void
    {
        $this->socio->forceFill(['password_hash' => 'segretissima', 'email_opt_out_token' => 'gettone-opt-out'])->save();
        foreach ([[true, 2], [false, 1]] as [$accettato, $giorni]) {
            $this->travelTo(now()->subDays($giorni), fn () => Consenso::create(['associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'chiave' => 'foto', 'testo' => 'Foto', 'accettato' => $accettato, 'origine' => 'area_soci', 'ip' => '203.0.113.9']));
        }

        $testo = (string) json_encode($scheda = $this->scheda());

        $this->assertStringNotContainsString((string) $this->socio->password_hash, $testo);
        $this->assertStringNotContainsString('gettone-opt-out', $testo);
        $this->assertStringNotContainsString('203.0.113.9', $testo);
        $this->assertSame([['foto', false, 'area_soci']], array_map(fn (array $c): array => [$c['chiave'], $c['accettato'], $c['origine']], $scheda['consensi']));
    }

    public function test_lo_storico_dice_anche_dei_soli_tag(): void
    {
        $tag = Tag::create(['associazione_id' => $this->associazione->id, 'nome_tag' => 'Coro', 'colore' => '#112233']);

        $this->modifica(['tag_ids' => [$tag->id, $tag->id]])->assertOk();
        $this->modifica(['tag_ids' => [$tag->id]])->assertOk();

        $this->assertSame(1, StoricoAttivitaSocio::query()->withoutGlobalScopes()->count());
    }

    public function test_chi_e_limitato_a_una_sede_non_ne_esce(): void
    {
        [$mia, $altra] = array_map(fn (string $n): Sede => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Mia', 'Altra']);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->forceFill(['limitato_sedi' => true])->save();
        $utente->sedi()->sync([$mia->id]);
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['soci:read', 'soci:write'])->plainTextToken];
        $url = '/api/v1/soci/'.$this->socio->id;

        $this->putJson($url, ['citta' => 'Bologna'], $token)->assertNotFound();
        $this->socio->forceFill(['sede_id' => $mia->id])->save();
        $this->putJson($url, ['citta' => 'Bologna'], $token)->assertOk();
        $this->putJson($url, ['sede_id' => $altra->id], $token)->assertStatus(400);
        $this->putJson($url, ['sede_id' => null], $token)->assertStatus(400);
        $this->assertSame($mia->id, $this->socio->refresh()->sede_id);
    }
}
