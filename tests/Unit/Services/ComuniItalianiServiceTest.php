<?php

namespace Tests\Unit\Services;

use App\Console\Commands\ComuniAggiorna;
use App\Services\Sistema\ComuniItalianiService;
use PHPUnit\Framework\TestCase;

/**
 * Issue #60: ricerca dei comuni per CAP, per nome e per codice catastale su un
 * dataset di prova con la stessa struttura di resources/data/comuni.json.
 */
class ComuniItalianiServiceTest extends TestCase
{
    private string $percorso;

    private ComuniItalianiService $servizio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->percorso = tempnam(sys_get_temp_dir(), 'comuni').'.json';
        file_put_contents($this->percorso, json_encode([
            ['nome' => 'Agliè', 'sigla' => 'TO', 'codice_catastale' => 'A074', 'cap' => ['10011']],
            ['nome' => 'Bologna', 'sigla' => 'BO', 'codice_catastale' => 'A944', 'cap' => ['40121', '40122', '40141']],
            ['nome' => "Sant'Agata Bolognese", 'sigla' => 'BO', 'codice_catastale' => 'I191', 'cap' => ['40019']],
            ['nome' => 'Castel di Casio', 'sigla' => 'BO', 'codice_catastale' => 'C075', 'cap' => ['40030']],
            ['nome' => 'Camugnano', 'sigla' => 'BO', 'codice_catastale' => 'B572', 'cap' => ['40032', '40030']],
            ['nome' => 'Forlì', 'sigla' => 'FC', 'codice_catastale' => 'D704', 'cap' => ['47121', '47122']],
        ], JSON_UNESCAPED_UNICODE));

        $this->servizio = new ComuniItalianiService($this->percorso);
    }

    protected function tearDown(): void
    {
        @unlink($this->percorso);
        parent::tearDown();
    }

    public function test_cap_con_un_solo_comune(): void
    {
        $this->assertSame([['nome' => 'Agliè', 'sigla' => 'TO', 'cap_unico' => true]], $this->servizio->perCap('10011'));
    }

    public function test_cap_con_piu_comuni(): void
    {
        $comuni = $this->servizio->perCap('40030');

        $this->assertSame(['Castel di Casio', 'Camugnano'], array_column($comuni, 'nome'));
        $this->assertSame([true, false], array_column($comuni, 'cap_unico'));
    }

    public function test_comune_con_piu_cap(): void
    {
        $this->assertSame('Bologna', $this->servizio->perCap('40141')[0]['nome']);
        $this->assertFalse($this->servizio->perCap('40141')[0]['cap_unico']);
        $this->assertSame(['40121', '40122', '40141'], $this->servizio->cerca('bologna')[0]['cap']);
    }

    public function test_ricerca_senza_accenti_e_apostrofi(): void
    {
        $this->assertSame('Forlì', $this->servizio->cerca('FORLI')[0]['nome']);
        $this->assertSame('Agliè', $this->servizio->cerca('aglie')[0]['nome']);
        $this->assertSame("Sant'Agata Bolognese", $this->servizio->cerca('sant agata')[0]['nome']);
        $this->assertSame("Sant'Agata Bolognese", $this->servizio->cerca('Sant’Agata')[0]['nome']);
        // prima chi inizia con il testo, poi chi lo contiene
        $this->assertSame(['Bologna', "Sant'Agata Bolognese"], array_column($this->servizio->cerca('bolog'), 'nome'));
    }

    public function test_cap_non_valido_o_sconosciuto(): void
    {
        $this->assertSame([], $this->servizio->perCap('4012'));
        $this->assertSame([], $this->servizio->perCap('abcde'));
        $this->assertSame([], $this->servizio->perCap('99999'));
        $this->assertSame([], $this->servizio->cerca('b'));
    }

    public function test_per_codice_catastale(): void
    {
        $this->assertSame('Forlì', $this->servizio->perCodiceCatastale('d704')['nome']);
        $this->assertNull($this->servizio->perCodiceCatastale('Z999'));
    }

    public function test_espansione_dei_cap_del_comando(): void
    {
        $this->assertSame(['00118', '00119', '00120'], ComuniAggiorna::cap('00118-00120'));
        $this->assertSame(['40121', '40122'], ComuniAggiorna::cap('40121; 40122 x'));
    }
}
