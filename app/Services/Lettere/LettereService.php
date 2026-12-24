<?php

namespace App\Services\Lettere;

use App\Models\Associazione;
use App\Models\Carica;
use App\Models\Lettera;
use App\Models\LetteraDestinatario;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Services\Email\EmailPlaceholders;
use App\Services\Pagamenti\BonificoQuota;
use App\Services\Rinnovi\RinnovoService;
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

    /** Fogli di etichette e righe dell'elenco per la consegna in un solo PDF. */
    public const FOGLI_PER_PARTE = 20;

    public const RIGHE_PER_PARTE = 500;

    public function __construct(private readonly RinnovoService $rinnovi) {}

    /**
     * Segnaposto della lettera: quelli delle email che hanno senso su carta.
     *
     * @api elencati nella vista
     */
    public const SEGNAPOSTO = ['NOME', 'COGNOME', 'NUMERO_SOCIO', 'NOME_ASSOCIAZIONE', 'EMAIL_ASSOCIAZIONE', 'ANNO', 'DATA_CORRENTE', 'IMPORTO', 'BONIFICO'];

    /**
     * @param  Collection<int, Socio>  $soci
     * @param  array<string, string>  $importi  socio_id => quota da pagare
     * @param  array<string, string>  $quote  socio_id => id della quota, se è una sola
     */
    public function crea(Associazione $associazione, string $oggetto, string $testo, Collection $soci, bool $soloSenzaEmail, ?string $utenteId, array $importi = [], array $quote = []): Lettera
    {
        if ($soci->isEmpty()) {
            throw ValidationException::withMessages(['chi' => 'Nessun socio da questa scelta.']);
        }
        $soci = $soloSenzaEmail ? $soci->filter(self::soloCarta(...)) : $soci;
        if ($soci->isEmpty()) {
            throw ValidationException::withMessages(['chi' => 'Tutti i soci scelti ricevono le email: togli la spunta per scrivere anche a loro.']);
        }

        return DB::transaction(function () use ($associazione, $oggetto, $testo, $soci, $utenteId, $importi, $quote): Lettera {
            $lettera = Lettera::query()->create(['associazione_id' => $associazione->id, 'oggetto' => $oggetto, 'testo' => $testo, 'creata_da' => $utenteId]);
            foreach ($soci as $socio) {
                $lettera->destinatari()->create(['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'quota_id' => $quote[$socio->id] ?? null, 'importo' => $importi[$socio->id] ?? null]);
            }

            return $lettera;
        });
    }

    /**
     * Soci con quote associative da pagare per l'anno, totale dovuto e quota
     * (se è una sola).
     *
     * @return array{0: Collection<int, Socio>, 1: array<string, string>, 2: array<string, string>}
     */
    public function morosi(int $anno): array
    {
        $dovute = Quota::query()->associative()->where('anno', $anno)->whereNull('data_pagamento')->get(['id', 'socio_id', 'importo'])->groupBy('socio_id');
        $importi = $dovute->map(fn (Collection $q) => number_format((float) $q->sum('importo'), 2, '.', ''))->all();
        $quote = $dovute->filter(fn (Collection $q) => $q->count() === 1)->map(fn (Collection $q) => (string) $q->firstOrFail()->id)->all();

        return [Socio::query()->whereKey(array_keys($importi))->whereNotIn('stato', Socio::STATI_CESSATI)->get(), $importi, $quote];
    }

    /** Chi ha rifiutato le email non le riceve: la carta serve anche a lui. */
    private static function soloCarta(Socio $socio): bool
    {
        return blank($socio->email) || $socio->email_opt_out;
    }

    /**
     * Quota di rinnovo dei soci che la campagna mostra da rinnovare: come con
     * l'email, chi non ha ancora la quota dell'anno la riceve ora.
     *
     * @param  Collection<int, Socio>  $soci  da CampagnaRinnoviService::sociDaRinnovare()
     * @return array{0: Collection<int, Socio>, 1: array<string, string>, 2: array<string, string>}
     */
    public function daRinnovare(Collection $soci, int $anno, bool $soloSenzaEmail): array
    {
        $importi = [];
        $quote = [];
        foreach ($soloSenzaEmail ? $soci->filter(self::soloCarta(...)) : $soci as $socio) {
            $quota = $this->rinnovi->quotaPerRinnovo($socio, $anno);
            if ($quota !== null) {
                $importi[$socio->id] = number_format((float) $quota->importo, 2, '.', '');
                $quote[$socio->id] = $quota->id;
            }
        }

        return [$soci->filter(fn (Socio $s) => isset($importi[$s->id]))->values(), $importi, $quote];
    }

    /**
     * Invitati alla riunione che sono soci. Prima della convocazione di un
     * organo, chi ha una carica in corso.
     *
     * @return Collection<int, Socio>
     */
    public function invitati(Riunione $riunione): Collection
    {
        $invitati = fn () => RiunionePartecipante::query()->where('riunione_id', $riunione->id)->whereNotNull('socio_id');

        return Socio::query()->whereIn('id', $riunione->isAssemblea() || $invitati()->exists()
            ? $invitati()->select('socio_id')
            : Carica::query()->attive()->whereNotNull('socio_id')->select('socio_id'))->get();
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

        $destinatari = $this->destinatari($lettera)->forPage($parte, self::PER_PARTE)->get();
        // Le coordinate del bonifico valgono per una quota sola
        $quote = str_contains((string) $lettera->testo, '{BONIFICO}')
            ? Quota::query()->whereNull('data_pagamento')->whereIn('id', $destinatari->whereNotNull('quota_id')->pluck('quota_id'))->get()->keyBy('id')
            : collect();
        $bonifico = app(BonificoQuota::class);

        return $destinatari
            ->map(function (LetteraDestinatario $d) use ($lettera, $comuni, $quote, $bonifico): array {
                /** @var Socio $socio */
                $socio = $d->socio;
                $quota = $quote->get($d->quota_id);

                return [
                    'socio' => $socio,
                    'indirizzo' => self::indirizzo($socio),
                    // Il testo diventa HTML sicuro prima dei segnaposto, già sicuri
                    'testo' => nl2br(EmailPlaceholders::render(e($lettera->testo), array_map('strval', [
                        'NOME' => e($socio->nome),
                        'COGNOME' => e($socio->cognome),
                        'NUMERO_SOCIO' => e($socio->numero_socio),
                        'IMPORTO' => $d->importo === null ? '' : '€ '.number_format((float) $d->importo, 2, ',', '.'),
                        'BONIFICO' => $quota === null ? '' : e($bonifico->testo($quota)),
                    ] + $comuni))),
                ];
            })->toBase();
    }

    /**
     * Celle delle etichette per foglio, solo per chi ha un indirizzo.
     *
     * @return list<list<array{x: float, y: float, righe: list<string>}>>
     */
    public function etichette(Lettera $lettera, FoglioEtichette $foglio, int $salta = 0, int $parte = 1): array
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

        return array_slice($fogli, ($parte - 1) * self::FOGLI_PER_PARTE, self::FOGLI_PER_PARTE);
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
