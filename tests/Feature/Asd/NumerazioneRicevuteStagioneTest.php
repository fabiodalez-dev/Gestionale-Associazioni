<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Pagamenti\RicevutaService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\View;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 9 — numerazione delle ricevute con la stagione sportiva:
 * la serie segue l'anno solare del pagamento e la stagione della quota
 * resta l'anno di riferimento stampato. Senza stagione la numerazione e il
 * PDF restano quelli di prima.
 */
class NumerazioneRicevuteStagioneTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->travelTo('2027-03-15 09:00:00');

        $this->associazione = Associazione::factory()->create(['nome' => 'Polisportiva Prova']);
        $this->socio = Socio::factory()->create(['associazione_id' => $this->associazione->id]);
    }

    private function aStagione(): void
    {
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 9]);
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE]);
    }

    private function ricevuta(int $anno, string $pagata): Ricevuta
    {
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id,
            'socio_id' => $this->socio->id,
            'anno' => $anno,
            'importo' => 80,
            'tipo' => 'Quota Associativa',
            'data_scadenza' => '2027-12-31',
            'data_pagamento' => $pagata,
            'metodo_pagamento' => 'contanti',
        ]);
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertNotNull($ricevuta);

        return $ricevuta->refresh();
    }

    private function html(Ricevuta $ricevuta): string
    {
        $dati = null;
        View::composer('email-conferme.ricevuta-pdf', function ($view) use (&$dati): void {
            $dati ??= $view->getData();
        });
        app(RicevutaService::class)->pdfContent($ricevuta->fresh());
        $this->assertIsArray($dati);

        return view('email-conferme.ricevuta-pdf', $dati)->render();
    }

    public function test_con_la_stagione_la_serie_segue_l_anno_del_pagamento(): void
    {
        $this->aStagione();

        // Stagione 2026/27 pagata a dicembre 2026 e a marzo 2027
        $dicembre = $this->ricevuta(2026, '2026-12-20');
        $marzo = $this->ricevuta(2026, '2027-03-10');
        // Stagione 2027/28 pagata in anticipo a marzo 2027: stessa serie
        $anticipo = $this->ricevuta(2027, '2027-03-12');

        $this->assertSame([1, 2026, '2026/27'], [$dicembre->numero, $dicembre->anno, $dicembre->anno_riferimento]);
        $this->assertSame([1, 2027, '2026/27'], [$marzo->numero, $marzo->anno, $marzo->anno_riferimento]);
        $this->assertSame([2, 2027, '2027/28'], [$anticipo->numero, $anticipo->anno, $anticipo->anno_riferimento]);
        $this->assertSame('1/2027', $marzo->numero_completo);

        $html = $this->html($marzo);
        $this->assertStringContainsString('Ricevuta di pagamento n. 1/2027', $html);
        $this->assertStringContainsString('<tr><th>Anno di riferimento</th><td>2026/27</td></tr>', $html);
    }

    public function test_senza_stagione_resta_l_anno_della_quota(): void
    {
        // Modalità ASD accesa ma tesseramento ad anno solare
        $this->attivaAsd($this->associazione);

        $ricevuta = $this->ricevuta(2026, '2027-01-05');

        $this->assertSame([1, 2026, null], [$ricevuta->numero, $ricevuta->anno, $ricevuta->anno_riferimento]);
        $html = $this->html($ricevuta);
        $this->assertStringContainsString('Ricevuta di pagamento n. 1/2026', $html);
        $this->assertStringContainsString('<tr><th>Anno di riferimento</th><td>2026</td></tr>', $html);
    }

    public function test_stagione_salvata_con_la_modalita_spenta_non_cambia_la_numerazione(): void
    {
        $this->aStagione();
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $ricevuta = $this->ricevuta(2026, '2027-03-10');

        $this->assertSame([2026, null], [$ricevuta->anno, $ricevuta->anno_riferimento]);
    }

    public function test_nessuna_lettura_non_bloccante_tra_la_quota_e_il_contatore(): void
    {
        $this->aStagione();
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'anno' => 2026,
            'importo' => 80, 'tipo' => 'Quota Associativa', 'data_scadenza' => '2027-12-31',
            'data_pagamento' => '2027-03-10', 'metodo_pagamento' => 'contanti',
        ]);

        // Su MariaDB con innodb_snapshot_isolation una lettura normale prima
        // del lock del contatore fisserebbe lo snapshot (errore 1020)
        $query = [];
        Event::listen(TransactionBeginning::class, function () use (&$query): void {
            $query[] = 'BEGIN';
        });
        DB::listen(function ($evento) use (&$query): void {
            $query[] = strtolower($evento->sql);
        });
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota);
        $this->assertSame([2027, '2026/27'], [$ricevuta->anno, $ricevuta->anno_riferimento]);

        $inizio = array_search('BEGIN', $query, true);
        $this->assertIsInt($inizio);
        $primaDelContatore = [];
        foreach (array_slice($query, $inizio + 1) as $sql) {
            if (str_contains($sql, 'ricevuta_counters')) {
                break;
            }
            $primaDelContatore[] = $sql;
        }
        // Solo la rilettura della quota (bloccata) prima del contatore
        $this->assertCount(1, $primaDelContatore, implode("\n", $primaDelContatore));
        $this->assertStringContainsString('"quote"', $primaDelContatore[0]);
    }

    public function test_serie_e_dati_fiscali_dalla_stessa_lettura_della_modalita(): void
    {
        $this->aStagione();
        $this->associazione->asdFisco()->aggiorna(['ricevuta_piede' => 'ASD Polisportiva Prova']);
        $quota = Quota::factory()->create([
            'associazione_id' => $this->associazione->id, 'socio_id' => $this->socio->id, 'anno' => 2026,
            'importo' => 80, 'tipo' => 'Quota Associativa', 'data_scadenza' => '2027-12-31',
            'data_pagamento' => '2027-03-10', 'metodo_pagamento' => 'contanti',
        ]);

        // La modalità si spegne mentre la ricevuta si sta emettendo
        $spenta = false;
        Event::listen(TransactionBeginning::class, function () use (&$spenta): void {
            if (! $spenta) {
                $spenta = true;
                Associazione::query()->find($this->associazione->id)->asd()->aggiorna(['attiva' => false]);
            }
        });
        $ricevuta = app(RicevutaService::class)->emettiPerQuota($quota)->refresh();

        // Tutta con la modalità letta all'inizio: serie della stagione e dati fiscali
        $this->assertTrue($spenta);
        $this->assertSame([2027, '2026/27'], [$ricevuta->anno, $ricevuta->anno_riferimento]);
        $this->assertSame('ASD Polisportiva Prova', $ricevuta->piede);
    }

    public function test_schema_dell_installer(): void
    {
        $schema = (string) file_get_contents(database_path('installer/schema.sql'));

        $this->assertStringContainsString('`anno_riferimento` varchar(9) COLLATE utf8mb4_unicode_ci DEFAULT NULL', $schema);
        $this->assertStringContainsString("('2026_12_15_100200_add_anno_riferimento_to_ricevute', 1)", $schema);
    }
}
