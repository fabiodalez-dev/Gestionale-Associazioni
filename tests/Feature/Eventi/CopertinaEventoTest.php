<?php

namespace Tests\Feature\Eventi;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use App\Services\FrontendPubblico\DatiStrutturati;
use App\Support\Media\RiduciImmagine;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * L'immagine di copertina si carica nel gestionale; quella di un altro sito
 * non si accetta e, se c'era già, non si mostra (#467).
 */
class CopertinaEventoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create(['attiva' => true, 'frontend_pubblico_attivo' => true, 'slug' => 'circolo-prova']);
        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]));
    }

    private function senzaPermessi(): Utente
    {
        $this->seed(RolesSeeder::class);
        $utente = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $utente->syncRoles([]);

        return $utente->fresh();
    }

    /** @param  array<model-property<Evento>, mixed>  $dati */
    private function evento(array $dati = []): Evento
    {
        return Evento::factory()->pubblicato()->create($dati + ['associazione_id' => $this->associazione->id, 'titolo' => 'Gita', 'data_evento' => now()->addDays(10)]);
    }

    private function foto(string $nome = 'locandina.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($nome, 2400, 1200);
    }

    public function test_si_carica_si_cambia_e_si_toglie(): void
    {
        $this->post(route('eventi.store'), ['titolo' => 'Festa', 'data_evento' => now()->addDays(5)->format('Y-m-d\TH:i'), 'copertina' => $this->foto()])->assertSessionHasNoErrors();
        $evento = Evento::query()->where('titolo', 'Festa')->sole();
        $media = $evento->getFirstMedia(Evento::COLLEZIONE_COPERTINA);
        Storage::disk('public')->assertExists($media->getPathRelativeToRoot());
        $this->assertStringStartsWith('evento-', $media->file_name);
        $this->assertSame(RiduciImmagine::LATO_MASSIMO, getimagesize($media->getPath())[0]);
        $this->assertSame($evento->immagine_url, $evento->copertina());

        // Senza un file nuovo resta quella di prima
        $base = ['titolo' => 'Festa', 'data_evento' => $evento->data_evento->format('Y-m-d\TH:i')];
        $this->put(route('eventi.update', $evento), $base)->assertSessionHasNoErrors();
        $this->assertSame($media->id, $evento->fresh()->getFirstMedia(Evento::COLLEZIONE_COPERTINA)->id);

        // Una nuova prende il posto della vecchia, anche con «togli» segnato
        $this->put(route('eventi.update', $evento), $base + ['copertina' => $this->foto('altra.png'), 'togli_copertina' => '1'])->assertSessionHasNoErrors();
        $nuova = $evento->fresh()->getMedia(Evento::COLLEZIONE_COPERTINA)->sole();
        $this->assertNotSame($media->id, $nuova->id);
        Storage::disk('public')->assertMissing($media->getPathRelativeToRoot());

        $this->put(route('eventi.update', $evento), $base + ['togli_copertina' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([null, null], [$evento->fresh()->copertina(), $evento->fresh()->immagine_url]);
        Storage::disk('public')->assertMissing($nuova->getPathRelativeToRoot());
    }

    public function test_un_file_che_non_e_un_immagine_o_e_troppo_grande_si_rifiuta(): void
    {
        $evento = $this->evento();
        $base = ['titolo' => 'Gita', 'data_evento' => $evento->data_evento->format('Y-m-d\TH:i')];
        foreach ([UploadedFile::fake()->create('programma.pdf', 20, 'application/pdf'), UploadedFile::fake()->image('larga.jpg', 7001, 10), $this->foto()->size(6000)] as $file) {
            $this->put(route('eventi.update', $evento), $base + ['copertina' => $file])->assertSessionHasErrors('copertina');
        }
        $this->assertNull($evento->fresh()->copertina());
    }

    public function test_l_immagine_di_un_altro_sito_non_si_mostra_piu(): void
    {
        $esterna = 'https://foto.example/gita.jpg';
        $evento = $this->evento(['immagine_url' => $esterna]);
        $this->assertNull($evento->copertina());
        $this->assertStringNotContainsString('foto.example', (string) json_encode(app(DatiStrutturati::class)->evento($evento, $associazione = $this->associazione)));
        foreach ([route('pubblico.home.show', $associazione->slug), route('pubblico.eventi.index', $associazione->slug), route('pubblico.eventi.show', ['associazione' => $associazione->slug, 'evento' => $evento->id])] as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('Gita')->assertDontSee('foto.example');
        }

        // Il modulo lo spiega, e il resto dell'evento si salva lo stesso
        $this->get(route('eventi.index', ['edit' => $evento->id]))->assertOk()->assertSee('era indicata con un indirizzo')->assertSee('Togli l\'immagine', false);
        $this->put(route('eventi.update', $evento), ['titolo' => 'Gita al lago', 'data_evento' => $evento->data_evento->format('Y-m-d\TH:i'), 'immagine_url' => 'https://altro.example/x.jpg'])->assertSessionHasNoErrors();
        $this->assertSame(['Gita al lago', $esterna], [$evento->fresh()->titolo, $evento->fresh()->immagine_url]);
    }

    public function test_quella_caricata_si_vede_sul_sito(): void
    {
        $evento = $this->evento();
        $this->put(route('eventi.update', $evento), ['titolo' => 'Gita', 'data_evento' => $evento->data_evento->format('Y-m-d\TH:i'), 'copertina' => $this->foto()])->assertSessionHasNoErrors();
        $indirizzo = (string) $evento->fresh()->copertina();
        $slug = $this->associazione->slug;
        foreach ([route('pubblico.home.show', $slug), route('pubblico.eventi.index', $slug)] as $pagina) {
            $this->get($pagina)->assertOk()->assertSee('<img src="'.$indirizzo.'"', false);
        }
        $this->get(route('pubblico.eventi.show', ['associazione' => $slug, 'evento' => $evento->id]))->assertOk()
            ->assertSee('<img src="'.$indirizzo.'"', false)->assertSee('<meta property="og:image" content="'.$indirizzo.'">', false);
    }

    /** Ogni data ha la sua copia: eliminarne una per sempre non toglie l'immagine alle altre. */
    public function test_in_una_serie_ogni_data_ha_la_sua_copia(): void
    {
        $inizio = now()->addDays(3)->setTime(18, 0);
        $this->post(route('eventi-ricorrenti.store'), [
            'titolo' => 'Prove', 'data_evento' => $inizio->format('Y-m-d\TH:i'), 'frequenza' => 'settimanale', 'fino_al' => $inizio->copy()->addDays(15)->toDateString(), 'copertina' => $this->foto(),
        ])->assertSessionHasNoErrors();
        $date = Evento::query()->where('titolo', 'Prove')->orderBy('data_evento')->get();
        $this->assertCount(3, $date);
        $this->assertCount(3, $date->map(fn (Evento $e) => $e->copertina())->filter()->unique());

        $prima = $date->shift();
        $percorso = $prima->getFirstMedia(Evento::COLLEZIONE_COPERTINA)->getPathRelativeToRoot();
        $prima->forceDelete();
        Storage::disk('public')->assertMissing($percorso);
        foreach ($date as $evento) {
            Storage::disk('public')->assertExists($evento->getFirstMedia(Evento::COLLEZIONE_COPERTINA)->getPathRelativeToRoot());
        }

        // Dalla pagina della serie si cambia o si toglie a tutte
        $serie = ['titolo' => 'Prove', 'stato_pubblicazione' => 'pubblicato', 'prezzo' => '0', 'iscrizioni_aperte' => '1', 'richiede_approvazione' => '0', 'solo_soci' => '0'];
        $this->get(route('eventi.serie.show', $date[0]))->assertOk()->assertSee('name="copertina"', false);
        $vecchie = $date->map(fn (Evento $e) => $e->copertina())->all();
        $this->put(route('eventi.serie.update', $date[0]), $serie + ['copertina' => $this->foto()])->assertSessionHasNoErrors();
        $nuove = $date->map(fn (Evento $e) => $e->fresh()->copertina())->filter()->all();
        $this->assertCount(2, array_diff($nuove, $vecchie));
        $this->put(route('eventi.serie.update', $date[0]), $serie + ['togli_copertina' => '1'])->assertSessionHasNoErrors();
        $this->assertSame([null, null], $date->map(fn (Evento $e) => $e->fresh()->copertina())->values()->all());
    }

    public function test_chi_non_puo_cambiare_l_evento_non_carica_niente(): void
    {
        $evento = $this->evento();
        $dati = ['titolo' => 'Gita', 'data_evento' => $evento->data_evento->format('Y-m-d\TH:i')];
        $this->actingAs($this->senzaPermessi());
        $this->put(route('eventi.update', $evento), $dati + ['copertina' => $this->foto()])->assertForbidden();
        $this->post(route('eventi.store'), $dati + ['copertina' => $this->foto()])->assertForbidden();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
