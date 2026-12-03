<?php

namespace Tests\Feature\Importazioni;

use App\Models\Associazione;
use App\Models\Importazione;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use Database\Seeders\RolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Concerns\ImportaSoci;
use Tests\TestCase;

/**
 * Permessi dell'import soci e dello storico delle importazioni: soci.create
 * per importare, soci.update per cambiare i soci esistenti, storico limitato
 * alle proprie importazioni per chi lavora solo su alcune sedi.
 */
class ImportAutorizzazioniTest extends TestCase
{
    use ImportaSoci;
    use RefreshDatabase;

    private Associazione $associazione;

    private Utente $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(RolesSeeder::class);

        $this->associazione = Associazione::factory()->create();
        $this->admin = $this->utente([Utente::RUOLO_ADMIN_ASSOCIAZIONE], Utente::RUOLO_ADMIN_ASSOCIAZIONE);
    }

    /**
     * @param  list<string>  $ruoli
     */
    private function utente(array $ruoli, string $ruolo = Utente::RUOLO_OPERATORE): Utente
    {
        $utente = Utente::factory()->create(['associazione_id' => $this->associazione->id, 'ruolo' => $ruolo]);
        $utente->syncRoles($ruoli);

        return $utente;
    }

    private function come(Utente $utente): self
    {
        return $this->actingAs($utente)->withSession(['associazione_id' => $this->associazione->id]);
    }

    /**
     * @param  list<string>  $righe
     */
    private function csv(array $righe): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('soci.csv', implode("\n", $righe));
    }

    private function importazione(Utente $utente, string $tipo = Importazione::TIPO_SOCI): Importazione
    {
        $importazione = new Importazione([
            'tipo' => $tipo, 'nome_file' => 'file-di-'.$utente->id.'.csv', 'righe_lette' => 1,
            'intestazioni' => ['nome'], 'scartate' => 1,
        ]);
        $importazione->associazione_id = $this->associazione->id;
        $importazione->utente_id = $utente->id;
        $importazione->save();

        return $importazione;
    }

    public function test_senza_soci_update_l_import_non_modifica_i_soci_esistenti(): void
    {
        $socio = Socio::factory()->create([
            'associazione_id' => $this->associazione->id,
            'nome' => 'Mario', 'cognome' => 'Rossi', 'email' => 'mario@example.com', 'citta' => 'Roma',
        ]);

        Role::findOrCreate('solo_inserimento', 'web')->syncPermissions(['soci.view', 'soci.create']);
        $inserimento = $this->utente(['solo_inserimento']);

        $this->come($inserimento)->importaSoci($this->csv([
            'nome,cognome,email,citta',
            'Mario,Rossi,mario@example.com,Milano',
            'Mario,Rossi,mario@example.com,Roma',
            'Anna,Bianchi,anna@example.com,Torino',
        ]))->assertRedirect(route('soci.import'));

        $report = session('import_report');
        $this->assertSame([1, 0], [$report['creati'], $report['aggiornati']]);
        $this->assertSame([2], array_column($report['errori'], 'riga'));
        $this->assertStringContainsString('Non hai il permesso di modificare', $report['errori'][0]['errori'][0]);
        $this->assertSame('Roma', $socio->fresh()->citta);

        // Con soci.update la stessa riga aggiorna
        $this->come($this->admin)->importaSoci($this->csv([
            'nome,cognome,email,citta',
            'Mario,Rossi,mario@example.com,Milano',
        ]));
        $this->assertSame(1, session('import_report')['aggiornati']);
        $this->assertSame('Milano', $socio->fresh()->citta);
    }

    public function test_senza_soci_create_le_rotte_di_import_e_storico_rispondono_403(): void
    {
        Role::findOrCreate('solo_lettura', 'web')->syncPermissions(['soci.view']);
        $lettore = $this->utente(['solo_lettura']);
        $importazione = $this->importazione($this->admin);
        $token = '9b2c1c7e-0f7a-4c55-9c39-2f5a3c6b1d10';

        $this->come($lettore)->post(route('soci.import.anteprima'), ['token' => $token])->assertForbidden();
        $this->come($lettore)->post(route('soci.import.conferma'), ['token' => $token])->assertForbidden();
        $this->come($lettore)->get(route('importazioni.index'))->assertForbidden();
        $this->come($lettore)->get(route('importazioni.show', $importazione))->assertForbidden();
        $this->come($lettore)->get(route('importazioni.errori-csv', $importazione))->assertForbidden();
    }

    public function test_chi_e_limitato_a_delle_sedi_vede_solo_le_sue_importazioni(): void
    {
        $sede = Sede::create(['associazione_id' => $this->associazione->id, 'nome' => 'Padova']);
        $responsabile = $this->utente([Utente::RUOLO_OPERATORE]);
        $responsabile->assegnaSedi([$sede->id]);
        $this->assertTrue($responsabile->fresh()->limitato_sedi);

        $sua = $this->importazione($responsabile);
        $altrui = $this->importazione($this->admin, Importazione::TIPO_AGGIORNAMENTO_SOCI);

        $this->come($responsabile)->get(route('importazioni.index'))
            ->assertOk()->assertSee($sua->nome_file)->assertDontSee($altrui->nome_file);
        $this->come($responsabile)->get(route('importazioni.show', $sua))->assertOk();
        $this->come($responsabile)->get(route('importazioni.show', $altrui))->assertNotFound();
        $this->come($responsabile)->get(route('importazioni.errori-csv', $altrui))->assertNotFound();

        // Un operatore senza sedi e l'admin vedono tutto lo storico
        $this->come($this->utente([Utente::RUOLO_OPERATORE]))->get(route('importazioni.index'))
            ->assertOk()->assertSee($sua->nome_file)->assertSee($altrui->nome_file);
        $this->come($this->admin)->get(route('importazioni.show', $sua))->assertOk();
    }
}
