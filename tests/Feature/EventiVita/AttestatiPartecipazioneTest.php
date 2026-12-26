<?php

namespace Tests\Feature\EventiVita;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\AttestatoPartecipazione;
use App\Models\Corso;
use App\Models\DocumentoVerificabile;
use App\Models\EmailQueue;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Sede;
use App\Models\SmtpSetting;
use App\Models\Socio;
use App\Models\Tutela;
use App\Models\Utente;
use App\Services\AnagraficaPro\MergeSociService;
use App\Services\Attestati\AttestatiPartecipazione;
use App\Services\Pdf\PdfABlocchi;
use App\Services\Privacy\DatiPersonali;
use App\Settings\CorsiSettings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\quote_pagamenti\ConfiguraTenantQuote;
use Tests\TestCase;

/** Attestati di partecipazione: chi li riceve, verifica pubblica, scarico, email e dati personali. */
class AttestatiPartecipazioneTest extends TestCase
{
    use ConfiguraTenantQuote;
    use RefreshDatabase;

    private const MODELLO = ['titolo' => 'Laboratorio di ceramica', 'ore' => '4.5', 'testo' => 'Con <b>buon</b> profitto.', 'firmatario' => 'Ada Neri', 'ruolo' => 'La presidente'];

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-20 09:00:00');
        $this->configuraTenant();
        $this->associazione->update(['frontend_pubblico_attivo' => true]);
        $this->come($this->admin);
        $this->evento = $this->crea('2027-03-10 18:00:00', ['titolo' => 'Ceramica in piazza']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function come(Utente $utente): void
    {
        $this->app['auth']->forgetGuards();
        $this->actingAs($utente)->withSession(['associazione_id' => $utente->associazione_id]);
    }

    /** @param  array<string, mixed>  $altro */
    private function crea(string $quando, array $altro = []): Evento
    {
        return Evento::factory()->pubblicato()->create($altro + ['associazione_id' => $this->associazione->id, 'data_evento' => $quando]);
    }

    private function presente(Evento $evento, Socio $socio, string $stato = EventoPartecipante::STATO_CONFERMATO): void
    {
        EventoPartecipante::create(['associazione_id' => $evento->associazione_id, 'evento_id' => $evento->id, 'socio_id' => $socio->id, 'stato_partecipazione' => $stato]);
    }

    /** Il socio con un attestato valido dell'evento di prova. */
    private function conAttestato(array $dati = []): AttestatoPartecipazione
    {
        $socio = $this->creaSocio($dati);
        $this->presente($this->evento, $socio);
        $this->evento->update(['attestato' => self::MODELLO]);
        app(AttestatiPartecipazione::class)->rilascia($this->evento, $socio->id);

        return AttestatoPartecipazione::query()->withoutGlobalScopes()->where('socio_id', $socio->id)->sole();
    }

    public function test_solo_i_presenti_e_una_volta_sola(): void
    {
        $url = "/eventi/{$this->evento->id}/attestati";
        $anna = $this->creaSocio(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $bruno = $this->creaSocio(['nome' => 'Bruno', 'cognome' => 'Verdi']);
        $forse = $this->creaSocio(['nome' => 'Carla', 'cognome' => 'Forse']);
        $assente = $this->creaSocio(['nome' => 'Dario', 'cognome' => 'Assente']);
        $this->presente($this->evento, $anna);
        $this->presente($this->evento, $bruno);
        $this->presente($this->evento, $forse, EventoPartecipante::STATO_FORSE);

        // Senza modello non si rilascia
        $this->post($url)->assertSessionHasErrors('attestati');
        $this->put($url, ['titolo' => ''])->assertSessionHasErrors('titolo');
        $this->put($url, self::MODELLO)->assertSessionHasNoErrors()->assertRedirect($url);

        $this->get($url)->assertOk()->assertSee('Presenti senza attestato: 2')->assertSee('Rossi Anna')->assertDontSee('Forse Carla');
        $this->post($url, ['socio_id' => $assente->id])->assertSessionHasNoErrors();
        $this->post($url, ['socio_id' => $forse->id]);
        $this->assertSame(0, AttestatoPartecipazione::count());

        $this->post($url, ['socio_id' => $anna->id])->assertSessionHas('success', 'Attestato rilasciato.');
        $this->post($url)->assertSessionHas('success', 'Attestato rilasciato.');
        $this->post($url)->assertSessionHas('success', 'Nessun nuovo attestato da rilasciare.');
        $this->assertEqualsCanonicalizing([$anna->id, $bruno->id], AttestatoPartecipazione::pluck('socio_id')->all());
        $this->assertSame(2, DocumentoVerificabile::where('tipo', DocumentoVerificabile::TIPO_ATTESTATO_PARTECIPAZIONE)->count());

        // La copia resta quella del rilascio, anche se il modello cambia
        $this->put($url, ['titolo' => 'Altro titolo'] + self::MODELLO);
        $this->assertSame(['Laboratorio di ceramica'], AttestatoPartecipazione::distinct()->pluck('titolo')->all());

        // Chi viene tolto dai presenti si vede
        EventoPartecipante::where('socio_id', $anna->id)->delete();
        $this->get($url)->assertOk()->assertSee('Non risulta più presente');
    }

    public function test_il_database_rifiuta_un_secondo_attestato_valido(): void
    {
        $attestato = $this->conAttestato();
        $this->expectException(UniqueConstraintViolationException::class);
        AttestatoPartecipazione::create($attestato->only(['associazione_id', 'socio_id', 'evento_id', 'titolo', 'data_dal', 'data_al']));
    }

    public function test_un_evento_non_finito_non_da_attestati_e_conta_l_ora_italiana(): void
    {
        $domani = $this->crea('2027-03-21 18:00:00', ['attestato' => self::MODELLO]);
        $this->presente($domani, $this->creaSocio());
        $this->post("/eventi/{$domani->id}/attestati")->assertSessionHasErrors('attestati');

        // Sono le 10 in Italia (le 9 UTC): quello finito alle 9:30 è già finito
        $mattina = $this->crea('2027-03-20 08:00:00', ['data_fine' => '2027-03-20 09:30:00', 'attestato' => self::MODELLO]);
        $this->presente($mattina, $this->creaSocio());
        $this->post("/eventi/{$mattina->id}/attestati")->assertSessionHasNoErrors();
        $this->assertSame([$mattina->id], AttestatoPartecipazione::pluck('evento_id')->all());
    }

    public function test_un_evento_annullato_non_da_attestati(): void
    {
        $annullato = $this->crea('2027-03-10 18:00:00', ['attestato' => self::MODELLO, 'annullato_at' => '2027-03-09 10:00:00']);
        $this->presente($annullato, $this->creaSocio());
        $this->get("/eventi/{$annullato->id}/attestati")->assertOk()->assertSee('L\'evento è annullato')->assertDontSee('non è ancora finito');
        $this->post("/eventi/{$annullato->id}/attestati")->assertSessionHasErrors('attestati');
        $this->assertSame(0, AttestatoPartecipazione::count());
    }

    public function test_corso_con_il_minimo_di_lezioni(): void
    {
        $corso = Corso::create(['associazione_id' => $this->associazione->id, 'nome' => 'Inglese base', 'stato' => Corso::STATO_ATTIVO]);
        $url = "/corsi/{$corso->id}/attestati";
        $this->get($url)->assertNotFound();
        $this->associazione->fresh()->impostazioni(CorsiSettings::class)->aggiorna(['attivi' => true]);

        $lezioni = array_map(fn (string $giorno) => $this->crea($giorno, ['corso_id' => $corso->id]), ['2027-02-01 18:00:00', '2027-02-08 18:00:00', '2027-02-15 18:00:00', '2027-04-01 18:00:00']);
        $bozza = $this->crea('2027-02-16 18:00:00', ['corso_id' => $corso->id, 'stato_pubblicazione' => Evento::STATO_BOZZA]);
        [$assidua, $rara] = [$this->creaSocio(['cognome' => 'Assidua']), $this->creaSocio(['cognome' => 'Rara'])];
        $this->presente($lezioni[0], $assidua);
        $this->presente($lezioni[2], $assidua);
        // Annullata dopo l'ultima svolta: non conta e non allunga il periodo scritto sull'attestato
        $annullata = $this->crea('2027-02-22 18:00:00', ['corso_id' => $corso->id, 'annullato_at' => '2027-02-21 10:00:00']);
        // Una lezione svolta, una futura, una in bozza e una annullata: conta solo la prima
        foreach ([$lezioni[1], $lezioni[3], $bozza, $annullata] as $lezione) {
            $this->presente($lezione, $rara);
        }

        $this->put($url, self::MODELLO)->assertSessionHasErrors('minimo');
        $this->put($url, ['minimo' => 2] + self::MODELLO)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Lezioni svolte: 3')->assertSee('Assidua')->assertDontSee('Rara');
        $this->post($url)->assertSessionHasNoErrors();

        $attestato = AttestatoPartecipazione::sole();
        $this->assertSame([$assidua->id, $corso->id, null], [$attestato->socio_id, $attestato->corso_id, $attestato->evento_id]);
        $this->assertSame('dal 01/02/2027 al 15/02/2027', $attestato->periodo());
        $this->get("/corsi/{$corso->id}")->assertOk()->assertSee($url, false);
    }

    public function test_verifica_pubblica_valida_e_poi_annullata(): void
    {
        // Il nome casuale dell'associazione può contenere il cognome che cerchiamo
        $this->associazione->update(['nome' => 'Circolo di prova']);
        $attestato = $this->conAttestato(['nome' => 'Anna', 'cognome' => 'Rossi', 'codice_fiscale' => 'RSSNNA80A41H501X']);
        $codice = DocumentoVerificabile::where('origine_id', $attestato->id)->sole()->codice;

        $this->get("/verifica-documento/{$codice}")->assertOk()->assertSee('Documento valido')->assertSee('Laboratorio di ceramica')
            ->assertSee('4,5')->assertSee('10/03/2027')->assertSee('Anna R.')->assertDontSee('Rossi')->assertDontSee('RSSNNA80A41H501X')->assertDontSee('Ore di volontariato');
        $this->getJson("/api/verifica-documento/{$codice}")->assertJsonPath('stato', 'valido')->assertJsonPath('documento.tipo', 'attestato_partecipazione');

        $this->delete("/eventi/{$this->evento->id}/attestati/{$attestato->id}")->assertSessionHasNoErrors();
        $this->get("/verifica-documento/{$codice}")->assertOk()->assertSee('Documento annullato')->assertSee('Laboratorio di ceramica');
        $this->get("/eventi/{$this->evento->id}/attestati/{$attestato->id}/pdf")->assertNotFound();

        // Dopo l'annullo se ne può rilasciare un altro, con un codice nuovo
        $this->post("/eventi/{$this->evento->id}/attestati");
        $this->assertSame(2, AttestatoPartecipazione::where('socio_id', $attestato->socio_id)->count());
        $this->assertNotSame($codice, DocumentoVerificabile::whereNull('annullato_at')->sole()->codice);
    }

    public function test_eliminato_il_socio_il_codice_risulta_annullato(): void
    {
        $attestato = $this->conAttestato();
        $codice = DocumentoVerificabile::where('origine_id', $attestato->id)->sole()->codice;
        $attestato->socio->forceDelete();
        $this->getJson("/api/verifica-documento/{$codice}")->assertJsonPath('stato', 'annullato');
    }

    public function test_pdf_di_uno_e_di_tutti_a_blocchi(): void
    {
        $attestato = $this->conAttestato(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $this->get("/eventi/{$this->evento->id}/attestati/{$attestato->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        for ($i = 0; $i < 60; $i++) {
            $this->presente($this->evento, $this->creaSocio());
        }
        $this->post("/eventi/{$this->evento->id}/attestati")->assertSessionHas('success', 'Attestati rilasciati: 60.');

        // Il motore PDF si sostituisce: qui conta che i dati arrivino divisi, non il disegno
        $blocchi = [];
        $this->mock(PdfABlocchi::class)->shouldReceive('rispondi')->once()->andReturnUsing(function (iterable $dati, string $vista) use (&$blocchi): Response {
            foreach ($dati as $blocco) {
                $blocchi[] = count($blocco['pagine']);
                $html ??= view($vista, $blocco)->render();
            }
            $this->assertStringContainsString('Laboratorio di ceramica', $html);
            $this->assertStringContainsString('Con &lt;b&gt;buon&lt;/b&gt; profitto.', $html);

            return response('ok');
        });
        $this->get("/eventi/{$this->evento->id}/attestati/pdf")->assertOk();
        $this->assertSame([50, 11], $blocchi);
    }

    public function test_il_socio_scarica_solo_il_suo(): void
    {
        $mio = $this->conAttestato(['password_hash' => 'segreta-lunga']);
        $altrui = $this->conAttestato();
        $this->actingAs($mio->socio, 'socio');

        $this->get('/area-soci/attestati')->assertOk()->assertSee('Laboratorio di ceramica')->assertSee($mio->id)->assertDontSee($altrui->id);
        $this->get("/area-soci/attestati/{$mio->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/area-soci/attestati/{$altrui->id}/pdf")->assertNotFound();

        app(AttestatiPartecipazione::class)->annulla($mio);
        $this->get("/area-soci/attestati/{$mio->id}/pdf")->assertNotFound();
        $this->get('/area-soci/attestati')->assertDontSee($mio->id);
    }

    public function test_il_tutore_scarica_quello_del_minore_finche_dura_la_tutela(): void
    {
        $attestato = $this->conAttestato(['data_nascita' => '2015-01-01']);
        $altrui = $this->conAttestato();
        $tutore = Account::factory()->create(['associazione_id' => $this->associazione->id]);
        $tutela = Tutela::create(['associazione_id' => $this->associazione->id, 'account_id' => $tutore->id, 'socio_id' => $attestato->socio_id, 'valida_dal' => '2027-03-01', 'verificata_at' => now()]);
        $this->actingAs($tutore, 'account');
        $base = "/a/{$this->associazione->slug}/account";

        $this->get("{$base}/tutele/{$tutela->id}")->assertOk()->assertSee('Attestati di partecipazione')->assertSee($attestato->id);
        $this->get("{$base}/tutele/{$tutela->id}/attestati/{$attestato->id}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("{$base}/tutele/{$tutela->id}/attestati/{$altrui->id}/pdf")->assertNotFound();
        // Il tutore non è il socio: dalla sua area non esce niente
        $this->get("{$base}/attestati/{$attestato->id}/pdf")->assertNotFound();

        $tutela->update(['revocata_at' => now()]);
        $this->get("{$base}/tutele/{$tutela->id}/attestati/{$attestato->id}/pdf")->assertNotFound();
    }

    public function test_l_account_collegato_scarica_il_suo(): void
    {
        $attestato = $this->conAttestato();
        $account = Account::factory()->create(['associazione_id' => $this->associazione->id, 'socio_id' => $attestato->socio_id]);
        $this->actingAs($account, 'account');
        $this->get("/a/{$this->associazione->slug}/account/tessera")->assertOk()->assertSee('Laboratorio di ceramica');
        $this->get("/a/{$this->associazione->slug}/account/attestati/{$attestato->id}/pdf")->assertOk();
    }

    public function test_email_una_volta_sola_al_tutore_e_non_a_chi_l_ha_rifiutata(): void
    {
        $adulto = $this->conAttestato(['email' => 'anna@example.com']);
        $this->conAttestato(['email' => 'no@example.com', 'email_opt_out' => true]);
        $this->conAttestato(['email' => null, 'data_nascita' => '2015-01-01', 'tutore_nome' => 'Mara Bianchi', 'tutore_email' => 'mara@example.com']);
        $url = "/eventi/{$this->evento->id}/attestati/invia";

        $this->post($url)->assertSessionHasErrors('attestati');
        SmtpSetting::create(['associazione_id' => $this->associazione->id, 'smtp_host' => 'smtp.test', 'smtp_port' => 587, 'smtp_user' => 'prova', 'smtp_pass_encrypted' => 'segretissima', 'from_email' => 'info@example.com', 'from_name' => 'Prova']);
        $this->post($url)->assertSessionHas('success', 'Email in partenza: 2. Senza un indirizzo a cui scrivere: 1.');
        $this->post($url)->assertSessionHas('success', 'Email in partenza: 0. Senza un indirizzo a cui scrivere: 1.');
        $this->assertEqualsCanonicalizing(['anna@example.com', 'mara@example.com'], EmailQueue::pluck('to_email')->all());

        // Il link si apre senza accesso, solo con la firma e finché l'attestato vale
        preg_match('/href="([^"]+)"/', (string) EmailQueue::where('to_email', 'anna@example.com')->sole()->body_html, $trovato);
        $link = html_entity_decode($trovato[1]);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get("/attestati/{$adulto->id}/pdf")->assertForbidden();
        app(AttestatiPartecipazione::class)->annulla($adulto);
        $this->get($link)->assertNotFound();
    }

    #[DataProvider('esclusi')]
    public function test_chi_non_puo(string $chi): void
    {
        $attestato = $this->conAttestato();
        $url = "/eventi/{$this->evento->id}/attestati";
        if ($chi === 'volontario') {
            $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id]);
            $utente->syncRoles(['volontario']);
            $atteso = 403;
        } else {
            $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => Associazione::factory()->create()->id]);
            $utente->syncRoles(['admin_associazione']);
            $atteso = 404;
        }
        $this->come($utente);

        $this->get($url)->assertStatus($atteso);
        $this->put($url, self::MODELLO)->assertStatus($atteso);
        $this->post($url)->assertStatus($atteso);
        $this->post("{$url}/invia")->assertStatus($atteso);
        $this->get("{$url}/pdf")->assertStatus($atteso);
        $this->get("{$url}/{$attestato->id}/pdf")->assertStatus($atteso);
        $this->delete("{$url}/{$attestato->id}")->assertStatus($atteso);
        $this->assertTrue((bool) $attestato->fresh()->valido);
    }

