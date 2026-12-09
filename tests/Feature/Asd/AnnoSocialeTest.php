<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83, fase 2 — anno sociale: anno solare per tutte, stagione
 * sportiva per le ASD con tesseramento a stagione. L'anno della stagione è
 * quello in cui comincia (2026/27 = 2026).
 */
class AnnoSocialeTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    protected function setUp(): void
    {
        parent::setUp();
        $this->associazione = Associazione::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function aStagione(int $mese = 9): AnnoSociale
    {
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => $mese]);
        $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => Tessera::TIPO_SCADENZA_STAGIONE]);

        return AnnoSociale::per($this->associazione->fresh());
    }

    public function test_senza_associazione_e_anno_solare(): void
    {
        $anno = AnnoSociale::per(null);

        $this->assertFalse($anno->stagionale());
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-08-31')));
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-12-31')));
        $this->assertSame('2026-01-01', $anno->inizio(2026)->toDateString());
        $this->assertSame('2026-12-31', $anno->fine(2026)->toDateString());
        $this->assertSame('2026', $anno->etichetta(2026));
        $this->assertSame("l'anno 2026", $anno->conArticolo(2026));
    }

    public function test_la_stagione_cambia_tra_31_agosto_e_1_settembre(): void
    {
        $anno = $this->aStagione();

        $this->assertTrue($anno->stagionale());
        $this->assertSame(2025, $anno->corrente(Carbon::parse('2026-08-31 23:59:59')));
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-09-01 00:00:00')));
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2027-01-15')));
        $this->assertSame('2026-09-01', $anno->inizio(2026)->toDateString());
        $this->assertSame('2027-08-31', $anno->fine(2026)->toDateString());
        $this->assertSame('2026/27', $anno->etichetta(2026));
        $this->assertSame('1999/00', $anno->etichetta(1999));
        $this->assertSame('la stagione 2026/27', $anno->conArticolo(2026));
    }

    public function test_corrente_senza_data_usa_oggi(): void
    {
        $anno = $this->aStagione();

        Carbon::setTestNow('2027-03-10');
        $this->assertSame(2026, $anno->corrente());
    }

    public function test_fine_di_febbraio_negli_anni_bisestili(): void
    {
        $anno = $this->aStagione(3);

        $this->assertSame('2028-02-29', $anno->fine(2027)->toDateString());
        $this->assertSame('2027-02-28', $anno->fine(2026)->toDateString());
    }

    public function test_mese_di_inizio_gennaio_vale_come_anno_solare(): void
    {
        $anno = $this->aStagione(1);

        $this->assertFalse($anno->stagionale());
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-01-01')));
        $this->assertSame('2026-12-31', $anno->fine(2026)->toDateString());
        $this->assertSame('2026', $anno->etichetta(2026));
    }

    public function test_con_la_modalita_asd_spenta_la_stagione_non_conta(): void
    {
        $this->aStagione();
        $this->associazione->asd()->aggiorna(['attiva' => false]);

        $anno = AnnoSociale::per($this->associazione->fresh());

        $this->assertFalse($anno->stagionale());
        $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-10-01')));
    }

    public function test_con_scadenza_solare_o_annuale_la_modalita_asd_non_cambia_l_anno(): void
    {
        $this->attivaAsd($this->associazione);

        foreach ([Tessera::TIPO_SCADENZA_SOLARE, Tessera::TIPO_SCADENZA_ANNUALE] as $tipo) {
            $this->associazione->tesseramento()->aggiorna(['tipo_scadenza_default' => $tipo]);
            $anno = AnnoSociale::per($this->associazione->fresh());

            $this->assertFalse($anno->stagionale(), $tipo);
            $this->assertSame(2026, $anno->corrente(Carbon::parse('2026-10-01')), $tipo);
        }
    }

    public function test_mese_di_inizio_normalizzato(): void
    {
        $this->attivaAsd($this->associazione, ['mese_inizio_stagione' => 13]);
        $this->assertSame(9, $this->associazione->fresh()->asd()->mese_inizio_stagione);

        $this->associazione->asd()->aggiorna(['mese_inizio_stagione' => '7']);
        $this->assertSame(7, $this->associazione->fresh()->asd()->mese_inizio_stagione);
    }
}
