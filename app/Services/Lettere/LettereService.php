<?php

namespace App\Services\Lettere;

use App\Models\Associazione;
use App\Models\Lettera;
use App\Models\LetteraDestinatario;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Services\Email\EmailPlaceholders;
use App\Services\Stampa\FoglioEtichette;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Lettere su carta: una pagina per socio, con gli stessi segnaposto delle
 * email, più le etichette con gli indirizzi e l'elenco per la consegna a
 * mano. Si scarica a parti, così ogni PDF resta leggero.
 */
class LettereService
{
    public const PER_PARTE = 150;

    /**
     * Segnaposto della lettera: quelli delle email che hanno senso su carta.
     *
     * @api elencati nella vista
     */
    public const SEGNAPOSTO = ['NOME', 'COGNOME', 'NUMERO_SOCIO', 'NOME_ASSOCIAZIONE', 'EMAIL_ASSOCIAZIONE', 'ANNO', 'DATA_CORRENTE', 'IMPORTO'];

    /**
     * @param  Collection<int, Socio>  $soci
     * @param  array<string, string>  $importi  socio_id => quota da pagare
     */
    public function crea(Associazione $associazione, string $oggetto, string $testo, Collection $soci, bool $soloSenzaEmail, ?string $utenteId, array $importi = []): Lettera
    {
        // Chi ha rifiutato le email non le riceve: la carta serve anche a lui
        $soci = $soloSenzaEmail ? $soci->filter(fn (Socio $s) => blank($s->email) || $s->email_opt_out) : $soci;
        if ($soci->isEmpty()) {
            throw ValidationException::withMessages(['chi' => $soloSenzaEmail ? 'Tutti i soci scelti ricevono le email: togli la spunta per scrivere anche a loro.' : 'Nessun socio da questa scelta.']);
        }

        return DB::transaction(function () use ($associazione, $oggetto, $testo, $soci, $utenteId, $importi): Lettera {
            $lettera = Lettera::query()->create(['associazione_id' => $associazione->id, 'oggetto' => $oggetto, 'testo' => $testo, 'creata_da' => $utenteId]);
            foreach ($soci as $socio) {
                $lettera->destinatari()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'importo' => $importi[$socio->id] ?? null]);
            }

            return $lettera;
        });
    }

    /**
     * Soci con quote associative da pagare per l'anno e totale dovuto.
     *
     * @return array{0: Collection<int, Socio>, 1: array<string, string>}
     */
    public function morosi(int $anno): array
    {
        $importi = Quota::query()->associative()->where('anno', $anno)->whereNull('data_pagamento')
            ->groupBy('socio_id')->selectRaw('socio_id, SUM(importo) as totale')->toBase()->pluck('totale', 'socio_id')
            ->map(fn ($totale) => number_format((float) $totale, 2, '.', ''))->all();

        return [Socio::query()->whereKey(array_keys($importi))->whereNotIn('stato', Socio::STATI_CESSATI)->get(), $importi];
    }

    /**
     * Invitati alla riunione che sono soci.
     *
     * @return Collection<int, Socio>
     */
    public function invitati(Riunione $riunione): Collection
    {
        return Socio::query()->whereIn('id', RiunionePartecipante::query()->where('riunione_id', $riunione->id)->whereNotNull('socio_id')->select('socio_id'))->get();
    }

    /**
     * Destinatari visibili a chi scarica (perimetro della sede), in ordine.
     *
     * @return Builder<LetteraDestinatario>
     */
    public function destinatari(Lettera $lettera): Builder
    {
        return LetteraDestinatario::query()->select('lettera_destinatari.*')
            ->join('soci', 'soci.id', '=', 'lettera_destinatari.socio_id')
            ->where('lettera_destinatari.lettera_id', $lettera->id)
            ->whereIn('lettera_destinatari.socio_id', Socio::query()->select('soci.id'))
            ->orderBy('soci.cognome')->orderBy('soci.nome')->orderBy('soci.id')
            ->with('socio');
    }

    /**
     * Pagine della parte richiesta (da 1).
     *
     * @return Collection<int, array{socio: Socio, indirizzo: list<string>, testo: string}>
     */
    public function pagine(Lettera $lettera, Associazione $associazione, int $parte): Collection
    {
        $comuni = EmailPlaceholders::buildValues($associazione);

        return $this->destinatari($lettera)->forPage($parte, self::PER_PARTE)->get()
            ->map(function (LetteraDestinatario $d) use ($lettera, $comuni): array {
                /** @var Socio $socio */
                $socio = $d->socio;

                return [
                    'socio' => $socio,
                    'indirizzo' => self::indirizzo($socio),
                    // Il testo diventa HTML sicuro prima dei segnaposto, già sicuri
                    'testo' => nl2br(EmailPlaceholders::render(e($lettera->testo), array_map('strval', [
                        'NOME' => e($socio->nome),
                        'COGNOME' => e($socio->cognome),
                        'NUMERO_SOCIO' => e($socio->numero_socio),
                        'IMPORTO' => $d->importo === null ? '' : '€ '.number_format((float) $d->importo, 2, ',', '.'),
                    ] + $comuni))),
                ];
            })->toBase();
    }

    /**
     * Celle delle etichette per foglio, solo per chi ha un indirizzo.
     *
     * @return list<list<array{x: float, y: float, righe: list<string>}>>
     */
    public function etichette(Lettera $lettera, FoglioEtichette $foglio, int $salta = 0): array
    {
        $fogli = [];
        $indice = $salta;
        foreach ($this->destinatari($lettera)->get() as $destinatario) {
            if ($destinatario->socio === null || ! self::haIndirizzo($destinatario->socio)) {
                continue;
            }
            $fogli[intdiv($indice, $foglio->perFoglio())][] = $foglio->posizione($indice) + ['righe' => self::indirizzo($destinatario->socio)];
            $indice++;
        }

        return array_values($fogli);
    }

    public static function haIndirizzo(Socio $socio): bool
    {
        return filled($socio->indirizzo) && filled($socio->citta);
    }

    /**
     * Intestazione della busta. Per un minorenne la lettera va a chi ne ha la tutela.
     *
     * @return list<string>
     */
    public static function indirizzo(Socio $socio): array
    {
        $nome = trim($socio->nome.' '.$socio->cognome);
        if ($socio->isMinorenne()) {
            $nome = $socio->hasTutore()
                ? trim((string) $socio->tutore_nome)
                : 'Ai genitori di '.$nome;
        }

        return array_values(array_filter([
            $nome,
            trim((string) $socio->indirizzo),
            trim($socio->cap.' '.$socio->citta.(filled($socio->provincia) ? ' ('.$socio->provincia.')' : '')),
        ]));
    }
}
