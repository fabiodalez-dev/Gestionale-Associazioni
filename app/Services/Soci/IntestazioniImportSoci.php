<?php

namespace App\Services\Soci;

/**
 * Riconoscimento delle intestazioni del file di import soci.
 *
 * normalizza() riduce un'intestazione a una chiave confrontabile senza
 * dipendere dal locale del processo (niente iconv/setlocale): BOM tolto,
 * minuscolo multibyte, accenti tolti con una mappa esplicita, spazi e
 * punteggiatura eliminati. suggerisci() propone per ogni colonna un campo
 * standard (via sinonimi IT/EN) o un campo personalizzato del tenant.
 */
class IntestazioniImportSoci
{
    /** Prefisso del valore di mappatura per i campi personalizzati. */
    public const PREFISSO_CAMPO_PERSONALIZZATO = 'cp:';

    /** Campi standard importabili, con etichetta per la pagina di mappatura. */
    public const CAMPI = [
        'nome' => 'Nome',
        'cognome' => 'Cognome',
        'email' => 'Email',
        'codice_fiscale' => 'Codice fiscale',
        'telefono' => 'Telefono',
        'data_nascita' => 'Data di nascita',
        'sesso' => 'Sesso',
        'luogo_nascita' => 'Luogo di nascita',
        'provincia_nascita' => 'Provincia di nascita',
        'data_iscrizione' => 'Data di iscrizione',
        'stato' => 'Stato',
        'numero_socio' => 'Numero socio',
        'indirizzo' => 'Indirizzo',
        'citta' => 'Città',
        'provincia' => 'Provincia',
        'cap' => 'CAP',
        'note' => 'Note',
    ];

    /** Campi che la mappatura deve sempre coprire. */
    public const CAMPI_OBBLIGATORI = ['nome', 'cognome'];

    /** Ne serve almeno uno, per riconoscere il socio alla prossima importazione. */
    public const CAMPI_IDENTIFICATIVI = ['email', 'codice_fiscale', 'numero_socio'];

    /**
     * Sinonimi IT/EN per ogni campo standard, scritti in chiaro:
     * vengono confrontati dopo normalizza().
     */
    public const SINONIMI = [
        'nome' => ['nome', 'nome socio', 'first name', 'firstname', 'given name', 'name'],
        'cognome' => ['cognome', 'surname', 'last name', 'lastname', 'family name'],
        'email' => ['email', 'e-mail', 'mail', 'indirizzo email', 'posta elettronica', 'email address'],
        'codice_fiscale' => ['codice fiscale', 'codice_fiscale', 'c.f.', 'cf', 'cod. fiscale', 'cod fisc', 'tax code', 'fiscal code', 'tax id'],
        'telefono' => ['telefono', 'tel', 'tel.', 'cellulare', 'cell', 'cell.', 'mobile', 'phone', 'phone number', 'numero di telefono'],
        'data_nascita' => ['data di nascita', 'data_nascita', 'data nascita', 'nato il', 'birth date', 'birthdate', 'date of birth', 'dob'],
        'sesso' => ['sesso', 'genere', 'gender', 'sex'],
        'luogo_nascita' => ['luogo di nascita', 'luogo_nascita', 'luogo nascita', 'comune di nascita', 'comune nascita', 'nato a', 'place of birth', 'birthplace', 'birth place'],
        'provincia_nascita' => ['provincia di nascita', 'provincia_nascita', 'provincia nascita', 'prov. di nascita', 'prov nascita', 'prov di nascita', 'province of birth'],
        'data_iscrizione' => ['data di iscrizione', 'data_iscrizione', 'data iscrizione', 'iscritto il', 'membership date', 'join date', 'joined', 'registration date'],
        'stato' => ['stato', 'stato socio', 'status'],
        'numero_socio' => ['numero socio', 'numero_socio', 'n. socio', 'n socio', 'nr socio', 'n. tessera socio', 'member number', 'membership number', 'member id'],
        'indirizzo' => ['indirizzo', 'via', 'residenza', 'address', 'street'],
        'citta' => ['città', 'citta', 'comune', 'località', 'city', 'town'],
        'provincia' => ['provincia', 'prov', 'prov.', 'province', 'county', 'state'],
        'cap' => ['cap', 'c.a.p.', 'codice postale', 'zip', 'zip code', 'postal code', 'postcode'],
        'note' => ['note', 'annotazioni', 'osservazioni', 'notes', 'comments'],
    ];

