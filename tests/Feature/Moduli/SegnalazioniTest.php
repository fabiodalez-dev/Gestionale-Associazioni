<?php

namespace Tests\Feature\Moduli;

use App\Models\Associazione;
use App\Models\ModuloOnline;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\Coordinate;
use App\Support\Media\RiduciImmagine;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Segnalazioni con i moduli online: punto sulla mappa, istruttoria, protocollo e GeoJSON (#421). */
class SegnalazioniTest extends TestCase
{
    use RefreshDatabase;

    private const CAMPO = 'c0000000';

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        config(['honeypot.enabled' => false]);
        Storage::fake('media_private');
        $this->travelTo('2027-03-10 09:00:00');
        $this->associazione = Associazione::factory()->create(['slug' => 'circolo', 'frontend_pubblico_attivo' => true]);
    }

    protected function tearDown(): void
    {
        $this->app->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    /** @param  list<string>|null  $permessi  null: amministratore */
    private function staff(?array $permessi = null, ?Associazione $di = null): Utente
    {
        $di ??= $this->associazione;
        $utente = ($permessi === null ? Utente::factory()->adminAssociazione() : Utente::factory()->operatore())->create(['associazione_id' => $di->id]);
        if ($permessi === null) {
            $utente->syncRoles(['admin_associazione']);
        } else {
            $utente->syncRoles([Role::create(['name' => 'prova-'.uniqid(), 'guard_name' => 'web'])->givePermissionTo($permessi)]);
        }
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('tenant.pubblico');
        $this->actingAs($utente)->withSession(['associazione_id' => $di->id]);

        return $utente;
    }

    /** @param  array<string, mixed>  $dati */
    private function modulo(array $dati = []): ModuloOnline
    {
        $campi = [];
        foreach (['a' => ['coordinate', 'Dove', true], 'b' => ['select', 'Tipo', false], 'c' => ['text', 'Racconta', false], 'd' => ['email', 'Email', false], 'e' => ['file', 'Foto', false]] as $lettera => [$tipo, $etichetta, $obbligatorio]) {
            $campi[] = ['id' => self::CAMPO.$lettera, 'tipo' => $tipo, 'etichetta' => $etichetta, 'opzioni' => $tipo === 'select' ? ['Rifiuti', 'Frana'] : [], 'obbligatorio' => $obbligatorio, 'aiuto' => null];
        }

        return ModuloOnline::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $this->associazione->id, 'titolo' => 'Segnala un problema', 'accesso' => ModuloOnline::PUBBLICO, 'pubblicato' => true,
            'informativa' => 'Serve per la mappa.', 'giorni_conservazione' => 30, 'campi' => $campi, 'istruttoria' => true,
        ]);
    }

    /** @param  array<string, mixed>  $risposte */
    private function invia(ModuloOnline $modulo, array $risposte): TestResponse
    {
        return $this->post("/a/circolo/moduli/{$modulo->id}", ['consenso' => '1', 'condizioni' => $modulo->condizioni(),
            'risposte' => collect($risposte)->mapWithKeys(fn (mixed $v, string $k): array => [self::CAMPO.$k => $v])->all()]);
    }

    /** @param  array<string, mixed>  $dati */
    private function risposta(ModuloOnline $modulo, string $punto = '45.464200, 9.190000', array $dati = []): RispostaModulo
    {
        return RispostaModulo::query()->withoutGlobalScopes()->create($dati + [
            'associazione_id' => $modulo->associazione_id, 'modulo_id' => $modulo->id, 'informativa' => 'x', 'elimina_il' => now()->addDays(20),
            'dati' => [
                self::CAMPO.'a' => ['etichetta' => 'Dove', 'tipo' => 'coordinate', 'valore' => $punto],
                self::CAMPO.'b' => ['etichetta' => 'Tipo', 'tipo' => 'select', 'valore' => 'Rifiuti'],
                self::CAMPO.'c' => ['etichetta' => 'Racconta', 'tipo' => 'text', 'valore' => 'Li ha buttati il vicino'],
                self::CAMPO.'d' => ['etichetta' => 'Email', 'tipo' => 'email', 'valore' => 'anna@example.com'],
            ],
        ]);
    }

    /** @return array<string, array{string, string|null}> */
    public static function scritte(): array
    {
        return [
            'copiate da una mappa' => ['45.4642035123, 9.1899821', '45.464204, 9.189982'],
            'senza spazio' => ['45.4642,9.19', '45.464200, 9.190000'],
            'con la virgola decimale' => ['45,4642; 9,19', '45.464200, 9.190000'],
            'virgola dappertutto' => ['45,4642, 9,19', '45.464200, 9.190000'],
            'emisfero sud' => [' -33.8 151.2 ', '-33.800000, 151.200000'],
            'gradi interi' => ['45, 9', '45.000000, 9.000000'],
            'una latitudine sola' => ['45,46', null],
            'un numero' => ['45.4642', null],
            'oltre il polo' => ['91, 9', null],
            'oltre la linea del cambio di data' => ['45, 181', null],
            'parole' => ['in piazza', null],
        ];
    }

    #[DataProvider('scritte')]
    public function test_le_coordinate_si_leggono_come_si_scrivono(string $testo, ?string $attese): void
    {
        $this->assertSame($attese, Coordinate::leggi($testo));
    }

    public function test_il_punto_si_manda_dal_sito_e_si_apre_sulla_mappa(): void
    {
        $modulo = $this->modulo();
        $this->get("/a/circolo/moduli/{$modulo->id}")->assertOk()->assertSee('data-posizione="campo-'.self::CAMPO.'a"', false)->assertSee('assets/js/posizione.js', false)
            ->assertHeader('Permissions-Policy', 'geolocation=(self), microphone=(), camera=()');
        $this->invia($modulo, ['a' => 'in piazza'])->assertSessionHasErrors('risposte.'.self::CAMPO.'a');
        $this->invia($modulo, ['a' => ''])->assertSessionHasErrors('risposte.'.self::CAMPO.'a');
        $this->invia($modulo, ['a' => '45,4642; 9,19', 'b' => 'Frana'])->assertSessionHasNoErrors();
        $this->assertSame('45.464200, 9.190000', RispostaModulo::query()->withoutGlobalScopes()->sole()->testo(self::CAMPO.'a'));

        $this->staff();
        $this->get(route('moduli-online.show', $modulo))->assertOk()->assertSee('https://www.openstreetmap.org/?mlat=45.464200&amp;mlon=9.190000#map=16/45.464200/9.190000', false);
    }

    public function test_la_posizione_si_puo_chiedere_solo_dove_serve(): void
    {
        $senza = $this->modulo(['campi' => [['id' => self::CAMPO.'a', 'tipo' => 'text', 'etichetta' => 'Dove', 'opzioni' => [], 'obbligatorio' => true, 'aiuto' => null]]]);
        $chiusa = 'geolocation=(), microphone=(), camera=()';
        $this->get("/a/circolo/moduli/{$senza->id}")->assertOk()->assertHeader('Permissions-Policy', $chiusa)->assertDontSee('posizione.js');

        // Dentro il sito dell'associazione il browser non la dà: niente pulsante
        $this->associazione->moduli()->aggiorna(['sito_web' => 'https://www.circolo.example']);
        $this->get('/a/circolo/moduli/'.$this->modulo()->id.'?incorporato=1', ['Sec-Fetch-Site' => 'same-site'])->assertOk()
            ->assertSee('45.464200, 9.190000')->assertDontSee('data-posizione', false)->assertHeader('Permissions-Policy', $chiusa);
    }

    public function test_senza_socio_nemmeno_chi_e_entrato_risulta(): void
    {
        $socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri', 'stato' => Socio::STATO_ATTIVO]);
        [$collegato, $anonimo] = [$this->modulo(), $this->modulo(['senza_socio' => true])];
        $this->actingAs($socio, 'socio');
        $this->get(route('area-soci.moduli.show', $collegato))->assertOk()->assertSee('Rispondi come Ada Neri');
        $this->get(route('area-soci.moduli.show', $anonimo))->assertOk()->assertSee('non viene collegata a nessun socio')->assertDontSee('Rispondi come');

        foreach ([$collegato, $anonimo] as $modulo) {
            $this->post(route('area-soci.moduli.store', $modulo), ['consenso' => '1', 'condizioni' => $modulo->condizioni(), 'risposte' => [self::CAMPO.'a' => '45.4, 9.1']])->assertSessionHasNoErrors();
            $this->invia($modulo, ['a' => '45.4, 9.1'])->assertSessionHasNoErrors();
        }
        $di = fn (ModuloOnline $m): array => $m->risposte()->withoutGlobalScopes()->pluck('socio_id')->all();
        $this->assertSame([[$socio->id, $socio->id], [null, null]], [$di($collegato), $di($anonimo)]);
    }

    public function test_senza_socio_una_foto_che_non_si_ripulisce_non_si_salva(): void
    {
        $foto = function (): UploadedFile {
            $percorso = (string) tempnam(sys_get_temp_dir(), 'segnala');
            imagejpeg(imagecreatetruecolor(40, 30), $percorso);
            $jpeg = (string) file_get_contents($percorso);
            $xmp = "http://ns.adobe.com/xap/1.0/\0".'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="45,26.0N"/></rdf:RDF></x:xmpmeta>';
            file_put_contents($percorso, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($xmp) + 2).$xmp.substr($jpeg, 2));

            return new UploadedFile($percorso, 'telefono di Ada Neri.jpg', null, null, true);
        };
        $modulo = $this->modulo(['senza_socio' => true]);
        $this->invia($modulo, ['a' => '45.4, 9.1', 'e' => $foto()])->assertSessionHasNoErrors();
        $risposta = RispostaModulo::query()->withoutGlobalScopes()->sole();
        $salvata = $risposta->file(self::CAMPO.'e');
        // Nemmeno il nome del file dice di chi è
        $this->assertSame('allegato.jpg', $risposta->testo(self::CAMPO.'e'));
        $this->assertStringNotContainsString('Neri', (string) json_encode([$risposta->getAttributes(), $salvata?->getAttributes()]));
        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents((string) $salvata?->getPath()));

        // Un server senza le librerie per le immagini non le ripulisce
        $prima = RiduciImmagine::$estensioni;
        RiduciImmagine::$estensioni = ['estensione-che-non-esiste'];
        try {
            $this->invia($modulo, ['a' => '45.4, 9.1', 'e' => $foto()])->assertSessionHasErrors('risposte.'.self::CAMPO.'e');
        } finally {
            RiduciImmagine::$estensioni = $prima;
        }
        $this->assertSame(1, RispostaModulo::query()->withoutGlobalScopes()->count());
    }

    public function test_se_l_opzione_cambia_mentre_si_compila_si_rilegge(): void
    {
        $modulo = $this->modulo(['senza_socio' => true]);
        $letto = ModuloOnline::query()->withoutGlobalScopes()->findOrFail($modulo->id);
        $modulo->update(['senza_socio' => false]);
        // Chi ha letto «non viene collegata a nessun socio» non può risultare collegato
        $this->invia($letto, ['a' => '45.4, 9.1'])->assertSessionHasErrors('condizioni');
        $this->assertSame(0, RispostaModulo::query()->withoutGlobalScopes()->count());
        $this->invia($modulo, ['a' => '45.4, 9.1'])->assertSessionHasNoErrors();
    }

    public function test_le_due_opzioni_che_non_stanno_insieme(): void
    {
        $this->staff();
        $dati = ['titolo' => 'Segnala', 'accesso' => 'pubblico', 'pubblicato' => '1', 'informativa' => 'Serve', 'giorni_conservazione' => 30, 'senza_socio' => '1', 'istruttoria' => '1', 'campi' => [['etichetta' => 'Dove', 'tipo' => 'coordinate']]];
        $this->post(route('moduli-online.store'), $dati + ['una_per_socio' => '1'])->assertSessionHasErrors('senza_socio');
        $this->post(route('moduli-online.store'), $dati + ['una_per_socio' => '0'])->assertSessionHasNoErrors();
        $modulo = ModuloOnline::query()->sole();
        $this->assertSame([true, true, 'coordinate'], [$modulo->senza_socio, $modulo->istruttoria, $modulo->campi[0]['tipo']]);
    }

    public function test_l_istruttoria_non_tocca_la_risposta(): void
    {
        $modulo = $this->modulo();
        $risposta = $this->risposta($modulo);
        $altra = $this->risposta($modulo);
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $estraneo = Progetto::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->staff();
        $salva = fn (array $dati): TestResponse => $this->put(route('moduli-online.risposte.istruttoria', $risposta), $dati);

        $salva(['stato' => 'inventato'])->assertSessionHasErrors('stato');
        $salva(['stato' => 'protocollata'])->assertSessionHasErrors('stato');
        $salva(['stato' => 'verificata', 'progetto_id' => $estraneo->id])->assertSessionHasErrors('progetto_id');
        $salva(['stato' => 'verificata', 'nota_interna' => 'Visto sul posto', 'progetto_id' => $progetto->id, 'dati' => []])->assertSessionHasNoErrors();
        $prima = $risposta->dati;
        $risposta->refresh();
        $this->assertSame(['verificata', 'Visto sul posto', $progetto->id, $prima], [$risposta->stato, $risposta->nota_interna, $risposta->progetto_id, $risposta->dati]);

        $this->get(route('moduli-online.show', [$modulo, 'stato' => 'verificata']))->assertOk()->assertSee('id="risposta-'.$risposta->id.'"', false)->assertDontSee('id="risposta-'.$altra->id.'"', false);
        $this->get(route('moduli-online.show', [$modulo, 'stato' => 'archiviata']))->assertSee('Nessuna risposta in questo stato.');
        $this->assertStringContainsString('Verificata;"Visto sul posto"', $this->get(route('moduli-online.export', $modulo))->streamedContent());
    }

    public function test_senza_permesso_o_senza_opzione_niente_istruttoria(): void
    {
        $risposta = $this->risposta($this->modulo());
        $spenta = $this->risposta($this->modulo(['istruttoria' => false]));
        $this->staff(['comunicazione.view']);
        $this->put(route('moduli-online.risposte.istruttoria', $risposta), ['stato' => 'verificata'])->assertForbidden();
        $this->get(route('moduli-online.geojson', $risposta->modulo_id))->assertForbidden();
        $this->staff(di: Associazione::factory()->create());
        $this->put(route('moduli-online.risposte.istruttoria', $risposta), ['stato' => 'verificata'])->assertNotFound();
        $this->staff();
        $this->put(route('moduli-online.risposte.istruttoria', $spenta), ['stato' => 'verificata'])->assertForbidden();
        $this->get(route('moduli-online.geojson', $spenta->modulo_id))->assertNotFound();
        $this->get(route('moduli-online.show', $spenta->modulo_id))->assertOk()->assertDontSee('Nota interna')->assertDontSee('GeoJSON');
        $this->assertSame(['nuova', 'nuova'], [$risposta->fresh()->stato, $spenta->fresh()->stato]);
    }

    public function test_geojson_con_precisione_ridotta(): void
    {
        $modulo = $this->modulo();
        $this->risposta($modulo, '-33.812345, 151.234567', ['stato' => 'verificata']);
        $this->staff();

        foreach ([
            [null, [151.234567, -33.812345], '-punti.geojson'],
            ['3', [151.235, -33.812], '-approx-100m.geojson'],
            ['2', [151.23, -33.81], '-approx-1km.geojson'],
        ] as [$precisione, $coordinate, $suffisso]) {
            $risposta = $this->get(route('moduli-online.geojson', [$modulo, 'precisione' => $precisione]))->assertOk();
            $this->assertStringContainsString($suffisso, (string) $risposta->headers->get('Content-Disposition'));
            $risposta->assertJsonPath('features.0.geometry.coordinates', $coordinate);
        }
    }

    public function test_il_geojson_ha_solo_punti_verificati_e_campi_scelti(): void
    {
        $modulo = $this->modulo();
        $this->risposta($modulo);
        $verificata = $this->risposta($modulo, '-33.800000, 151.200000', ['stato' => 'verificata', 'nota_interna' => 'Segreto']);
        $this->risposta($modulo, '1.000000, 2.000000', ['stato' => 'verificata', 'elimina_il' => now()->subMinute()]);
        $this->risposta($modulo, '', ['stato' => 'verificata']);
        $this->staff();

        $risposta = $this->get(route('moduli-online.geojson', $modulo))->assertOk()->assertHeader('Content-Type', 'application/geo+json');
        // Senza scegliere niente c'è solo il punto, con la longitudine per prima
        $this->assertEquals(['type' => 'FeatureCollection', 'features' => [['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [151.2, -33.8]], 'properties' => []]]], json_decode((string) $risposta->getContent(), true));
        $this->assertStringContainsString('"properties": {}', (string) $risposta->getContent());

        $testo = (string) $this->get(route('moduli-online.geojson', [$modulo, 'campi' => [self::CAMPO.'b'], 'data' => 1]))->assertOk()->getContent();
        $this->assertSame(['Data di invio' => '2027-03-10', 'Tipo' => 'Rifiuti'], json_decode($testo, true)['features'][0]['properties']);
        foreach ([$verificata->id, 'anna@example.com', 'vicino', 'Segreto'] as $vietato) {
            $this->assertStringNotContainsString($vietato, $testo);
        }
        // Testi liberi e recapiti non si possono scegliere
        foreach (['c', 'd', 'a'] as $lettera) {
            $this->get(route('moduli-online.geojson', [$modulo, 'campi' => [self::CAMPO.$lettera]]))->assertSessionHasErrors('campi.0');
        }
    }

    public function test_una_domanda_che_era_un_testo_libero_non_porta_fuori_le_vecchie_risposte(): void
    {
        $modulo = $this->modulo();
        $vecchia = $this->risposta($modulo, dati: ['stato' => 'verificata']);
        $vecchia->update(['dati' => array_replace_recursive($vecchia->dati, [self::CAMPO.'b' => ['tipo' => 'text', 'valore' => 'Mario Rossi']])]);
        $this->staff();
        $testo = (string) $this->get(route('moduli-online.geojson', [$modulo, 'campi' => [self::CAMPO.'b']]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Mario Rossi', $testo);
        $this->assertSame(['Tipo' => null], json_decode($testo, true)['features'][0]['properties']);
    }

    public function test_i_numeri_escono_come_numeri(): void
    {
        $modulo = $this->modulo();
        $modulo->update(['campi' => array_map(fn (array $c): array => $c['etichetta'] === 'Tipo' ? ['tipo' => 'number', 'etichetta' => 'Quanti'] + $c : $c, $modulo->campi)]);
        foreach (['12', '2.5', null, '1e400'] as $valore) {
            $risposta = $this->risposta($modulo, dati: ['stato' => 'verificata']);
            $risposta->update(['dati' => array_replace_recursive($risposta->dati, [self::CAMPO.'b' => ['tipo' => 'number', 'valore' => $valore]])]);
        }
        $this->staff();
        $punti = json_decode((string) $this->get(route('moduli-online.geojson', [$modulo, 'campi' => [self::CAMPO.'b']]))->assertOk()->getContent(), true)['features'];
        $this->assertEqualsCanonicalizing([12, 2.5, null, null], array_map(fn (array $p): mixed => $p['properties']['Quanti'], $punti));
        $this->assertContains(12, array_map(fn (array $p): mixed => $p['properties']['Quanti'], $punti));
    }

    public function test_in_protocollo_non_passa_niente_di_chi_segnala_e_resta_dopo_la_cancellazione(): void
    {
        $modulo = $this->modulo();
        // Un cognome che Faker non usa: «Neri» può capitare a chi è collegato
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Zuccherini']);
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $risposta = $this->risposta($modulo, dati: ['socio_id' => $socio->id, 'progetto_id' => $progetto->id]);
        $this->staff();
        $this->get(route('moduli-online.show', $modulo))->assertSee('Prepara in protocollo');
        $this->get(route('protocollo.index', ['risposta' => $risposta->id]))->assertOk()
            ->assertSee('value="Segnala un problema del 10/03/2027"', false)->assertSee('name="risposta_modulo_id" value="'.$risposta->id.'"', false)
            ->assertDontSee('anna@example.com')->assertDontSee('Zuccherini')->assertDontSee('vicino');

        $dati = ['verso' => 'uscita', 'mezzo' => array_key_first(RegistrazioneProtocollo::MEZZI), 'data' => '2027-03-10', 'corrispondente' => 'Comune', 'oggetto' => 'Segnala un problema del 10/03/2027', 'progetto_id' => $progetto->id, 'risposta_modulo_id' => $risposta->id];
        $this->post(route('protocollo.store'), $dati)->assertSessionHasNoErrors();
        $registrazione = RegistrazioneProtocollo::query()->sole();
        $risposta->refresh();
        $this->assertSame(['protocollata', $registrazione->id, $progetto->id], [$risposta->stato, $risposta->protocollo_id, $registrazione->progetto_id]);
        $this->get(route('moduli-online.show', $modulo))->assertSee($registrazione->numero_completo)->assertDontSee('Prepara in protocollo');

        // Una volta sola, a meno che la registrazione non sia annullata
        $this->post(route('protocollo.store'), $dati)->assertSessionHasErrors('risposta_modulo_id');
        $this->assertSame(1, RegistrazioneProtocollo::query()->count());
        $punti = fn (): int => count(json_decode((string) $this->get(route('moduli-online.geojson', $modulo))->assertOk()->getContent(), true)['features']);
        $this->assertSame(1, $punti());
        $registrazione->update(['annullata_il' => now(), 'motivo_annullo' => 'Errore']);
        // Era nuova: senza la registrazione nessuno l'ha verificata, e il punto non esce più
        $this->assertSame(0, $punti());
        $this->post(route('protocollo.store'), $dati)->assertSessionHasNoErrors();
        $seconda = RegistrazioneProtocollo::query()->whereNull('annullata_il')->sole();
        $this->assertSame($seconda->id, $risposta->fresh()->protocollo_id);
        $this->assertSame(1, $punti());

        $risposta->delete();
        $this->assertSame(2, RegistrazioneProtocollo::query()->count());
    }

    public function test_dal_protocollo_non_si_raggiunge_una_risposta_che_non_si_puo_leggere(): void
    {
        $risposta = $this->risposta($this->modulo());
        $dati = ['verso' => 'uscita', 'mezzo' => array_key_first(RegistrazioneProtocollo::MEZZI), 'data' => '2027-03-10', 'corrispondente' => 'Comune', 'oggetto' => 'Esposto', 'risposta_modulo_id' => $risposta->id];
        foreach ([[['verbali.view', 'verbali.create', 'protocollo.view'], null], [null, Associazione::factory()->create()]] as [$permessi, $di]) {
            $this->staff($permessi, $di);
            $this->get(route('protocollo.index', ['risposta' => $risposta->id]))->assertOk()->assertDontSee('Segnala un problema');
            $this->post(route('protocollo.store'), $dati)->assertSessionHasErrors('risposta_modulo_id');
        }
        $this->assertSame([0, 'nuova'], [RegistrazioneProtocollo::query()->withoutGlobalScopes()->count(), $risposta->fresh()->stato]);
    }
}
