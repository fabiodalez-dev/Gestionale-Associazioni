<?php

namespace Tests\Feature\Sistema;

use App\Console\Commands\ComuniAggiorna;
use Tests\TestCase;

/**
 * Issue #60: CAP dal file IT.txt di GeoNames abbinati ai comuni.
 */
class ComuniAggiornaGeonamesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/geonames_'.uniqid();
        mkdir($this->dir);
        file_put_contents($this->dir.'/comuni.csv', implode("\n", [
            'nome;sigla;codice_catastale',
            'Agliè;TO;A074',
            'Bolzano/Bozen;BZ;A952',
            'Armungia;SU;A419',
            'Barrali;SU;A677',
            'Calliano;AT;B418',
            'Calliano;TN;B419',
            'Pianezza;TO;G696',
            'Isili;SU;E336',
            'Monte Compatri;RM;F477',
            'Paese Nuovo;ZZ;Z999',
        ]));
        $riga = fn (string $cap, string $nome, string $sigla) => implode("\t", ['IT', $cap, $nome, 'Regione', '01', 'Provincia', $sigla, '', '', '45.0', '7.0', '4']);
        file_put_contents($this->dir.'/IT.txt', implode("\n", [
            $riga('10011', 'Agliè', 'TO'),
            $riga('10044', 'Pianezza', 'TO'),
            $riga('39100', 'Bolzano', 'BZ'),
            $riga('09040', 'Armungia', 'CA'),   // provincia cambiata: abbinata per nome
            $riga('09040', 'Barrali', 'CA'),
            $riga('14031', 'Calliano', 'AT'),
            $riga('38060', 'Calliano', 'TN'),
            $riga('00010', 'Frazione Inventata', 'RM'), // frazione: scartata
            $riga('90100', 'Pianezza', 'PA'),   // omonima in altra zona: non sovrascrive
            $riga('08033', 'Isili', 'NU'),      // ex provincia di Nuoro, prefisso diverso da quelli SU
            $riga('00077', 'Montecompatri', 'RM'),
            $riga('00199', 'Paese Nuovo', 'RM'), // provincia senza riscontri: scartata
        ])."\n");
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, list<string>> */
    private function genera(): array
    {
        $this->artisan('app:comuni-aggiorna', [
            '--sorgente' => $this->dir.'/comuni.csv',
            '--geonames' => $this->dir.'/IT.txt',
            '--output' => $this->dir.'/out.json',
        ])->assertSuccessful();

        $comuni = json_decode((string) file_get_contents($this->dir.'/out.json'), true);

        return array_column($comuni, 'cap', 'codice_catastale');
    }

    public function test_i_cap_si_abbinano_per_nome_e_sigla(): void
    {
        $cap = $this->genera();

        $this->assertSame(['10011'], $cap['A074']);
        $this->assertSame(['39100'], $cap['A952']);
        $this->assertSame(['14031'], $cap['B418']);
        $this->assertSame(['38060'], $cap['B419']);
    }

    public function test_provincia_cambiata_abbinata_per_nome_ma_omonime_di_altre_zone_scartate(): void
    {
        $cap = $this->genera();

        $this->assertSame(['09040'], $cap['A419']);
        $this->assertSame(['09040'], $cap['A677']);
        $this->assertSame(['10044'], $cap['G696']);
        $this->assertSame(['08033'], $cap['E336']);
        $this->assertSame([], $cap['Z999']);
    }

    public function test_nomi_scritti_attaccati_o_staccati_si_abbinano(): void
    {
        $this->assertSame(['00077'], $this->genera()['F477']);
    }

    public function test_legge_l_elenco_istat_con_intestazioni_su_piu_righe(): void
    {
        file_put_contents($this->dir.'/comuni.csv', mb_convert_encoding(implode("\r\n", [
            'Codice Regione;"Codice dell\'Unità territoriale sovracomunale '."\n".'(valida a fini statistici)";Denominazione in italiano;Sigla automobilistica;Codice Catastale del comune',
            '01;201;Agliè;TO;A074',
            '01;201;Pianezza;TO;G696',
        ]), 'Windows-1252', 'UTF-8'));

        $cap = $this->genera();

        $this->assertSame(['10011'], $cap['A074']);
        $this->assertSame(['10044'], $cap['G696']);
    }

    public function test_cap_senza_sorgente_parte_dal_dataset_attuale_e_aggiunge_solo_cap(): void
    {
        // Comune nato da fusione, assente da codici-catastali.csv
        file_put_contents($this->dir.'/out.json', json_encode([
            ['nome' => 'Val di Chy', 'sigla' => 'TO', 'codice_catastale' => 'M405', 'cap' => []],
            ['nome' => 'Agliè', 'sigla' => 'TO', 'codice_catastale' => 'A074', 'cap' => ['10011']],
        ]));
        file_put_contents($this->dir.'/cap.csv', "codice_catastale,cap\nM405,10080\n");

        $this->artisan('app:comuni-aggiorna', ['--cap' => $this->dir.'/cap.csv', '--output' => $this->dir.'/out.json'])
            ->assertSuccessful();

        $comuni = json_decode((string) file_get_contents($this->dir.'/out.json'), true);
        $this->assertCount(2, $comuni);
        $perCodice = array_column($comuni, null, 'codice_catastale');
        $this->assertSame(['10080'], $perCodice['M405']['cap']);
        $this->assertSame('TO', $perCodice['M405']['sigla']);
        $this->assertSame(['10011'], $perCodice['A074']['cap']);
    }

    public function test_csv_con_solo_cr_e_righe_vuote_iniziali(): void
    {
        file_put_contents($this->dir.'/comuni.csv', "\r\rnome;sigla;codice_catastale\rAgliè;TO;A074\rAcceglio;CN;A016\r");
        file_put_contents($this->dir.'/cap.csv', "\n\ncodice_catastale,cap\nA074,10011\n");

        $this->artisan('app:comuni-aggiorna', ['--sorgente' => $this->dir.'/comuni.csv', '--cap' => $this->dir.'/cap.csv', '--output' => $this->dir.'/out.json'])
            ->assertSuccessful();

        $perCodice = array_column(json_decode((string) file_get_contents($this->dir.'/out.json'), true), null, 'codice_catastale');
        $this->assertCount(2, $perCodice);
        $this->assertSame(['10011'], $perCodice['A074']['cap']);
    }

    public function test_calliano_monferrato_riceve_il_cap_di_calliano_at(): void
    {
        file_put_contents($this->dir.'/comuni.csv', "nome;sigla;codice_catastale\nCalliano Monferrato;AT;B418\nCalliano;TN;B419\n");
        file_put_contents($this->dir.'/IT.txt', "IT\t14031\tCalliano\tPiemonte\t12\tAsti\tAT\t\t\t45.0\t8.2\t4\n");

        $this->artisan('app:comuni-aggiorna', ['--sorgente' => $this->dir.'/comuni.csv', '--geonames' => $this->dir.'/IT.txt', '--output' => $this->dir.'/out.json'])
            ->assertSuccessful();

        $perCodice = array_column(json_decode((string) file_get_contents($this->dir.'/out.json'), true), null, 'codice_catastale');
        $this->assertSame(['14031'], $perCodice['B418']['cap']);
        $this->assertSame([], $perCodice['B419']['cap']);
    }

    public function test_dataset_senza_comuni_validi_non_viene_sovrascritto(): void
    {
        $contenuto = json_encode([['nome' => 'Agliè', 'sigla' => 'TO', 'cap' => ['10011']]]);
        file_put_contents($this->dir.'/out.json', $contenuto);

        $this->artisan('app:comuni-aggiorna', ['--output' => $this->dir.'/out.json'])->assertFailed();

        $this->assertSame($contenuto, file_get_contents($this->dir.'/out.json'));
    }

    public function test_cap_corretti_sostituiscono_quelli_di_geonames(): void
    {
        file_put_contents($this->dir.'/comuni.csv', "nome;sigla;codice_catastale\nMontecopiolo;RN;F478\n");
        file_put_contents($this->dir.'/IT.txt', "IT\t61014\tMontecopiolo\tMarche\t11\tPesaro e Urbino\tPU\t\t\t43.8\t12.3\t4\n");

        $this->artisan('app:comuni-aggiorna', ['--sorgente' => $this->dir.'/comuni.csv', '--geonames' => $this->dir.'/IT.txt', '--output' => $this->dir.'/out.json'])
            ->assertSuccessful();

        $this->assertSame(['47868'], json_decode((string) file_get_contents($this->dir.'/out.json'), true)[0]['cap']);

        // I CAP dati con --cap restano anche per i comuni corretti
        file_put_contents($this->dir.'/cap.csv', "codice_catastale,cap\nF478,47899\n");
        $this->artisan('app:comuni-aggiorna', ['--cap' => $this->dir.'/cap.csv', '--output' => $this->dir.'/out.json'])
            ->assertSuccessful();
        $this->assertSame(['47868', '47899'], json_decode((string) file_get_contents($this->dir.'/out.json'), true)[0]['cap']);
    }

    public function test_fine_riga_cr_fuori_dalle_virgolette(): void
    {
        $this->assertSame("a;\"x\ry\"\nb;\"p\nq\"\n", ComuniAggiorna::fineRigaCr("a;\"x\ry\"\rb;\"p\nq\"\r"));
        $this->assertSame("a;b\r\nc;d\r\n", ComuniAggiorna::fineRigaCr("a;b\r\nc;d\r\n"));
    }

    public function test_file_non_geonames_viene_rifiutato(): void
    {
        file_put_contents($this->dir.'/IT.txt', "non è un file geonames\n");

        $this->artisan('app:comuni-aggiorna', [
            '--sorgente' => $this->dir.'/comuni.csv',
            '--geonames' => $this->dir.'/IT.txt',
            '--output' => $this->dir.'/out.json',
        ])->assertFailed();
    }
}
