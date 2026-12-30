<?php

namespace Tests\Feature\api_v1;

use App\Models\Annuncio;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentazioneApi;
use Tests\TestCase;

/** Annunci e convocazioni letti da un altro sito (#412). */
class AnnunciApiTest extends TestCase
{
    use DocumentazioneApi;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-01 10:00:00');
        $this->associazione = Associazione::factory()->create();
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'prova', 'nome' => 'Sito', 'permessi' => ['annunci:read'], 'attiva' => true]);
    }

    private function leggi(string $percorso, string $chiave = 'prova'): TestResponse
    {
        return $this->getJson('/api/v1/'.$percorso, ['X-API-Key' => $chiave]);
    }

    /** @param array<string, mixed> $dati */
    private function annuncio(string $titolo, array $dati = []): Annuncio
    {
        return Annuncio::factory()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => $titolo, 'pubblicato_dal' => '2026-04-20 09:00:00', 'pubblicato_al' => null, 'solo_soci' => false]);
    }

    public function test_elenco_e_filtro_per_un_sito(): void
    {
        $this->annuncio('Aperto');
        $this->annuncio('Per i soci', ['solo_soci' => true]);
        $this->annuncio('Bozza', ['pubblicato_dal' => null]);
        $this->annuncio('Domani', ['pubblicato_dal' => '2026-05-02 09:00:00']);
        $this->annuncio('Scaduto', ['pubblicato_al' => '2026-04-30 09:00:00']);
        $this->annuncio('Di altri', ['associazione_id' => Associazione::factory()->create()->id]);
        $titoli = fn (string $filtri): array => collect($this->leggi('annunci'.$filtri)->assertOk()->json('annunci'))->pluck('titolo')->sort()->values()->all();

        $this->assertSame(['Aperto', 'Bozza', 'Domani', 'Per i soci', 'Scaduto'], $titoli(''));
        $this->assertSame(['Aperto'], $titoli('?pubblici=1'));
        $this->assertSame(['Aperto'], $titoli('?pubblici=true'));
        $this->assertCount(5, $titoli('?pubblici=0'));
        foreach (['?pubblici=si', '?pubblici[]=1'] as $sbagliato) {
            $this->leggi('annunci'.$sbagliato)->assertStatus(400)->assertJsonPath('code', 'invalid_filter');
        }
        $visibili = collect($this->leggi('annunci')->json('annunci'))->where('pubblicato', true)->pluck('titolo')->sort()->values()->all();
        $this->assertSame(['Aperto', 'Per i soci'], $visibili);
    }

    public function test_una_convocazione_con_i_suoi_dati_e_senza_stili_delle_email(): void
    {
        $annuncio = $this->annuncio('Assemblea', ['tipo' => Annuncio::TIPO_CONVOCAZIONE, 'corpo_html' => '<style>.navbar{display:none}</style><p>Vi aspettiamo</p>', 'data_assemblea' => '2026-06-10 20:30:00', 'luogo_assemblea' => 'Sede', 'ordine_del_giorno' => 'Bilancio']);
        $dati = $this->leggi('annunci/'.$annuncio->id)->assertOk()->json('annuncio');

        $this->assertSame('<p>Vi aspettiamo</p>', $dati['corpo_html']);
        $this->assertSame(['2026-04-20T09:00:00+02:00', '2026-06-10T20:30:00+02:00', 'Sede', 'Bilancio'], [$dati['pubblicato_dal'], $dati['data_assemblea'], $dati['luogo_assemblea'], $dati['ordine_del_giorno']]);
        $this->assertDocumentata('/annunci/{id}', 'annuncio', ['annuncio' => $dati]);
        $this->assertDocumentata('/annunci', 'annunci', (array) $this->leggi('annunci')->json(), ['pubblici', 'associazione_id', 'page', 'limit']);

        $altrui = $this->annuncio('Di altri', ['associazione_id' => Associazione::factory()->create()->id]);
        $this->leggi('annunci/'.$altrui->id)->assertNotFound()->assertJsonPath('code', 'not_found');
        $this->postJson('/api/v1/annunci', [], ['X-API-Key' => 'prova'])->assertStatus(405);
    }

    public function test_serve_il_permesso_e_per_un_token_anche_quello_di_chi_lo_possiede(): void
    {
        ApiKey::create(['associazione_id' => $this->associazione->id, 'api_key' => 'poco', 'nome' => 'Poco', 'permessi' => ['eventi:read'], 'attiva' => true]);
        $this->leggi('annunci', 'poco')->assertForbidden();

        $this->seed(RolesSeeder::class);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([]);
        $token = ['Authorization' => 'Bearer '.$utente->createToken('Mio', ['annunci:read'])->plainTextToken];
        $this->getJson('/api/v1/annunci', $token)->assertForbidden();
        $utente->givePermissionTo('comunicazione.view');
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/annunci', $token)->assertOk();
    }

    /** Aggiornando il programma gli annunci di ieri non devono ripartire tutti. */
    public function test_la_migrazione_segna_gli_annunci_gia_visibili(): void
    {
        $visibile = $this->annuncio('Ieri');
        $futuro = $this->annuncio('Domani', ['pubblicato_dal' => '2026-05-02 09:00:00']);
        $bozza = $this->annuncio('Bozza', ['pubblicato_dal' => null]);

        $migrazione = require database_path('migrations/2026_12_31_170008_add_webhook_inviato_at_to_annunci.php');
        $migrazione->down();
        $migrazione->up();

        $this->assertNotNull($visibile->fresh()->webhook_inviato_at);
        $this->assertNull($futuro->fresh()->webhook_inviato_at);
        $this->assertNull($bozza->fresh()->webhook_inviato_at);
    }
}