    /** @return array<string, array{0: string}> */
    public static function esclusi(): array
    {
        return ['senza permesso' => ['volontario'], 'di un\'altra associazione' => ['altra']];
    }

    public function test_chi_e_limitato_a_una_sede_rilascia_solo_ai_suoi(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $altra = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $evento = $this->crea('2027-03-10 18:00:00', ['sede_id' => $sede->id, 'attestato' => self::MODELLO]);
        [$suo, $altrui] = [$this->creaSocio(['sede_id' => $sede->id]), $this->creaSocio(['sede_id' => $altra->id])];
        $this->presente($evento, $suo);
        $this->presente($evento, $altrui);
        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->syncRoles(['responsabile_sede']);
        $responsabile->assegnaSedi([$sede->id]);
        $this->come($responsabile);

        $this->post("/eventi/{$evento->id}/attestati")->assertSessionHasNoErrors();
        $this->assertSame([$suo->id], AttestatoPartecipazione::query()->withoutGlobalScopes()->pluck('socio_id')->all());
    }

    public function test_unione_di_schede_doppie_scheda_socio_ed_esportazione_dei_dati(): void
    {
        $principale = $this->conAttestato(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $doppio = $this->conAttestato(['nome' => 'Anna', 'cognome' => 'Rossi']);
        $solo = $this->crea('2027-01-10 18:00:00', ['attestato' => ['titolo' => 'Corso di teatro', 'ore' => '3'] + self::MODELLO]);
        $this->presente($solo, $doppio->socio);
        app(AttestatiPartecipazione::class)->rilascia($solo);

        app(MergeSociService::class)->merge($principale->socio, $doppio->socio, $this->admin);

        $suoi = AttestatoPartecipazione::where('socio_id', $principale->socio_id)->get();
        $this->assertCount(3, $suoi);
        $this->assertEqualsCanonicalizing(['Laboratorio di ceramica', 'Corso di teatro'], $suoi->where('valido', true)->pluck('titolo')->all());
        $this->assertNotNull(DocumentoVerificabile::where('origine_id', $doppio->id)->sole()->annullato_at);

        $this->get("/soci/{$principale->socio_id}?tab=vita-sociale")->assertOk()->assertSee('Corso di teatro')->assertSeeInOrder(['Ore dagli attestati nel 2027', '7,5']);
        $this->assertCount(3, app(DatiPersonali::class)->socio($principale->socio->fresh())['attestati_partecipazione']);
    }
}
