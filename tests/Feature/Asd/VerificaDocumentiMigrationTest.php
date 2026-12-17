<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Socio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Issue #83, fase 5 — la migration della verifica dei documenti segna come
 * verificati i documenti già caricati (verificato_at = created_at): per
 * loro il controllo del certificato al check-in non cambia.
 */
class VerificaDocumentiMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_i_documenti_esistenti_risultano_verificati_alla_data_di_caricamento(): void
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/2026_12_13_100000_add_verifica_to_documenti_socio.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('documenti_socio', 'verificato_at'));

        $associazione = Associazione::factory()->create();
        $socio = Socio::factory()->create(['associazione_id' => $associazione->id]);
        $id = (string) Str::uuid();
        DB::table('documenti_socio')->insert([
            'id' => $id,
            'associazione_id' => $associazione->id,
            'socio_id' => $socio->id,
            'nome_file' => 'certificato.pdf',
            'percorso_file' => 'x/certificato.pdf',
            'tipo_documento' => 'certificato_medico',
            'data_scadenza' => '2027-06-01',
            'created_at' => '2026-03-04 05:06:07',
            'updated_at' => '2026-03-04 05:06:07',
        ]);

        $migration->up();

        $riga = DB::table('documenti_socio')->where('id', $id)->first();
        $this->assertSame('2026-03-04 05:06:07', (string) $riga->verificato_at);
        $this->assertNull($riga->verificato_da);
    }
}
