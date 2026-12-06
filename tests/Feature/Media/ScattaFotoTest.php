<?php

namespace Tests\Feature\Media;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Progetto;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pulsante "Scatta" (#72, partials/scatta-foto) accanto agli input file di
 * foto e documenti: input nascosto accept="image/*" capture="environment"
 * collegato all'input principale, che resta senza capture.
 */
class ScattaFotoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesSeeder::class);
        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->admin->assignRole('admin_associazione');
    }

    public function test_scheda_socio_foto_e_documento(): void
    {
        $socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);

        $html = $this->actingAs($this->admin)->get(route('soci.show', $socio))->assertOk()->getContent();

        $this->assertScatta((string) $html, 'foto');
        $this->assertScatta((string) $html, 'doc_file');
    }

    public function test_documenti(): void
    {
        $html = $this->actingAs($this->admin)->get(route('documenti.index'))->assertOk()->getContent();

        $this->assertScatta((string) $html, 'document_file');
    }

    public function test_documenti_socio(): void
    {
        $html = $this->actingAs($this->admin)->get(route('documenti-socio.index'))->assertOk()->getContent();

        $this->assertScatta((string) $html, 'document_file_socio');
    }

    public function test_allegati(): void
    {
        $progetto = Progetto::factory()->create(['associazione_id' => $this->associazione->id]);

        $html = $this->actingAs($this->admin)->get(route('allegati.index', ['progetti', $progetto->id]))->assertOk()->getContent();

        $this->assertScatta((string) $html, 'allegato-file');
    }

    public function test_galleria_evento(): void
    {
        $evento = Evento::factory()->create(['associazione_id' => $this->associazione->id]);

        $html = $this->actingAs($this->admin)->get(route('eventi.galleria.index', $evento))->assertOk()->getContent();

        $this->assertScatta((string) $html, 'galleria-foto');
        $this->assertMatchesRegularExpression('/<input[^>]*id="galleria-foto"[^>]*multiple/s', (string) $html);
    }

    /**
     * Input "Scatta" collegato all'id e input principale senza capture.
     */
    private function assertScatta(string $html, string $id): void
    {
        $this->assertMatchesRegularExpression(
            '/<input[^>]*accept="image\/\*"[^>]*capture="environment"[^>]*data-scatta-per="'.preg_quote($id, '/').'"/s',
            $html,
            "Manca il pulsante Scatta per #{$id}",
        );

        $this->assertSame(1, preg_match('/<input[^>]*\bid="'.preg_quote($id, '/').'"[^>]*>/s', $html, $principale), "Manca l'input #{$id}");
        $this->assertStringNotContainsString('capture=', $principale[0], "L'input principale #{$id} non deve avere capture");
        $this->assertStringContainsString('type="file"', $principale[0]);
    }
}