    /**
     * Mappa esplicita per togliere gli accenti: nessuna dipendenza da
     * locale o estensioni, il risultato è lo stesso su ogni server.
     */
    private const ACCENTI = [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
        'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'ý' => 'y', 'ÿ' => 'y', 'ß' => 'ss', 'œ' => 'oe', 'æ' => 'ae',
    ];

    /** @var array<string, string>|null chiave normalizzata => campo standard */
    private ?array $indiceSinonimi = null;

    public function normalizza(mixed $intestazione): string
    {
        $testo = (string) $intestazione;

        // BOM UTF-8 (tipico della prima cella dei CSV salvati da Excel)
        if (str_starts_with($testo, "\u{FEFF}")) {
            $testo = substr($testo, 3);
        }

        $testo = mb_strtolower($testo, 'UTF-8');
        $testo = strtr($testo, self::ACCENTI);

        // Via tutto ciò che non è lettera o cifra ASCII: spazi, punti, trattini, underscore
        return (string) preg_replace('/[^a-z0-9]+/', '', $testo);
    }

    /**
     * Campo standard riconosciuto per un'intestazione, o null.
     */
    public function campoStandard(mixed $intestazione): ?string
    {
        return $this->indiceSinonimi()[$this->normalizza($intestazione)] ?? null;
    }

    /**
     * Proposta di mappatura: indice colonna => campo standard, "cp:<id>"
     * o null (colonna ignorata). I campi standard hanno la precedenza sui
     * personalizzati e ogni campo viene assegnato una sola volta (vince la
     * prima colonna che lo riconosce).
     *
     * @param  array<int, mixed>  $intestazioni
     * @param  iterable<object{id: string, nome_campo: string}>  $campiPersonalizzati
     * @return array<int, string|null>
     */
    public function suggerisci(array $intestazioni, iterable $campiPersonalizzati = []): array
    {
        $proposta = [];
        $assegnati = [];

        // Primo giro: i campi standard
        foreach ($intestazioni as $indice => $intestazione) {
            $campo = $this->campoStandard($intestazione);
            $proposta[$indice] = null;

            if ($campo !== null && ! isset($assegnati[$campo])) {
                $proposta[$indice] = $campo;
                $assegnati[$campo] = true;
            }
        }

        // Secondo giro: i campi personalizzati, per nome, sulle colonne rimaste libere
        $personalizzati = [];
        foreach ($campiPersonalizzati as $campo) {
            $chiave = $this->normalizza($campo->nome_campo);
            if ($chiave !== '' && ! isset($personalizzati[$chiave])) {
                $personalizzati[$chiave] = self::PREFISSO_CAMPO_PERSONALIZZATO.$campo->id;
            }
        }

        foreach ($intestazioni as $indice => $intestazione) {
            if ($proposta[$indice] !== null) {
                continue;
            }

            $valore = $personalizzati[$this->normalizza($intestazione)] ?? null;

            if ($valore !== null && ! isset($assegnati[$valore])) {
                $proposta[$indice] = $valore;
                $assegnati[$valore] = true;
            }
        }

        return $proposta;
    }

    /**
     * @return array<string, string>
     */
    private function indiceSinonimi(): array
    {
        if ($this->indiceSinonimi !== null) {
            return $this->indiceSinonimi;
        }

        $indice = [];
        foreach (self::SINONIMI as $campo => $sinonimi) {
            foreach ([$campo, ...$sinonimi] as $sinonimo) {
                $indice[$this->normalizza($sinonimo)] ??= $campo;
            }
        }

        return $this->indiceSinonimi = $indice;
    }
}
