<?php

namespace Tests\Feature\Servizi;

use App\Jobs\ConsegnaWebhook;
use App\Models\Annuncio;
use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\ModuloOnline;
use App\Models\Prenotazione;
use App\Models\RegistroArchiviato;
use App\Models\RichiestaIscrizione;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Verbale;
use App\Models\VerbaleFirmatario;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Services\Accesso\ClienteOidc;
use App\Services\ApiV1\WebhookInUscita;
use App\Support\OraItaliana;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

class WebhookInUscitaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /**
     * @param  list<string>  $eventi
     */
    private function webhook(array $eventi): WebhookUscita
    {
        return WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'Automazioni', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => $eventi]);
    }

    public function test_solo_indirizzi_https_pubblici(): void
    {
        $dati = ['nome' => 'Zapier', 'eventi' => ['quota.pagata']];
        foreach (['http://hooks.example.com', 'https://127.0.0.1/x', 'https://10.0.0.8', 'https://169.254.169.254/latest', 'https://100.64.0.1/x', 'https://localhost/x', 'https://u:p@hooks.example.com/x', 'https://[::1]/x', 'https://hooks.example.com./x'] as $url) {
            $this->post(route('webhook.store'), ['url' => $url] + $dati)->assertSessionHasErrors('url');
        }
        $this->post(route('webhook.store'), ['url' => 'https://hooks.example.com/x', 'eventi' => ['altro']] + $dati)->assertSessionHasErrors('eventi.0');
        $this->post(route('webhook.store'), ['url' => 'https://hooks.example.com/x'] + $dati)->assertSessionHasNoErrors();
        $webhook = WebhookUscita::query()->firstOrFail();

        // Il segreto si vede una volta sola ed è cifrato in tabella
        $segreto = $webhook->segreto;
        $this->assertStringNotContainsString($segreto, (string) DB::table('webhook_uscita')->value('segreto'));
        $this->get(route('webhook.show', $webhook))->assertOk()->assertSee($segreto);
        $this->get(route('webhook.show', $webhook))->assertOk()->assertDontSee($segreto);
        $this->get(route('webhook.index'))->assertOk()->assertSee('hooks.example.com');
        $this->post(route('webhook.segreto', $webhook))->assertSessionHasNoErrors();
        $this->assertNotSame($segreto, $webhook->fresh()->segreto);

        $this->actingAs($this->creaUtenteSenzaPermessi());
        $this->get(route('webhook.index'))->assertForbidden();
        $this->put(route('webhook.update', $webhook), ['url' => 'https://hooks.example.com/y'] + $dati)->assertForbidden();
    }

    public function test_host_interno_ammesso_solo_dal_file_env(): void
    {
        $dati = ['nome' => 'n8n', 'eventi' => ['quota.pagata']];
        $this->post(route('webhook.store'), ['url' => 'https://10.0.0.8:5678/webhook/x'] + $dati)->assertSessionHasErrors('url');

        config(['services.webhook.host_privati' => ' N8N.lan , 10.0.0.8:5678']);
        foreach (['https://n8n.lan/x' => true, 'https://n8n.lan:5678/x' => false, 'https://10.0.0.8:5678/x' => true, 'https://10.0.0.8/x' => false, 'http://n8n.lan/x' => false, 'https://a:b@n8n.lan/x' => false, 'https://altro.n8n.lan/x' => false, 'https://hooks.example.com/x' => true] as $url => $ammesso) {
            $this->assertSame($ammesso, WebhookInUscita::ammesso($url), $url);
            $this->assertSame($ammesso, WebhookInUscita::opzioni($url) !== null, $url);
        }
        $this->post(route('webhook.store'), ['url' => 'https://10.0.0.8:5678/webhook/x'] + $dati)->assertSessionHasNoErrors();
        // L'accesso con OpenID Connect ha un elenco suo
        $this->assertNull(WebhookInUscita::connessione('https://10.0.0.8:5678/x'));
        $this->assertFalse(ClienteOidc::raggiungibile('https://10.0.0.8:5678/x'));

        Http::fake(['10.0.0.8:5678/*' => Http::response('ok')]);
        $this->post(route('webhook.prova', WebhookUscita::query()->sole()));
        $this->assertSame('consegnata', WebhookConsegna::query()->sole()->stato);

        // Tolto dal file, non si manda più niente
        config(['services.webhook.host_privati' => '']);
        $this->post(route('webhook.prova', WebhookUscita::query()->sole()));
        Http::assertSentCount(1);
    }

    public function test_consegna_firmata_e_nuovi_tentativi(): void
    {
        Http::fake(['hooks.example.com/*' => Http::sequence()->push('ok')->push('no', 500)->push('', 302, ['Location' => 'http://127.0.0.1/'])]);
        $webhook = $this->webhook(['quota.pagata']);
        $quota = $this->creaQuota($this->creaSocio());
        $this->assertSame(0, WebhookConsegna::query()->count());
        $quota->update(['data_pagamento' => OraItaliana::giorno(), 'metodo_pagamento' => 'contanti']);

        $consegna = WebhookConsegna::query()->sole();
        $this->assertSame(['consegnata', 200, 1], [$consegna->stato, $consegna->codice_http, $consegna->tentativi]);
        Http::assertSent(function (Request $r) use ($quota, $consegna): bool {
            preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $r->header('X-Webhook-Firma')[0], $m);
            $dati = json_decode($r->body(), true);

            return hash_equals(hash_hmac('sha256', $m[1].'.'.$r->body(), 'prova'), $m[2]) && $r->header('X-Webhook-Id')[0] === $consegna->id
                && $dati['evento'] === 'quota.pagata' && $dati['dati']['id'] === $quota->id && $dati['dati']['data_pagamento'] === OraItaliana::oggi()->toDateString();
        });
        // Correggere la data di una quota già pagata non è un nuovo pagamento
        $quota->update(['data_pagamento' => OraItaliana::giorno()->subDay()]);
        $this->assertSame(1, WebhookConsegna::query()->count());

        // Errore e reindirizzamento: non consegnata, si può riprovare a mano
        Queue::fake();
        app(WebhookInUscita::class)->accoda($this->associazione->id, $webhook->id, 'prova', []);
        $fallita = WebhookConsegna::query()->where('evento', 'prova')->sole();
        $lavoro = (new ConsegnaWebhook($fallita->id))->withFakeQueueInteractions();
        $lavoro->handle();
        $lavoro->assertReleased(60);
        $this->assertSame(['in_attesa', 500], [$fallita->fresh()->stato, $fallita->fresh()->codice_http]);
        (new ConsegnaWebhook($fallita->id))->withFakeQueueInteractions()->handle();
        $this->assertSame([302, 2], [$fallita->fresh()->codice_http, $fallita->fresh()->tentativi]);
        $fallita->update(['stato' => 'fallita']);
        $this->get(route('webhook.show', $webhook))->assertSee('Il server ha risposto 302.')->assertSee('Riprova');
        $this->post(route('webhook.riprova', [$webhook, $fallita]))->assertSessionHasNoErrors();
        $this->post(route('webhook.riprova', [$webhook, $consegna]))->assertNotFound();
        // La prova parte subito, senza coda
        Queue::assertPushed(ConsegnaWebhook::class, 2);
    }

    public function test_con_coda_sincrona_un_errore_permette_di_riprovare_a_mano(): void
    {
        config(['queue.default' => 'sync']);
        Http::fake(['hooks.example.com/*' => Http::sequence()->push('no', 500)->push('ok')]);
        $webhook = $this->webhook(['quota.pagata']);

        app(WebhookInUscita::class)->accoda($this->associazione->id, $webhook->id, 'prova', []);
        $consegna = WebhookConsegna::query()->sole();
        $this->assertSame(['fallita', 500, 1], [$consegna->stato, $consegna->codice_http, $consegna->tentativi]);

        $this->post(route('webhook.riprova', [$webhook, $consegna]))->assertSessionHasNoErrors();
        $consegna->refresh();
        $this->assertSame(['consegnata', 200, 2], [$consegna->stato, $consegna->codice_http, $consegna->tentativi]);
    }

    public function test_server_muto_e_webhook_spento(): void
    {
        Queue::fake();
        $chiamate = 0;
        Http::fake(function () use (&$chiamate): never {
            $chiamate++;
            throw new ConnectionException('timeout');
        });
        $webhook = $this->webhook(['quota.pagata']);
        $servizio = app(WebhookInUscita::class);
        foreach (['prova', 'prova', 'prova'] as $evento) {
            $servizio->accoda($this->associazione->id, $webhook->id, $evento, []);
        }
        $consegne = WebhookConsegna::query()->get();
        foreach ($consegne as $consegna) {
            (new ConsegnaWebhook($consegna->id))->withFakeQueueInteractions()->handle();
        }
        // Una sola attesa: le altre consegne non bussano a un server muto
        $this->assertSame(1, $chiamate);
        $this->assertSame('Nessuna risposta dal server.', $consegne[0]->fresh()->errore);
        $this->assertStringStartsWith('In attesa', $consegne[1]->fresh()->errore);
        $this->travel(1)->minutes();
        (new ConsegnaWebhook($consegne[1]->id))->withFakeQueueInteractions()->handle();
        $this->assertSame(2, $chiamate);

        // Si spegne anche con un indirizzo che non è più raggiungibile
        $dati = ['nome' => 'Automazioni', 'url' => 'https://127.0.0.1/x', 'eventi' => ['quota.pagata']];
        $this->put(route('webhook.update', $webhook), $dati + ['attivo' => 1])->assertSessionHasErrors('url');
        $this->put(route('webhook.update', $webhook), $dati)->assertSessionHasNoErrors();
        $this->assertFalse($webhook->fresh()->attivo);
        (new ConsegnaWebhook($consegne[2]->id))->withFakeQueueInteractions()->handle();
        $this->assertSame(['fallita', 'Webhook spento.'], [$consegne[2]->fresh()->stato, $consegne[2]->fresh()->errore]);
        $this->assertSame(2, $chiamate);
    }

    /** @return array<string, array{int, bool}> */
    public static function risposteConPausa(): array
    {
        return ['troppe richieste' => [429, true], 'gateway' => [502, true], 'manutenzione' => [503, true], 'tempo scaduto' => [504, true], 'errore suo' => [500, false], 'non trovato' => [404, false]];
    }

    #[DataProvider('risposteConPausa')]
    public function test_pausa_anche_quando_risponde_il_server_davanti(int $stato, bool $pausa): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('', $stato)]);
        $webhook = $this->webhook(['quota.pagata']);
        foreach ([1, 2] as $i) {
            app(WebhookInUscita::class)->accoda($this->associazione->id, $webhook->id, 'prova', []);
        }
        $consegne = WebhookConsegna::query()->orderBy('created_at')->orderBy('id')->get();
        foreach ($consegne as $consegna) {
            (new ConsegnaWebhook($consegna->id))->withFakeQueueInteractions()->handle();
        }
        Http::assertSentCount($pausa ? 1 : 2);
        // Chi aspetta non ha consumato un tentativo, e torna in coda da solo
        $this->assertSame([1, $pausa ? 0 : 1], [$consegne[0]->fresh()->tentativi, $consegne[1]->fresh()->tentativi]);
        $this->assertSame([$stato, 'in_attesa'], [$consegne[0]->fresh()->codice_http, $consegne[0]->fresh()->stato]);
        // Finita la pausa si torna a chiamare
        $this->travel(1)->minutes();
        (new ConsegnaWebhook($consegne[1]->id))->withFakeQueueInteractions()->handle();
        Http::assertSentCount($pausa ? 2 : 3);
    }

    public function test_la_pausa_non_consuma_i_tentativi_gia_contati(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('', 503)]);
        $webhook = $this->webhook(['quota.pagata']);
        app(WebhookInUscita::class)->accoda($this->associazione->id, $webhook->id, 'prova', []);
        $consegna = WebhookConsegna::query()->sole();
        $lavoro = function (int $fatti) use ($consegna): ConsegnaWebhook {
            $lavoro = (new ConsegnaWebhook($consegna->id))->withFakeQueueInteractions();
            $lavoro->fatti = $fatti;
            $lavoro->handle();

            return $lavoro;
        };

        // In pausa: un lavoro nuovo, fra uno e tre minuti, che ricorda i tre tentativi fatti
        Cache::put(ConsegnaWebhook::muto($webhook), true, 55);
        $lavoro(3)->assertNotReleased();
        Http::assertNothingSent();
        Queue::assertPushed(ConsegnaWebhook::class, fn (ConsegnaWebhook $l): bool => $l->fatti === 3 && $l->delay >= 60 && $l->delay <= 180);
        $this->assertSame(['in_attesa', 0], [$consegna->fresh()->stato, $consegna->fresh()->tentativi]);

        // Il quarto riprova dopo sei ore, il quinto è l'ultimo
        Cache::forget(ConsegnaWebhook::muto($webhook));
        $lavoro(3)->assertReleased(21600);
        Cache::forget(ConsegnaWebhook::muto($webhook));
        $lavoro(4)->assertNotReleased();
        $this->assertSame('fallita', $consegna->fresh()->stato);

        // Dopo un giorno anche la pausa conta: una consegna non resta in coda per sempre
        $consegna->update(['stato' => 'in_attesa']);
        $this->travel(25)->hours();
        Cache::put(ConsegnaWebhook::muto($webhook), true, 55);
        $lavoro(0)->assertReleased(60);
        Http::assertSentCount(2);
    }

    public function test_le_consegne_hanno_una_coda_loro(): void
    {
        Queue::fake();
        app(WebhookInUscita::class)->accoda($this->associazione->id, $this->webhook(['quota.pagata'])->id, 'prova', []);
        Queue::assertPushedOn(ConsegnaWebhook::CODA, ConsegnaWebhook::class);
    }

    public function test_eventi_dai_dati(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $eventi = fn () => WebhookConsegna::query()->orderBy('created_at')->pluck('evento')->all();
        $webhook = $this->webhook(['socio.creato', 'socio.aggiornato', 'donazione.ricevuta']);

        // Transazione annullata: nessun avviso
        try {
            DB::transaction(function (): never {
                $this->creaSocio();
                throw new \RuntimeException('annulla');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame([], $eventi());
        // La coda finta non aspetta la transazione: si controlla che l'avviso lo chieda
        Queue::assertPushed(ConsegnaWebhook::class, fn (ConsegnaWebhook $lavoro) => $lavoro->afterCommit === true);

        $socio = $this->creaSocio(['nome' => 'Ada']);
        $this->assertSame(['socio.creato'], $eventi());
        // Un accesso all'area soci non è una modifica del socio
        $socio->forceFill(['password_reset_token' => 'abc'])->save();
        $this->assertCount(1, $eventi());
        $socio->update(['nome' => 'Grazia']);
        $this->assertCount(2, $eventi());

        // Il nome di chi dona in forma anonima non esce
        Donazione::create(['associazione_id' => $this->associazione->id, 'donatore_nome' => 'Ada Riservata', 'donatore_email' => 'ada@example.com', 'importo' => 10, 'anonimo' => true, 'stato' => Donazione::STATO_IN_ATTESA])
            ->update(['stato' => Donazione::STATO_PAGATA]);
        $donazione = WebhookConsegna::query()->where('evento', 'donazione.ricevuta')->sole();
        $this->assertStringNotContainsString('Riservata', $donazione->contenuto);

        // Associazione disattivata: non parte niente, nemmeno ciò che era in coda
        $this->associazione->update(['attiva' => false]);
        $socio->update(['nome' => 'Rita']);
        $this->assertCount(3, $eventi());
        Http::fake();
        (new ConsegnaWebhook($donazione->id))->withFakeQueueInteractions()->handle();
        Http::assertNothingSent();
        $this->assertSame('fallita', $donazione->fresh()->stato);
        $this->associazione->update(['attiva' => true]);

        // Spento: niente più avvisi
        $webhook->update(['attivo' => false]);
        $socio->update(['nome' => 'Gina']);
        $this->assertCount(3, $eventi());

        $this->travel(31)->days();
        $this->artisan('model:prune', ['--model' => [WebhookConsegna::class]])->assertSuccessful();
        $this->assertSame([], $eventi());
    }

    /** Chi copia gli eventi su un altro sito deve sapere anche quando cambiano (#412): un avviso solo per salvataggio. */
    public function test_vita_di_un_evento_pubblicato(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->webhook(['evento.pubblicato', 'evento.aggiornato', 'evento.annullato', 'evento.rinviato', 'evento.eliminato']);
        $partiti = function (): array {
            $consegne = WebhookConsegna::query()->get()->map(fn (WebhookConsegna $c): array => [$c->evento, json_decode($c->contenuto, true)['dati']])->all();
            WebhookConsegna::query()->delete();

            return $consegne;
        };
        $nomi = fn (): array => array_column($partiti(), 0);

        // Finché è in bozza non lo sa nessuno, nemmeno se si elimina
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'stato_pubblicazione' => Evento::STATO_BOZZA, 'titolo' => 'Gita', 'data_evento' => now()->addMonth()]);
        $evento->update(['titolo' => 'Gita al lago', 'annullato_at' => now()]);
        $evento->update(['annullato_at' => null]);
        $evento->delete();
        $evento->restore();
        $this->assertSame([], $nomi());

        $evento->update(['stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'luogo' => 'Lecco']);
        $this->assertSame(['evento.pubblicato'], $nomi());
        $evento->update(['titolo' => 'Gita a Lecco', 'data_fine' => now()->addMonth()->addHours(3)]);
        $this->assertSame(['evento.aggiornato'], $nomi());
        // Con la lista d'attesa un evento pieno torna prenotabile
        $evento->update(['lista_attesa_attiva' => ! $evento->lista_attesa_attiva]);
        $this->assertSame(['evento.aggiornato'], $nomi());
        // Un dato interno non interessa a nessun sito
        $evento->update(['budget' => 100]);
        $this->assertSame([], $nomi());

        // Aperto a tutti, poi riservato ai soci: chi l'ha pubblicato altrove deve toglierlo
        $evento->update(['solo_soci' => true]);
        [[$nome, $dati]] = $partiti();
        $this->assertSame(['evento.aggiornato', true, Evento::STATO_PUBBLICATO], [$nome, $dati['solo_soci'], $dati['stato_pubblicazione']]);

        $evento->update(['data_evento' => now()->addMonths(2), 'rinviato_dal' => $evento->data_evento, 'rinviato_at' => now(), 'avviso_cambio' => 'Pioggia']);
        $this->assertSame(['evento.rinviato'], $nomi());
        $evento->update(['annullato_at' => now(), 'avviso_cambio' => 'Frana']);
        $this->assertSame(['evento.annullato'], $nomi());

        // Tolto dal sito in tre modi: archiviato, eliminato, e il cestino svuotato non lo ripete
        $evento->update(['stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        [[$nome, $dati]] = $partiti();
        $this->assertSame(['evento.aggiornato', Evento::STATO_ARCHIVIATO], [$nome, $dati['stato_pubblicazione']]);
        $evento->update(['stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
        $evento->delete();
        $this->assertSame(['evento.pubblicato', 'evento.eliminato'], $nomi());
        $evento->restore();
        $evento->delete();
        $evento->forceDelete();
        $this->assertSame(['evento.pubblicato', 'evento.eliminato'], $nomi());
    }

    /** Chi ascolta solo le pubblicazioni deve sapere anche di un annuncio che ricompare (#412). */
    public function test_un_annuncio_scaduto_o_ritirato_e_poi_rimesso_e_una_nuova_pubblicazione(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->travelTo('2026-05-10 08:00:00');
        $this->webhook(['annuncio.pubblicato', 'annuncio.aggiornato']);
        $partiti = function (): array {
            $consegne = WebhookConsegna::query()->pluck('evento')->all();
            WebhookConsegna::query()->delete();

            return $consegne;
        };
        $annuncio = Annuncio::factory()->create(['associazione_id' => $this->associazione->id, 'pubblicato_dal' => '2026-05-01 09:00:00', 'pubblicato_al' => null]);
        $this->assertSame(['annuncio.pubblicato'], $partiti());

        // Ritirato con «Pubblicato fino al» e riaperto
        $annuncio->update(['pubblicato_al' => '2026-05-09 09:00:00']);
        $this->assertSame(['annuncio.aggiornato'], $partiti());
        $annuncio->update(['pubblicato_al' => '2026-05-12 09:00:00']);
        $this->assertSame(['annuncio.pubblicato'], $partiti());
        // Prolungato mentre si vede: resta una modifica
        $annuncio->update(['pubblicato_al' => '2026-05-13 09:00:00']);
        $this->assertSame(['annuncio.aggiornato'], $partiti());

        // Scaduto da solo e riusato con date nuove, già cominciate
        $this->travelTo('2026-06-10 08:00:00');
        $annuncio->update(['titolo' => 'Di nuovo']);
        $this->assertSame(['annuncio.aggiornato'], $partiti());
        $annuncio->update(['pubblicato_dal' => '2026-06-09 09:00:00', 'pubblicato_al' => null]);
        $this->assertSame(['annuncio.pubblicato'], $partiti());
        $this->artisan('annunci:webhook')->expectsOutput('Annunci diventati visibili: 0');
        $this->assertSame([], $partiti());
    }

    /** Anche un annuncio programmato arriva quando si vede, e una volta sola (#412). */
    public function test_vita_di_un_annuncio(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->travelTo('2026-05-01 08:00:00');
        $this->webhook(['annuncio.pubblicato', 'annuncio.aggiornato', 'annuncio.eliminato']);
        $partiti = function (): array {
            $consegne = WebhookConsegna::query()->get()->map(fn (WebhookConsegna $c): array => [$c->evento, json_decode($c->contenuto, true)['dati']['visibile']])->all();
            WebhookConsegna::query()->delete();

            return $consegne;
        };
        $annuncio = fn (array $dati): Annuncio => Annuncio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'pubblicato_al' => null]);

        // In bozza non lo sa nessuno, nemmeno se si modifica o si elimina
        $bozza = $annuncio(['pubblicato_dal' => null]);
        $bozza->update(['titolo' => 'Altro titolo']);
        $bozza->delete();
        $this->assertSame([], $partiti());

        // Programmato per le 11 italiane: al salvataggio niente, poi una volta sola
        $programmato = $annuncio(['pubblicato_dal' => '2026-05-01 11:00:00', 'solo_soci' => true]);
        $this->artisan('annunci:webhook')->expectsOutput('Annunci diventati visibili: 0');
        $this->assertSame([], $partiti());
        $this->travelTo('2026-05-01 09:01:00');
        $this->artisan('annunci:webhook')->expectsOutput('Annunci diventati visibili: 1')->assertSuccessful();
        $this->artisan('annunci:webhook')->expectsOutput('Annunci diventati visibili: 0');
        $this->assertSame([['annuncio.pubblicato', true]], $partiti());

        $programmato->refresh()->update(['titolo' => 'Corretto']);
        $programmato->update(['titolo' => 'Corretto']);
        $this->assertSame([['annuncio.aggiornato', true]], $partiti());
        // Ritirato e poi rimesso: sono due notizie diverse
        $programmato->update(['pubblicato_dal' => null]);
        $this->assertSame([['annuncio.aggiornato', false]], $partiti());
        $programmato->update(['titolo' => 'In bozza']);
        $this->assertSame([], $partiti());
        $programmato->update(['pubblicato_dal' => '2026-05-01 10:00:00']);
        $this->assertSame([['annuncio.pubblicato', true]], $partiti());
        $programmato->delete();
        $this->assertSame([['annuncio.eliminato', true]], $partiti());

        // Visibile da subito: parte al salvataggio, e il controllo dopo non lo ripete
        $annuncio(['pubblicato_dal' => '2026-05-01 10:30:00']);
        $this->artisan('annunci:webhook')->expectsOutput('Annunci diventati visibili: 0');
        $this->assertSame([['annuncio.pubblicato', true]], $partiti());
    }

    /** Gli eventi aggiunti con la #325: una volta sola, senza motivi. */
    public function test_eventi_della_vita_del_socio(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->webhook(['iscrizione.ricevuta', 'iscrizione.approvata', 'iscrizione.rifiutata', 'socio.cessato', 'tessera.emessa', 'prenotazione.annullata', 'modulo.risposta_ricevuta']);
        $nuovi = function (): array {
            $consegne = WebhookConsegna::query()->get()->mapWithKeys(fn (WebhookConsegna $c): array => [$c->evento => json_decode($c->contenuto, true)['dati']])->all();
            WebhookConsegna::query()->delete();
            ksort($consegne);

            return $consegne;
        };
        $socio = $this->creaSocio(['stato' => Socio::STATO_IN_ATTESA]);
        $domanda = fn (string $stato): RichiestaIscrizione => RichiestaIscrizione::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'stato' => $stato, 'dati_form' => ['nome' => 'Ada', 'luogo_nascita' => 'Padova']]);

        $richiesta = $domanda(RichiestaIscrizione::STATO_IN_ATTESA);
        $this->assertSame(['iscrizione.ricevuta'], array_keys($nuovi()));
        $richiesta->update(['stato' => RichiestaIscrizione::STATO_APPROVATA]);
        $this->assertSame(['iscrizione.approvata' => ['id' => $richiesta->id, 'stato' => 'approvata', 'socio_id' => $socio->id, 'nome' => 'Ada']], $nuovi());
        $richiesta->update(['delibera_numero' => '7']);
        $this->assertSame([], $nuovi());
        // Iscrizione diretta: nasce già approvata
        $domanda(RichiestaIscrizione::STATO_APPROVATA);
        $this->assertSame(['iscrizione.approvata', 'iscrizione.ricevuta'], array_keys($nuovi()));

        $rifiutata = $domanda(RichiestaIscrizione::STATO_IN_ATTESA);
        $nuovi();
        $rifiutata->update(['stato' => RichiestaIscrizione::STATO_RIFIUTATA, 'motivo_rifiuto' => 'Motivo riservato']);
        $this->assertStringNotContainsString('riservato', (string) json_encode($rifiuto = $nuovi()));
        $this->assertSame(['iscrizione.rifiutata'], array_keys($rifiuto));
        // Chi rifà la domanda di persona non è stato rifiutato da nessuno
        foreach ([RichiestaIscrizione::MOTIVO_SOSTITUITA, RichiestaIscrizione::MOTIVO_UNITA] as $motivo) {
            $sostituita = $domanda(RichiestaIscrizione::STATO_IN_ATTESA);
            $nuovi();
            $sostituita->update(['stato' => RichiestaIscrizione::STATO_RIFIUTATA, 'motivo_rifiuto' => $motivo]);
            $this->assertSame([], $nuovi());
        }

        $cessazione = Cessazione::create(['associazione_id' => $this->associazione->id, 'socio_id' => $socio->id, 'tipo' => 'espulsione', 'data' => '2027-01-05', 'motivo' => 'Motivo riservato', 'registrata_da' => $this->admin->id]);
        $this->assertSame(['socio.cessato' => ['id' => $cessazione->id, 'socio_id' => $socio->id, 'tipo' => 'espulsione', 'data' => '2027-01-05']], $nuovi());

        $tessera = Tessera::factory()->create(['socio_id' => $socio->id, 'associazione_id' => $this->associazione->id, 'numero_tessera' => '20270001', 'anno_validita' => 2027, 'data_scadenza' => '2027-12-31']);
        $tessera->update(['stato' => Tessera::STATO_ANNULLATA]);
        $this->assertSame(['tessera.emessa' => ['id' => $tessera->id, 'socio_id' => $socio->id, 'numero_tessera' => '20270001', 'anno_validita' => 2027, 'data_scadenza' => '2027-12-31']], $nuovi());

        $prenotazione = Prenotazione::factory()->create(['evento_id' => Evento::factory()->create(['associazione_id' => $this->associazione->id])->id, 'posti' => 2]);
        $this->assertSame([], $nuovi());
        $prenotazione->update(['stato' => Prenotazione::STATO_ANNULLATA]);
        $prenotazione->update(['note' => 'x']);
        $this->assertSame(['prenotazione.annullata' => ['id' => $prenotazione->id, 'evento_id' => $prenotazione->evento_id, 'stato' => 'annullata', 'posti' => 2]], $nuovi());

        $modulo = ModuloOnline::create(['associazione_id' => $this->associazione->id, 'titolo' => 'Gita', 'accesso' => 'pubblico', 'pubblicato' => true, 'informativa' => 'x', 'giorni_conservazione' => 30, 'campi' => []]);
        $risposta = RispostaModulo::create(['associazione_id' => $this->associazione->id, 'modulo_id' => $modulo->id, 'socio_id' => null, 'informativa' => 'x', 'dati' => ['a' => ['etichetta' => 'Salute', 'tipo' => 'text', 'valore' => 'Dato delicato']], 'elimina_il' => now()->addDay()]);
        $this->assertSame(['modulo.risposta_ricevuta' => ['id' => $risposta->id, 'modulo_id' => $modulo->id, 'socio_id' => null]], $nuovi());
    }

    /** Chi archivia alla ricezione di «approvato» deve sapere che gli allegati sono cambiati (#413). */
    public function test_allegato_cambiato_dopo_l_approvazione(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        Storage::fake('media_private');
        $this->webhook(['verbale.allegati_cambiati']);
        $verbale = Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Seduta', 'numero' => 3, 'anno' => 2026, 'data_riunione' => '2026-04-18', 'tipo_riunione' => 'Consiglio Direttivo', 'approvato' => false]);
        $carica = fn () => $this->post(route('allegati.store', ['verbali', $verbale->id]), ['file' => UploadedFile::fake()->createWithContent('bilancio.csv', "voce,euro\nQuote,100\n")])->assertSessionHasNoErrors();
        $partiti = fn (): array => WebhookConsegna::query()->pluck('evento')->all();

        $carica();
        $this->assertSame([], $partiti(), 'Una bozza non è ancora un documento');
        $verbale->refresh()->update(['approvato' => true]);
        $aggiornato = $verbale->refresh()->updated_at;

        $this->travel(5)->minutes();
        $carica();
        $this->assertSame(['verbale.allegati_cambiati'], $partiti());
        $this->assertTrue($verbale->refresh()->updated_at->gt($aggiornato));
        $this->assertSame(['id' => $verbale->id, 'numero_completo' => '3/2026', 'tipo_riunione' => 'Consiglio Direttivo', 'data_riunione' => '2026-04-18'], json_decode(WebhookConsegna::query()->sole()->contenuto, true)['dati']);

        $this->delete(route('allegati.destroy', ['verbali', $verbale->id, $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI)->last()->id]))->assertSessionHasNoErrors();
        $this->assertCount(2, $partiti());
        $this->assertTrue($verbale->refresh()->approvato);
    }

    /** L'avviso parla sempre del verbale, e parte quando non manca più nessuna firma (#413). */
    public function test_vita_di_un_verbale(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->webhook(['verbale.approvato', 'verbale.firmato']);
        $partiti = function (): array {
            $consegne = WebhookConsegna::query()->get()->map(fn (WebhookConsegna $c): array => [$c->evento, json_decode($c->contenuto, true)['dati']])->all();
            WebhookConsegna::query()->delete();

            return $consegne;
        };
        $verbale = Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Seduta', 'numero' => 3, 'anno' => 2026, 'data_riunione' => '2026-04-18', 'tipo_riunione' => 'Consiglio Direttivo']);
        $dati = ['id' => $verbale->id, 'numero_completo' => '3/2026', 'tipo_riunione' => 'Consiglio Direttivo', 'data_riunione' => '2026-04-18'];
        $persona = fn (string $nome): VerbaleFirmatario => $verbale->firmatari()->create(['associazione_id' => $this->associazione->id, 'nome' => $nome])->fresh();
        [$presidente, $segretario, $assente] = [$persona('Presidente'), $persona('Segretario'), $persona('Assente')];
        $firma = fn (VerbaleFirmatario $f) => $this->post(route('verbali.firmatari.firma', [$verbale, $f]))->assertSessionHasNoErrors();

        $firma($presidente);
        $firma($segretario);
        $this->assertSame([], $partiti(), 'Manca ancora una firma');
        $this->delete(route('verbali.firmatari.destroy', [$verbale, $assente]))->assertSessionHasNoErrors();
        $this->assertSame([['verbale.firmato', $dati]], $partiti());

        $this->post(route('verbali.approva', $verbale))->assertSessionHasNoErrors();
        $this->assertSame([['verbale.approvato', $dati]], $partiti());
        $verbale->refresh()->update(['visibile_ai_soci' => false, 'approvato' => true]);
        $this->assertSame([], $partiti(), 'Era già approvato');

        // Riaperto e rifatto: sono documenti nuovi, e si annunciano di nuovo
        $this->post(route('verbali.riapri', $verbale))->assertSessionHasNoErrors();
        $this->assertSame([], $partiti());
        $this->delete(route('verbali.firmatari.destroy', [$verbale, $segretario]));
        $this->assertSame([], $partiti(), 'Chi resta non ha firmato');
        $firma($presidente);
        $this->assertSame([['verbale.firmato', $dati]], $partiti());
        // Tolto l'unico firmatario di una bozza non c'è nessuna firma
        $altro = Verbale::query()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Bozza', 'numero' => 4, 'anno' => 2026, 'data_riunione' => '2026-04-19', 'tipo_riunione' => 'Commissione']);
        $altro->firmatari()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Unico'])->fresh()->delete();
        $this->assertSame([], $partiti());
    }

    public function test_un_registro_archiviato_si_annuncia_per_ogni_pdf(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $this->webhook(['registro.archiviato']);
        $lotto = (string) Str::uuid();
        $parti = array_map(fn (int $n): RegistroArchiviato => RegistroArchiviato::create(['associazione_id' => $this->associazione->id, 'tipo' => RegistroArchiviato::PROTOCOLLO, 'anno' => 2025, 'lotto' => $lotto, 'parte' => $n, 'parti' => 2, 'righe' => 200, 'contenuto' => str_repeat('a', 64)]), [1, 2]);
        $parti[0]->delete();

        $dati = WebhookConsegna::query()->get()->map(fn (WebhookConsegna $c): array => json_decode($c->contenuto, true)['dati'])->sortBy('parte')->values()->all();
        $this->assertSame(array_map(fn (RegistroArchiviato $r): array => ['id' => $r->id, 'tipo' => 'protocollo', 'anno' => 2025, 'lotto' => $lotto, 'parte' => $r->parte, 'parti' => 2], $parti), $dati);
    }

    public function test_ogni_webhook_riceve_solo_gli_eventi_che_ha_scelto(): void
    {
        Queue::fake([ConsegnaWebhook::class]);
        $soloRicevute = $this->webhook(['iscrizione.ricevuta']);
        $tutte = $this->webhook(['iscrizione.ricevuta', 'iscrizione.approvata']);

        RichiestaIscrizione::create(['associazione_id' => $this->associazione->id, 'stato' => RichiestaIscrizione::STATO_APPROVATA, 'dati_form' => []]);

        $this->assertSame(['iscrizione.ricevuta'], WebhookConsegna::query()->where('webhook_id', $soloRicevute->id)->pluck('evento')->all());
        $this->assertSame(['iscrizione.approvata', 'iscrizione.ricevuta'], WebhookConsegna::query()->where('webhook_id', $tutte->id)->orderBy('evento')->pluck('evento')->all());
    }

    public function test_ci_si_collega_solo_all_indirizzo_controllato(): void
    {
        $this->assertSame(['proxy' => '', 'curl' => [CURLOPT_RESOLVE => ['93.184.215.14:443:93.184.215.14']]], WebhookInUscita::connessione('https://93.184.215.14/avvisi'));
        $this->assertSame(['93.184.215.14:8443:93.184.215.14'], WebhookInUscita::connessione('https://93.184.215.14:8443/avvisi')['curl'][CURLOPT_RESOLVE] ?? null);
        foreach (['http://93.184.215.14/', 'https://10.0.0.5/', 'https://127.0.0.1/', 'https://169.254.169.254/', 'https://utente:x@93.184.215.14/', 'https://vault.local/', 'non un indirizzo'] as $rifiutato) {
            $this->assertNull(WebhookInUscita::connessione($rifiutato), $rifiutato);
        }
    }
}
