<?php

namespace App\Services\SpaziRisorse;

use App\Models\Attrezzatura;
use App\Models\RevisioneInventario as Revisione;
use App\Models\RevisioneInventarioLettura as Lettura;
use App\Models\RevisioneInventarioRiga as Riga;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Revisione inventariale delle attrezzature (issue #64).
 *
 * - apri(): crea la revisione e congela le righe (nome, codice, spazio,
 *   pezzi attesi = quantita, pezzi in prestito) delle attrezzature nel
 *   perimetro scelto;
 * - registraLettura(): classifica una lettura (trovata, fuori posto, in
 *   prestito, sconosciuta o ripetuta) contando un pezzo per lettura, in una
 *   transazione con la revisione e la riga bloccate;
 * - riepilogo(): totali calcolati solo dalle righe, con
 *   attese = trovate + fuori posto + in prestito + mancanti;
 * - chiudi(): chiude la revisione e, se richiesto, segna i pezzi mancanti:
 *   tutti mancanti → stato "perso", alcuni → quantità ridotta, annotata
 *   nel registro attività.
 */
class RevisioneInventario
{
    public function __construct(private readonly CodiceAttrezzatura $codici) {}

    /**
     * @param  array{nome: string, sede_id?: ?string, filtro_categoria?: ?string, filtro_spazio_id?: ?string, filtro_ubicazione?: ?string}  $dati
     */
    public function apri(array $dati, ?Utente $utente): Revisione
    {
        return DB::transaction(function () use ($dati, $utente): Revisione {
            $revisione = Revisione::create([
                'nome' => $dati['nome'],
                'sede_id' => $dati['sede_id'] ?? null,
                'filtro_categoria' => $dati['filtro_categoria'] ?? null,
                'filtro_spazio_id' => $dati['filtro_spazio_id'] ?? null,
                'filtro_ubicazione' => $dati['filtro_ubicazione'] ?? null,
                'stato' => Revisione::STATO_APERTA,
                'aperta_da' => $utente?->getKey(),
            ]);

            $this->attrezzatureNelPerimetro($revisione)
                ->with('spazio')
                // Tutti i prestiti attivi, anche a soci di sedi fuori dal perimetro di
                // chi apre: altrimenti quei pezzi risulterebbero mancanti
                ->withSum(['prestiti as quantita_in_prestito' => fn ($q) => $q->withoutGlobalScope('sede')->whereNull('restituito_at')], 'quantita')
                ->orderBy('nome')
                ->get()
                ->each(function (Attrezzatura $a) use ($revisione): void {
                    $attese = (int) $a->quantita;

                    Riga::create([
                        'associazione_id' => $revisione->associazione_id,
                        'revisione_id' => $revisione->id,
                        'attrezzatura_id' => $a->id,
                        'nome' => $a->nome,
                        'codice_inventario' => $a->codice_inventario,
                        'categoria' => $a->categoria,
                        'spazio_id' => $a->spazio_id,
                        'spazio_nome' => $a->spazio?->nome,
                        'ubicazione' => $a->ubicazione,
                        'attese' => $attese,
                        'in_prestito' => min($attese, (int) ($a->getAttribute('quantita_in_prestito') ?? 0)),
                        'trovate' => 0,
                        'fuori_posto' => 0,
                    ]);
                });

            return $revisione;
        });
    }

    /**
     * Classifica e registra una lettura. Un pezzo per lettura: finché la
     * riga ha pezzi mancanti la lettura li conta (trovata o fuori posto),
     * poi segnala i pezzi in prestito e infine le ripetizioni.
     *
     * @throws RevisioneChiusaException
     */
    public function registraLettura(
        Revisione $revisione,
        string $codice,
        string $sorgente,
        ?string $spazioRilevatoId = null,
        ?Utente $utente = null,
    ): Lettura {
        // Codice nudo normalizzato in maiuscolo; l'URL letto dal QR resta com'è
        $codice = preg_match('#^https?://#i', trim($codice)) === 1
            ? trim($codice)
            : CodiceAttrezzatura::normalizza($codice);

        return DB::transaction(function () use ($revisione, $codice, $sorgente, $spazioRilevatoId, $utente): Lettura {
            $bloccata = Revisione::query()->whereKey($revisione->id)->lockForUpdate()->first();
            if ($bloccata === null || ! $bloccata->isAperta()) {
                throw new RevisioneChiusaException;
            }

            $riga = $this->rigaPerCodice($bloccata, $codice);
            $attrezzaturaId = $riga?->attrezzatura_id;
            $esito = Lettura::ESITO_SCONOSCIUTA;

            if ($riga === null) {
                // Attrezzatura esistente ma fuori dal perimetro congelato:
                // resta "sconosciuta" per questa revisione, con il riferimento
                $attrezzaturaId = $this->codici->risolvi($codice)?->id;
            } else {
                /** @var Riga $riga */
                $riga = Riga::query()->whereKey($riga->id)->lockForUpdate()->firstOrFail();

                if ($riga->mancanti() > 0) {
                    $fuoriPosto = $spazioRilevatoId !== null
                        && $riga->spazio_id !== null
                        && $riga->spazio_id !== $spazioRilevatoId;

                    $esito = $fuoriPosto ? Lettura::ESITO_FUORI_POSTO : Lettura::ESITO_TROVATA;
                    $riga->increment($fuoriPosto ? 'fuori_posto' : 'trovate');
                } else {
                    $segnalateInPrestito = Lettura::query()
                        ->where('riga_id', $riga->id)
                        ->where('esito', Lettura::ESITO_IN_PRESTITO)
                        ->count();

                    $esito = $segnalateInPrestito < $riga->in_prestito
                        ? Lettura::ESITO_IN_PRESTITO
                        : Lettura::ESITO_RIPETUTA;
                }
            }

            $lettura = Lettura::create([
                'associazione_id' => $bloccata->associazione_id,
                'revisione_id' => $bloccata->id,
                'riga_id' => $riga?->id,
                'codice' => mb_substr($codice, 0, 255),
                'attrezzatura_id' => $attrezzaturaId,
                'esito' => $esito,
                'sorgente' => $sorgente,
                'spazio_rilevato_id' => $spazioRilevatoId,
                'utente_id' => $utente?->getKey(),
            ]);

            $lettura->setRelation('riga', $riga);

            return $lettura;
        });
    }

    /**
     * Totali della revisione calcolati solo dalle righe congelate.
     *
     * @return array{righe: int, attese: int, trovate: int, fuori_posto: int, in_prestito: int, mancanti: int}
     */
    public function riepilogo(Revisione $revisione): array
    {
        $totali = ['righe' => 0, 'attese' => 0, 'trovate' => 0, 'fuori_posto' => 0, 'in_prestito' => 0, 'mancanti' => 0];

        Riga::query()->where('revisione_id', $revisione->id)->get()
            ->each(function (Riga $riga) use (&$totali): void {
                $totali['righe']++;
                $totali['attese'] += $riga->attese;
                $totali['trovate'] += $riga->trovate;
                $totali['fuori_posto'] += $riga->fuori_posto;
                $totali['in_prestito'] += $riga->in_prestito;
                $totali['mancanti'] += $riga->mancanti();
            });

        return $totali;
    }

    /**
     * Chiude la revisione. Con $segnaPerse i pezzi mancanti vengono tolti
     * dall'inventario: se mancano tutti l'attrezzatura diventa "perso", se ne
     * mancano alcuni la quantità si riduce (mai sotto i pezzi in prestito).
     *
     * @throws RevisioneChiusaException
     */
    public function chiudi(Revisione $revisione, ?Utente $utente, bool $segnaPerse = false): Revisione
    {
        return DB::transaction(function () use ($revisione, $utente, $segnaPerse): Revisione {
            $bloccata = Revisione::query()->whereKey($revisione->id)->lockForUpdate()->first();
            if ($bloccata === null || ! $bloccata->isAperta()) {
                throw new RevisioneChiusaException;
            }

            if ($segnaPerse) {
                Riga::query()->where('revisione_id', $bloccata->id)->whereNotNull('attrezzatura_id')->get()
                    ->filter(fn (Riga $riga) => $riga->mancanti() > 0)
                    ->each(fn (Riga $riga) => $this->segnaMancanti($bloccata, $riga, $utente));
            }

            $bloccata->update([
                'stato' => Revisione::STATO_CHIUSA,
                'chiusa_da' => $utente?->getKey(),
                'chiusa_at' => now(),
                'esito_mancanti' => $segnaPerse ? Revisione::MANCANTI_SEGNATI_PERSI : Revisione::MANCANTI_NESSUNA_AZIONE,
            ]);

            return $bloccata;
        });
    }

    /**
     * Attrezzature dell'associazione nel perimetro della revisione (quelle
     * già perse restano fuori: non sono attese).
     *
     * @return Builder<Attrezzatura>
     */
    private function attrezzatureNelPerimetro(Revisione $revisione): Builder
    {
        return Attrezzatura::query()
            ->where('stato', '!=', Attrezzatura::STATO_PERSO)
            ->when($revisione->filtro_categoria, fn ($q, $c) => $q->where('categoria', $c))
            ->when($revisione->filtro_spazio_id, fn ($q, $s) => $q->where('spazio_id', $s))
            ->when($revisione->filtro_ubicazione, fn ($q, $u) => $q->where('ubicazione', 'like', '%'.$u.'%'))
            ->when($revisione->sede_id, fn ($q, $sede) => $q->whereHas('spazio', fn ($s) => $s->where('sede_id', $sede)));
    }

    private function rigaPerCodice(Revisione $revisione, string $codice): ?Riga
    {
        if ($codice === '') {
            return null;
        }

        $riga = Riga::query()
            ->where('revisione_id', $revisione->id)
            ->where('codice_inventario', $codice)
            ->first();

        if ($riga !== null) {
            return $riga;
        }

        // Codice cambiato dopo l'apertura: si risale all'attrezzatura
        $attrezzatura = $this->codici->risolvi($codice);

        return $attrezzatura === null ? null : Riga::query()
            ->where('revisione_id', $revisione->id)
            ->where('attrezzatura_id', $attrezzatura->id)
            ->first();
    }

    private function segnaMancanti(Revisione $revisione, Riga $riga, ?Utente $utente): void
    {
        $attrezzatura = Attrezzatura::query()->whereKey($riga->attrezzatura_id)->lockForUpdate()->first();
        if ($attrezzatura === null) {
            return;
        }

        $mancanti = $riga->mancanti();
        $prima = (int) $attrezzatura->quantita;

        if ($mancanti >= $riga->attese) {
            $attrezzatura->update(['stato' => Attrezzatura::STATO_PERSO]);
            $descrizione = "Revisione inventariale \"{$revisione->nome}\": tutti i {$mancanti} pezzi mancanti, attrezzatura segnata come persa";
        } else {
            $nuova = max(1, $attrezzatura->quantitaInPrestito(), $prima - $mancanti);
            $attrezzatura->update(['quantita' => $nuova]);
            $descrizione = "Revisione inventariale \"{$revisione->nome}\": {$mancanti} pezzi mancanti, quantità da {$prima} a {$nuova}";
        }

        activity()
            ->performedOn($attrezzatura)
            ->causedBy($utente)
            ->withProperties([
                'revisione_id' => $revisione->id,
                'mancanti' => $mancanti,
                'quantita_prima' => $prima,
                'quantita_dopo' => (int) $attrezzatura->quantita,
                'stato' => $attrezzatura->stato,
            ])
            ->log($descrizione);
    }
}
