<?php

namespace Tests\Feature\Operations;

use App\Health\RiferimentiOrfaniCheck;
use App\Models\Associazione;
use App\Models\GruppoDinamico;
use App\Models\Sede;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Health\Enums\Status;
use Tests\TestCase;

/**
 * Issue #63: check di salute sui riferimenti a dati eliminati.
 */
class RiferimentiOrfaniCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_avviso_con_i_conteggi_per_tipo(): void
    {
        $associazione = Associazione::factory()->create();
        $this->assertSame(Status::ok()->value, RiferimentiOrfaniCheck::new()->run()->status->value);

        $sede = Sede::create(['associazione_id' => $associazione->id, 'nome' => 'Padova']);
        GruppoDinamico::create(['associazione_id' => $associazione->id, 'nome_gruppo' => 'Padovani', 'filtri_json' => ['sede_id' => $sede->id]]);
        $sede->delete();

        $risultato = RiferimentiOrfaniCheck::new()->run();

        $this->assertSame(Status::warning()->value, $risultato->status->value);
        $this->assertSame(1, $risultato->meta['gruppi_dinamici']);
        $this->assertSame(1, $risultato->meta['totale']);
    }
}
