<?php

namespace App\Exports;

use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Services\Soci\SociFilter;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Export soci in Excel/CSV con gli stessi filtri della lista
 * (spec soci §1.11 + miglioramento 13).
 *
 * Intestazioni e mappatura sono statiche (intestazioni(), riga()) così le
 * riusano l'export CSV in streaming del controller e quello della
 * selezione. Larghezze di colonna fisse invece di ShouldAutoSize, che
 * misura ogni cella e su molti soci costa tempo e memoria (#57).
 */
class SociExport implements FromQuery, WithColumnWidths, WithHeadings, WithMapping
{
    /** Larghezza delle colonne (in caratteri), nell'ordine di intestazioni(). */
    private const LARGHEZZE = [
        12, 18, 16, 28, 16,
        18, 14, 14, 12,
        16, 16, 16, 28, 18, 10, 8,
        14, 14, 24, 30,
        10, 22, 16, 26,
        20,
        8, 22, 10,
        18, 30, 20, 20, 14,
    ];

    public function __construct(private readonly SociFilter $filter) {}

    public function query(): Builder
    {
        return $this->filter->build()->with($this->filter->relazioneTesseramentiSportivi());
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return self::intestazioni();
    }

    /**
     * @param  Socio  $socio
     * @return list<mixed>
     */
    public function map(mixed $socio): array
    {
        return self::riga($socio);
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        $larghezze = [];

        foreach (self::LARGHEZZE as $indice => $larghezza) {
            $larghezze[Coordinate::stringFromColumnIndex($indice + 1)] = $larghezza;
        }

        return $larghezze;
    }

    /**
     * @return list<string>
     */
    public static function intestazioni(): array
    {
        return [
            'Numero Socio', 'Cognome', 'Nome', 'Email', 'Telefono',
            'Codice Fiscale', 'Data di Nascita', 'Data Iscrizione', 'Stato',
            'Tipo Socio', 'Categoria', 'Sede', 'Indirizzo', 'Città', 'Provincia', 'CAP',
            'Numero Tessera', 'Scadenza Tessera', 'Tags', 'Note',
            // f.22 (piano "Gestione 2"): soci minorenni e tutore
            'Minorenne', 'Tutore', 'Telefono Tutore', 'Email Tutore',
            // f.20 (piano "Gestione 2"): nucleo familiare
            'Nucleo Familiare',
            // issue #59: dati di nascita ricavati dal codice fiscale
            'Sesso', 'Luogo di Nascita', 'Provincia di Nascita',
            // #100: tesseramento sportivo (più tesseramenti separati da "; ")
            'Tipo Adesione', 'Ente Sportivo', 'N. Tessera Ente', 'Disciplina', 'Stagione Sportiva',
        ];
    }

    /**
     * @return list<mixed>
     */
    public static function riga(Socio $socio): array
    {
        return [
            $socio->numero_socio,
            $socio->cognome,
            $socio->nome,
            $socio->email,
            $socio->telefono,
            $socio->codice_fiscale,
            $socio->data_nascita?->format('d/m/Y'),
            $socio->data_iscrizione->format('d/m/Y'),
            $socio->stato,
            $socio->tipoSocio?->nome,
            $socio->categoriaSocio?->nome,
            $socio->sede?->nome,
            $socio->indirizzo,
            $socio->citta,
            $socio->provincia,
            $socio->cap,
            $socio->ultimaTessera?->numero_tessera,
            $socio->ultimaTessera?->data_scadenza?->format('d/m/Y'),
            $socio->tags->pluck('nome_tag')->implode(', '),
            $socio->note,
            $socio->isMinorenne() ? 'Sì' : 'No',
            $socio->tutore_nome,
            $socio->tutore_telefono,
            $socio->tutore_email,
            $socio->nucleo?->nome,
            $socio->sesso,
            $socio->luogo_nascita,
            $socio->provincia_nascita,
            ...self::colonneTesseramentoSportivo($socio),
        ];
    }

    /**
     * Una riga per socio anche con più tesseramenti sportivi (#100): i
     * valori di ogni colonna sono uniti da "; " nello stesso ordine, così
     * l'n-esimo ente va con l'n-esimo numero, disciplina e stagione. Con il
     * filtro per stagione la relazione è già limitata a quella stagione.
     *
     * @return list<string>
     */
    private static function colonneTesseramentoSportivo(Socio $socio): array
    {
        $tesseramenti = $socio->tesseramentiSportivi;
        // Con più tesseramenti un valore mancante diventa "—", per non
        // spostare quelli che seguono
        $vuoto = $tesseramenti->count() > 1 ? '—' : '';
        $unisci = fn (callable $valore): string => $tesseramenti
            ->map(fn (TesseramentoSportivo $t) => filled($valore($t)) ? (string) $valore($t) : $vuoto)
            ->implode('; ');

        return [
            $socio->tipoAdesioneLabel(),
            $unisci(fn (TesseramentoSportivo $t) => $t->enteCompleto()),
            $unisci(fn (TesseramentoSportivo $t) => $t->numero_tessera),
            $unisci(fn (TesseramentoSportivo $t) => $t->disciplina),
            $unisci(fn (TesseramentoSportivo $t) => $t->stagione),
        ];
    }
}
