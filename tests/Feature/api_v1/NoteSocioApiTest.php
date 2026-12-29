<?php

namespace Tests\Feature\api_v1;

use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\NotaSocio;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\WebhookConsegna;
use App\Models\WebhookUscita;
use App\Services\Privacy\DatiPersonali;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Note interne del socio via API v1 (#327). */
class NoteSocioApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->associazione = Associazione::factory()->create();
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->chiave('prova', ['soci.note:read', 'soci.note:write'], 'n8n');
    }

    /** @param list<string> $permessi */
    private function chiave(string $segreto, array $permessi, string $nome): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => $segreto, 'nome' => $nome, 'permessi' => $permessi, 'attiva' => true]);
    }

    /** @param array<string, mixed> $dati */
    private function scrivi(array $dati, string $chiave = 'prova', ?Socio $socio = null): TestResponse
    {
        return $this->postJson('/api/v1/soci/'.($socio ?? $this->socio)->id.'/note', $dati, ['X-API-Key' => $chiave]);
    }

    private function leggi(string $query = '', string $chiave = 'prova', ?Socio $socio = null): TestResponse
    {
        return $this->getJson('/api/v1/soci/'.($socio ?? $this->socio)->id.'/note'.$query, ['X-API-Key' => $chiave]);
    }

    public function test_si_aggiunge_una_nota_senza_toccare_le_altre(): void
    {
        WebhookUscita::create(['associazione_id' => $this->associazione->id, 'nome' => 'n8n', 'url' => 'https://hooks.example.com/x', 'segreto' => 'prova', 'eventi' => ['socio.aggiornato']]);
        $vecchia = NotaSocio::factory()->create(['socio_id' => $this->socio->id, 'testo' => 'Della segreteria', 'fissata' => false, 'autore_id' => null]);

        $this->travel(1)->minutes();
        $nota = $this->scrivi(['testo' => "  Prima riga\nSeconda\x07  ", 'fissata' => true])->assertCreated()->json('nota');

        $this->assertSame(["Prima riga\nSeconda", true, 'Chiave API «n8n»'], [$nota['testo'], $nota['fissata'], $nota['autore']]);
        $this->assertSame('Della segreteria', $vecchia->refresh()->testo);
        // Non è una modifica del socio: chi ascolta i webhook non riparte
        $this->assertSame(0, WebhookConsegna::query()->withoutGlobalScopes()->count());
        $salvata = NotaSocio::query()->withoutGlobalScopes()->findOrFail($nota['id']);
        $this->assertSame([$this->associazione->id, null, 'chiave API «n8n»'], [$salvata->associazione_id, $salvata->autore_id, $salvata->autore_etichetta]);
    }

    public function test_elenco_a_pagine_nell_ordine_della_scheda(): void
    {
        foreach ([['Vecchia fissata', true], ['Di mezzo', false], ['Ultima', false]] as [$testo, $fissata]) {
            $this->travel(1)->minutes();
            $this->scrivi(['testo' => $testo, 'fissata' => $fissata])->assertCreated();
        }

        $this->leggi()->assertOk()->assertJsonPath('total', 3)->assertJsonPath('note.*.testo', ['Vecchia fissata', 'Ultima', 'Di mezzo']);
        $this->leggi('?limit=2&page=2')->assertJsonPath('note.*.testo', ['Di mezzo']);
    }

    public function test_testi_non_validi(): void
    {
        foreach ([[], ['testo' => ''], ['testo' => "  \x07 "], ['testo' => str_repeat('a', 5001)], ['testo' => ['x']], ['testo' => 'x', 'fissata' => 'forse'], ['testo' => 'x', 'fissata' => null]] as $dati) {
            $this->scrivi($dati)->assertStatus(400);
        }
        $this->scrivi(['testo' => str_repeat('à', 5000)])->assertCreated()->assertJsonPath('nota.fissata', false);
        $this->assertSame(1, NotaSocio::query()->withoutGlobalScopes()->count());
    }

    public function test_con_un_token_si_vede_che_non_e_scritta_a_mano(): void
    {
        $utente = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id, 'nome' => 'Rita', 'cognome' => 'Blu']);
        $token = ['Authorization' => 'Bearer '.$utente->createToken('n8n', ['soci.note:read', 'soci.note:write'])->plainTextToken];

        $this->postJson('/api/v1/soci/'.$this->socio->id.'/note', ['testo' => 'Ciao'], $token)->assertCreated()->assertJsonPath('nota.autore', 'Rita Blu (token «n8n»)');
        $this->getJson('/api/v1/soci/'.$this->socio->id.'/note', $token)->assertOk()->assertJsonPath('note.0.autore', 'Rita Blu (token «n8n»)');
        $this->assertSame($utente->id, NotaSocio::query()->withoutGlobalScopes()->sole()->autore_id);

        // Nella copia dei dati personali l'autore c'è, anche per le chiavi
        $this->scrivi(['testo' => 'Dalla chiave'])->assertCreated();
        $this->assertEqualsCanonicalizing(['Rita Blu (token «n8n»)', 'Chiave API «n8n»'], array_column(array_filter(app(DatiPersonali::class)->socio($this->socio->refresh())['note_interne'], fn (array $n): bool => $n['tipo'] === 'Nota della segreteria'), 'autore'));
    }

    public function test_un_nome_lungo_non_fa_fallire_la_nota(): void
    {
        $this->chiave('lunga', ['soci.note:write'], str_repeat('à', 255));

        $this->scrivi(['testo' => 'Ciao'], 'lunga')->assertCreated();

        $this->assertLessThanOrEqual(150, mb_strlen((string) NotaSocio::query()->withoutGlobalScopes()->sole()->autore_etichetta));
    }

    public function test_soci_non_raggiungibili(): void
    {
        $altrui = Socio::factory()->create(['associazione_id' => Associazione::factory()->create()->id]);
        $this->scrivi(['testo' => 'x'], socio: $altrui)->assertNotFound();
        $this->leggi(socio: $altrui)->assertNotFound();

        $this->socio->forceFill(['stato' => Socio::STATO_RADIATO, 'dati_ridotti_il' => now()])->saveQuietly();
        $this->scrivi(['testo' => 'x'])->assertStatus(409)->assertJsonPath('code', 'data_reduced');
        $this->assertSame(0, NotaSocio::query()->withoutGlobalScopes()->count());
    }

    public function test_permessi_e_sede(): void
    {
        $this->chiave('soci', ['soci:read', 'soci:write', 'soci.note:read'], 'Soci');
        $this->leggi(chiave: 'soci')->assertOk();
        $this->scrivi(['testo' => 'x'], 'soci')->assertForbidden();

        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Centro']);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->sedi()->sync([$sede->id]);
        $utente->forceFill(['limitato_sedi' => true])->save();
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['soci.note:read', 'soci.note:write'])->plainTextToken];
        $this->postJson('/api/v1/soci/'.$this->socio->id.'/note', ['testo' => 'x'], $token)->assertNotFound();
        $this->socio->forceFill(['sede_id' => $sede->id])->save();
        $this->postJson('/api/v1/soci/'.$this->socio->id.'/note', ['testo' => 'x'], $token)->assertCreated();
    }

    public function test_la_documentazione_descrive_l_elenco(): void
    {
        $this->scrivi(['testo' => 'Prova'])->assertCreated();

        $this->assertDocumentata('/soci/{id}/note', 'note', (array) $this->leggi()->assertOk()->json(), ['page', 'limit']);
    }
}
