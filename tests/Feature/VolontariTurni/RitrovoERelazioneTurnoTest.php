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
use App\Models\TurnoContributo;
use App\Models\Utente;
use App\Notifications\VolontariTurni\PromemoriaTurnoNotification;
use App\Services\AnagraficaPro\UnioneVitaAssociativa;
use App\Services\Privacy\AnonimizzaSocio;
use App\Services\Privacy\DatiPersonali;
use App\Services\VolontariTurni\RelazioneTurno;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'luogo' => 'Rifugio', 'latitudine' => 46, 'longitudine' => 11]);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Magazzino']);
        $this->assertNull($this->turno()->ritrovo());
        $this->assertSame(['Rifugio', '46.000000, 11.000000'], array_values(array_slice($this->turno(['evento_id' => $evento->id])->ritrovo() ?? [], 0, 2)));
        $this->assertSame(['Magazzino', null], array_values(array_slice($this->turno(['evento_id' => $evento->id, 'spazio_id' => $spazio->id])->ritrovo() ?? [], 0, 2)));
        // In bozza o nel cestino il luogo dell'evento non si dice
        $turno = $this->turno(['evento_id' => $evento->id]);
        $evento->update(['stato_pubblicazione' => Evento::STATO_BOZZA]);
        $this->assertNull($turno->fresh()->ritrovo());
        $evento->update(['stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
        $this->assertNotNull($turno->fresh()->ritrovo());
        $evento->delete();
        $this->assertNull($turno->fresh()->setRelation('evento', Evento::withTrashed()->find($evento->id))->ritrovo());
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

    public function test_se_cambia_il_luogo_dell_evento_o_dello_spazio_la_voce_si_aggiorna(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'luogo' => 'Rifugio']);
        $spazio = Spazio::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Magazzino']);
        $conEvento = $this->turno(['evento_id' => $evento->id]);
        $conSpazio = $this->turno(['spazio_id' => $spazio->id]);
        $altro = $this->turno();
        $revisioni = fn (): array => [(int) $conEvento->fresh()->revisione, (int) $conSpazio->fresh()->revisione, (int) $altro->fresh()->revisione];
        $evento->update(['luogo' => 'Diga']);
        $this->assertSame([1, 0, 0], $revisioni());
        $evento->update(['descrizione' => 'Portare acqua']);
        $spazio->update(['nome' => 'Magazzino nuovo']);
        $this->assertSame([1, 1, 0], $revisioni());
        // Anche passando a un luogo suo il numero cresce sempre
        $conEvento->fresh()->update(['luogo' => 'Bivio']);
        $this->assertSame([2, 1, 0], $revisioni());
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
        $this->get(route('area-soci.volontariato'))->assertOk()->assertSee('entro il 04/01/2027')->assertDontSee('Pulito il primo tratto.');
        $invia([])->assertSessionHas('error', 'Scrivi qualcosa o scegli almeno un file.');
        $invia(['nota' => 'Visti due scarichi.', 'file' => [$this->foto()]])->assertSessionHasNoErrors()->assertSessionHas('success');
        // Una riga sua, con chi l'ha scritta: quella dell'organizzazione non cambia
        $this->assertSame('Pulito il primo tratto.', $turno->fresh()->esito_sopralluogo);
        $riga = TurnoContributo::query()->withoutGlobalScopes()->sole();
        $this->assertSame([$this->socio->id, 'Visti due scarichi.'], [$riga->socio_id, $riga->testo]);
        // Il nome del file può dire di chi è: se ne salva uno neutro
        $this->assertSame('file di un volontario.jpg', $turno->fresh()->relazione()->sole()->getCustomProperty('nome_originale'));
        $this->get(route('area-soci.volontariato'))->assertSee('Visti due scarichi.');

        $this->travelTo('2027-01-04 22:30:00');
        $invia(['nota' => 'Ultimo giorno.'])->assertSessionHas('success');
        // In Italia è già il 5 gennaio
        $this->travelTo('2027-01-04 23:30:00');
        $invia(['nota' => 'Tardi'])->assertSessionHas('error');
        $this->assertSame(['Visti due scarichi.', 'Ultimo giorno.'], $turno->contributi()->pluck('testo')->all());
    }

    public function test_nessuno_puo_scrivere_a_nome_di_un_altro_e_l_organizzazione_puo_togliere(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        $turno = $this->turno();
        $assegnazione = $this->assegna($turno);
        $this->entra($this->socio);
        $this->post(route('area-soci.volontariato.relazione', $assegnazione), ['nota' => "Tutto bene.\n\nBruno Verdi: colpa mia"])->assertSessionHas('success');
        $contributo = TurnoContributo::query()->withoutGlobalScopes()->sole();

        // Il testo resta tutto sotto il nome di chi l'ha scritto davvero
        $this->entra($this->admin);
        $this->get(route('turni.show', $turno))->assertOk()->assertSeeInOrder(['Ada Neri, 28/12/2026 13:00', 'Bruno Verdi: colpa mia']);
        $this->delete(route('turni.contributi.elimina', [$this->turno(), $contributo]))->assertNotFound();
        $this->delete(route('turni.contributi.elimina', [$turno, $contributo]))->assertSessionHasNoErrors();
        $this->assertSame(0, TurnoContributo::query()->count());
    }

    public function test_nei_dati_della_persona_e_senza_nome_quando_si_tolgono(): void
    {
        $turno = $this->turno();
        app(RelazioneTurno::class)->aggiungi($turno, $this->socio, 'Visti due scarichi.', []);
        $righe = app(DatiPersonali::class)->socio($this->socio)['racconti_dei_turni'];
        $this->assertSame(['Argine', 'Visti due scarichi.'], [$righe[0]['turno'], $righe[0]['testo']]);

        app(AnonimizzaSocio::class)->riduci($this->socio);
        $contributo = TurnoContributo::query()->sole();
        $this->assertSame([null, 'Visti due scarichi.'], [$contributo->socio_id, $contributo->testo]);
        $this->get(route('turni.show', $turno))->assertOk()->assertSee('Un volontario, ');
    }

    public function test_i_file_di_un_volontario_seguono_la_persona(): void
    {
        $turno = $this->turno();
        app(RelazioneTurno::class)->scrivi($turno, 'Fatto', [$this->foto()]);
        app(RelazioneTurno::class)->aggiungi($turno, $this->socio, '', [$this->file('ada neri.gpx', self::GPX)]);
        // Solo il suo, senza il suo nome
        $righe = app(DatiPersonali::class)->socio($this->socio)['file_dei_turni'];
        $this->assertCount(1, $righe);
        $this->assertSame('Argine', $righe[0]['turno']);
        $this->assertStringEndsWith('.gpx', $righe[0]['file_nell_archivio']);
        $this->assertStringNotContainsStringIgnoringCase('neri', $righe[0]['file_nell_archivio']);

        // Unite due schede passa a quella che resta
        $altra = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        app(UnioneVitaAssociativa::class)->sposta($altra, $this->socio);
        $this->assertCount(0, RelazioneTurno::fileDi($this->socio));
        $this->assertCount(1, RelazioneTurno::fileDi($altra));

        // Tolti i dati della persona il file resta al turno, senza dire di chi è
        app(AnonimizzaSocio::class)->riduci($altra);
        $this->assertCount(0, RelazioneTurno::fileDi($altra));
        $this->assertCount(2, $turno->fresh()->relazione());
    }

    public function test_un_file_rifiutato_non_fa_perdere_il_testo(): void
    {
        $this->travelTo('2026-12-28 12:00:00');
        $assegnazione = $this->assegna($this->turno());
        $altra = $this->assegna($this->turno(['ora_inizio' => '15:00', 'ora_fine' => '16:00']));
        $this->entra($this->socio);
        $pagina = $this->from(route('area-soci.volontariato'))->followingRedirects()
            ->post(route('area-soci.volontariato.relazione', $assegnazione), ['assegnazione' => $assegnazione->id, 'nota' => 'Visti due scarichi.', 'file' => [$this->file('x.gpx', '<html></html>')]])
            ->assertOk()->assertSee('La traccia non è un file GPX valido.');
        $testo = fn (TurnoAssegnazione $a): string => Str::betweenFirst(Str::after((string) $pagina->getContent(), 'id="nota_'.$a->id.'"'), '>', '</textarea>');
        $this->assertSame(['Visti due scarichi.', ''], [$testo($assegnazione), $testo($altra)]);
    }

    public function test_il_testo_non_finisce_nel_registro_attivita(): void
    {
        $turno = $this->turno();
        $this->put(route('turni.relazione', $turno), ['nota' => 'Incontrato il signor Rossi.'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('signor Rossi', (string) json_encode(DB::table('activity_log')->get()));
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
        $this->assertSame(0, Turno::query()->withoutGlobalScopes()->whereNotNull('esito_sopralluogo')->count() + TurnoContributo::query()->withoutGlobalScopes()->count());
    }

    public function test_ognuno_scrive_al_massimo_cinque_volte(): void
    {
        $turno = $this->turno();
        foreach (range(1, 5) as $n) {
            app(RelazioneTurno::class)->aggiungi($turno, $this->socio, 'Nota '.$n, []);
        }
        $altro = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        app(RelazioneTurno::class)->aggiungi($turno, $altro, 'La mia', []);
        $this->assertSame(6, $turno->contributi()->count());
        $this->expectException(ValidationException::class);
        app(RelazioneTurno::class)->aggiungi($turno, $this->socio, 'Nota 6', []);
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
