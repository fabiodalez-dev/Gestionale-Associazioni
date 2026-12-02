<?php

namespace Tests\Unit\Soci;

use App\Services\Soci\IntestazioniImportSoci;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IntestazioniImportSociTest extends TestCase
{
    private string|false $localePrecedente;

    private IntestazioniImportSoci $servizio;

    protected function setUp(): void
    {
        parent::setUp();

        // Il locale "C" è quello in cui iconv//TRANSLIT perde gli accenti:
        // il riconoscimento non deve dipendere dal locale del processo
        $this->localePrecedente = setlocale(LC_ALL, '0');
        setlocale(LC_ALL, 'C');

        $this->servizio = new IntestazioniImportSoci;
    }

    protected function tearDown(): void
    {
        if ($this->localePrecedente !== false) {
            setlocale(LC_ALL, $this->localePrecedente);
        }

        parent::tearDown();
    }

    public function test_normalizza_toglie_bom_accenti_spazi_e_punteggiatura(): void
    {
        $this->assertSame('cognome', $this->servizio->normalizza("\u{FEFF}Cognome"));
        $this->assertSame('citta', $this->servizio->normalizza('Città'));
        $this->assertSame('citta', $this->servizio->normalizza('CITTÀ'));
        $this->assertSame('localita', $this->servizio->normalizza(' Località '));
        $this->assertSame('cf', $this->servizio->normalizza('C.F.'));
        $this->assertSame('datadinascita', $this->servizio->normalizza('Data di  nascita'));
        $this->assertSame('email', $this->servizio->normalizza('E-Mail'));
        $this->assertSame('numerosocio', $this->servizio->normalizza('numero_socio'));
        $this->assertSame('', $this->servizio->normalizza(null));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function intestazioni(): array
    {
        return [
            'cognome italiano' => ['Cognome', 'cognome'],
            'last name' => ['Last name', 'cognome'],
            'surname' => ['SURNAME', 'cognome'],
            'c.f.' => ['C.F.', 'codice_fiscale'],
            'tax code' => ['Tax code', 'codice_fiscale'],
            'codice fiscale slug' => ['codice_fiscale', 'codice_fiscale'],
            'e-mail' => ['E-mail', 'email'],
            'birth date' => ['Birth date', 'data_nascita'],
            'data di nascita' => ['Data di nascita', 'data_nascita'],
            'città accentata' => ['Città', 'citta'],
            'città maiuscola' => ['CITTÀ', 'citta'],
            'località' => ['Località', 'citta'],
            'cap puntato' => ['C.A.P.', 'cap'],
            'cellulare' => ['Cellulare', 'telefono'],
            'n. socio' => ['N. socio', 'numero_socio'],
            'con bom' => ["\u{FEFF}nome", 'nome'],
        ];
    }

    #[DataProvider('intestazioni')]
    public function test_riconosce_sinonimi_it_en_anche_accentati(string $intestazione, string $atteso): void
    {
        $this->assertSame($atteso, $this->servizio->campoStandard($intestazione));
    }

    public function test_intestazione_sconosciuta_non_riconosciuta(): void
    {
        $this->assertNull($this->servizio->campoStandard('Taglia maglietta'));
        $this->assertNull($this->servizio->campoStandard(''));
    }

    public function test_suggerisci_con_intestazioni_miste_e_campi_personalizzati(): void
    {
        $taglia = (object) ['id' => 'id-taglia', 'nome_campo' => 'Taglia maglietta'];
        $patente = (object) ['id' => 'id-patente', 'nome_campo' => 'Patente'];
        // Un campo personalizzato con il nome di un campo standard non vince mai
        $omonimo = (object) ['id' => 'id-email', 'nome_campo' => 'Email'];

        $proposta = $this->servizio->suggerisci(
            ["\u{FEFF}First name", 'Last name', 'E-mail', 'C.F.', 'Città', 'taglia  MAGLIETTA', 'Colonna ignota', 'Email'],
            [$taglia, $patente, $omonimo],
        );

        $this->assertSame([
            0 => 'nome',
            1 => 'cognome',
            2 => 'email',
            3 => 'codice_fiscale',
            4 => 'citta',
            5 => 'cp:id-taglia',
            6 => null,
            // seconda colonna "Email": il campo standard è già assegnato e il
            // personalizzato omonimo resta libero per lei
            7 => 'cp:id-email',
        ], $proposta);
    }

    public function test_suggerisci_assegna_ogni_campo_una_sola_volta(): void
    {
        $proposta = $this->servizio->suggerisci(['Cognome', 'Surname', 'Last name', 'Nome']);

        $this->assertSame([0 => 'cognome', 1 => null, 2 => null, 3 => 'nome'], $proposta);
    }
}
