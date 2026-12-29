<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\Socio;
use App\Models\StoricoAttivitaSocio;
use App\Models\Utente;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Support\ContestoDiSistema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** PUT /api/v1/soci/{id} passa dal modello, e i webhook dicono da dove viene la modifica (#325). */
class SociApiModificaTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    private ApiKey $chiave;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->associazione = Associazione::factory()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id, 'stato' => 'Attivo', 'telefono' => '3330000000', 'citta' => 'Roma']);
        $this->chiave = ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => str_repeat('ab12', 16), 'nome' => 'Sito', 'permessi' => ['soci:read', 'soci:write'], 'attiva' => true]);
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => ['socio.aggiornato', 'socio.creato']]);
        Activity::query()->delete();
    }

    /** @param array<string, mixed> $dati */
    private function modifica(array $dati, ?string $token = null): void
    {
        $this->putJson('/api/v1/soci/'.$this->socio->id, $dati, $token === null ? ['X-API-Key' => str_repeat('ab12', 16)] : ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->socio->refresh();
    }

    /** @return list<array<string, mixed>> */
    private function avvisi(): array
    {
        return WebhookConsegna::allTenants()->orderBy('created_at')->get()->map(fn (WebhookConsegna $c): array => json_decode($c->contenuto, true))->all();
    }

    public function test_la_modifica_manda_il_webhook_con_l_identificativo_della_chiave(): void
    {
        $this->modifica(['citta' => 'Bologna']);

        $avviso = collect($this->avvisi())->sole();
        $this->assertSame(['socio.aggiornato', 'api', ['tipo' => 'chiave', 'id' => (string) $this->chiave->id], $this->socio->id], [$avviso['evento'], $avviso['origine'], $avviso['credenziale'], $avviso['dati']['id']]);
        $this->assertStringNotContainsString(str_repeat('ab12', 16), (string) json_encode($avviso));
    }

    public function test_senza_cambiamenti_non_parte_niente(): void
    {
        $this->modifica(['citta' => 'Roma']);

        $this->assertSame([], $this->avvisi());
        $this->assertSame(0, StoricoAttivitaSocio::query()->withoutGlobalScopes()->count());
    }

    public function test_registro_e_storico_dicono_con_che_cosa_e_stata_fatta(): void
    {
        $this->modifica(['citta' => 'Bologna']);

        $voce = Activity::query()->where('subject_id', $this->socio->id)->sole();
        $this->assertSame('updated', $voce->event);
        $this->assertNull($voce->causer_id);
        $storico = StoricoAttivitaSocio::query()->withoutGlobalScopes()->sole();
        $this->assertStringContainsString('via API (chiave API «Sito»)', $storico->descrizione);
        $this->assertNull($storico->utente_id);
    }

    public function test_con_un_token_l_autore_e_il_suo_proprietario(): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $token = $utente->createToken('Portatile', ['soci:write']);
        Activity::query()->delete();

        $this->modifica(['citta' => 'Bologna'], $token->plainTextToken);

        $this->assertSame($utente->id, Activity::query()->where('subject_id', $this->socio->id)->sole()->causer_id);
        $this->assertSame($utente->id, StoricoAttivitaSocio::query()->withoutGlobalScopes()->sole()->utente_id);
        $this->assertSame(['tipo' => 'token', 'id' => (string) $token->accessToken->getKey()], $this->avvisi()[0]['credenziale']);
    }

    public function test_telefono_cercabile_nella_forma_nuova(): void
    {
        $prima = $this->socio->telefono_normalizzato;

        $this->modifica(['telefono' => '347 111 22 33']);

        $this->assertNotSame($prima, $this->socio->telefono_normalizzato);
        $this->assertStringContainsString('3471112233', (string) $this->socio->telefono_normalizzato);
    }

    public function test_un_cambio_di_stato_ha_gli_stessi_effetti_della_scheda(): void
    {
        CalendarioFeedToken::genera($this->socio, $this->associazione->id);

        $this->modifica(['stato' => 'Radiato']);

        $this->assertSame('Radiato', $this->socio->stato);
        $this->assertTrue((bool) $this->socio->cessazione_da_registrare);
        $this->assertNull(CalendarioFeedToken::attivoDi($this->socio, $this->associazione->id));
    }

    public function test_email_gia_usata_non_lascia_tracce(): void
    {
        Socio::factory()->create(['associazione_id' => $this->associazione->id, 'email' => 'presa@example.org']);
        WebhookConsegna::query()->withoutGlobalScopes()->delete();

        $this->putJson('/api/v1/soci/'.$this->socio->id, ['email' => 'presa@example.org', 'citta' => 'Bologna'], ['X-API-Key' => str_repeat('ab12', 16)])
            ->assertStatus(409)->assertJsonPath('code', 'duplicate_email');

        $this->assertSame('Roma', $this->socio->fresh()->citta);
        $this->assertSame([], $this->avvisi());
        $this->assertSame(0, StoricoAttivitaSocio::query()->withoutGlobalScopes()->count());
    }

    public function test_socio_di_un_altra_associazione(): void
    {
        $altro = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id, 'citta' => 'Pisa']);

        $this->putJson('/api/v1/soci/'.$altro->id, ['citta' => 'Bologna'], ['X-API-Key' => str_repeat('ab12', 16)])->assertNotFound();

        $this->assertSame('Pisa', $altro->fresh()->citta);
    }

    public function test_origine_dal_pannello_e_dai_lavori_automatici(): void
    {
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        // Fuori da una richiesta: come dal cron o dalla coda
        $this->socio->update(['citta' => 'Milano']);
        // Il recupero del cron gira dentro la visita di qualcuno
        $this->app['router']->get('/prova-origine', function (): string {
            ContestoDiSistema::esegui(fn () => $this->socio->update(['citta' => 'Torino']));
            $this->socio->update(['citta' => 'Genova']);

            return 'ok';
        });
        $this->actingAs($admin)->get('/prova-origine')->assertOk();

        $avvisi = $this->avvisi();
        $this->assertEqualsCanonicalizing(['sistema', 'sistema', 'web'], array_column($avvisi, 'origine'));
        $this->assertSame([], array_column($avvisi, 'credenziale'));
        $this->assertFalse(ContestoDiSistema::attivo());
    }

    public function test_contesto_di_sistema_si_chiude_anche_con_un_errore(): void
    {
        try {
            ContestoDiSistema::esegui(function (): void {
                $this->assertTrue(ContestoDiSistema::attivo());
                throw new \RuntimeException('prova');
            });
        } catch (\RuntimeException) {
        }

        $this->assertFalse(ContestoDiSistema::attivo());
    }
}
