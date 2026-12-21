<?php

namespace App\Exports;

use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Services\Soci\SociFilter;
use App\Services\Tessere\AnnoSociale;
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
 *
 * Con la modalità ASD accesa (issue #83) ci sono in fondo le colonne della
 * qualifica e dei tesseramenti sportivi: più tesseramenti dello stesso socio
 * stanno nella stessa cella separati da "; ", limitati alla stagione filtrata.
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
    ];

    /** Larghezze delle colonne della modalità ASD, in fondo. */
    private const LARGHEZZE_ASD = [22, 30, 20, 20, 16];

    private readonly ?AnnoSociale $annoSociale;

    public function __construct(private readonly SociFilter $filter)
    {
        $this->annoSociale = self::annoSocialeAsd($filter);
    }

    /**
     * Anno sociale per le etichette delle stagioni se il filtro ha la
     * modalità ASD accesa, altrimenti null: niente colonne ASD.
     */
    public static function annoSocialeAsd(SociFilter $filter): ?AnnoSociale
    {
        return $filter->asdAttiva() ? AnnoSociale::per($filter->associazione()) : null;
    }

    public function query(): Builder
    {
        return self::conTesseramenti($this->filter->build(), $this->filter);
    }

    /**
     * Precarica i tesseramenti sportivi (una query per blocco di soci) se
     * l'export ha le colonne ASD.
     *
     * @param  Builder<Socio>  $query
     * @return Builder<Socio>
     */
    public static function conTesseramenti(Builder $query, SociFilter $filter): Builder
    {
        return $filter->asdAttiva() ? $query->with($filter->relazioneTesseramentiSportivi()) : $query;
    }

    /**
     * @return list<string>
     */
    public function headings(): array
    {
        return self::intestazioni($this->annoSociale !== null);
    }

    /**
     * @param  Socio  $socio
     * @return list<mixed>
     */
    public function map(mixed $socio): array
    {
        return self::riga($socio, $this->annoSociale);
    }

    /**
     * @return array<string, int>
     */
    public function columnWidths(): array
    {
        $larghezze = [];

        $colonne = $this->annoSociale !== null ? [...self::LARGHEZZE, ...self::LARGHEZZE_ASD] : self::LARGHEZZE;

        foreach ($colonne as $indice => $larghezza) {
            $larghezze[Coordinate::stringFromColumnIndex($indice + 1)] = $larghezza;
        }

        return $larghezze;
    }

    /**
     * @return list<string>
     */
    public static function intestazioni(bool $asd = false): array
    {
        $intestazioni = [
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
        ];

        return $asd
            ? [...$intestazioni, 'Qualifica', 'Ente Sportivo', 'N. Tessera Sportiva', 'Disciplina', 'Stagione Sportiva']
            : $intestazioni;
    }

    /**
     * Con l'anno sociale (modalità ASD accesa) aggiunge le colonne ASD.
     *
     * @return list<mixed>
     */
    public static function riga(Socio $socio, ?AnnoSociale $annoSociale = null): array
    {
        $riga = [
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
        ];

        return $annoSociale !== null ? [...$riga, ...self::colonneAsd($socio, $annoSociale)] : $riga;
    }

    /**
     * Qualifica e tesseramenti sportivi: l'n-esimo ente va con l'n-esimo
     * numero, disciplina e stagione; con più tesseramenti un valore mancante
     * diventa "—", per non spostare quelli che seguono.
     *
     * @return list<string>
     */
    private static function colonneAsd(Socio $socio, AnnoSociale $annoSociale): array
    {
        $tesseramenti = $socio->tesseramentiSportivi;
        $vuoto = $tesseramenti->count() > 1 ? '—' : '';
        $unisci = fn (callable $valore): string => $tesseramenti
            ->map(fn (TesseramentoSportivo $t) => filled($v = $valore($t)) ? (string) $v : $vuoto)
            ->implode('; ');

        return [
            Socio::QUALIFICHE[$socio->qualifica] ?? (string) $socio->qualifica,
            $unisci(fn (TesseramentoSportivo $t) => $t->ente_nome),
            $unisci(fn (TesseramentoSportivo $t) => $t->numero_tessera),
            $unisci(fn (TesseramentoSportivo $t) => $t->disciplina),
            $unisci(fn (TesseramentoSportivo $t) => $annoSociale->etichetta((int) $t->stagione)),
        ];
    }
}
