<?php

namespace Tests\Feature\Asd;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Asd\CertificatiMedici;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\ModalitaAsd;
use Tests\TestCase;

/**
 * Issue #83 — stato del certificato medico: valido, in scadenza, scaduto,
 * mancante, esente; vale il certificato con la scadenza più lontana.
 */
class CertificatiMediciStatoTest extends TestCase
{
    use ModalitaAsd;
    use RefreshDatabase;

    private Associazione $associazione;

    private CertificatiMedici $certificati;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-09 10:00:00');

        $this->associazione = Associazione::factory()->create();
        $this->attivaAsd($this->associazione);
        $this->certificati = app(CertificatiMedici::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function socio(array $attributi = []): Socio
    {
        return Socio::factory()->create($attributi + ['associazione_id' => $this->associazione->id, 'data_nascita' => '1990-05-01']);
    }

    private function stato(Socio $socio): string
    {
        $socio = $socio->fresh();

        return $this->certificati->valuta($socio, $this->certificati->documentoCorrente($socio), $this->associazione->fresh()->asd());
    }

    public function test_i_cinque_stati(): void
    {
        $valido = $this->socio();
        $this->certificato($valido, ['data_scadenza' => '2027-06-30']);

        $inScadenza = $this->socio();
        $this->certificato($inScadenza, ['data_scadenza' => '2027-01-08']); // 30 giorni

        $scaduto = $this->socio();
        $this->certificato($scaduto, ['data_scadenza' => '2026-12-08']);

        $mancante = $this->socio();

        $bambino = $this->socio(['data_nascita' => '2021-01-10']); // 5 anni

        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($valido));
        $this->assertSame(CertificatiMedici::STATO_IN_SCADENZA, $this->stato($inScadenza));
        $this->assertSame(CertificatiMedici::STATO_SCADUTO, $this->stato($scaduto));
        $this->assertSame(CertificatiMedici::STATO_MANCANTE, $this->stato($mancante));
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($bambino));

        // Il giorno della scadenza il certificato vale ancora
        $oggi = $this->socio();
        $this->certificato($oggi, ['data_scadenza' => '2026-12-09']);
        $this->assertSame(CertificatiMedici::STATO_IN_SCADENZA, $this->stato($oggi));
    }

    public function test_l_esenzione_per_eta_segue_l_impostazione(): void
    {
        $bambino = $this->socio(['data_nascita' => '2020-12-10']); // compie 6 anni domani
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($bambino));

        Carbon::setTestNow('2026-12-10 08:00:00');
        $this->assertSame(CertificatiMedici::STATO_MANCANTE, $this->stato($bambino));

        $this->associazione->asd()->aggiorna(['certificato_eta_esenzione' => 0]);
        $piccolo = $this->socio(['data_nascita' => '2025-01-01']);
        $this->assertSame(CertificatiMedici::STATO_MANCANTE, $this->stato($piccolo));
    }

    public function test_vale_il_certificato_con_la_scadenza_piu_lontana_e_il_cestino_non_conta(): void
    {
        $socio = $this->socio();
        $vecchio = $this->certificato($socio, ['data_scadenza' => '2026-11-30']);
        $nuovo = $this->certificato($socio, ['data_scadenza' => '2027-11-30', 'sottotipo' => 'agonistico']);

        $this->assertTrue($this->certificati->documentoCorrente($socio)->is($nuovo));
        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($socio));

        $nuovo->delete();
        $this->assertTrue($this->certificati->documentoCorrente($socio)->is($vecchio));
        $this->assertSame(CertificatiMedici::STATO_SCADUTO, $this->stato($socio));

        // Un altro tipo di documento o un certificato senza scadenza non contano
        $vecchio->delete();
        $this->certificato($socio, ['tipo_documento' => 'documento_identita', 'data_scadenza' => '2030-01-01']);
        $this->certificato($socio, ['data_scadenza' => null]);
        $this->assertNull($this->certificati->documentoCorrente($socio));
        $this->assertSame(CertificatiMedici::STATO_MANCANTE, $this->stato($socio));
    }

    public function test_dichiarazione_di_esenzione_vale_fino_alla_scadenza(): void
    {
        $socio = $this->socio();
        $this->certificato($socio, ['sottotipo' => 'esenzione_under6', 'data_scadenza' => '2027-01-05']);
        $this->assertSame(CertificatiMedici::STATO_ESENTE, $this->stato($socio));

        Carbon::setTestNow('2027-01-06 08:00:00');
        $this->assertSame(CertificatiMedici::STATO_SCADUTO, $this->stato($socio));
    }

    public function test_la_finestra_in_scadenza_segue_il_primo_promemoria(): void
    {
        $socio = $this->socio();
        $this->certificato($socio, ['data_scadenza' => '2027-01-28']); // 50 giorni
        $this->assertSame(CertificatiMedici::STATO_VALIDO, $this->stato($socio));

        $this->associazione->asd()->aggiorna(['certificati_promemoria_prima' => [60, 7]]);
        $this->assertSame(CertificatiMedici::STATO_IN_SCADENZA, $this->stato($socio));
    }

    public function test_elenco_e_conteggi_solo_soci_attivi_dell_associazione(): void
    {
        $this->certificato($this->socio(['cognome' => 'Bianchi']), ['data_scadenza' => '2026-01-01']);
        $this->socio(['cognome' => 'Rossi']);
        $this->socio(['cognome' => 'Sospeso', 'stato' => Socio::STATO_SOSPESO]);
        $altra = Associazione::factory()->create();
        Socio::factory()->create(['associazione_id' => $altra->id]);

        $this->actingAs(Utente::factory()->adminAssociazione()->create(['associazione_id' => $this->associazione->id]));
        session(['associazione_id' => $this->associazione->id]);

        $elenco = $this->certificati->elenco($this->associazione->asd());
        $this->assertSame(['Bianchi', 'Rossi'], $elenco->map(fn ($r) => $r->socio->cognome)->all());
        $conteggi = $this->certificati->conteggi($elenco);
        $this->assertSame(1, $conteggi[CertificatiMedici::STATO_SCADUTO]);
        $this->assertSame(1, $conteggi[CertificatiMedici::STATO_MANCANTE]);
        $this->assertSame(0, $conteggi[CertificatiMedici::STATO_VALIDO]);
    }
}
