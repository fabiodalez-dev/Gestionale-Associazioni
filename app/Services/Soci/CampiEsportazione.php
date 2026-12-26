<?php

namespace App\Services\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\ModelloEsportazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\TesseramentoSportivo;
use App\Models\Utente;
use App\Services\Tessere\AnnoSociale;
use Carbon\CarbonInterface;

/**
 * Elenco chiuso dei campi che un modello di esportazione può usare. Le schede
 * riservate (minori, infortuni, beneficiari, controlli) non ci sono e non
 * vanno aggiunte.
 */
class CampiEsportazione
{
    /** Valore uguale su ogni riga, per esempio il codice della società. */
    public const FISSO = 'fisso';

    /** Prefisso dei campi personalizzati, seguito dall'id. */
    public const PERSONALIZZATO = 'personalizzato:';

    private const QUOTE = ['quote_versate', 'quote_da_pagare'];

    /**
     * Campi che chiedono il permesso di un altro modulo. Numero e scadenza
     * della tessera, qualifica, ente, numero, disciplina e stagione non ci
     * sono: l'export dei soci li mostra già con il solo permesso sui soci.
     */
    private const RISERVATI = [
        Quota::class => self::QUOTE,
        Tessera::class => ['tessera_anno', 'tessera_emissione', 'tessera_stato'],
        TesseramentoSportivo::class => ['sport_qualifica', 'sport_agonista', 'sport_inizio', 'sport_scadenza'],
    ];

    /** Solo con la modalità ASD/SSD accesa. */
    private const SPORT = ['qualifica', 'sport_ente', 'sport_numero', 'sport_disciplina', 'sport_qualifica', 'sport_agonista', 'sport_stagione', 'sport_inizio', 'sport_scadenza'];

    private const ETICHETTE = [
        'Anagrafica' => [
            'numero_socio' => 'Numero socio', 'cognome' => 'Cognome', 'nome' => 'Nome', 'codice_fiscale' => 'Codice fiscale',
            'data_nascita' => 'Data di nascita', 'luogo_nascita' => 'Luogo di nascita', 'provincia_nascita' => 'Provincia di nascita',
            'codice_catastale_nascita' => 'Codice catastale di nascita', 'sesso' => 'Sesso', 'minorenne' => 'Minorenne',
        ],
        'Contatti' => [
            'email' => 'Email', 'telefono' => 'Telefono', 'indirizzo' => 'Indirizzo', 'cap' => 'CAP', 'citta' => 'Città', 'provincia' => 'Provincia',
        ],
        'Tutore' => [
            'tutore_nome' => 'Nome del tutore', 'tutore_codice_fiscale' => 'Codice fiscale del tutore', 'tutore_telefono' => 'Telefono del tutore', 'tutore_email' => 'Email del tutore',
        ],
        'Associazione' => [
            'data_iscrizione' => 'Data di iscrizione', 'stato' => 'Stato', 'tipo_socio' => 'Tipo socio', 'categoria' => 'Categoria', 'sede' => 'Sede', 'nucleo' => 'Nucleo familiare', 'tag' => 'Tag', 'note' => 'Note',
        ],
        'Tessera' => [
            'tessera_numero' => 'Numero tessera', 'tessera_anno' => 'Anno della tessera', 'tessera_emissione' => 'Tessera emessa il', 'tessera_scadenza' => 'Tessera scade il', 'tessera_stato' => 'Stato della tessera',
        ],
        'Sport' => [
            'qualifica' => 'Qualifica', 'sport_ente' => 'Ente sportivo', 'sport_numero' => 'Numero tessera sportiva', 'sport_disciplina' => 'Disciplina', 'sport_qualifica' => 'Qualifica sportiva',
            'sport_agonista' => 'Agonista', 'sport_stagione' => 'Stagione sportiva', 'sport_inizio' => 'Tesseramento dal', 'sport_scadenza' => 'Tesseramento fino al',
        ],
        'Quote dell\'anno in corso' => [
            'quote_versate' => 'Importo versato', 'quote_da_pagare' => 'Importo da pagare',
        ],
    ];

