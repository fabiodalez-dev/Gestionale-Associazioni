<?php

namespace Tests\Feature\api_v1;

use App\Jobs\ConsegnaWebhook;
use App\Models\ApiKey;
use App\Models\Appuntamento;
use App\Models\Associazione;
use App\Models\FasciaAppuntamento;
use App\Models\MessaggioSegreteria;
use App\Models\RichiestaSegreteria;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Notifications\Segreteria\MessaggioSegreteriaNotification;
use App\Services\ApiV1\EsempiWebhook;
use App\Services\ApiV1\PermessiApi;
use App\Services\Segreteria\AppuntamentiSegreteria;
use App\Services\Segreteria\RichiesteSegreteria;
use App\Settings\AppuntamentiSettings;
use App\Support\SocioInPagina;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Richieste dei soci e appuntamenti con la segreteria: webhook e API (#373). */
class SegreteriaApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->seed(RolesSeeder::class);
        // Lunedì, le 10 in Italia
        $this->travelTo('2027-03-01 09:00:00');
        Storage::fake('media_private');
        Notification::fake();
        Queue::fake([ConsegnaWebhook::class]);
        $this->associazione = Associazione::factory()->create();
        $this->altra = Associazione::factory()->create();
        $this->socio = $this->socio($this->associazione);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'n8n', 'permessi' => ['segreteria:read', 'appuntamenti:read'], 'attiva' => true]);
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
    }

    private function socio(Associazione $associazione, ?Sede $sede = null): Socio
    {
        return Socio::factory()->create(['associazione_id' => $associazione->id, 'sede_id' => $sede?->id, 'stato' => Socio::STATO_ATTIVO, 'email' => fake()->unique()->safeEmail()]);
    }

    /** L'area soci aperta da questa persona. */
    private function pagina(Socio $socio): SocioInPagina
    {
        $richiesta = Request::create('/');
        $richiesta->setRouteResolver(fn () => (new Route('GET', '/', []))->name('area-soci.prova'));
        $richiesta->setUserResolver(fn () => $socio);

        return SocioInPagina::da($richiesta);
    }

    private function sede(string $nome): Sede
    {
        return Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $nome]);
    }

    /** @param  array<string, mixed>  $dati */
    private function apri(array $dati = [], ?UploadedFile $file = null, ?Socio $socio = null): RichiestaSegreteria
    {
        $richiesta = app(RichiesteSegreteria::class)->apri($this->pagina($socio ?? $this->socio), $dati + ['argomento' => 'tessera', 'oggetto' => 'Oggetto riservato', 'testo' => 'Testo riservato'], $file);
        $this->assertNotNull($richiesta);

        return $richiesta;
    }

    /** @param  array<string, mixed>  $dati */
    private function appuntamento(string $inizio, array $dati = [], ?Socio $socio = null): Appuntamento
    {
        return Appuntamento::create($dati + ['associazione_id' => $this->associazione->id, 'socio_id' => ($socio ?? $this->socio)->id, 'inizio' => $inizio, 'fine' => substr($inizio, 0, 14).'45:00', 'motivo' => 'Motivo riservato']);
    }

    private function leggi(string $percorso, string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    /**
     * @param  list<string>  $permessi
     * @return array<string, string>
     */
    private function token(Utente $utente, array $permessi): array
    {
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.$utente->createToken('Mio', $permessi)->plainTextToken];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> gli eventi usciti dall'ultima chiamata */
    private function usciti(): array
    {
        $consegne = WebhookConsegna::query()->get()->map(function (WebhookConsegna $c): array {
            $this->assertStringNotContainsString('riservato', $c->contenuto);

            return [$c->evento, json_decode($c->contenuto, true)['dati']];
        })->all();
        WebhookConsegna::query()->delete();

        return $consegne;
    }

    private function webhook(): void
    {
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://n8n.example.com/x', 'segreto' => 'segreto', 'eventi' => ['segreteria.richiesta_aperta', 'segreteria.messaggio_socio', 'appuntamento.prenotato', 'appuntamento.disdetto']]);
    }

    public function test_webhook_delle_richieste_una_volta_sola_e_senza_testi(): void
    {
        $this->webhook();
        $servizio = app(RichiesteSegreteria::class);
        $richiesta = $this->apri();
        $dati = ['socio_id' => $this->socio->id, 'argomento' => 'tessera', 'stato' => 'nuova', 'da_rispondere' => true];
        // Il primo messaggio nasce con la richiesta: un evento solo
        $this->assertSame([['segreteria.richiesta_aperta', ['id' => $richiesta->id] + $dati]], $this->usciti());

        // Due messaggi di fila: la richiesta aspettava già una risposta, ma il secondo si segnala
        $servizio->aggiungi($richiesta, 'Anna', 'Altro testo riservato', null);
        [$evento, $contenuto] = $this->usciti()[0];
        $this->assertSame('segreteria.messaggio_socio', $evento);
        $messaggio = MessaggioSegreteria::allTenants()->whereKey($contenuto['id'])->sole();
        $this->assertSame('Altro testo riservato', $messaggio->testo);
        $this->assertSame(['id' => $messaggio->id, 'richiesta_id' => $richiesta->id] + $dati, $contenuto);

        // La risposta della segreteria e la chiusura non sono messaggi del socio
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $servizio->rispondi($richiesta, $admin, 'Risposta', null, true);
        $this->assertSame([], $this->usciti());

        // Se il socio riscrive, la richiesta si riapre: lo stato è quello nuovo
        $servizio->aggiungi($richiesta->fresh(), 'Anna', 'Ancora', null);
        $this->assertSame([['segreteria.messaggio_socio', 'in_corso']], array_map(fn (array $e): array => [$e[0], $e[1]['stato']], $this->usciti()));

        // Un'altra associazione non manda niente qui
        $this->apri([], null, $this->socio($this->altra));
        $this->assertSame([], $this->usciti());
    }

    public function test_webhook_degli_appuntamenti_con_l_ora_giusta(): void
    {
        $this->webhook();
        $sede = $this->sede('Centro');
        $this->socio->update(['sede_id' => $sede->id]);
        $this->associazione->impostazioni(AppuntamentiSettings::class)->aggiorna(['attivi' => true, 'preavviso' => 0, 'avanti' => 40, 'massimo' => 2]);
        $fascia = FasciaAppuntamento::create(['associazione_id' => $this->associazione->id, 'sede_id' => $sede->id, 'giorno' => 2, 'dalle' => '09:00', 'alle' => '10:00', 'durata' => 30]);
        $servizio = app(AppuntamentiSegreteria::class);

        $preso = $servizio->prenota($this->pagina($this->socio->fresh()), $fascia->id, '2027-03-02 09:30', 'Motivo riservato');
        $dati = ['id' => $preso->id, 'socio_id' => $this->socio->id, 'sede_id' => $sede->id, 'inizio' => '2027-03-02T09:30:00+01:00', 'fine' => '2027-03-02T10:00:00+01:00'];
        $this->assertSame([['appuntamento.prenotato', $dati]], $this->usciti());

        // Il promemoria non è una novità; la disdetta sì, una volta sola
        $preso->update(['promemoria_il' => now()]);
        $this->assertSame([], $this->usciti());
        $servizio->disdici($preso->fresh());
        $this->assertSame([['appuntamento.disdetto', $dati]], $this->usciti());
        $preso->fresh()->update(['messaggio' => 'riservato']);
        $this->assertSame([], $this->usciti());

        // Con l'ora legale il fuso cambia
        $estivo = $this->appuntamento('2027-06-15 09:15:00');
        $this->assertSame('2027-06-15T09:15:00+02:00', $this->usciti()[0][1]['inizio']);
        app(AppuntamentiSegreteria::class)->annulla($estivo, 'Messaggio riservato');
        $this->assertSame('appuntamento.disdetto', $this->usciti()[0][0]);
    }

    public function test_primo_messaggio(): void
    {
        $richiesta = $this->apri();
        $primo = $richiesta->messaggi()->sole();
        $this->assertTrue($primo->primo());
        app(RichiesteSegreteria::class)->aggiungi($richiesta, 'Anna', 'Altro', null);
        $this->assertFalse(MessaggioSegreteria::allTenants()->where('testo', 'Altro')->sole()->primo());
        // Quelli delle altre richieste non contano
        $this->assertTrue($this->apri()->messaggi()->sole()->primo());
    }

    public function test_esempi_per_provare_i_webhook(): void
    {
        $this->assertSame('tessera', EsempiWebhook::modello('segreteria.richiesta_aperta')->getAttribute('argomento'));
        $this->assertSame('tessera', EsempiWebhook::modello('segreteria.messaggio_socio')->getRelation('richiesta')->argomento);
        $this->assertNull(EsempiWebhook::modello('appuntamento.prenotato')->getAttribute('disdetto_il'));
        $this->assertNotNull(EsempiWebhook::modello('appuntamento.disdetto')->getAttribute('disdetto_il'));
    }

    public function test_elenco_delle_richieste_con_i_filtri(): void
    {
        $prima = $this->apri();
        $this->travel(1)->minutes();
        $seconda = $this->apri(['argomento' => 'quota']);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        app(RichiesteSegreteria::class)->rispondi($seconda, $admin, 'Fatto', null, true);
        $prima->update(['assegnata_a' => $admin->id]);
        $this->apri([], null, $this->socio($this->altra));
        $trovate = fn (string $filtri, string $chiave = 'prova'): array => array_column($this->leggi('segreteria?'.$filtri, $chiave)->assertOk()->json('richieste'), 'id');

        $tutte = $this->leggi('segreteria')->assertOk()->assertJsonPath('total', 2)->json();
        $this->assertSame([$seconda->id, $prima->id], array_column($tutte['richieste'], 'id'));
        $this->assertArrayNotHasKey('messaggi', $tutte['richieste'][0]);
        $this->assertSame([$prima->id], $trovate('da_rispondere=1'));
        $this->assertSame([$seconda->id], $trovate('da_rispondere=0'));
        $this->assertSame([$seconda->id], $trovate('stato=chiusa'));
        $this->assertSame([$seconda->id], $trovate('argomento=quota'));
        $this->assertSame([$prima->id], $trovate('assegnata_a='.$admin->id));
        $this->assertCount(3, $trovate('', 'globale'));
        $this->assertCount(1, $trovate('associazione_id='.$this->altra->id, 'globale'));
        foreach (['stato=boh', 'argomento=boh', 'da_rispondere=forse', 'assegnata_a=io'] as $sbagliato) {
            $this->leggi('segreteria?'.$sbagliato)->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        }
        $this->assertDocumentata('/segreteria', 'richieste', $tutte, ['stato', 'da_rispondere', 'argomento', 'assegnata_a', 'associazione_id']);
    }

    public function test_dettaglio_con_messaggi_e_allegato(): void
    {
        $richiesta = $this->apri([], UploadedFile::fake()->createWithContent('modulo.pdf', '%PDF-1.4 prova'));
        $this->travel(1)->minutes();
        app(RichiesteSegreteria::class)->rispondi($richiesta, Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Ada', 'cognome' => 'Ferri']), 'Eccola', null, false);

        $dettaglio = $this->leggi('segreteria/'.$richiesta->id)->assertOk()
            ->assertJsonPath('richiesta.oggetto', 'Oggetto riservato')
            ->assertJsonPath('richiesta.messaggi.0.testo', 'Testo riservato')->assertJsonPath('richiesta.messaggi.0.dalla_segreteria', false)->assertJsonPath('richiesta.messaggi.0.allegato.nome', 'modulo.pdf')
            ->assertJsonPath('richiesta.messaggi.1.autore', 'Ada Ferri')->assertJsonPath('richiesta.messaggi.1.dalla_segreteria', true)->assertJsonPath('richiesta.messaggi.1.allegato', null)->json();
        $this->assertDocumentata('/segreteria/{id}', 'richiesta', $dettaglio);

        [$primo, $secondo] = array_column($dettaglio['richiesta']['messaggi'], 'id');
        $file = $this->leggi("segreteria/{$richiesta->id}/messaggi/{$primo}/allegato")->assertOk();
        $this->assertSame('%PDF-1.4 prova', $file->streamedContent());
        $this->assertStringContainsString('attachment', (string) $file->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'accessi', 'event' => 'scaricato', 'subject_id' => $richiesta->id]);
        $this->leggi("segreteria/{$richiesta->id}/messaggi/{$secondo}/allegato")->assertNotFound();

        // Il messaggio va chiesto dalla sua richiesta, e quelle altrui non esistono
        $this->leggi("segreteria/{$this->apri()->id}/messaggi/{$primo}/allegato")->assertNotFound();
        $altrui = $this->apri([], null, $this->socio($this->altra));
        $this->leggi('segreteria/'.$altrui->id)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->leggi('segreteria/'.$altrui->id, 'globale')->assertOk();
    }

    public function test_elenco_degli_appuntamenti(): void
    {
        $sede = $this->sede('Centro');
        $dopo = $this->appuntamento('2027-03-05 09:15:00', ['sede_id' => $sede->id]);
        $prima = $this->appuntamento('2027-03-02 18:15:00');
        $disdetto = $this->appuntamento('2027-03-03 09:15:00', ['disdetto_il' => now()]);
        $this->appuntamento('2027-03-02 09:15:00', ['associazione_id' => $this->altra->id], $this->socio($this->altra));
        $trovati = fn (string $filtri): array => array_column($this->leggi('appuntamenti?'.$filtri)->assertOk()->json('appuntamenti'), 'id');

        $tutti = $this->leggi('appuntamenti')->assertOk()->assertJsonPath('total', 2)
            ->assertJsonPath('appuntamenti.0.inizio', '2027-03-02T18:15:00+01:00')->assertJsonPath('appuntamenti.0.sede', null)
            ->assertJsonPath('appuntamenti.1.sede', 'Centro')->json();
        $this->assertSame([$prima->id, $dopo->id], array_column($tutti['appuntamenti'], 'id'));
        $this->assertSame([$prima->id, $disdetto->id, $dopo->id], $trovati('includi_disdetti=1'));
        // I giorni sono compresi, anche l'ultimo fino a sera
        $this->assertSame([$prima->id], $trovati('dal=2027-03-02&al=2027-03-02'));
        $this->assertSame([$dopo->id], $trovati('dal=2027-03-03'));
        $this->assertSame([$dopo->id], $trovati('sede_id='.$sede->id));
        foreach (['dal=domani', 'al=2027-02-30', 'sede_id=centro', 'includi_disdetti=forse'] as $sbagliato) {
            $this->leggi('appuntamenti?'.$sbagliato)->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        }
        $this->assertDocumentata('/appuntamenti', 'appuntamenti', $tutti, ['dal', 'al', 'sede_id', 'includi_disdetti', 'associazione_id']);
    }

    /**
     * @param  array<string, mixed>  $corpo
     * @param  array<string, string>  $intestazioni
     */
    private function scrivi(string $metodo, string $percorso, array $corpo, array $intestazioni = ['X-API-Key' => 'scrive']): TestResponse
    {
        ApiKey::query()->withoutGlobalScopes()->where('nome', 'Bot')->exists()
            || ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'scrive', 'nome' => 'Bot', 'permessi' => ['segreteria:write'], 'attiva' => true]);

        return $this->json($metodo, '/api/v1/segreteria/'.$percorso, $corpo, $intestazioni);
    }

    private function segretario(string $nome = 'Ada'): Utente
    {
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome, 'cognome' => 'Ferri']);
        $utente->syncRoles(['segretario']);

        return $utente;
    }

    public function test_risposta_una_volta_sola_anche_se_si_ritenta(): void
    {
        $this->webhook();
        $richiesta = $this->apri();
        $this->usciti();
        $email = fn (int $quante) => Notification::assertSentOnDemandTimes(MessaggioSegreteriaNotification::class, $quante);
        $email(0);

        $prima = $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => ' Passa in sede '])->assertCreated()
            ->assertJsonPath('avvisato', true)->assertJsonPath('messaggio.testo', 'Passa in sede')->assertJsonPath('messaggio.autore', 'Segreteria')->assertJsonPath('messaggio.dalla_segreteria', true)
            ->assertJsonPath('richiesta.stato', 'in_corso')->assertJsonPath('richiesta.da_rispondere', false)->json('messaggio.id');
        $email(1);
        // Un'automazione che risponde non deve ricevere il webhook della sua risposta
        $this->assertSame([], $this->usciti());
        $this->assertDatabaseHas('activity_log', ['event' => 'inviato', 'subject_id' => $richiesta->id, 'description' => 'Risposta a una richiesta alla segreteria inviata via API (chiave API «Bot»)']);

        $this->travel(5)->minutes();
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Passa in sede'])->assertOk()->assertJsonPath('messaggio.id', $prima)->assertJsonPath('avvisato', null);
        // Il nuovo tentativo può comunque chiuderla
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Passa in sede', 'chiudi' => true])->assertOk()->assertJsonPath('richiesta.stato', 'chiusa');
        $email(1);
        $this->assertSame(2, $richiesta->messaggi()->count());

        // Il socio ha riscritto: la stessa frase ora è una risposta nuova
        app(RichiesteSegreteria::class)->aggiungi($richiesta->fresh(), 'Anna', 'Quando?', null);
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Passa in sede', 'chiudi' => true])->assertCreated()->assertJsonPath('richiesta.stato', 'chiusa');
        $email(2);

        // Senza un indirizzo si salva e si dice
        $this->socio->forceFill(['email' => null])->saveQuietly();
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Altro'])->assertCreated()->assertJsonPath('avvisato', false);
        $email(2);
    }

    public function test_risposta_con_token_e_casi_rifiutati(): void
    {
        $richiesta = $this->apri();
        $ada = $this->segretario();
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Ciao'], $this->token($ada, ['segreteria:write']))->assertCreated()->assertJsonPath('messaggio.autore', 'Ada Ferri');
        $this->assertSame($ada->id, MessaggioSegreteria::allTenants()->where('testo', 'Ciao')->sole()->utente_id);

        // Nella pagina si capisce chi ha risposto, anche quando quella persona non c'è più; la chiave API è già «Segreteria»
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'Dalla chiave'])->assertCreated();
        $capo = $this->segretario('Lia');
        MessaggioSegreteria::allTenants()->where('testo', 'Ciao')->update(['utente_id' => null]);
        $this->actingAs($capo)->get(route('segreteria.show', $richiesta))->assertOk()->assertSee('Ada Ferri (segreteria)')->assertDontSee('Segreteria (segreteria)');

        // La pagina aperta qui sopra lascia l'associazione nella sessione: l'API non ne ha una
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        foreach ([[], ['testo' => ''], ['testo' => str_repeat('a', 5001)], ['testo' => 'x', 'chiudi' => 'forse']] as $corpo) {
            $this->scrivi('POST', $richiesta->id.'/risposte', $corpo)->assertStatus(400);
        }
        $this->scrivi('POST', $this->apri([], null, $this->socio($this->altra))->id.'/risposte', ['testo' => 'x'])->assertNotFound();
        // La sola lettura non basta
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'x'], ['X-API-Key' => 'prova'])->assertForbidden();
        $this->scrivi('PUT', $richiesta->id, ['stato' => 'chiusa'], ['X-API-Key' => 'prova'])->assertForbidden();
        $soloVista = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $soloVista->syncRoles([]);
        $soloVista->givePermissionTo('segreteria.view');
        $this->scrivi('POST', $richiesta->id.'/risposte', ['testo' => 'x'], $this->token($soloVista, ['segreteria:write']))->assertForbidden();
        $this->assertSame(3, $richiesta->messaggi()->count());
    }

    public function test_incaricato_e_chiusura(): void
    {
        $richiesta = $this->apri();
        [$ada, $ivo] = [$this->segretario(), $this->segretario('Ivo')];
        Notification::fake();

        $this->scrivi('PUT', $richiesta->id, ['assegnata_a' => $ada->id])->assertOk()->assertJsonPath('richiesta.assegnata_a', $ada->id)->assertJsonPath('richiesta.stato', 'in_corso')
            // Scrivere non basta per leggere
            ->assertJsonMissingPath('richiesta.oggetto')->assertJsonMissingPath('richiesta.richiedente');
        $this->scrivi('PUT', $richiesta->id, ['assegnata_a' => $ada->id])->assertOk();
        Notification::assertSentToTimes($ada, MessaggioSegreteriaNotification::class, 1);
        // Chi la prende per sé con il proprio token non si avvisa da solo
        $this->scrivi('PUT', $richiesta->id, ['assegnata_a' => $ivo->id], $this->token($ivo, ['segreteria:write']))->assertOk();
        Notification::assertNotSentTo($ivo, MessaggioSegreteriaNotification::class);

        $this->app['auth']->forgetGuards();
        $chiusa = $this->scrivi('PUT', $richiesta->id, ['stato' => 'chiusa'])->assertOk()->assertJsonPath('richiesta.assegnata_a', $ivo->id)->assertJsonPath('richiesta.da_rispondere', false)->json('richiesta.chiusa_il');
        $this->assertNotNull($chiusa);
        $this->travel(1)->hours();
        $this->scrivi('PUT', $richiesta->id, ['stato' => 'chiusa'])->assertOk()->assertJsonPath('richiesta.chiusa_il', $chiusa);
        $this->scrivi('PUT', $richiesta->id, ['stato' => 'in_corso', 'assegnata_a' => null])->assertOk()->assertJsonPath('richiesta.chiusa_il', null)->assertJsonPath('richiesta.assegnata_a', null);

        $estranea = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->altra->id]);
        $this->scrivi('PUT', $richiesta->id, ['assegnata_a' => $estranea->id])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        $this->scrivi('PUT', $richiesta->id, ['stato' => 'nuova'])->assertStatus(400);
        $this->scrivi('PUT', $richiesta->id, ['oggetto' => 'Cambiato'])->assertStatus(400)->assertJsonPath('code', 'no_valid_fields');
        $this->scrivi('PUT', '00000000-0000-4000-8000-000000000000', ['stato' => 'chiusa'])->assertNotFound();
    }

    public function test_permessi_e_sedi_di_chi_possiede_il_token(): void
    {
        [$centro, $mare] = [$this->sede('Centro'), $this->sede('Mare')];
        [$vicino, $lontano] = [$this->socio($this->associazione, $centro), $this->socio($this->associazione, $mare)];
        $sua = $this->apri([], null, $vicino);
        $altrui = $this->apri([], null, $lontano);
        $suo = $this->appuntamento('2027-03-02 09:15:00', [], $vicino);
        $this->appuntamento('2027-03-02 10:15:00', [], $lontano);
        $segretario = function (): Utente {
            $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
            $utente->syncRoles(['segretario']);

            return $utente;
        };
        $permessi = ['segreteria:read', 'appuntamenti:read'];

        $limitato = $segretario();
        $limitato->assegnaSedi([$centro->id]);
        $token = $this->token($limitato, $permessi);
        $this->getJson('/api/v1/segreteria', $token)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('richieste.0.id', $sua->id);
        $this->getJson('/api/v1/segreteria/'.$altrui->id, $token)->assertNotFound();
        $this->getJson('/api/v1/appuntamenti', $token)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('appuntamenti.0.id', $suo->id);

        $senza = $segretario();
        $senza->syncRoles([]);
        $token = $this->token($senza, $permessi);
        $this->getJson('/api/v1/segreteria', $token)->assertForbidden();
        $this->getJson('/api/v1/appuntamenti', $token)->assertForbidden();

        // Ogni elenco vuole il suo permesso
        $this->app['auth']->forgetGuards();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'agenda', 'nome' => 'Agenda', 'permessi' => ['appuntamenti:read'], 'attiva' => true]);
        $this->leggi('segreteria', 'agenda')->assertForbidden();
        $this->leggi('appuntamenti', 'agenda')->assertOk();
        $this->assertSame('segreteria.view', PermessiApi::delProprietario('segreteria:read'));
        $this->postJson('/api/v1/appuntamenti', [], ['X-API-Key' => 'prova'])->assertStatus(405);
    }
}
