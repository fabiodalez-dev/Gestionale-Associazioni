<?php

namespace Tests\Feature\Servizi;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\ApiV1\AzioniEsterne;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class AzioniEsterneTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private const CHIAVE = 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $dati
     */
    private function azione(array $dati = []): AzioneEsterna
    {
        return AzioneEsterna::create($dati + [
            'associazione_id' => $this->associazione->id, 'nome' => 'Stampa buste', 'icona' => 'bi-printer',
            'posizioni' => ['menu', 'scheda', 'elenco'], 'url' => 'https://buste.example.com/avvia', 'segreto' => 'prova',
        ]);
    }

    private function utente(string $ruolo): Utente
    {
        $utente = $this->creaUtenteSenzaPermessi();
        $utente->assignRole($ruolo);

        return $utente;
    }

    private function chiave(string $associazioneId, string $chiave = self::CHIAVE): void
    {
        ApiKey::create(['associazione_id' => $associazioneId, 'api_key' => $chiave, 'nome' => 'Programma esterno', 'permessi' => ['soci:read', 'azioni-esterne:write'], 'attiva' => true]);
    }

    private function verifica(string $gettone, string $azioneId, string $chiave = self::CHIAVE): TestResponse
    {
        return $this->postJson('/api/v1/azioni-esterne/verifica', ['gettone' => $gettone, 'azione_id' => $azioneId], ['Authorization' => 'Bearer '.$chiave]);
    }

    /**
     * @return array<string, mixed>
     */
    private function corpoInviato(): array
    {
        return json_decode(Http::recorded()->last()[0]->body(), true);
    }

    public function test_percorso_completo_dalla_creazione_al_gettone(): void
    {
        $this->travelTo(now()->startOfSecond());
        Http::fake(['buste.example.com/*' => Http::response(['messaggio' => "Pronte <b>2</b> buste\nin coda", 'apri' => 'https://buste.example.com/lavori/7?x=1'])]);

        // Senza azioni non compare niente
        $operatore = $this->utente('operatore');
        $this->actingAs($operatore);
        $soci = collect([$this->creaSocio(), $this->creaSocio()]);
        $this->get(route('soci.index', ['tessera_stato' => 'all']))->assertOk()->assertDontSee('azioni-esterne');
        $this->get(route('soci.show', $soci[0]))->assertOk()->assertDontSee('azioni-esterne');

        $this->actingAs($this->admin);
        $this->post(route('azioni-esterne.store'), ['nome' => 'Stampa buste', 'icona' => 'bi-printer', 'posizioni' => ['menu', 'scheda', 'elenco'], 'url' => 'https://buste.example.com/avvia'])->assertSessionHasNoErrors();
        $azione = AzioneEsterna::query()->sole();
        // Il segreto si vede una volta sola ed è cifrato in tabella
        $segreto = $azione->segreto;
        $this->assertStringNotContainsString($segreto, (string) DB::table('azioni_esterne')->value('segreto'));
        $this->get(route('azioni-esterne.show', $azione))->assertOk()->assertSee($segreto);
        $this->get(route('azioni-esterne.show', $azione))->assertOk()->assertDontSee($segreto);

        // L'operatore trova i pulsanti nel menu, nell'elenco e nella scheda
        $this->actingAs($operatore);
        $avvia = route('azioni-esterne.avvia', $azione);
        $this->get(route('dashboard'))->assertOk()->assertSee('action="'.$avvia.'"', false);
        $this->get(route('soci.index', ['tessera_stato' => 'all']))->assertOk()->assertSee('formaction="'.$avvia.'?da=elenco"', false);
        $this->get(route('soci.show', $soci[0]))->assertOk()->assertSee('name="da" value="scheda"', false);

        $risposta = $this->post($avvia.'?da=elenco', ['soci_ids' => $soci->pluck('id')->all()]);
        $chiamata = AzioneEsternaChiamata::query()->sole();
        $risposta->assertRedirect(route('azioni-esterne.esito', $chiamata));
        $this->get(route('azioni-esterne.esito', $chiamata))->assertOk()
            ->assertSee('per 2 soci')
            ->assertSee('Pronte &lt;b&gt;2&lt;/b&gt; buste', false)
            ->assertSee('href="https://buste.example.com/lavori/7?x=1" class="btn btn-primary" target="_blank" rel="noopener noreferrer"', false)
            ->assertSee(route('soci.index'));
        // Il messaggio non resta: ricaricando c'è solo l'esito
        $this->get(route('azioni-esterne.esito', $chiamata))->assertOk()->assertSee('per 2 soci')->assertDontSee('in coda');

        // Firma come i webhook; dei soci solo gli identificativi
        Http::assertSentCount(1);
        Http::assertSent(function (Request $r) use ($segreto, $chiamata): bool {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $r->header('X-Webhook-Firma')[0], $m);

            return hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), $segreto), $m[2]) && $r->header('X-Webhook-Id')[0] === $chiamata->id;
        });
        $corpo = $this->corpoInviato();
        $this->assertSame([$this->associazione->id, 'elenco', $operatore->id, null], [$corpo['associazione_id'], $corpo['origine'], $corpo['operatore']['id'], $corpo['operatore']['sedi']]);
        $this->assertEqualsCanonicalizing($soci->pluck('id')->all(), $corpo['soci']);
        $this->assertStringNotContainsString($soci[0]->email, json_encode($corpo));

        // Il gettone vale una volta, e in tabella c'è solo l'impronta
        $this->assertSame(hash('sha256', $corpo['gettone']), DB::table('azioni_esterne_chiamate')->value('gettone_hash'));
        $this->chiave($this->associazione->id);
        $this->verifica($corpo['gettone'], $azione->id)->assertOk()->assertJson(['chiamata_id' => $chiamata->id, 'operatore_id' => $operatore->id, 'origine' => 'elenco', 'numero_soci' => 2]);
        $this->verifica($corpo['gettone'], $azione->id)->assertForbidden()->assertJsonPath('code', 'gettone_usato');

        // Il registro lo vede chi gestisce le azioni; la pagina dell'esito solo chi ha premuto
        $this->get(route('azioni-esterne.index'))->assertForbidden();
        $this->actingAs($this->admin);
        $this->get(route('azioni-esterne.index'))->assertOk()->assertSee($operatore->nome_completo)->assertSee('Riuscita')->assertSee('Gettone verificato');
        $this->get(route('azioni-esterne.esito', $chiamata))->assertNotFound();

        // Eliminata l'azione il registro resta
        $this->delete(route('azioni-esterne.destroy', $azione))->assertSessionHasNoErrors();
        $this->assertSame([null, 'Stampa buste'], [$chiamata->fresh()->azione_id, $chiamata->fresh()->azione_nome]);
    }

    public function test_dalla_scheda_e_dal_menu(): void
    {
        Http::fake(['buste.example.com/*' => Http::response('ok')]);
        $socio = $this->creaSocio();
        $azione = $this->azione();

        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'scheda', 'soci_ids' => [$socio->id]])->assertSessionHasNoErrors();
        $this->assertSame([$socio->id], $this->corpoInviato()['soci']);
        $this->get(route('azioni-esterne.esito', AzioneEsternaChiamata::query()->sole()))->assertSee(route('soci.show', $socio));

        // Dal menu non parte nessun socio, nemmeno se qualcuno li aggiunge a mano
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu', 'soci_ids' => [$socio->id]])->assertSessionHasNoErrors();
        $this->assertSame([], $this->corpoInviato()['soci']);

        // Una posizione non scelta dall'amministratore, nessun socio, due dalla scheda
        $azione->update(['posizioni' => ['scheda']]);
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'elenco', 'soci_ids' => [$socio->id]])->assertSessionHasErrors('da');
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'scheda'])->assertSessionHasErrors('soci_ids');
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'scheda', 'soci_ids' => [$socio->id, $this->creaSocio()->id]])->assertSessionHasErrors('soci_ids');
        $this->get(route('dashboard'))->assertOk()->assertDontSee(route('azioni-esterne.avvia', $azione));

        // Spenta: sparisce e non parte
        $azione->update(['attivo' => false]);
        $this->get(route('soci.show', $socio))->assertOk()->assertDontSee(route('azioni-esterne.avvia', $azione));
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'scheda', 'soci_ids' => [$socio->id]])->assertSessionHas('error');
        Http::assertSentCount(2);
    }

    public function test_solo_indirizzi_https_pubblici(): void
    {
        $dati = ['nome' => 'Buste', 'icona' => 'bi-printer', 'posizioni' => ['menu']];
        foreach (['http://buste.example.com', 'https://127.0.0.1/x', 'https://10.0.0.8', 'https://169.254.169.254/latest', 'https://localhost/x', 'https://u:p@buste.example.com/x', 'https://[::1]/x'] as $url) {
            $this->post(route('azioni-esterne.store'), ['url' => $url] + $dati)->assertSessionHasErrors('url');
        }
        $this->post(route('azioni-esterne.store'), ['url' => 'https://buste.example.com', 'icona' => 'bi-x" onclick="'] + $dati)->assertSessionHasErrors('icona');
        $this->post(route('azioni-esterne.store'), ['url' => 'https://buste.example.com', 'posizioni' => ['altrove']] + $dati)->assertSessionHasErrors('posizioni.0');
        $this->assertSame(0, AzioneEsterna::query()->count());

        // Un indirizzo diventato interno dopo il salvataggio non viene chiamato
        Http::fake();
        $azione = $this->azione(['url' => 'https://127.0.0.1/x']);
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu']);
        Http::assertNothingSent();
        $chiamata = AzioneEsternaChiamata::query()->sole();
        $this->assertSame(['fallita', 'Indirizzo non raggiungibile o non pubblico.'], [$chiamata->stato, $chiamata->errore]);

        // Si spegne anche se l'indirizzo non va più bene
        $this->put(route('azioni-esterne.update', $azione), ['url' => 'https://127.0.0.1/x', 'attivo' => 1] + $dati)->assertSessionHasErrors('url');
        $this->put(route('azioni-esterne.update', $azione), ['url' => 'https://127.0.0.1/x'] + $dati)->assertSessionHasNoErrors();
        $this->assertFalse($azione->fresh()->attivo);
    }

    public function test_gettone_scaduto_di_un_altra_azione_o_di_un_altra_associazione(): void
    {
        $this->travelTo(now()->startOfSecond());
        Http::fake(['buste.example.com/*' => Http::response('ok')]);
        $azione = $this->azione();
        $altraAzione = $this->azione(['nome' => 'Altra']);
        $altra = Associazione::factory()->create();
        $chiaveAltra = str_repeat('f0', 32);
        $this->chiave($this->associazione->id);
        $this->chiave($altra->id, $chiaveAltra);

        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu']);
        $gettone = $this->corpoInviato()['gettone'];
        $this->verifica($gettone, $altraAzione->id)->assertForbidden()->assertJsonPath('code', 'gettone_non_valido');
        $this->verifica($gettone, $azione->id, $chiaveAltra)->assertForbidden()->assertJsonPath('code', 'gettone_non_valido');
        $this->verifica('inventato', $azione->id)->assertForbidden()->assertJsonPath('code', 'gettone_non_valido');
        $this->verifica('', $azione->id)->assertStatus(400)->assertJsonPath('code', 'missing_gettone');
        $this->postJson('/api/v1/azioni-esterne/verifica', ['gettone' => $gettone, 'azione_id' => $azione->id])->assertUnauthorized();
        $this->getJson('/api/v1/azioni-esterne/verifica')->assertStatus(405);

        // I tentativi sbagliati non l'hanno consumato; allo scadere non vale più
        $this->assertNull(AzioneEsternaChiamata::query()->sole()->gettone_usato_il);
        $this->travel(10)->minutes();
        $this->verifica($gettone, $azione->id)->assertForbidden()->assertJsonPath('code', 'gettone_scaduto');

        // Azione spenta: il gettone appena mandato non passa
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu']);
        $azione->update(['attivo' => false]);
        $this->verifica($this->corpoInviato()['gettone'], $azione->id)->assertForbidden()->assertJsonPath('code', 'gettone_non_valido');
    }

    public function test_sede_e_altra_associazione(): void
    {
        Http::fake(['buste.example.com/*' => Http::response('ok')]);
        $azione = $this->azione();
        $nord = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Nord']);
        $sud = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Sud']);
        $delNord = $this->creaSocio(['sede_id' => $nord->id]);
        $delSud = $this->creaSocio(['sede_id' => $sud->id]);
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id]);
        $avvia = route('azioni-esterne.avvia', $azione);

        $operatore = $this->utente('operatore');
        $operatore->sedi()->attach($nord->id);
        $operatore->forceFill(['limitato_sedi' => true])->save();
        $this->actingAs($operatore->fresh());
        foreach ([$delSud, $estraneo] as $vietato) {
            $this->post($avvia, ['da' => 'elenco', 'soci_ids' => [$delNord->id, $vietato->id]])->assertSessionHasErrors('soci_ids');
            $this->post($avvia, ['da' => 'scheda', 'soci_ids' => [$vietato->id]])->assertSessionHasErrors('soci_ids');
        }
        Http::assertNothingSent();
        $this->post($avvia, ['da' => 'elenco', 'soci_ids' => [$delNord->id]])->assertSessionHasNoErrors();
        $this->assertSame([[$delNord->id], [$nord->id]], [$this->corpoInviato()['soci'], $this->corpoInviato()['operatore']['sedi']]);

        // L'amministratore vede tutte le sedi, ma non un'altra associazione né chi è nel cestino
        $this->actingAs($this->admin);
        $this->post($avvia, ['da' => 'elenco', 'soci_ids' => [$delNord->id, $delSud->id]])->assertSessionHasNoErrors();
        $this->post($avvia, ['da' => 'scheda', 'soci_ids' => [$estraneo->id]])->assertSessionHasErrors('soci_ids');
        $delSud->delete();
        $this->post($avvia, ['da' => 'scheda', 'soci_ids' => [$delSud->id]])->assertSessionHasErrors('soci_ids');
        Http::assertSentCount(2);

        // Azioni e registro di un'altra associazione non esistono
        $adminAltra = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);
        $adminAltra->assignRole('admin_associazione');
        $this->actingAs($adminAltra);
        $this->post($avvia, ['da' => 'menu'])->assertNotFound();
        $this->get(route('azioni-esterne.show', $azione))->assertNotFound();
        $this->get(route('azioni-esterne.index'))->assertOk()->assertDontSee('Stampa buste');
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Stampa buste');
    }

    public function test_permessi(): void
    {
        Http::fake();
        $azione = $this->azione();
        $socio = $this->creaSocio();
        $dati = ['nome' => 'Buste', 'icona' => 'bi-printer', 'posizioni' => ['menu'], 'url' => 'https://buste.example.com'];

        // Chi legge soltanto i soci non vede i pulsanti e non li usa
        $this->actingAs($this->utente('consigliere'));
        $this->get(route('soci.show', $socio))->assertOk()->assertDontSee('Stampa buste');
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'scheda', 'soci_ids' => [$socio->id]])->assertForbidden();

        // Chi li usa non li gestisce
        $this->actingAs($this->utente('operatore'));
        $this->get(route('azioni-esterne.index'))->assertForbidden();
        $this->get(route('azioni-esterne.show', $azione))->assertForbidden();
        $this->post(route('azioni-esterne.store'), $dati)->assertForbidden();
        $this->put(route('azioni-esterne.update', $azione), $dati)->assertForbidden();
        $this->post(route('azioni-esterne.segreto', $azione))->assertForbidden();
        $this->delete(route('azioni-esterne.destroy', $azione))->assertForbidden();

        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->assertForbidden();
        auth()->logout();
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->assertRedirect(route('login'));
        Http::assertNothingSent();
        $this->assertSame('prova', $azione->fresh()->segreto);
    }

    public function test_programma_che_non_risponde_o_risponde_male(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->chiave($this->associazione->id);
        $azione = $this->azione();
        $servizio = app(AzioniEsterne::class);
        $risposte = [
            fn () => throw new ConnectionException('timeout'),
            fn () => Http::response('no', 500),
            fn () => Http::response('', 302, ['Location' => 'http://127.0.0.1/']),
            // Verifica il gettone e poi cade: chi ripete deve saperlo
            function (Request $r) use ($servizio, $azione): never {
                $this->assertInstanceOf(AzioneEsternaChiamata::class, $servizio->verifica(json_decode($r->body(), true)['gettone'], $azione->id, $azione->associazione_id));
                throw new ConnectionException('timeout');
            },
            fn () => Http::response(['messaggio' => ['x'], 'apri' => 'javascript:alert(1)']),
            fn () => Http::response(['apri' => 'http://buste.example.com/7']),
            fn () => Http::response(['apri' => 'https://banca.example@buste.example.com/7']),
        ];
        Http::fake(function (Request $r) use (&$risposte) {
            return array_shift($risposte)($r);
        });

        foreach ([[null, 'Nessuna risposta dal server.'], [500, 'Il server ha risposto 500.'], [302, 'Il server ha risposto 302.']] as [$codice, $errore]) {
            $this->travel(1)->minutes();
            $url = $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->headers->get('Location');
            $this->get($url)->assertOk()->assertSee('La richiesta non è riuscita. '.$errore);
            $chiamata = AzioneEsternaChiamata::query()->latest()->first();
            $this->assertSame(['fallita', $codice, $errore], [$chiamata->stato, $chiamata->codice_http, $chiamata->errore]);
        }
        // Dopo un errore il gettone non vale più: ripetendo non si lavora due volte
        $this->verifica(json_decode(Http::recorded()->last()[0]->body(), true)['gettone'], $azione->id)->assertForbidden()->assertJsonPath('code', 'gettone_scaduto');

        $url = $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('controlla lì prima di ripetere');

        // Indirizzi da aprire non https o ingannevoli: riuscita, ma senza collegamento
        foreach (['javascript:', 'http://buste.example.com/7', 'banca.example'] as $vietato) {
            $url = $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->headers->get('Location');
            $this->get($url)->assertOk()->assertSee('ha ricevuto la richiesta')->assertSee('indirizzo da aprire non valido')->assertDontSee($vietato);
        }
        $this->assertSame([], $risposte);
    }

    public function test_doppio_invio_associazione_spenta_e_pulizia_del_registro(): void
    {
        Http::fake(['buste.example.com/*' => Http::response('ok')]);
        $azione = $this->azione();

        $lock = Cache::lock('azione-esterna:'.$azione->id.':'.$this->admin->id, 30);
        $this->assertTrue($lock->get());
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->assertSessionHas('warning');
        Http::assertNothingSent();
        $this->assertSame(0, AzioneEsternaChiamata::query()->count());
        $lock->release();
        $this->post(route('azioni-esterne.avvia', $azione), ['da' => 'menu'])->assertSessionMissing('warning');
        Http::assertSentCount(1);

        // Di un'associazione disattivata non esce niente
        $this->associazione->update(['attiva' => false]);
        app(AzioniEsterne::class)->avvia($azione->fresh(), $this->admin, 'menu', []);
        Http::assertSentCount(1);
        $this->assertSame(1, AzioneEsternaChiamata::query()->where('errore', 'Associazione disattivata.')->count());

        $this->assertNotEmpty(collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'model:prune') && str_contains((string) $e->command, 'AzioneEsternaChiamata')));
        $this->travel(89)->days();
        $this->artisan('model:prune', ['--model' => [AzioneEsternaChiamata::class]])->assertSuccessful();
        $this->assertSame(2, AzioneEsternaChiamata::allTenants()->count());
        $this->travel(2)->days();
        $this->artisan('model:prune', ['--model' => [AzioneEsternaChiamata::class]])->assertSuccessful();
        $this->assertSame(0, AzioneEsternaChiamata::allTenants()->count());
    }

    public function test_azione_verso_un_host_interno_ammesso_dal_file_env(): void
    {
        $dati = ['nome' => 'Stampa', 'icona' => 'bi-printer', 'posizioni' => ['menu'], 'url' => 'https://10.0.0.8:5678/avvia'];
        $this->post(route('azioni-esterne.store'), $dati)->assertSessionHasErrors('url');

        config(['services.webhook.host_privati' => '10.0.0.8:5678']);

        $this->post(route('azioni-esterne.store'), $dati)->assertSessionHasNoErrors();
    }
}