    /** @var array<string, CampoPersonalizzato>|null per id, dell'associazione corrente */
    private ?array $personalizzati = null;

    /**
     * Campi che questa persona può mettere in un modello, per gruppo.
     *
     * @return array<string, array<string, string>>
     */
    public function disponibili(Utente $utente, ?Associazione $associazione): array
    {
        $vietati = array_flip([...self::vietatiA($utente), ...($this->sport($associazione) ? [] : self::SPORT)]);
        $gruppi = array_filter(array_map(fn (array $campi): array => array_diff_key($campi, $vietati), self::ETICHETTE));
        foreach ($this->personalizzati() as $id => $campo) {
            $gruppi['Campi personalizzati'][self::PERSONALIZZATO.$id] = $campo->nome_campo;
        }
        $gruppi['Altro'][self::FISSO] = 'Valore fisso';

        return $gruppi;
    }

    /** @return list<string> campi che questa persona non può esportare */
    public static function vietatiA(Utente $utente): array
    {
        return array_merge(...array_values(array_filter(self::RISERVATI, fn (string $modello): bool => $utente->cannot('viewAny', $modello), ARRAY_FILTER_USE_KEY)));
    }

    /**
     * Colonne che non hanno più un dato: campo personalizzato eliminato o
     * modalità ASD spenta. Restano nel file, vuote, per non spostare le altre.
     *
     * @return array<string, string> campo => intestazione
     */
    public function senzaDato(ModelloEsportazione $modello, ?Associazione $associazione): array
    {
        $sport = $this->sport($associazione);

        return array_filter(array_column($modello->colonne, 'intestazione', 'campo'), fn (string $campo): bool => str_starts_with($campo, self::PERSONALIZZATO)
            ? ! isset($this->personalizzati()[substr($campo, strlen(self::PERSONALIZZATO))])
            : ! $sport && in_array($campo, self::SPORT, true), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Relazioni da precaricare: solo quelle dei campi scelti.
     *
     * @return array<int|string, mixed>
     */
    public function relazioni(ModelloEsportazione $modello, AnnoSociale $annoSociale): array
    {
        $campi = array_column($modello->colonne, 'campo');
        $relazioni = ['tipoSocio', 'categoriaSocio', 'sede', 'nucleo', 'tags'];
        if (array_intersect($campi, self::QUOTE) !== []) {
            $relazioni['quote'] = fn ($q) => $q->where('anno', $annoSociale->corrente());
        }
        if (array_filter($campi, fn (string $c): bool => str_starts_with($c, self::PERSONALIZZATO)) !== []) {
            $relazioni[] = 'valoriCampiPersonalizzati';
        }

        return $relazioni;
    }

    /**
     * Valore di una colonna: testo, data già formattata, importo come numero
     * o null. La tessera e i tesseramenti sono quelli caricati sul socio.
     */
    public function valore(Socio $socio, string $campo, string $formatoData, AnnoSociale $annoSociale): string|float|null
    {
        if (str_starts_with($campo, self::PERSONALIZZATO)) {
            return $this->personalizzato($socio, substr($campo, strlen(self::PERSONALIZZATO)), $formatoData);
        }
        if (str_starts_with($campo, 'sport_')) {
            return $this->sportivo($socio, $campo, $formatoData, $annoSociale);
        }
        $tessera = str_starts_with($campo, 'tessera_') ? $socio->ultimaTessera : null;

        $valore = match ($campo) {
            'numero_socio', 'cognome', 'nome', 'codice_fiscale', 'data_nascita', 'luogo_nascita', 'provincia_nascita', 'codice_catastale_nascita', 'sesso',
            'email', 'telefono', 'indirizzo', 'cap', 'citta', 'provincia',
            'tutore_nome', 'tutore_codice_fiscale', 'tutore_telefono', 'tutore_email', 'data_iscrizione', 'stato', 'note' => $socio->getAttribute($campo),
            'minorenne' => $socio->isMinorenne() ? 'Sì' : 'No',
            'tipo_socio' => $socio->tipoSocio?->nome,
            'categoria' => $socio->categoriaSocio?->nome,
            'sede' => $socio->sede?->nome,
            'nucleo' => $socio->nucleo?->nome,
            'tag' => $socio->tags->pluck('nome_tag')->implode(', '),
            'tessera_numero' => $tessera?->numero_tessera,
            'tessera_anno' => $tessera?->annoScritto(),
            'tessera_emissione' => $tessera?->data_emissione,
            'tessera_scadenza' => $tessera?->data_scadenza,
            'tessera_stato' => $tessera?->statoVisualizzato(),
            'qualifica' => Socio::QUALIFICHE[$socio->qualifica] ?? $socio->qualifica,
            'quote_versate' => $this->somma($socio, true),
            'quote_da_pagare' => $this->somma($socio, false),
            default => null,
        };

        return match (true) {
            $valore instanceof CarbonInterface => $valore->format($formatoData),
            is_float($valore) || $valore === null => $valore,
            default => (string) $valore,
        };
    }

    private function somma(Socio $socio, bool $pagate): float
    {
        return round((float) $socio->quote->filter(fn (Quota $q): bool => $q->isPagata() === $pagate)->sum(fn (Quota $q): float => (float) $q->importo), 2);
    }

    private function personalizzato(Socio $socio, string $id, string $formatoData): string
    {
        $valore = (string) $socio->valoriCampiPersonalizzati->firstWhere('campo_id', $id)?->valore;
        if (($this->personalizzati()[$id] ?? null)?->tipo_campo === 'checkbox') {
            return $valore === '1' ? 'Sì' : 'No';
        }

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valore, $p) === 1 && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
            ? now()->setDate((int) $p[1], (int) $p[2], (int) $p[3])->format($formatoData)
            : $valore;
    }

    /** Più tesseramenti nella stessa cella, separati da "; ", come nell'export dei soci. */
    private function sportivo(Socio $socio, string $campo, string $formatoData, AnnoSociale $annoSociale): string
    {
        $tesseramenti = $socio->tesseramentiSportivi;
        $vuoto = $tesseramenti->count() > 1 ? '—' : '';

        return $tesseramenti->map(function (TesseramentoSportivo $t) use ($campo, $formatoData, $annoSociale, $vuoto): string {
            $valore = (string) $this->tesseramento($t, $campo, $formatoData, $annoSociale);

            return $valore === '' ? $vuoto : $valore;
        })->implode('; ');
    }

    private function tesseramento(TesseramentoSportivo $t, string $campo, string $formatoData, AnnoSociale $annoSociale): ?string
    {
        return match ($campo) {
            'sport_ente' => $t->ente_nome,
            'sport_numero' => $t->numero_tessera,
            'sport_disciplina' => $t->disciplina,
            'sport_qualifica' => $t->etichettaQualifica(),
            'sport_agonista' => $t->agonista ? 'Sì' : 'No',
            'sport_stagione' => $annoSociale->etichetta((int) $t->stagione),
            'sport_inizio' => $t->data_inizio?->format($formatoData),
            'sport_scadenza' => $t->data_scadenza?->format($formatoData),
            default => null,
        };
    }

    private function sport(?Associazione $associazione): bool
    {
        return $associazione?->asd()->attiva ?? false;
    }

    /** @return array<string, CampoPersonalizzato> */
    private function personalizzati(): array
    {
        return $this->personalizzati ??= CampoPersonalizzato::query()->orderBy('ordine')->orderBy('nome_campo')->get()->keyBy('id')->all();
    }
}
