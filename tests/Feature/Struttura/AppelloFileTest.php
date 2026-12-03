<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Appello dell'assemblea da un file del lettore (issue #66): codici validi,
 * ripetuti, sconosciuti e un socio non attivo, senza doppie scritture su
 * RiunionePartecipante; presenze bloccate e riunioni che non sono assemblee.
 */
class AppelloFileTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->associazione = Associazione::factory()->create();
        $this->admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]);
    }

    public function test_appello_da_file(): void
    {
        $riunione = $this->assemblea();
        $anna = $this->socio(['numero_socio' => 'A-1']);
        $tesseraAnna = Tessera::factory()->create(['socio_id' => $anna->id, 'associazione_id' => $this->associazione->id]);
        $luca = $this->socio(['numero_socio' => 'A-2']);
        $giaPresente = $this->socio(['numero_socio' => 'A-3']);
        $sospeso = Socio::factory()->sospeso()->create(['associazione_id' => $this->associazione->id, 'numero_socio' => 'B-9']);

        $this->actAsAdmin()->post(route('riunioni.aventi-diritto', $riunione));
        RiunionePartecipante::query()->where('socio_id', $giaPresente->id)->firstOrFail()
            ->update(['stato' => RiunionePartecipante::STATO_CONFERMATO, 'presente_at' => now()->subMinutes(5)]);
        $presenteAt = RiunionePartecipante::query()->where('socio_id', $giaPresente->id)->value('presente_at');

        $csv = implode("\n", [
            route('tessere.verifica', $tesseraAnna->id).';x', // 1 registrato
            'A-2;y',                                          // 2 registrato
            ' A-2 ;z',                                        // 3 ripetuto
            strtoupper($tesseraAnna->id).';w',                // 4 ripetuto (stessa tessera della riga 1)
            'A-3',                                            // 5 già presente
            'B-9',                                            // 6 socio non attivo: nessun avente diritto
            'nessuno',                                        // 7 sconosciuto
        ]);

        $this->actAsAdmin()
            ->post(route('riunioni.appello.file', $riunione), ['file' => UploadedFile::fake()->createWithContent('appello.csv', $csv)])
            ->assertRedirect(route('riunioni.appello', $riunione));

        $esito = session('esito_file');
        $this->assertSame([
            'registrato' => 2,
            'gia_registrato' => 1,
            'non_trovato' => 2,
            'non_valido' => 0,
            'ripetuto' => 2,
        ], $esito['conteggi']);
        $this->assertSame([6, 7], array_column($esito['errori'], 'riga'));

        $this->assertTrue(RiunionePartecipante::query()->where('socio_id', $anna->id)->sole()->isPresente());
        $this->assertTrue(RiunionePartecipante::query()->where('socio_id', $luca->id)->sole()->isPresente());
        // Già presente: orario invariato, nessuna nuova riga
        $this->assertEquals($presenteAt, RiunionePartecipante::query()->where('socio_id', $giaPresente->id)->value('presente_at'));
        $this->assertSame(3, RiunionePartecipante::query()->where('riunione_id', $riunione->id)->count());
        $this->assertFalse(RiunionePartecipante::query()->where('socio_id', $sospeso->id)->exists());

        $this->actAsAdmin()->withSession(['esito_file' => $esito])->get(route('riunioni.appello', $riunione))
            ->assertOk()
            ->assertSee('Appello da file')
            ->assertSee('nessuno')
            ->assertSee(route('riunioni.appello.file', $riunione), false);
    }

    public function test_presenze_bloccate_e_riunione_non_assemblea(): void
    {
        $svolta = $this->assemblea(['stato' => Riunione::STATO_SVOLTA]);
        $socio = $this->socio(['numero_socio' => 'A-1']);
        RiunionePartecipante::factory()->create([
            'associazione_id' => $this->associazione->id,
            'riunione_id' => $svolta->id,
            'socio_id' => $socio->id,
            'stato' => RiunionePartecipante::STATO_INVITATO,
        ]);

        $this->actAsAdmin()
            ->post(route('riunioni.appello.file', $svolta), ['file' => UploadedFile::fake()->createWithContent('a.txt', "A-1\n")])
            ->assertRedirect(route('riunioni.appello', $svolta))
            ->assertSessionHas('error');
        $this->assertFalse(RiunionePartecipante::query()->where('riunione_id', $svolta->id)->sole()->isPresente());

        $direttivo = Riunione::factory()->create(['associazione_id' => $this->associazione->id]);
        $this->actAsAdmin()
            ->post(route('riunioni.appello.file', $direttivo), ['file' => UploadedFile::fake()->createWithContent('a.txt', "A-1\n")])
            ->assertNotFound();
    }

    public function test_appello_da_file_di_altra_associazione_non_accessibile(): void
    {
        $riunione = $this->assemblea();
        $altra = Associazione::factory()->create();
        $estraneo = Utente::factory()->adminAssociazione()->create(['associazione_id' => $altra->id]);

        $this->actingAs($estraneo)->withSession(['associazione_id' => $altra->id])
            ->post(route('riunioni.appello.file', $riunione), ['file' => UploadedFile::fake()->createWithContent('a.txt', "A-1\n")])
            ->assertNotFound();
    }

    private function actAsAdmin(): self
    {
        $this->actingAs($this->admin)->withSession(['associazione_id' => $this->associazione->id]);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create(['associazione_id' => $this->associazione->id] + $attributi);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    private function assemblea(array $attributi = []): Riunione
    {
        return Riunione::factory()->assemblea()->create(['associazione_id' => $this->associazione->id] + $attributi);
    }
}
