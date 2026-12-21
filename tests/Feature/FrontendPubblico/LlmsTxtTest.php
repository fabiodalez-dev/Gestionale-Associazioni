<?php

namespace Tests\Feature\FrontendPubblico;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * llms.txt della piattaforma e del mini-sito (issue #42).
 */
class LlmsTxtTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create([
            'nome' => 'Circolo Lettori',
            'slug' => 'circolo-lettori',
            'frontend_pubblico_attivo' => true,
            'iscrizioni_socio_aperte' => true,
            'descrizione_pubblica' => "<p>Gruppo di <em>lettura</em>\ne scambio libri.</p>",
            'citta' => 'Bologna',
            'provincia' => 'BO',
        ]);
    }

    private function evento(array $attributi = [], ?Associazione $associazione = null): Evento
    {
        return Evento::factory()->pubblicato()->create(array_merge([
            'associazione_id' => ($associazione ?? $this->associazione)->id,
            'data_evento' => now()->addDays(5),
        ], $attributi));
    }

    private function testo(string $uri): string
    {
        $response = $this->get($uri)->assertOk();
        $this->assertSame('text/markdown; charset=UTF-8', $response->headers->get('Content-Type'));

        return (string) $response->getContent();
    }

    public function test_llms_dell_associazione_con_dati_eventi_e_iscrizione(): void
    {
        $evento = $this->evento(['titolo' => 'Incontro con l\'autore', 'luogo' => 'Biblioteca']);

        $md = $this->testo('/a/circolo-lettori/llms.txt');

        $this->assertStringStartsWith("# Circolo Lettori\n", $md);
        $this->assertStringContainsString('> Gruppo di lettura e scambio libri.', $md);
        $this->assertStringContainsString('Bologna (BO)', $md);
        $this->assertStringContainsString('## Come iscriversi', $md);
        $this->assertStringContainsString('[Diventa socio]('.route('pubblico.iscriviti', 'circolo-lettori').')', $md);
        $this->assertStringContainsString('## Prossimi eventi', $md);
        $this->assertStringContainsString(
            '- [Incontro con l\'autore]('.route('pubblico.eventi.show', ['circolo-lettori', $evento->id]).'): '.$evento->data_evento->format('d/m/Y H:i').', Biblioteca',
            $md
        );
        $this->assertStringContainsString('## Pagine', $md);
        $this->assertStringContainsString('[Calendario iCalendar]('.route('pubblico.calendario.ics', 'circolo-lettori').')', $md);
    }

    public function test_iscrizioni_chiuse_non_linkano_il_modulo(): void
    {
        $this->associazione->update(['iscrizioni_socio_aperte' => false]);

        $md = $this->testo('/a/circolo-lettori/llms.txt');

        $this->assertStringNotContainsString(route('pubblico.iscriviti', 'circolo-lettori'), $md);
        $this->assertStringContainsString('iscrizioni dei nuovi soci al momento sono chiuse', $md);
        $this->assertStringContainsString(route('pubblico.registrazione', 'circolo-lettori'), $md);
    }

    public function test_esclude_bozze_archiviati_passati_solo_soci_e_altri_tenant(): void
    {
        $this->evento(['titolo' => 'Evento visibile']);
        $this->evento(['titolo' => 'Evento in bozza', 'stato_pubblicazione' => Evento::STATO_BOZZA]);
        $this->evento(['titolo' => 'Evento archiviato', 'stato_pubblicazione' => Evento::STATO_ARCHIVIATO]);
        $this->evento(['titolo' => 'Evento passato', 'data_evento' => now()->subDay()]);
        $this->evento(['titolo' => 'Evento solo soci', 'solo_soci' => true]);

        $altra = Associazione::factory()->create(['slug' => 'altro', 'frontend_pubblico_attivo' => true]);
        $this->evento(['titolo' => 'Evento altrui'], $altra);

        $md = $this->testo('/a/circolo-lettori/llms.txt');

        $this->assertStringContainsString('Evento visibile', $md);
        foreach (['Evento in bozza', 'Evento archiviato', 'Evento passato', 'Evento solo soci', 'Evento altrui'] as $escluso) {
            $this->assertStringNotContainsString($escluso, $md);
        }
    }

    public function test_escape_di_parentesi_quadre_e_a_capo(): void
    {
        $this->evento(['titolo' => "Serata [speciale]\n## Titolo finto", 'luogo' => "Sala\nB"]);

        $md = $this->testo('/a/circolo-lettori/llms.txt');

        $this->assertStringContainsString('- [Serata \\[speciale\\] ## Titolo finto](', $md);
        $this->assertStringContainsString(', Sala B', $md);
        $this->assertStringNotContainsString("\n## Titolo finto", $md);
    }

    public function test_404_per_slug_inesistente_frontend_spento_o_associazione_sospesa(): void
    {
        $this->get('/a/non-esiste/llms.txt')->assertNotFound();

        $this->associazione->update(['frontend_pubblico_attivo' => false]);
        $this->get('/a/circolo-lettori/llms.txt')->assertNotFound();

        $this->associazione->update(['frontend_pubblico_attivo' => true, 'attiva' => false]);
        $this->get('/a/circolo-lettori/llms.txt')->assertNotFound();
    }

    public function test_llms_di_piattaforma_elenca_solo_le_associazioni_visibili(): void
    {
        Associazione::factory()->create(['nome' => 'Zeta Sospesa', 'slug' => 'zeta', 'attiva' => false, 'frontend_pubblico_attivo' => true]);
        Associazione::factory()->create(['nome' => 'Beta Senza Sito', 'slug' => 'beta', 'frontend_pubblico_attivo' => false]);
        Associazione::factory()->create(['nome' => 'Alfa [Aperta]', 'slug' => 'alfa', 'frontend_pubblico_attivo' => true]);

        $md = $this->testo('/llms.txt');

        $this->assertStringStartsWith('# '.config('app.name')."\n", $md);
        $this->assertStringContainsString('## Associazioni', $md);
        $this->assertStringContainsString('- [Alfa \\[Aperta\\]]('.route('pubblico.home.show', 'alfa').')', $md);
        $this->assertStringContainsString('- [Circolo Lettori]('.route('pubblico.home.show', 'circolo-lettori').'): Gruppo di lettura e scambio libri.', $md);
        $this->assertStringContainsString(route('pubblico.llms', 'circolo-lettori'), $md);
        $this->assertStringNotContainsString('Zeta Sospesa', $md);
        $this->assertStringNotContainsString('Beta Senza Sito', $md);

        // Ordine per nome
        $this->assertLessThan(strpos($md, 'Circolo Lettori'), strpos($md, 'Alfa'));
    }

    public function test_llms_di_piattaforma_non_dipende_dal_tenant_dello_staff_loggato(): void
    {
        $altra = Associazione::factory()->create(['nome' => 'Altra', 'slug' => 'altra', 'frontend_pubblico_attivo' => true]);
        $staff = Utente::factory()->create(['associazione_id' => $altra->id]);

        $md = (string) $this->actingAs($staff)->get('/llms.txt')->assertOk()->getContent();

        $this->assertStringContainsString('Circolo Lettori', $md);
        $this->assertStringContainsString('Altra', $md);
    }
}
