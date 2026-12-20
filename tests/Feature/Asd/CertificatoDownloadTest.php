<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 1 — il certificato medico è un dato sanitario: si scarica
 * solo con l'accesso ai documenti, anche per un ruolo personalizzato che
 * vede i soci. Gli altri documenti del socio restano scaricabili come prima.
 */
class CertificatoDownloadTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    public function test_download_del_certificato_richiede_l_accesso_ai_documenti(): void
    {
        $this->seed(RolesSeeder::class);
        Storage::fake('local');

        $associazione = Associazione::factory()->create();
        $this->attivaAsd($associazione);
        $admin = Utente::factory()->adminAssociazione()->create(['associazione_id' => $associazione->id]);
        $admin->assignRole('admin_associazione');

        $socio = Socio::factory()->create(['associazione_id' => $associazione->id, 'stato' => Socio::STATO_ATTIVO]);
        $certificato = $this->certificato($socio);
        Storage::disk('local')->put($certificato->percorso_file, 'pdf');
        $altro = DocumentoSocio::withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'nome_file' => 'privacy.pdf',
            'percorso_file' => 'documenti-soci/test/privacy.pdf', 'tipo_documento' => 'altro',
        ]);
        Storage::disk('local')->put($altro->percorso_file, 'pdf');

        $lettore = Utente::factory()->operatore()->create(['associazione_id' => $associazione->id]);
        $lettore->syncRoles([]);
        $lettore->givePermissionTo(['soci.view']);
        $come = fn (Utente $u) => $this->actingAs($u)->withSession(['associazione_id' => $associazione->id]);

        $come($lettore)->get(route('soci.documenti.download', [$socio, $certificato]))->assertForbidden();
        $come($lettore)->get(route('soci.documenti.download', [$socio, $altro]))->assertOk();
        $come($lettore)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertDontSee(route('soci.documenti.download', [$socio, $certificato]), false)
            ->assertSee(route('soci.documenti.download', [$socio, $altro]), false);

        $come($admin)->get(route('soci.documenti.download', [$socio, $certificato]))->assertOk();
        $come($admin)->get(route('soci.show', [$socio, 'tab' => 'documenti']))->assertOk()
            ->assertSee(route('soci.documenti.download', [$socio, $certificato]), false);
    }
}
