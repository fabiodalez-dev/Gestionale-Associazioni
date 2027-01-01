<?php

namespace Tests\Feature\Eventi;

use App\Models\Account;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Prenotazioni\PromemoriaEventoNotification;
use App\Services\EventiVita\IcsService;
use App\Services\EventiVita\SerieEventiService;
use App\Services\Prenotazioni\FoglioAccompagnatore;
use App\Support\Media\TracciaGpx;
use App\Support\OraItaliana;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Coordinate del ritrovo, tracce GPX e foglio per l'accompagnatore (#324). */
class UsciteTest extends TestCase
{
    use RefreshDatabase;

    private const GPX = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<gpx version="1.1" creator="prova" xmlns="http://www.topografix.com/GPX/1/1"><trk><name>Anello &amp; lago</name><trkseg><trkpt lat="45.1" lon="7.1"/></trkseg></trk></gpx>';

    private Associazione $associazione;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Anello del lago', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'data_evento' => now()->addWeek(), 'luogo' => 'Bivio sentiero 142']);
        $this->entra('admin_associazione');
    }

    protected function tearDown(): void
    {
        $this->app->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function entra(string $ruolo): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([$ruolo]);
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);

        return $utente;
    }

    /**
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    private function modulo(array $dati): array
    {
        return $dati + ['titolo' => 'Anello del lago', 'data_evento' => now()->addWeek()->format('Y-m-d H:i'), 'luogo' => 'Bivio', 'stato_pubblicazione' => 'pubblicato'];
    }

    private function vero(string $nome, string $contenuto): UploadedFile
    {
        // Un file vero: quelli finti di Laravel dicono il tipo dal nome
        $percorso = (string) tempnam(sys_get_temp_dir(), 'gpx');
        file_put_contents($percorso, $contenuto);

        return new UploadedFile($percorso, $nome, null, null, true);
    }

    /** @param  array<string, mixed>  $dati */
    private function prenotazione(array $dati = [], array $nomi = []): Prenotazione
    {
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Carlo', 'cognome' => 'Prenota', 'telefono' => '3330000001']);
        $prenotazione = Prenotazione::factory()->create($dati + ['evento_id' => $this->evento->id, 'associazione_id' => $this->associazione->id, 'account_id' => $account->id]);
        foreach ($nomi as $i => $n) {
            $prenotazione->partecipanti()->create($n + ['associazione_id' => $this->associazione->id, 'posto' => $i + 1]);
        }

        return $prenotazione;
    }

    public function test_le_coordinate_si_salvano_in_coppia(): void
    {
        $salva = fn (array $d) => $this->put(route('eventi.update', $this->evento), $this->modulo($d));
        $salva(['latitudine' => '45,4642', 'longitudine' => ' 9.19 '])->assertSessionHasNoErrors();
        $this->assertSame('45.464200, 9.190000', $this->evento->refresh()->coordinate());
        // Le due insieme, come le copiano le mappe; lo zero è una coordinata
        $salva(['latitudine' => '-33.856784, 151.215297', 'longitudine' => ''])->assertSessionHasNoErrors();
        $this->assertSame('-33.856784, 151.215297', $this->evento->refresh()->coordinate());
        $salva(['latitudine' => '0', 'longitudine' => '0'])->assertSessionHasNoErrors();
        $this->assertSame('0.000000, 0.000000', $this->evento->refresh()->coordinate());

        foreach ([['latitudine' => '45.1', 'longitudine' => '', 'longitudine'], ['latitudine' => '', 'longitudine' => '9.1', 'latitudine'], ['latitudine' => '91', 'longitudine' => '9', 'latitudine'], ['latitudine' => '45', 'longitudine' => '181', 'longitudine'], ['latitudine' => 'nord', 'longitudine' => '9', 'latitudine'], ['latitudine' => ['45'], 'longitudine' => '9', 'latitudine']] as $no) {
            $campo = $no[0];
            unset($no[0]);
            $salva($no)->assertSessionHasErrors($campo);
        }

        // Chi non manda i campi non le cambia; vuote si tolgono
        $salva([])->assertSessionHasNoErrors();
        $this->assertNotNull($this->evento->refresh()->coordinate());
        $salva(['latitudine' => '', 'longitudine' => ''])->assertSessionHasNoErrors();
        $this->assertNull($this->evento->refresh()->coordinate());
        $this->assertNull($this->evento->mappa());
    }

    public function test_nella_pagina_pubblica_un_link_alla_mappa_e_niente_mappe_incorporate(): void
    {
        $url = route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $this->evento->id]);
        $this->get($url)->assertOk()->assertDontSee('openstreetmap');
        $this->evento->update(['latitudine' => 45.4642, 'longitudine' => 9.19]);
        $pagina = $this->get($url)->assertOk()->assertSee('https://www.openstreetmap.org/?mlat=45.464200&amp;mlon=9.190000#map=16/45.464200/9.190000', false)->assertSee('rel="noopener noreferrer"', false);
        $this->assertSame(1, substr_count((string) $pagina->getContent(), 'openstreetmap.org'));
    }

    public function test_il_punto_e_nel_calendario_e_lo_aggiorna(): void
    {
        $this->assertStringNotContainsString('GEO:', app(IcsService::class)->evento($this->evento));
        $prima = (int) $this->evento->refresh()->revisione;
        $this->evento->update(['latitudine' => 45.4642, 'longitudine' => -9.19]);
        $this->assertSame($prima + 1, (int) $this->evento->refresh()->revisione);
        $this->assertStringContainsString("\r\nGEO:45.464200;-9.190000\r\n", app(IcsService::class)->evento($this->evento));
        $this->evento->refresh()->update(['latitudine' => '45.4642', 'longitudine' => '-9.190']);
        $this->assertSame($prima + 1, (int) $this->evento->refresh()->revisione);
    }

    public function test_nelle_serie_valgono_per_tutte_le_date(): void
    {
        $date = app(SerieEventiService::class)->creaSerie(['associazione_id' => $this->associazione->id, 'titolo' => 'Giro', 'data_evento' => now()->addDay()->toDateTimeString(), 'latitudine' => 45, 'longitudine' => 7], SerieEventiService::FREQUENZA_SETTIMANALE, now()->addDays(10));
        $this->assertCount(2, $date);
        $this->assertSame(['45.000000, 7.000000'], collect($date)->map(fn (Evento $e) => $e->refresh()->coordinate())->unique()->all());

        $this->put(route('eventi.serie.update', $date[0]), ['titolo' => 'Giro', 'luogo' => 'Altro bivio', 'latitudine' => '46,5', 'longitudine' => '8', 'stato_pubblicazione' => 'bozza', 'prezzo' => 0, 'iscrizioni_aperte' => 1, 'richiede_approvazione' => 0, 'solo_soci' => 0])->assertSessionHasNoErrors();
        $this->assertSame(['46.500000, 8.000000'], collect($date)->map(fn (Evento $e) => $e->refresh()->coordinate())->unique()->all());
        $this->get(route('eventi.serie.show', $date[0]))->assertOk()->assertSee('46.500000');
    }

    /** @return array<string, string> scheda come arriva dal modulo, con tutte le caselle */
    private function scheda(string ...$voci): array
    {
        return $voci + array_fill_keys(array_keys(Evento::SCHEDA_USCITA), '');
    }

    public function test_scheda_dell_uscita_vuota_non_cambia_niente(): void
    {
        $url = route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $this->evento->id]);
        $this->put(route('eventi.update', $this->evento), $this->modulo(['scheda_uscita' => $this->scheda(difficolta: '   ')]))->assertSessionHasNoErrors();
        $this->assertNull($this->evento->refresh()->scheda_uscita);
        $this->assertNull($this->evento->schedaUscita());
        $this->assertSame([], $this->evento->vociSchedaUscita());
        $this->get($url)->assertOk()->assertDontSee('schedaUscita');

        // Nel modulo il riquadro è chiuso; con qualcosa scritto è aperto
        $riquadro = fn (): string => Str::betweenFirst((string) $this->get(route('eventi.index', ['edit' => $this->evento->id]))->assertOk()->getContent(), '<details class="border rounded p-3 mb-3"', '>');
        $this->assertStringNotContainsString('open', $riquadro());
        $this->evento->update(['scheda_uscita' => ['equipaggiamento' => 'Guanti']]);
        $this->assertStringContainsString('open', $riquadro());
    }

    public function test_scheda_dell_uscita_si_salva_e_si_legge(): void
    {
        $url = route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $this->evento->id]);
        $this->put(route('eventi.update', $this->evento), $this->modulo(['scheda_uscita' => $this->scheda(difficolta: 'E - Escursionistico', distanza_km: '8,5', dislivello_m: '0', durata_ore: '4', equipaggiamento: 'Scarponcini <b>alti</b>') + ['altro' => 'x']]))->assertSessionHasNoErrors();
        // Solo le voci scritte (lo zero è un dato), i numeri come numeri, niente voci inventate
        $this->assertSame(['difficolta' => 'E - Escursionistico', 'distanza_km' => 8.5, 'dislivello_m' => 0, 'durata_ore' => 4.0, 'equipaggiamento' => 'Scarponcini <b>alti</b>'], $this->evento->refresh()->schedaUscita());
        $this->assertArrayNotHasKey('altro', $this->evento->scheda_uscita);
        $this->get($url)->assertOk()
            ->assertSee('<section class="mt-4" aria-labelledby="schedaUscita">', false)
            ->assertSeeInOrder(['<dt class="col-sm-4">Difficoltà</dt>', 'E - Escursionistico', 'Distanza', '8,5 km', 'Salita', '0 m', 'Durata', '4 ore', 'Equipaggiamento', 'Scarponcini &lt;b&gt;alti&lt;/b&gt;'], false)
            ->assertDontSee('Accessibilità motoria');
        $this->get(route('eventi.index', ['edit' => $this->evento->id]))->assertSee('value="8,5"', false);

        // Chi non manda la scheda non la tocca; vuota si toglie
        $this->put(route('eventi.update', $this->evento), $this->modulo([]))->assertSessionHasNoErrors();
        $this->assertNotNull($this->evento->refresh()->schedaUscita());
        $this->put(route('eventi.update', $this->evento), $this->modulo(['scheda_uscita' => $this->scheda()]))->assertSessionHasNoErrors();
        $this->assertNull($this->evento->refresh()->scheda_uscita);
    }

    /** @return array<string, array{string, mixed}> */
    public static function schedeNo(): array
    {
        return [
            'difficoltà lunga' => ['difficolta', str_repeat('a', 61)],
            'distanza a parole' => ['distanza_km', 'dieci'],
            'distanza con due decimali' => ['distanza_km', '8,55'],
            'distanza troppa' => ['distanza_km', '1000'],
            'salita negativa' => ['dislivello_m', '-1'],
            'salita con la virgola' => ['dislivello_m', '10,5'],
            'durata troppa' => ['durata_ore', '999,1'],
            'equipaggiamento lungo' => ['equipaggiamento', str_repeat('a', 501)],
            'motoria lunga' => ['accessibilita_motoria', str_repeat('a', 501)],
            'sensoriale lunga' => ['accessibilita_sensoriale', str_repeat('a', 501)],
            'mezzi non testo' => ['trasporto_pubblico', ['bus']],
        ];
    }

    #[DataProvider('schedeNo')]
    public function test_scheda_dell_uscita_con_valori_sbagliati(string $campo, mixed $valore): void
    {
        $this->put(route('eventi.update', $this->evento), $this->modulo(['scheda_uscita' => [$campo => $valore]]))->assertSessionHasErrors('scheda_uscita.'.$campo);
        $this->assertNull($this->evento->refresh()->scheda_uscita);
    }

    public function test_scheda_dell_uscita_in_tutte_le_date_della_serie(): void
    {
        $this->post(route('eventi-ricorrenti.store'), $this->modulo(['titolo' => 'Giro', 'frequenza' => 'settimanale', 'fino_al' => OraItaliana::giorno()->addDays(15)->toDateString(), 'scheda_uscita' => $this->scheda(durata_ore: '2,5')]))->assertSessionHasNoErrors();
        $date = Evento::query()->where('titolo', 'Giro')->get();
        $this->assertCount(2, $date);
        $this->assertSame([['durata_ore' => 2.5]], $date->map->schedaUscita()->unique()->values()->all());

        $serie = ['titolo' => 'Giro', 'stato_pubblicazione' => 'bozza', 'prezzo' => 0, 'iscrizioni_aperte' => 1, 'richiede_approvazione' => 0, 'solo_soci' => 0];
        $this->put(route('eventi.serie.update', $date[0]), $serie + ['scheda_uscita' => $this->scheda(trasporto_pubblico: 'Bus 12')])->assertSessionHasNoErrors();
        $this->assertSame([['trasporto_pubblico' => 'Bus 12']], $date->map(fn (Evento $e) => $e->refresh()->schedaUscita())->unique()->values()->all());
        $this->put(route('eventi.serie.update', $date[0]), $serie + ['scheda_uscita' => $this->scheda(distanza_km: 'x')])->assertSessionHasErrors('scheda_uscita.distanza_km');
        $this->get(route('eventi.serie.show', $date[0]))->assertOk()->assertSee('Bus 12');
    }

    public function test_equipaggiamento_nel_promemoria_e_scheda_nell_area_riservata(): void
    {
        $prenotazione = $this->prenotazione();
        $testo = fn (): string => implode(' ', (new PromemoriaEventoNotification($prenotazione->fresh()))->toMail($prenotazione->account)->introLines);
        $this->assertStringNotContainsString('Equipaggiamento', $testo());
        $this->evento->update(['scheda_uscita' => ['equipaggiamento' => 'Guanti e acqua', 'accessibilita_motoria' => 'Due gradini']]);
        $this->assertStringContainsString('Equipaggiamento: Guanti e acqua', $testo());
        $this->assertStringNotContainsString('Due gradini', $testo());

        $this->actingAs($prenotazione->account, 'account')->get(route('pubblico.account.prenotazioni.show', ['associazione' => $this->associazione->slug, 'prenotazione' => $prenotazione->id]))
            ->assertOk()->assertSeeInOrder(['Equipaggiamento', 'Guanti e acqua', 'Accessibilità motoria', 'Due gradini']);
    }

    public function test_le_stesse_voci_in_un_altro_ordine_non_sono_una_modifica(): void
    {
        // Come le restituisce MySQL, che riordina le chiavi
        $this->evento->newQuery()->whereKey($this->evento->id)->toBase()->update(['scheda_uscita' => '{"durata_ore": "4", "distanza_km": "8.5"}']);
        $evento = $this->evento->fresh();
        $evento->update(['scheda_uscita' => ['distanza_km' => '8.5', 'durata_ore' => '4']]);
        $this->assertFalse($evento->wasChanged('scheda_uscita'));
        $evento->update(['scheda_uscita' => ['distanza_km' => '9', 'durata_ore' => '4']]);
        $this->assertTrue($evento->wasChanged('scheda_uscita'));
        $this->assertSame(9.0, $evento->fresh()->schedaUscita()['distanza_km']);
        $evento->update(['scheda_uscita' => null]);
        $this->assertNull($evento->fresh()->scheda_uscita);
    }

    public function test_scheda_dell_uscita_sul_foglio_nella_conferma_e_su_piu_righe_nell_email(): void
    {
        $prenotazione = $this->prenotazione();
        $this->evento->update(['scheda_uscita' => ['durata_ore' => '1', 'equipaggiamento' => "- scarponi\r\n\r\n- acqua"]]);
        $evento = $this->evento->fresh();
        $this->assertSame('1 ora', $evento->vociSchedaUscita()['Durata']);
        app()->setLocale('en');
        $this->assertContains('1 hour', $evento->vociSchedaUscita());
        app()->setLocale('it');

        $righe = (new PromemoriaEventoNotification($prenotazione->fresh()))->toMail($prenotazione->account)->introLines;
        $this->assertContains('Equipaggiamento: - scarponi', $righe);
        $this->assertContains('- acqua', $righe);
        $this->assertNotContains('', $righe);

        $foglio = view('eventi.pdf.foglio-accompagnatore', ['evento' => $evento, 'foglio' => app(FoglioAccompagnatore::class)->per($evento, true), 'conNascita' => false, 'conCf' => false, 'conEmergenza' => false])->render();
        $this->assertStringContainsString('Durata: 1 ora', $foglio);
        $this->assertStringContainsString('- acqua', $foglio);

        $this->actingAs($prenotazione->account, 'account')->get(route('pubblico.prenotazioni.esito', ['associazione' => $this->associazione->slug, 'prenotazione' => $prenotazione->id]))
            ->assertOk()->assertSeeInOrder(['Informazioni sull&#039;uscita', '1 ora', '- scarponi'], false);
    }

    public function test_scheda_dell_uscita_nell_api(): void
    {
        ApiKey::create(['nome' => 'Sito', 'api_key' => str_repeat('ab12', 16), 'associazione_id' => $this->associazione->id, 'permessi' => ['eventi:read'], 'attiva' => true]);
        $elenco = fn () => $this->getJson('/api/v1/eventi', ['Authorization' => 'Bearer '.str_repeat('ab12', 16)])->assertOk()->json('eventi.0');
        $this->assertArrayHasKey('scheda_uscita', $elenco());
        $this->assertNull($elenco()['scheda_uscita']);
        $this->evento->update(['scheda_uscita' => ['dislivello_m' => '450', 'distanza_km' => '8.5']]);
        $this->assertSame(['distanza_km' => 8.5, 'dislivello_m' => 450], $elenco()['scheda_uscita']);
        $this->getJson('/api/v1/eventi/'.$this->evento->id, ['Authorization' => 'Bearer '.str_repeat('ab12', 16)])->assertOk()->assertJsonPath('evento.scheda_uscita.dislivello_m', 450);
    }

    public function test_una_traccia_si_carica_e_si_scarica_soltanto(): void
    {
        $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => [$this->vero('Anello.gpx', self::GPX)]])->assertSessionHasNoErrors();
        $traccia = $this->evento->refresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->sole();
        $this->assertTrue(TracciaGpx::e($traccia));
        $this->assertStringEndsWith('.gpx', $traccia->file_name);
        $this->assertStringNotContainsString('Anello', $traccia->file_name);

        foreach ([route('eventi.documenti.apri', [$this->evento, $traccia->id]), route('pubblico.eventi.documenti.apri', ['associazione' => $this->associazione->slug, 'evento' => $this->evento->id, 'media' => $traccia->id])] as $url) {
            $risposta = $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringStartsWith('application/gpx+xml', (string) $risposta->headers->get('Content-Type'));
            $this->assertStringStartsWith('attachment', (string) $risposta->headers->get('Content-Disposition'));
            $this->assertStringContainsString('Anello.gpx', (string) $risposta->headers->get('Content-Disposition'));
            $this->assertSame("default-src 'none'; sandbox", $risposta->headers->get('Content-Security-Policy'));
            $this->assertSame(self::GPX, $risposta->streamedContent());
        }

        // Non è un documento di cui confermare la lettura, nemmeno con una richiesta scritta a mano
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertDontSee('Anello.gpx');
        $this->put(route('eventi.dati-partecipanti.update', $this->evento), ['presa_visione' => 'Letto', 'documento_id' => $traccia->id])->assertSessionHasErrors('documento_id');
    }

    /** @return array<string, array{string}> */
    public static function tracceNo(): array
    {
        return [
            'con un DOCTYPE' => [str_replace('<gpx', '<!DOCTYPE gpx [<!ENTITY a "b">]><gpx', self::GPX)],
            'altra radice' => ['<?xml version="1.0"?><kml xmlns="http://www.topografix.com/GPX/1/1"/>'],
            'altro namespace' => ['<?xml version="1.0"?><gpx xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></gpx>'],
            'senza namespace' => ['<?xml version="1.0"?><gpx version="1.1"/>'],
            'tronca' => [substr(self::GPX, 0, -20)],
            'non XML' => ['una lista della spesa'],
            'pagina HTML' => ['<html><script>alert(1)</script></html>'],
            'vuota' => [''],
        ];
    }

    #[DataProvider('tracceNo')]
    public function test_una_traccia_che_non_lo_e_non_entra(string $contenuto): void
    {
        $file = $this->vero('giro.gpx', $contenuto);
        $this->assertFalse(TracciaGpx::valida($file->getRealPath()));
        $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => [$file]])->assertSessionHasErrors();
        $this->assertCount(0, $this->evento->refresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));
    }

    public function test_versione_1_0_e_nomi_ingannevoli(): void
    {
        $this->assertTrue(TracciaGpx::valida($this->vero('a.gpx', str_replace('GPX/1/1', 'GPX/1/0', self::GPX))->getRealPath()));
        // Una traccia chiamata .pdf o .xml non passa per un documento
        foreach (['giro.pdf', 'giro.xml'] as $nome) {
            $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => [$this->vero($nome, self::GPX)]])->assertSessionHasErrors('documenti.0');
        }
    }

    public function test_il_foglio_ha_una_riga_per_persona(): void
    {
        $this->prenotazione(['posti' => 2, 'telefono' => '3339998887'], [['nome' => 'Zoe', 'cognome' => 'Bianchi', 'tariffa' => 'Ridotto', 'data_nascita' => '2010-05-01', 'codice_fiscale' => 'BNCZOE10E41H501A'], ['nome' => 'Anna', 'cognome' => 'Verdi']]);
        // Nominativi non chiesti: una riga per posto con chi ha prenotato
        $this->prenotazione(['posti' => 2]);
        $this->prenotazione(['stato' => Prenotazione::STATO_ACCONTO_PAGATO], [['nome' => 'Ugo', 'cognome' => 'Saldo']]);
        $this->prenotazione(['stato' => Prenotazione::STATO_IN_APPROVAZIONE, 'posti' => 3]);
        $this->prenotazione(['stato' => Prenotazione::STATO_LISTA_ATTESA]);
        $this->prenotazione(['stato' => Prenotazione::STATO_ANNULLATA], [['nome' => 'Mai', 'cognome' => 'Venuto']]);

        $foglio = app(FoglioAccompagnatore::class)->per($this->evento, true);
        $this->assertSame(['Bianchi Zoe', 'Prenota Carlo (posto 1 di 2)', 'Prenota Carlo (posto 2 di 2)', 'Verdi Anna'], array_column($foglio['confermati'], 'nome'));
        $this->assertSame(['nome' => 'Bianchi Zoe', 'tariffa' => 'Ridotto', 'telefono' => '3339998887', 'nascita' => '01/05/2010', 'cf' => 'BNCZOE10E41H501A', 'emergenza' => null, 'posizione' => 'Esterno'], $foglio['confermati'][0]);
        $this->assertSame('3330000001', $foglio['confermati'][1]['telefono']);
        $this->assertSame(['Saldo Ugo'], array_column($foglio['da_saldare'], 'nome'));
        $this->assertSame([3, 1], [$foglio['in_sospeso'], $foglio['lista_attesa']]);
    }

    public function test_un_socio_iscritto_e_prenotato_compare_una_volta_se_c_e_il_suo_nome(): void
    {
        $socio = fn (array $d): Socio => Socio::factory()->create($d + ['associazione_id' => $this->associazione->id, 'telefono' => '3201112223', 'codice_fiscale' => null, 'data_nascita' => null]);
        $iscrivi = fn (Socio $s, string $stato = EventoPartecipante::STATO_CONFERMATO) => EventoPartecipante::create(['associazione_id' => $this->associazione->id, 'evento_id' => $this->evento->id, 'socio_id' => $s->id, 'stato_partecipazione' => $stato]);
        $iscrivi($socio(['nome' => 'Niccolò', 'cognome' => "D'Amico"]));
        $iscrivi($socio(['nome' => 'Anna', 'cognome' => 'Verdi', 'data_nascita' => '1980-01-01']));
        $iscrivi($socio(['nome' => 'Forse', 'cognome' => 'Viene']), EventoPartecipante::STATO_FORSE);
        $chi = $socio(['nome' => 'Carlo', 'cognome' => 'Prenota']);
        $iscrivi($chi);
        // «niccolo damico» è lui; un'altra Anna Verdi, nata un altro giorno, no; Carlo ha prenotato per loro
        $p = $this->prenotazione(['posti' => 2], [['nome' => 'niccolo', 'cognome' => "d'amico"], ['nome' => 'Anna', 'cognome' => 'Verdi', 'data_nascita' => '1999-09-09']]);
        $p->account->update(['socio_id' => $chi->id]);

        $foglio = app(FoglioAccompagnatore::class)->per($this->evento, true);
        $this->assertSame(["d'amico niccolo", 'Prenota Carlo', 'Verdi Anna', 'Verdi Anna'], array_column($foglio['confermati'], 'nome'));
        // Senza il permesso sui soci i loro recapiti non ci sono
        $senza = app(FoglioAccompagnatore::class)->per($this->evento, false);
        $this->assertNull(collect($senza['confermati'])->firstWhere('nome', 'Prenota Carlo')['telefono']);
        $this->assertCount(4, $senza['confermati']);
    }

    public function test_il_pdf_mostra_il_codice_fiscale_solo_se_richiesto(): void
    {
        $this->evento->update(['latitudine' => 45, 'longitudine' => 7]);
        $this->prenotazione([], [['nome' => 'Zoe', 'cognome' => 'Bianchi', 'codice_fiscale' => 'BNCZOE10E41H501A']]);
        $vista = fn (bool $cf): string => view('eventi.pdf.foglio-accompagnatore', ['evento' => $this->evento->refresh(), 'foglio' => app(FoglioAccompagnatore::class)->per($this->evento, true), 'conCf' => $cf, 'conNascita' => false, 'conEmergenza' => false])->render();
        $this->assertStringNotContainsString('BNCZOE10E41H501A', $vista(false));
        $this->assertStringContainsString('BNCZOE10E41H501A', $vista(true));
        $this->assertStringContainsString('45.000000, 7.000000', $vista(false));

        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee(route('eventi.dati-partecipanti.foglio', $this->evento));
        foreach (['', '?con_cf=1'] as $query) {
            $pdf = $this->get(route('eventi.dati-partecipanti.foglio', $this->evento).$query)->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        }
        $this->assertSame(2, Activity::query()->where('event', 'esportato')->where('description', 'Foglio accompagnatore')->count());
    }

    public function test_il_contatto_di_emergenza_e_nel_foglio_solo_se_l_evento_lo_chiede(): void
    {
        $this->prenotazione(['posti' => 2], [['nome' => 'Zoe', 'cognome' => 'Bianchi', 'emergenza_nome' => 'Lucia, madre', 'emergenza_telefono' => '3335556667'], ['nome' => 'Anna', 'cognome' => 'Verdi']]);
        $vista = fn (bool $chiesto): string => view('eventi.pdf.foglio-accompagnatore', ['evento' => $this->evento->refresh(), 'foglio' => app(FoglioAccompagnatore::class)->per($this->evento, true), 'conCf' => false, 'conNascita' => false, 'conEmergenza' => $chiesto])->render();
        $this->assertStringNotContainsString('Lucia', $vista(false));
        $this->assertStringContainsString('<td>Lucia, madre: 3335556667</td>', $vista(true));
        $this->assertStringContainsString('<td>non indicato</td>', $vista(true));

        $this->evento->update(['dati_partecipanti' => ['raccogli' => true, 'contatto_emergenza' => true]]);
        $this->assertStringStartsWith('%PDF', (string) $this->get(route('eventi.dati-partecipanti.foglio', $this->evento))->assertOk()->getContent());
        $this->assertSame(['contatti di emergenza'], Activity::query()->where('description', 'Foglio accompagnatore')->sole()->properties['filtri']);
        $this->get(route('eventi.dati-partecipanti.show', $this->evento))->assertOk()->assertSee('In emergenza: Lucia, madre: 3335556667');
        // Il file che si scarica resta senza: una copia non si cancella da sola
        $this->assertStringNotContainsString('3335556667', $this->get(route('eventi.dati-partecipanti.export', $this->evento))->assertOk()->streamedContent());
    }

    public function test_il_foglio_vuole_il_permesso_di_modificare_l_evento(): void
    {
        $url = route('eventi.dati-partecipanti.foglio', $this->evento);
        $this->entra('consigliere');
        $this->get($url)->assertForbidden();
        $limitato = $this->entra('operatore');
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Mia']);
        $limitato->sedi()->sync([$sede->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $this->actingAs($limitato->fresh())->get($url)->assertForbidden();
        $altra = Evento::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->entra('admin_associazione');
        $this->get(route('eventi.dati-partecipanti.foglio', $altra))->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($url)->assertRedirect(route('login'));
    }
}
