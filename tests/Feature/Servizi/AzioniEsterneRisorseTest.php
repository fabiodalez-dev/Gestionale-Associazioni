<?php

namespace Tests\Feature\Servizi;

use App\Models\Associazione;
use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Models\Evento;
use App\Models\Progetto;
use App\Models\RichiestaIscrizione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\ApiV1\AzioniEsterne;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Azioni esterne su eventi, domande di iscrizione e progetti (#328). */
class AzioniEsterneRisorseTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    private AzioneEsterna $azione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configuraTenant();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
        Http::fake(['*' => Http::response('ok')]);
        $this->azione = AzioneEsterna::create(['associazione_id' => $this->associazione->id, 'nome' => 'Crea cartella', 'icona' => 'bi-send', 'posizioni' => ['evento', 'iscrizione', 'progetto'], 'url' => 'https://n8n.example.com/avvia', 'segreto' => 'prova']);
    }

    private function avvia(string $da, ?string $id): TestResponse
    {
        return $this->post(route('azioni-esterne.avvia', $this->azione), ['da' => $da, 'risorsa_id' => $id]);
    }

    /** @return array<string, mixed> */
    private function inviato(): array
    {
        return json_decode(Http::recorded()->last()[0]->body(), true);
    }

    private function domanda(?Associazione $associazione = null, string $stato = RichiestaIscrizione::STATO_IN_ATTESA): RichiestaIscrizione
    {
        $associazione ??= $this->associazione;
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'nome' => 'Rita', 'cognome' => 'Riservata', 'stato' => Socio::STATO_IN_ATTESA]);

        return RichiestaIscrizione::query()->withoutGlobalScopes()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'stato' => $stato, 'dati_form' => ['nome' => 'Rita', 'cognome' => 'Riservata']]);
    }

    private function utente(string $ruolo): Utente
    {
        $utente = $this->creaUtenteSenzaPermessi();
        $utente->assignRole($ruolo);

        return $utente;
    }

    public function test_evento(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'titolo' => 'Festa «di» maggio']);

        $this->get(route('eventi.index'))->assertOk()->assertSee(route('azioni-esterne.avvia', $this->azione))->assertSee('per questo evento?');
        $this->avvia('evento', $evento->id)->assertSessionHasNoErrors();
        $corpo = $this->inviato();
        $this->assertSame([['tipo' => 'evento', 'id' => $evento->id, 'nome' => 'Festa «di» maggio'], [], 'evento'], [$corpo['risorsa'], $corpo['soci'], $corpo['origine']]);
        $chiamata = AzioneEsternaChiamata::query()->sole();
        $this->assertSame(['evento', 0, 'riuscita'], [$chiamata->origine, $chiamata->numero_soci, $chiamata->stato]);
        $this->get(route('azioni-esterne.esito', $chiamata))->assertOk()->assertSee(route('eventi.index'));
        $this->get(route('azioni-esterne.index'))->assertOk()->assertSee('<td>Evento</td>', false);
    }

    public function test_domanda_di_iscrizione_senza_il_nome(): void
    {
        $domanda = $this->domanda();

        $this->get(route('richieste-iscrizione.index'))->assertOk()->assertSee('per questa domanda?');
        $this->avvia('iscrizione', $domanda->id)->assertSessionHasNoErrors();
        $corpo = $this->inviato();
        $this->assertSame([['tipo' => 'iscrizione', 'id' => $domanda->id], [$domanda->socio_id]], [$corpo['risorsa'], $corpo['soci']]);
        $this->assertStringNotContainsString('Riservata', Http::recorded()->last()[0]->body());
        $this->assertSame(1, AzioneEsternaChiamata::query()->sole()->numero_soci);
        $this->get(route('azioni-esterne.esito', AzioneEsternaChiamata::query()->sole()))->assertSee(route('richieste-iscrizione.index'));

        // Senza scheda collegata non c'è un socio; già decisa, non parte
        $domanda->update(['socio_id' => null]);
        $this->avvia('iscrizione', $domanda->id);
        $this->assertSame([], $this->inviato()['soci']);
        $this->avvia('iscrizione', $this->domanda(stato: RichiestaIscrizione::STATO_APPROVATA)->id)->assertNotFound();
        Http::assertSentCount(2);
    }

    public function test_progetto(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Doposcuola']);

        $this->get(route('progetti.show', $progetto))->assertOk()->assertSee('per questo progetto?');
        $this->avvia('progetto', $progetto->id)->assertSessionHasNoErrors();
        $this->assertSame(['tipo' => 'progetto', 'id' => $progetto->id, 'nome' => 'Doposcuola'], $this->inviato()['risorsa']);
        $this->get(route('azioni-esterne.esito', AzioneEsternaChiamata::query()->sole()))->assertSee(route('progetti.show', $progetto));
    }

    public function test_dalle_posizioni_di_prima_la_risorsa_e_nulla(): void
    {
        $this->azione->update(['posizioni' => ['menu']]);
        $this->avvia('menu', null)->assertSessionHasNoErrors();
        $this->assertArrayHasKey('risorsa', $this->inviato());
        $this->assertNull($this->inviato()['risorsa']);

        // Una posizione non scelta, una che non esiste, nessun identificativo
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->avvia('progetto', $progetto->id)->assertSessionHasErrors('da');
        $this->avvia('altro', $progetto->id)->assertSessionHasErrors('da');
        $this->post(route('azioni-esterne.avvia', $this->azione), ['da' => ['progetto']])->assertSessionHasErrors('da');
        $this->post(route('azioni-esterne.avvia', $this->azione))->assertSessionHasErrors('da');
        $this->avvia('progetto', null)->assertSessionHasErrors('risorsa_id');
        $this->avvia('progetto', 'boh')->assertSessionHasErrors('risorsa_id');
        $this->get(route('progetti.show', $progetto))->assertOk()->assertDontSee('per questo progetto?');
        Http::assertSentCount(1);
    }

    public function test_conta_chi_puo_modificare_quella_voce(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);
        $domanda = $this->domanda();

        // Solo i permessi dei progetti: non serve poter modificare i soci
        $solo = $this->creaUtenteSenzaPermessi();
        $solo->syncPermissions(['progetti.view', 'progetti.update']);
        $this->actingAs($solo);
        $this->avvia('progetto', $progetto->id)->assertSessionHasNoErrors()->assertRedirect();
        $this->avvia('evento', $evento->id)->assertForbidden();
        $this->avvia('iscrizione', $domanda->id)->assertForbidden();
        $this->azione->update(['posizioni' => [...$this->azione->posizioni, 'menu']]);
        $this->avvia('menu', null)->assertForbidden();
        Http::assertSentCount(1);

        // Chi guarda soltanto non vede il pulsante
        $solo->syncPermissions(['progetti.view']);
        $this->actingAs($solo->fresh());
        $this->get(route('progetti.show', $progetto))->assertOk()->assertDontSee('per questo progetto?');
        $this->avvia('progetto', $progetto->id)->assertForbidden();
        // Prima il permesso, poi che cosa manca
        $this->post(route('azioni-esterne.avvia', $this->azione))->assertForbidden();
        $this->avvia('altro', null)->assertForbidden();
        Http::assertSentCount(1);
    }

    public function test_altra_associazione_e_altra_sede(): void
    {
        $altra = Associazione::factory()->create();
        foreach (['evento' => Evento::factory()->create(['associazione_id' => $altra->id]), 'progetto' => Progetto::factory()->create(['associazione_id' => $altra->id]), 'iscrizione' => $this->domanda($altra)] as $da => $altrui) {
            $this->avvia($da, $altrui->id)->assertNotFound();
        }

        [$mia, $lontana] = array_map(fn (string $n): Sede => Sede::create(['associazione_id' => $this->associazione->id, 'nome' => $n]), ['Mia', 'Lontana']);
        $limitato = $this->utente('operatore');
        $limitato->sedi()->sync([$mia->id]);
        $limitato->forceFill(['limitato_sedi' => true])->save();
        $domanda = $this->domanda();
        $domanda->socio->update(['sede_id' => $lontana->id]);
        $eventoLontano = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $lontana->id]);
        $eventoMio = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'sede_id' => $mia->id]);
        $this->actingAs($limitato->fresh());
        $this->assertContains($this->avvia('evento', $eventoLontano->id)->getStatusCode(), [403, 404]);
        $this->avvia('iscrizione', $domanda->id)->assertNotFound();
        Http::assertNothingSent();
        $this->avvia('evento', $eventoMio->id)->assertRedirect();
        Http::assertSentCount(1);
    }

    public function test_il_super_admin_non_mescola_due_associazioni(): void
    {
        $altra = Associazione::factory()->create();
        $super = Utente::factory()->superAdmin()->create();
        $progetto = Progetto::factory()->create(['associazione_id' => $altra->id]);

        $this->actingAs($super)->withSession(['associazione_id' => $this->associazione->id]);
        $this->avvia('progetto', $progetto->id)->assertNotFound();
        // Con l'altra scelta è l'azione a non esserci
        $this->withSession(['associazione_id' => $altra->id]);
        $this->avvia('progetto', $progetto->id)->assertNotFound();
        $this->withSession(['associazione_id' => null]);
        $this->avvia('progetto', $progetto->id)->assertRedirect(route('dashboard'));
        $this->assertCount(0, app(AzioniEsterne::class)->disponibili('progetto'));
        Http::assertNothingSent();
    }
}
