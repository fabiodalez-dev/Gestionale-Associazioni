<?php

namespace Tests\Feature\Struttura;

use App\Models\Associazione;
use App\Models\Documento;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Utente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** Eliminando un'associazione spariscono i suoi file, e solo i suoi. */
class FileAssociazioneTest extends TestCase
{
    use RefreshDatabase;

    private Associazione $associazione;

    private Associazione $altra;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('media_private');
        [$this->associazione, $this->altra] = Associazione::factory()->count(2)->create()->all();
    }

    /** @return array{0: string, 1: string} disco e percorso */
    private function documentoSocio(Associazione $associazione): array
    {
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);
        $documento = DocumentoSocio::query()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'nome_file' => 'carta.pdf', 'percorso_file' => '', 'tipo_documento' => 'Altro']);
        $media = $documento->addMedia(UploadedFile::fake()->createWithContent('carta.pdf', 'contenuto'))->toMediaCollection(DocumentoSocio::COLLEZIONE_FILE);
        $documento->forceFill(['percorso_file' => $media->getPathRelativeToRoot()])->save();
        // Anche quello nel cestino è un file dell'associazione
        $documento->delete();

        return [$media->disk, $media->getPathRelativeToRoot()];
    }

    private function vecchio(Associazione $associazione, string $percorso): void
    {
        Storage::disk('local')->put($percorso, 'vecchio');
        Documento::query()->create(['associazione_id' => $associazione->id, 'nome_file' => 'x.pdf', 'percorso_file' => $percorso]);
    }

    private function elimina(): void
    {
        $this->actingAs(Utente::factory()->superAdmin()->create())
            ->delete(route('associazioni.destroy', $this->associazione), ['conferma_nome' => $this->associazione->nome]);
    }

    public function test_i_file_spariscono_e_quelli_di_un_altra_associazione_restano(): void
    {
        [$disco, $suo] = $this->documentoSocio($this->associazione);
        [, $altrui] = $this->documentoSocio($this->altra);
        $logo = $this->associazione->addMedia(UploadedFile::fake()->image('logo.png', 60, 60))->toMediaCollection('logo');
        $logoAltrui = $this->altra->addMedia(UploadedFile::fake()->image('logo.png', 60, 60))->toMediaCollection('logo');
        $this->vecchio($this->associazione, 'documenti/suo.pdf');
        $this->vecchio($this->altra, 'documenti/altrui.pdf');
        $this->vecchio($this->associazione, 'documenti/in-comune.pdf');
        $this->vecchio($this->altra, 'documenti/in-comune.pdf');
        // Percorsi che non sono documenti dell'associazione
        $backup = config('backup.backup.name').'/2027-01-01-02-00-00.zip';
        $this->vecchio($this->associazione, $backup);
        $this->vecchio($this->associazione, 'esportazioni/altra/parte-1.zip');
        Storage::disk($disco)->assertExists($suo);

        $this->elimina();

        $this->assertDatabaseMissing('associazioni', ['id' => $this->associazione->id]);
        Storage::disk($disco)->assertMissing([$suo, dirname($suo)]);
        Storage::disk('public')->assertMissing((string) $logo->id);
        Storage::disk('local')->assertMissing('documenti/suo.pdf');

        Storage::disk($disco)->assertExists($altrui);
        Storage::disk('public')->assertExists($logoAltrui->getPathRelativeToRoot());
        Storage::disk('local')->assertExists(['documenti/altrui.pdf', 'documenti/in-comune.pdf', $backup, 'esportazioni/altra/parte-1.zip']);
        $this->assertDatabaseCount('media', 2);
    }

    public function test_se_l_eliminazione_non_riesce_i_file_restano(): void
    {
        [$disco, $suo] = $this->documentoSocio($this->associazione);
        $logo = $this->associazione->addMedia(UploadedFile::fake()->image('logo.png', 60, 60))->toMediaCollection('logo');
        Storage::disk('local')->put('discussioni/'.$this->associazione->id.'/1/mare.jpg', 'foto');
        Associazione::deleted(fn () => throw new RuntimeException('Database occupato'));

        $this->elimina();

        $this->assertDatabaseHas('associazioni', ['id' => $this->associazione->id]);
        Storage::disk($disco)->assertExists($suo);
        Storage::disk('public')->assertExists($logo->getPathRelativeToRoot());
        Storage::disk('local')->assertExists('discussioni/'.$this->associazione->id.'/1/mare.jpg');
        $this->assertDatabaseCount('media', 2);
    }
}
