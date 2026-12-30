<?php

namespace Tests\Feature\VolontariTurni;

use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\Evento;
use App\Models\Progetto;
use App\Models\Socio;
use App\Models\Spazio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Notifications\VolontariTurni\PromemoriaTurnoNotification;
use App\Services\VolontariTurni\RelazioneTurno;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Turni sul territorio: punto di ritrovo, voce del calendario e relazione a fine turno (#422). */
class RitrovoERelazioneTurnoTest extends TestCase
{
    use RefreshDatabase;

    private const GPX = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<gpx version="1.1" creator="prova" xmlns="http://www.topografix.com/GPX/1/1"><trk><trkseg><trkpt lat="45.1" lon="7.1"/></trkseg></trk></gpx>';

    private Associazione $associazione;

    private Utente $admin;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesSeeder::class);
        Storage::fake('media_private');
        $this->travelTo('2026-12-22 10:00:00');
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
        $this->socio = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Neri', 'stato' => Socio::STATO_ATTIVO]);
        $this->entra($this->admin);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function entra(Utente|Socio $chi): void
    {
        $this->app['auth']->forgetGuards();
        $chi instanceof Socio ? $this->actingAs($chi, 'socio') : $this->actingAs($chi, 'web')->withSession(['associazione_id' => $chi->associazione_id]);
    }

    /** @param  array<string, mixed>  $dati */
    private function turno(array $dati = []): Turno
    {
        return Turno::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Argine', 'data' => '2026-12-28']);
    }

    private function assegna(Turno $turno, string $stato = TurnoAssegnazione::STATO_CONFERMATO): TurnoAssegnazione
    {
        return TurnoAssegnazione::factory()->create(['associazione_id' => $this->associazione->id, 'turno_id' => $turno->id, 'socio_id' => $this->socio->id, 'stato' => $stato]);
    }

    /** Un file vero: quelli finti di Laravel dicono il tipo dal nome. */
    private function file(string $nome, string $contenuto): UploadedFile
    {
        $percorso = (string) tempnam(sys_get_temp_dir(), 'relazione');
        file_put_contents($percorso, $contenuto);

        return new UploadedFile($percorso, $nome, null, null, true);
    }

    /** Una foto con il luogo dello scatto nei metadati. */
    private function foto(string $nome = 'argine.jpg'): UploadedFile
    {
        $gd = imagecreatetruecolor(40, 30);
        ob_start();
        imagejpeg($gd);
        $jpeg = (string) ob_get_clean();
        $xmp = "http://ns.adobe.com/xap/1.0/\0".'<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"><rdf:Description xmlns:exif="http://ns.adobe.com/exif/1.0/" exif:GPSLatitude="45,26.0N"/></rdf:RDF></x:xmpmeta>';

        return $this->file($nome, substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($xmp) + 2).$xmp.substr($jpeg, 2));
    }

    public function test_luogo_e_coordinate_si_salvano_e_li_vedono_i_volontari(): void
    {
        $dati = ['titolo' => 'Argine', 'data' => '2026-12-28', 'ora_inizio' => '09:00', 'ora_fine' => '12:00', 'posti' => 3];
        $this->post(route('turni.store'), $dati + ['luogo' => 'Ponte <b>vecchio</b>', 'latitudine' => '45,4642, 9'])->assertSessionHasErrors('latitudine');
        $this->post(route('turni.store'), $dati + ['luogo' => str_repeat('a', 201)])->assertSessionHasErrors('luogo');
        $this->post(route('turni.store'), $dati + ['luogo' => 'Ponte <b>vecchio</b>', 'latitudine' => '45.4642, 9.19'])->assertSessionHasNoErrors();
        $turno = Turno::query()->sole();
        $mappa = 'https://www.openstreetmap.org/?mlat=45.464200&amp;mlon=9.190000#map=16/45.464200/9.190000';
        $this->get(route('turni.show', $turno))->assertOk()->assertSee('Ponte &lt;b&gt;vecchio&lt;/b&gt;', false)->assertSee($mappa, false);
        $this->get(route('turni.edit', $turno))->assertSee('value="45.464200"', false);

        // In area soci sia fra i turni aperti sia fra i miei
        $this->entra($this->socio);
        $this->get(route('area-soci.volontariato'))->assertOk()->assertSee($mappa, false);
        $this->assegna($turno);
        $this->get(route('area-soci.volontariato'))->assertOk()->assertSee('Ponte &lt;b&gt;vecchio', false)->assertSee($mappa, false);

        $email = implode(' ', (new PromemoriaTurnoNotification($turno))->toMail($this->socio)->introLines);
        $this->assertStringContainsString('Luogo: Ponte', $email);
        $this->assertStringContainsString('mlat=45.464200', $email);
    }

    public function test_luogo_e_punto_vengono_dalla_stessa_fonte(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'luogo' => 'Rifugio', 'latitudine' => 46, 'longitudine' => 11]);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Magazzino']);
        $this->assertNull($this->turno()->ritrovo());
        $this->assertSame(['Rifugio', '46.000000, 11.000000'], array_values(array_slice($this->turno(['evento_id' => $evento->id])->ritrovo() ?? [], 0, 2)));
        $this->assertSame(['Magazzino', null], array_values(array_slice($this->turno(['evento_id' => $evento->id, 'spazio_id' => $spazio->id])->ritrovo() ?? [], 0, 2)));
        // Il luogo scritto nel turno non si prende il punto dell'evento, che è un altro
        $this->assertSame(['luogo' => 'Bivio', 'coordinate' => null, 'mappa' => null], $this->turno(['evento_id' => $evento->id, 'luogo' => 'Bivio'])->ritrovo());
    }

    public function test_nel_calendario_del_volontario_c_e_il_ritrovo_e_si_aggiorna(): void
    {
        $turno = $this->turno(['luogo' => 'Ponte vecchio', 'latitudine' => 45.4642, 'longitudine' => 9.19]);
        $this->assegna($turno);
        $token = CalendarioFeedToken::genera($this->socio, $this->associazione->id);
        $feed = function () use ($token): string {
            app()->forgetInstance('tenant.pubblico');

            return str_replace("\r\n ", '', (string) $this->get('/calendario/'.$token.'.ics')->assertOk()->getContent());
        };
        $ics = $feed();
        $this->assertStringContainsString("\r\nLOCATION:Ponte vecchio\r\n", $ics);
        $this->assertStringContainsString("\r\nGEO:45.464200;9.190000\r\n", $ics);
        $this->assertStringContainsString("\r\nSEQUENCE:0\r\n", $ics);

        $turno->update(['luogo' => 'Diga']);
        $this->assertStringContainsString("\r\nSEQUENCE:1\r\n", $feed());
        // Le note non si vedono nel calendario: non cambia niente
        $turno->update(['note' => 'Portare i guanti']);
        $this->assertSame(1, $turno->fresh()->revisione);
    }

    public function test_l_organizzazione_scrive_la_relazione_con_i_file(): void
    {
        $turno = $this->turno();
        $invia = fn (array $dati): TestResponse => $this->put(route('turni.relazione', $turno), $dati);
        $invia(['nota' => 'Raccolti 40 kg.', 'file' => [$this->foto(), $this->file('giro.gpx', self::GPX)]])->assertSessionHasNoErrors()->assertRedirect(route('turni.show', $turno).'#relazione');
        $this->assertSame('Raccolti 40 kg.', $turno->fresh()->esito_sopralluogo);
        $file = $turno->fresh()->relazione();
        $this->assertSame(['jpg', 'gpx'], $file->map->extension->all());
        // Nella foto salvata non c'è più il luogo dello scatto
        $this->assertStringContainsString('GPSLatitude', (string) $this->foto()->getContent());
        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($file[0]->getPath()));

        $this->get(route('turni.show', $turno))->assertOk()->assertSee('argine.jpg')->assertSee('giro.gpx')->assertSee('Ancora un file');
        $this->get(route('turni.relazione.scarica', [$turno, $file[1]->id]))->assertOk()->assertHeader('Content-Type', 'application/gpx+xml');
        $this->get(route('turni.relazione.scarica', [$turno, $file[0]->id]))->assertOk()->assertDownload('argine.jpg');

        // Tre in tutto
        $invia(['nota' => 'x', 'file' => [$this->foto('a.jpg'), $this->foto('b.jpg')]])->assertSessionHasErrors('file');
        $this->assertSame(['Raccolti 40 kg.', 2], [$turno->fresh()->esito_sopralluogo, $turno->fresh()->relazione()->count()]);
        $this->delete(route('turni.relazione.elimina', [$turno, $file[0]->id]))->assertSessionHasNoErrors();
        $invia(['nota' => '', 'file' => [$this->foto('a.jpg'), $this->file('nota.pdf', "%PDF-1.4\n%%EOF")]])->assertSessionHasNoErrors();
        $this->assertSame([null, 3], [$turno->fresh()->esito_sopralluogo, $turno->fresh()->relazione()->count()]);
        // Il file di un altro turno non si raggiunge da qui
        $this->get(route('turni.relazione.scarica', [$this->turno(), $file[1]->id]))->assertNotFound();
    }

    public function test_file_che_non_vanno(): void
    {
        $turno = $this->turno();
        foreach ([$this->file('x.gpx', '<html></html>'), $this->file('x.html', '<html><script>alert(1)</script></html>'), $this->file('foto.jpg', 'testo qualunque')] as $file) {
            $this->put(route('turni.relazione', $turno), ['nota' => 'prova', 'file' => [$file]])->assertSessionHasErrors('file.0');
        }
        $this->put(route('turni.relazione', $turno), ['nota' => str_repeat('a', 5001)])->assertSessionHasErrors('nota');
        $this->assertSame([null, 0], [$turno->fresh()->esito_sopralluogo, $turno->fresh()->relazione()->count()]);
    }

    public function test_chi_c_era_aggiunge_la_sua_parte_entro_una_settimana(): void
    {
        $turno = $this->turno(['esito_sopralluogo' => 'Pulito il primo tratto.']);
        $assegnazione = $this->assegna($turno);
        $this->entra($this->socio);
        $invia = fn (array $dati): TestResponse => $this->post(route('area-soci.volontariato.relazione', $assegnazione), $dati);

        // Il giorno prima è presto
        $this->travelTo('2026-12-27 12:00:00');
        $this->get(route('area-soci.volontariato'))->assertDontSee('Racconta com');
        $invia(['nota' => 'Presto'])->assertSessionHas('error');

        $this->travelTo('2026-12-28 12:00:00');
        $this->get(route('area-soci.volontariato'))->assertOk()->assertSee('entro il 04/01/2027')->assertSee('Pulito il primo tratto.');
        $invia([])->assertSessionHas('error', 'Scrivi qualcosa o scegli almeno un file.');
        $invia(['nota' => 'Visti due scarichi.', 'file' => [$this->foto()]])->assertSessionHasNoErrors()->assertSessionHas('success');
        // Si aggiunge a quello che c'era, con il nome di chi scrive
        $this->assertSame("Pulito il primo tratto.\n\nAda Neri: Visti due scarichi.", $turno->fresh()->esito_sopralluogo);
        $this->assertCount(1, $turno->fresh()->relazione());

        $this->travelTo('2027-01-04 22:30:00');
        $invia(['nota' => 'Ultimo giorno.'])->assertSessionHas('success');
        // In Italia è già il 5 gennaio
        $this->travelTo('2027-01-04 23:30:00');
        $invia(['nota' => 'Tardi'])->assertSessionHas('error');
        $this->assertStringNotContainsString('Tardi', (string) $turno->fresh()->esito_sopralluogo);
    }

    public function test_chi_non_c_era_non_aggiunge_niente(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        $proposta = $this->assegna($this->turno(), TurnoAssegnazione::STATO_PROPOSTO);
        $this->entra($this->socio);
        $this->post(route('area-soci.volontariato.relazione', $proposta), ['nota' => 'x'])->assertSessionHas('error');

        $altro = Socio::factory()->conAccessoAreaSoci()->create(['associazione_id' => $this->associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $sua = $this->assegna($this->turno());
        $this->entra($altro);
        $this->post(route('area-soci.volontariato.relazione', $sua), ['nota' => 'x'])->assertForbidden();
        $this->assertSame(0, Turno::query()->withoutGlobalScopes()->whereNotNull('esito_sopralluogo')->count());
    }

    public function test_il_testo_di_tutti_insieme_ha_un_limite(): void
    {
        $turno = $this->turno(['esito_sopralluogo' => str_repeat('a', 4990)]);
        $this->expectException(ValidationException::class);
        app(RelazioneTurno::class)->aggiungi($turno, $this->socio, 'Una frase che non ci sta', []);
    }

    public function test_chi_vede_soltanto_legge_ma_non_scrive_e_dal_progetto_si_arriva_alla_relazione(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $turno = $this->turno(['progetto_id' => $progetto->id]);
        $this->get(route('progetti.show', $progetto))->assertOk()->assertSee(route('turni.show', $turno))->assertDontSee('#relazione');
        $turno->update(['esito_sopralluogo' => 'Tutto a posto.']);
        $this->get(route('progetti.show', $progetto))->assertSee(route('turni.show', $turno).'#relazione');

        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $senza->syncRoles(['tesoriere']);
        $this->entra($senza);
        $this->put(route('turni.relazione', $turno), ['nota' => 'x'])->assertForbidden();
        $this->assertSame('Tutto a posto.', $turno->fresh()->esito_sopralluogo);
    }
}
