<?php

namespace Tests\Feature\Eventi;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** PDF nella pagina pubblica dell'evento (#291). */
class DocumentiEventoTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    private Evento $evento;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_private');
        $this->associazione = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
        $this->evento = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);
    }

    protected function tearDown(): void
    {
        app()->forgetInstance('tenant.pubblico');
        parent::tearDown();
    }

    private function pdf(string $nome = 'Regolamento uscita.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nome, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF");
    }

    private function carica(UploadedFile ...$file): int
    {
        $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => $file])->assertSessionHasNoErrors()->assertRedirect(route('eventi.galleria.index', $this->evento));

        return (int) $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->last()->id;
    }

    private function pubblico(int $media, ?Evento $evento = null, ?Associazione $associazione = null): string
    {
        return route('pubblico.eventi.documenti.apri', ['associazione' => ($associazione ?? $this->associazione)->slug, 'evento' => ($evento ?? $this->evento)->id, 'media' => $media]);
    }

    public function test_si_carica_e_si_apre_dalla_pagina_pubblica(): void
    {
        $media = $this->carica($this->pdf());
        $this->get(route('eventi.galleria.index', $this->evento))->assertOk()->assertSee('Regolamento uscita.pdf');
        $this->get(route('eventi.documenti.apri', [$this->evento, $media]))->assertOk();

        auth()->logout();
        $this->get(route('pubblico.eventi.show', ['associazione' => $this->associazione->slug, 'evento' => $this->evento->id]))->assertOk()
            ->assertSee('Regolamento uscita.pdf')->assertSee($this->pubblico($media), false);
        $risposta = $this->get($this->pubblico($media))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('%PDF', $risposta->streamedContent());
        $this->assertStringContainsString('inline', (string) $risposta->headers->get('Content-Disposition'));
        $this->assertStringContainsString("script-src 'none'", (string) $risposta->headers->get('Content-Security-Policy'));
    }

    public function test_se_manca_il_file_la_pagina_non_c_e(): void
    {
        $media = $this->carica($this->pdf());
        Storage::disk('media_private')->delete($this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI)->sole()->getPathRelativeToRoot());
        $this->get($this->pubblico($media))->assertNotFound();
        $this->get(route('eventi.documenti.apri', [$this->evento, $media]))->assertNotFound();
    }

    public function test_solo_se_pubblicato_e_solo_i_suoi(): void
    {
        $media = $this->carica($this->pdf());
        $altra = Associazione::factory()->create(['frontend_pubblico_attivo' => true]);
        $this->get($this->pubblico($media, associazione: $altra))->assertNotFound();
        app()->forgetInstance('tenant.pubblico');
        $altro = Evento::factory()->create(['associazione_id' => $this->associazione->id, 'stato_pubblicazione' => Evento::STATO_PUBBLICATO]);
        $this->get($this->pubblico($media, $altro))->assertNotFound();
        // Una foto non passa da qui
        $foto = $this->evento->addMedia(UploadedFile::fake()->image('foto.jpg'))->toMediaCollection(Evento::COLLEZIONE_GALLERIA);
        $this->get($this->pubblico((int) $foto->id))->assertNotFound();

        foreach ([Evento::STATO_BOZZA, Evento::STATO_ARCHIVIATO] as $stato) {
            $this->evento->update(['stato_pubblicazione' => $stato]);
            $this->get($this->pubblico($media))->assertNotFound();
        }
    }

    public function test_solo_pdf_e_non_piu_di_dieci(): void
    {
        $carica = fn (array $file) => $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => $file]);
        $carica([])->assertSessionHasErrors('documenti');
        // Un file vero: quelli finti di Laravel dicono il tipo dal nome, non dal contenuto
        $finto = (string) tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($finto, '<html><script>alert(1)</script></html>');
        $carica([new UploadedFile($finto, 'finto.pdf', 'application/pdf', null, true)])->assertSessionHasErrors('documenti.0');
        $carica([UploadedFile::fake()->image('foto.jpg')])->assertSessionHasErrors('documenti.0');
        $carica(array_map(fn (int $i) => $this->pdf("$i.pdf"), range(1, 9)))->assertSessionHasNoErrors();
        $carica([$this->pdf('a.pdf'), $this->pdf('b.pdf')])->assertSessionHasErrors('documenti');
        $this->assertCount(9, $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));
    }

    public function test_si_elimina_e_servono_i_permessi(): void
    {
        $media = $this->carica($this->pdf());
        $this->seed(RolesSeeder::class);
        $this->admin->syncRoles(['admin_associazione']);
        $senza = Utente::factory()->operatore()->create(['associazione_id' => $this->associazione->id]);
        $senza->syncRoles(['revisore']);
        $this->actingAs($senza);
        $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => [$this->pdf()]])->assertForbidden();
        $this->delete(route('eventi.documenti.destroy', [$this->evento, $media]))->assertForbidden();
        $this->get(route('eventi.documenti.apri', [$this->evento, $media]))->assertForbidden();

        $this->actingAs($this->admin)->delete(route('eventi.documenti.destroy', [$this->evento, $media]))->assertSessionHas('success');
        $this->assertCount(0, $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));
        $this->get($this->pubblico($media))->assertNotFound();
    }

    public function test_dieci_documenti_si_l_undicesimo_no(): void
    {
        $invia = fn (int $quanti) => $this->post(route('eventi.documenti.store', $this->evento), ['documenti' => array_map(fn (int $i): UploadedFile => $this->pdf("Doc {$i}.pdf"), range(1, $quanti))]);
        $invia(1)->assertSessionHas('success', 'Documento caricato.');
        $invia(9)->assertSessionHasNoErrors()->assertSessionHas('success', '9 documenti caricati.');
        $invia(1)->assertSessionHasErrors(['documenti' => 'Un evento può avere al massimo 10 documenti.']);
        $this->assertCount(10, $this->evento->fresh()->getMedia(Evento::COLLEZIONE_DOCUMENTI));
    }
}
