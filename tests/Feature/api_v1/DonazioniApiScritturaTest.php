<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\Movimento;
use App\Models\RaccoltaFondi;
use App\Models\Ricevuta;
use App\Models\Utente;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Notifications\Economia\RicevutaDonazioneNotification;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\Feature\Economia\ConfiguraTenantEconomia;
use Tests\TestCase;

/** Donazioni arrivate da altri siti, registrate dall'API (#419). */
class DonazioniApiScritturaTest extends TestCase
{
    use ConfiguraTenantEconomia;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->travelTo('2026-05-10 10:00:00');
        Notification::fake();
        $this->configuraTenant();
        $this->associazione->datiDonazioni()->aggiorna(['ricevute' => true, 'testo_attestazione' => '']);
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'scrivi', 'nome' => 'n8n', 'permessi' => ['donazioni:write'], 'attiva' => true]);
    }

    /** @param  array<string, mixed>  $dati */
    private function manda(array $dati = [], string $chiave = 'scrivi'): TestResponse
    {
        return $this->postJson('/api/v1/donazioni', $dati + ['donatore_nome' => 'Ada Rossi', 'donatore_email' => 'ada@example.com', 'importo' => 50, 'pagata_at' => '2026-05-08', 'gateway' => 'bonifico'], ['X-API-Key' => $chiave]);
    }

    public function test_nasce_con_movimento_e_ricevuta_e_la_risposta_non_dice_chi_ha_donato(): void
    {
        $raccolta = RaccoltaFondi::create(['associazione_id' => $this->associazione->id, 'nome' => 'Un pulmino nuovo', 'dal' => '2026-05-01', 'al' => '2026-05-31']);
        $risposta = $this->manda(['transaction_id' => 'rete-1', 'donatore_codice_fiscale' => 'rss mra 80a01 h501u', 'no_precompilata' => true, 'raccolta_id' => $raccolta->id])
            ->assertCreated()->assertJsonPath('already_exists', false)->assertDontSee('Rossi')->assertDontSee('ada@example.com')->assertDontSee('RSSMRA');

        $donazione = Donazione::allTenants()->sole();
        $this->assertSame(['pagata', 'RSSMRA80A01H501U', true, 'rete-1', $raccolta->id, '2026-05-08'], [$donazione->stato, $donazione->donatore_codice_fiscale, $donazione->no_precompilata, $donazione->transaction_id, $donazione->raccolta_id, $donazione->pagata_at->toDateString()]);
        $movimento = Movimento::allTenants()->sole();
        $ricevuta = Ricevuta::allTenants()->sole();
        $this->assertSame(['50.00', '2026-05-08', $raccolta->id], [$movimento->importo, $movimento->data->toDateString(), $movimento->raccolta_id]);
        $this->assertSame(['id' => $donazione->id, 'importo' => '50.00', 'stato' => 'pagata', 'pagata_at' => '2026-05-08', 'gateway' => 'bonifico', 'transaction_id' => 'rete-1', 'rimborsata_il' => null,
            'movimento_id' => $movimento->id, 'ricevuta' => ['id' => $ricevuta->id, 'numero' => $ricevuta->numero_completo]], $risposta->json('donazione'));
        Notification::assertNothingSent();
    }

    public function test_oggi_e_il_giorno_italiano_anche_dopo_mezzanotte(): void
    {
        // Le 00:30 dell'11 maggio in Italia, ancora il 10 per il server
        $this->travelTo('2026-05-10 22:30:00');
        $this->manda(['pagata_at' => '2026-05-11'])->assertCreated()->assertJsonPath('donazione.pagata_at', '2026-05-11');
        $this->manda(['pagata_at' => '2026-05-12'])->assertStatus(400)->assertJsonPath('code', 'invalid_field');
    }

    public function test_la_documentazione_dice_di_non_mandare_le_donazioni_del_gestionale(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])
            ->get(route('api-docs.index'))->assertOk()->assertSee('Non mandare i pagamenti partiti dalla pagina «Dona» del gestionale');
    }

    public function test_la_stessa_transazione_si_registra_una_volta_sola(): void
    {
        $prima = $this->manda(['transaction_id' => 'x-1', 'invia_email_ricevuta' => true])->assertCreated()->json('donazione.id');
        Notification::assertSentOnDemandTimes(RicevutaDonazioneNotification::class, 1);
        $this->manda(['transaction_id' => 'x-1', 'invia_email_ricevuta' => true])->assertOk()->assertJsonPath('already_exists', true)->assertJsonPath('donazione.id', $prima);
        Notification::assertSentOnDemandTimes(RicevutaDonazioneNotification::class, 1);
        $this->manda(['transaction_id' => 'x-1', 'importo' => 51])->assertStatus(409)->assertJsonPath('code', 'amount_mismatch')->assertJsonPath('donazione.id', $prima);
        $this->assertSame([1, 1, 1], [Donazione::allTenants()->count(), Movimento::allTenants()->count(), Ricevuta::allTenants()->count()]);

        // Un altro circuito può avere lo stesso codice, e così un'altra associazione
        $this->manda(['transaction_id' => 'x-1', 'gateway' => 'paypal'])->assertCreated();
        $altra = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => null, 'globale' => true, 'api_key' => 'globale', 'nome' => 'Tutte', 'permessi' => ['*'], 'attiva' => true]);
        $this->manda(['transaction_id' => 'x-1', 'associazione_id' => $altra->id], 'globale')->assertCreated();
        $this->manda(['transaction_id' => 'x-1'], 'globale')->assertStatus(400)->assertJsonPath('code', 'missing_association');
        // Senza codice nessuno può sapere se è la stessa
        $this->manda()->assertCreated();
        $this->manda()->assertCreated();
        $this->assertSame(5, Donazione::allTenants()->count());
    }

    public function test_un_anonimo_senza_nome_non_consuma_un_numero_di_ricevuta(): void
    {
        $this->manda(['donatore_nome' => null, 'anonimo' => true])->assertCreated()->assertJsonPath('donazione.ricevuta', null);
        $this->assertNull(Donazione::allTenants()->sole()->donatore_nome);
        $this->assertSame(0, Ricevuta::allTenants()->count());
        // Con il nome la ricevuta c'è: anonimo lo è per il pubblico
        $this->manda(['anonimo' => true])->assertCreated();
        $this->assertSame('Ada Rossi', Ricevuta::allTenants()->sole()->intestatario_nome);
    }

    public function test_dati_non_validi(): void
    {
        $altrui = RaccoltaFondi::create(['associazione_id' => Associazione::factory()->create()->id, 'nome' => 'Altrui', 'dal' => '2026-05-01', 'al' => '2026-05-31']);
        foreach ([
            ['donatore_nome' => null], ['donatore_nome' => null, 'anonimo' => true, 'donatore_codice_fiscale' => 'RSSMRA80A01H501U'], ['donatore_email' => 'non-valida'], ['donatore_codice_fiscale' => 'ABC'],
            ['importo' => 0], ['importo' => 10.555], ['pagata_at' => '2026-05-11'], ['pagata_at' => '08/05/2026'], ['gateway' => 'altro'], ['raccolta_id' => $altrui->id], ['transaction_id' => str_repeat('x', 192)], ['anonimo' => 'forse'],
        ] as $dati) {
            $this->manda($dati)->assertStatus(400)->assertJsonPath('code', 'invalid_field');
        }
        $this->assertSame(0, Donazione::allTenants()->count());
    }

    /** Il denaro c'è: con l'anno chiuso il movimento prende la data di oggi, la donazione resta nel suo anno. */
    public function test_un_pagamento_di_un_esercizio_chiuso_entra_oggi(): void
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id])->post(route('esercizi.chiudi'), ['anno' => 2025])->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
        $this->manda(['pagata_at' => '2025-12-30'])->assertCreated()->assertJsonPath('donazione.pagata_at', '2025-12-30');
        $movimento = Movimento::allTenants()->sole();
        $this->assertSame('2026-05-10', $movimento->data->toDateString());
        $this->assertStringContainsString('30/12/2025', $movimento->descrizione);
    }

    public function test_senza_movimento_non_resta_niente(): void
    {
        $this->partialMock(PrimaNotaService::class, fn (MockInterface $m) => $m->shouldReceive('registraDonazioneBestEffort')->andReturnNull());
        $this->manda(['invia_email_ricevuta' => true])->assertStatus(500);
        $this->assertSame([0, 0], [Donazione::allTenants()->count(), Ricevuta::allTenants()->count()]);
        Notification::assertNothingSent();
    }

    public function test_permessi_e_webhook_con_l_origine(): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'leggi', 'nome' => 'Sito', 'permessi' => ['donazioni:read'], 'attiva' => true]);
        $this->manda([], 'leggi')->assertForbidden();
        $this->getJson('/api/v1/donazioni', ['X-API-Key' => 'scrivi'])->assertForbidden();
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['donazioni:write'])->plainTextToken];
        $corpo = ['donatore_nome' => 'Ada Rossi', 'importo' => 5, 'pagata_at' => '2026-05-08', 'gateway' => 'contanti'];
        $utente->givePermissionTo('economia.view');
        $this->postJson('/api/v1/donazioni', $corpo, $token)->assertForbidden();
        $utente->givePermissionTo('economia.create');
        $this->app['auth']->forgetGuards();
        $this->postJson('/api/v1/donazioni', $corpo, $token)->assertCreated();

        Queue::fake();
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => ['donazione.ricevuta']]);
        $this->app['auth']->forgetGuards();
        $id = $this->manda()->assertCreated()->json('donazione.id');
        $avviso = json_decode(WebhookConsegna::query()->sole()->contenuto, true);
        $this->assertSame(['donazione.ricevuta', 'api', $id], [$avviso['evento'], $avviso['origine'], $avviso['dati']['id']]);
    }
}
