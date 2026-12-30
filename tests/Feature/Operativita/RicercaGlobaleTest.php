<?php

namespace Tests\Feature\Operativita;

use App\Models\Associazione;
use App\Models\Documento;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Services\Tessere\TesseraQrService;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * f.1 — Ricerca globale (command palette ⌘K): endpoint JSON throttled e
 * tenant-scoped con risultati raggruppati (soci via Scout, LIKE per il
 * resto, catalogo pagine admin).
 */
class RicercaGlobaleTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create([
            'associazione_id' => $this->associazione->id,
        ]);
    }

    /**
     * @return list<string>
     */
    private function nomiGruppi(array $json): array
    {
        return array_column($json['gruppi'], 'gruppo');
    }

    public function test_richiede_autenticazione(): void
    {
        $this->get('/ricerca-globale?q=rossi')->assertRedirect('/login');
    }

    public function test_query_troppo_corta_restituisce_nessun_gruppo(): void
    {
        $response = $this->actingAs($this->admin)->getJson('/ricerca-globale?q=a');

        $response->assertOk()->assertExactJson(['query' => 'a', 'gruppi' => []]);
    }

    public function test_trova_i_soci_del_tenant_per_cognome(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario',
            'cognome' => 'Rossini',
        ]);

        $response = $this->actingAs($this->admin)->getJson('/ricerca-globale?q=Rossini');

        $response->assertOk();
        $gruppi = collect($response->json('gruppi'));
        $soci = $gruppi->firstWhere('gruppo', 'Soci');

        $this->assertNotNull($soci);
        $this->assertSame('Rossini Mario', $soci['risultati'][0]['titolo']);
        $this->assertStringContainsString("/soci/{$socio->id}", $soci['risultati'][0]['url']);
    }

    public function test_non_trova_i_soci_di_un_altro_tenant(): void
    {
        $altra = Associazione::factory()->create();
        Socio::factory()->create([
            'associazione_id' => $altra->id,
            'nome' => 'Estraneo',
            'cognome' => 'Verdolini',
        ]);

        $response = $this->actingAs($this->admin)->getJson('/ricerca-globale?q=Verdolini');

        $response->assertOk();
        $this->assertNotContains('Soci', $this->nomiGruppi($response->json()));
    }

    public function test_trova_eventi_prenotazioni_e_documenti(): void
    {
        $evento = Evento::factory()->create([
            'associazione_id' => $this->associazione->id,
            'titolo' => 'Cena sociale di primavera',
        ]);
        $prenotazione = Prenotazione::factory()->confermata()->create([
            'evento_id' => $evento->id,
            'codice' => 'PRN-ZZZ999',
        ]);
        Documento::create([
            'associazione_id' => $this->associazione->id,
            'nome_file' => 'statuto-aggiornato.pdf',
            'percorso_file' => 'documenti/statuto-aggiornato.pdf',
        ]);

        $eventi = collect($this->actingAs($this->admin)->getJson('/ricerca-globale?q=primavera')->json('gruppi'))
            ->firstWhere('gruppo', 'Eventi');
        $this->assertNotNull($eventi);
        $this->assertSame('Cena sociale di primavera', $eventi['risultati'][0]['titolo']);

        $prenotazioni = collect($this->actingAs($this->admin)->getJson('/ricerca-globale?q=ZZZ999')->json('gruppi'))
            ->firstWhere('gruppo', 'Prenotazioni');
        $this->assertNotNull($prenotazioni);
        $this->assertSame('PRN-ZZZ999', $prenotazioni['risultati'][0]['titolo']);
        $this->assertStringContainsString("/eventi/{$evento->id}/prenotazioni", $prenotazioni['risultati'][0]['url']);

        $documenti = collect($this->actingAs($this->admin)->getJson('/ricerca-globale?q=statuto')->json('gruppi'))
            ->firstWhere('gruppo', 'Documenti');
        $this->assertNotNull($documenti);
        $this->assertSame('statuto-aggiornato.pdf', $documenti['risultati'][0]['titolo']);
    }

    public function test_trova_le_pagine_admin_per_titolo_e_keyword(): void
    {
        $this->seed(RolesSeeder::class);
        $this->admin->syncRoles([Utente::RUOLO_ADMIN_ASSOCIAZIONE]);
        $response = $this->actingAs($this->admin)->getJson('/ricerca-globale?q=tessere');

        $pagine = collect($response->json('gruppi'))->firstWhere('gruppo', 'Pagine');

        $this->assertNotNull($pagine);
        $this->assertContains('Tessere', array_column($pagine['risultati'], 'titolo'));
    }

    public function test_endpoint_throttled(): void
    {
        $route = app('router')->getRoutes()->getByName('ricerca-globale');

        $this->assertNotNull($route);
        $this->assertContains('throttle:30,1', $route->middleware());
    }

    /**
     * @return list<string>
     */
    private function titoliSoci(string $q, ?Utente $utente = null): array
    {
        $response = $this->actingAs($utente ?? $this->admin)
            ->getJson('/ricerca-globale?q='.urlencode($q))
            ->assertOk();

        $soci = collect($response->json('gruppi'))->firstWhere('gruppo', 'Soci');

        return $soci === null ? [] : array_column($soci['risultati'], 'titolo');
    }

    public function test_tre_formati_di_telefono_trovano_lo_stesso_socio(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Lucia',
            'cognome' => 'Telefonini',
            'telefono' => '+39 333 123 4567',
        ]);

        $this->assertSame('3331234567', $socio->fresh()->telefono_normalizzato);

        foreach (['333 12 34 567', '+393331234567', '3331234567'] as $formato) {
            $this->assertSame(['Telefonini Lucia'], $this->titoliSoci($formato), $formato);
        }
    }

    public function test_parte_del_numero_con_il_prefisso_internazionale_trova_il_socio(): void
    {
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Lucia',
            'cognome' => 'Telefonini',
            'telefono' => '3331234567',
        ]);
        // Fisso breve salvato con il prefisso
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Marco',
            'cognome' => 'Fissi',
            'telefono' => '+39 06 12345',
        ]);

        $this->assertSame(['Telefonini Lucia'], $this->titoliSoci('+39 333 1234'));
        $this->assertSame(['Fissi Marco'], $this->titoliSoci('06 12345'));
    }

    public function test_il_telefono_normalizzato_segue_le_modifiche(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'telefono' => '333 1234567',
        ]);

        $socio->update(['telefono' => '0039 347 7654321']);
        $this->assertSame('3477654321', $socio->fresh()->telefono_normalizzato);

        $socio->update(['telefono' => null]);
        $this->assertNull($socio->fresh()->telefono_normalizzato);
    }

    public function test_trova_il_socio_per_numero_di_tessera(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Piero',
            'cognome' => 'Tesserati',
        ]);
        Tessera::factory()->create(['socio_id' => $socio->id, 'numero_tessera' => 'T-2026-0042']);

        $this->assertSame(['Tesserati Piero'], $this->titoliSoci('T-2026-0042'));
    }

    public function test_trova_il_socio_dall_url_del_qr(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Quirino',
            'cognome' => 'Scansionati',
        ]);
        $tessera = Tessera::factory()->create(['socio_id' => $socio->id]);

        $url = app(TesseraQrService::class)->verificationUrl($tessera);

        $this->assertSame(['Scansionati Quirino'], $this->titoliSoci($url));
    }

    public function test_url_del_qr_di_una_tessera_di_altro_tenant_non_trova_nulla(): void
    {
        $altra = Associazione::factory()->create();
        $estraneo = Socio::factory()->create(['associazione_id' => $altra->id, 'cognome' => 'Forestieri']);
        $tessera = Tessera::factory()->create(['socio_id' => $estraneo->id]);

        $url = app(TesseraQrService::class)->verificationUrl($tessera);

        $this->assertSame([], $this->titoliSoci($url));
    }

    public function test_trova_il_socio_per_codice_fiscale_parziale_in_minuscolo(): void
    {
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Carla',
            'cognome' => 'Fiscali',
            'codice_fiscale' => 'FSCCRL80A41H501Z',
        ]);

        $this->assertSame(['Fiscali Carla'], $this->titoliSoci('crl80a41'));
    }

    public function test_la_corrispondenza_esatta_compare_prima_delle_parziali(): void
    {
        // Per cognome verrebbe prima "Abate" (parziale sul numero socio)
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Anna',
            'cognome' => 'Abate',
            'numero_socio' => 'S1200',
        ]);
        Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Zeno',
            'cognome' => 'Zanetti',
            'numero_socio' => '1200',
        ]);

        $this->assertSame(['Zanetti Zeno', 'Abate Anna'], $this->titoliSoci('1200'));
    }

    public function test_un_socio_fuori_sede_non_viene_restituito(): void
    {
        $padova = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $vicenza = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Vicenza']);

        $responsabile = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $responsabile->assegnaSedi([$padova->id]);

        Socio::factory()->create([
            'associazione_id' => $this->associazione->id, 'sede_id' => $padova->id,
            'nome' => 'Dora', 'cognome' => 'Perimetrali', 'telefono' => '3471112222',
        ]);
        $fuori = Socio::factory()->create([
            'associazione_id' => $this->associazione->id, 'sede_id' => $vicenza->id,
            'nome' => 'Fabio', 'cognome' => 'Perimetrali', 'telefono' => '3471112222',
            'numero_socio' => 'FUORI-77',
        ]);
        Tessera::factory()->create(['socio_id' => $fuori->id, 'numero_tessera' => 'TV-0077']);

        $this->assertSame(['Perimetrali Dora'], $this->titoliSoci('Perimetrali', $responsabile));
        $this->assertSame(['Perimetrali Dora'], $this->titoliSoci('+39 347 111 2222', $responsabile));
        $this->assertSame([], $this->titoliSoci('FUORI-77', $responsabile));
        $this->assertSame([], $this->titoliSoci('TV-0077', $responsabile));
    }

    public function test_prenotazione_di_altro_tenant_non_visibile(): void
    {
        $altra = Associazione::factory()->create();
        $eventoAltrui = Evento::factory()->create(['associazione_id' => $altra->id]);
        Prenotazione::factory()->confermata()->create([
            'evento_id' => $eventoAltrui->id,
            'codice' => 'PRN-ALTRUI1',
        ]);

        $response = $this->actingAs($this->admin)->getJson('/ricerca-globale?q=ALTRUI1');

        $this->assertNotContains('Prenotazioni', $this->nomiGruppi($response->json()));
    }
}
