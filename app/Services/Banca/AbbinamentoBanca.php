<?php

namespace App\Services\Banca;

use App\Models\AddebitoSepa;
use App\Models\Bonifico;
use App\Models\Conto;
use App\Models\DistintaBonifici;
use App\Models\DistintaSepa;
use App\Models\Donazione;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoCumulativoRiga;
use App\Models\PropostaMovimento;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Economia\AccreditiOnline;
use App\Services\Economia\DonazioneService;
use App\Services\Economia\MovimentiRicorrenti;
use App\Services\Economia\PrimaNotaService;
use App\Services\Economia\RimborsiVolontari;
use App\Services\Fatture\FattureService;
use App\Services\Pagamenti\PagamentiCumulativi;
use App\Services\Pagamenti\PaymentService;
use App\Services\Pagamenti\QuotaGiaPagataException;
use App\Services\Sepa\BonificiInUscita;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Abbina le righe dell'estratto conto a ciò che il gestionale conosce già:
 * movimenti di prima nota, movimenti ricorrenti da registrare, quote da incassare, fatture emesse e ricevute, rimborsi ai volontari.
 * Abbinare una quota, una fattura o un rimborso ne registra anche il pagamento.
 *
 * Dove l'utente può essere null lavora una chiave API: non ha permessi suoi, e
 * quello della chiave l'ha già controllato la rotta (#408).
 *
 * @phpstan-type Proposta array{valore: string, etichetta: string, sicura: bool}
 */
class AbbinamentoBanca
{
    /** Giorni di scarto fra la data in banca e quella del movimento. */
    private const GIORNI = 10;

    /** Tentativi se un altro pagamento blocca le stesse righe (deadlock). */
    private const TENTATIVI = 3;

    /** Voci mostrate per riga, e quante al massimo sono tenute per quelle dubbie. */
    private const VOCI = 8;

    private const VOCI_DUBBIE = 3;

    /** I gateway accreditano somme cumulative, non il singolo bonifico di chi paga. */
    private const GATEWAY = ['stripe', 'paypal', 'satispay'];

    /** Forme societarie, che le banche scrivono in modi diversi. */
    private const FORME = ['srl', 'srls', 'spa', 'snc', 'sas', 'scarl', 'aps', 'odv', 'ets', 'asd', 'ssd', 'onlus'];

    public function __construct(
        private readonly PaymentService $pagamenti,
        private readonly FattureService $fatture,
        private readonly PrimaNotaService $primaNota,
        private readonly MovimentiRicorrenti $ricorrenti,
        private readonly PagamentiCumulativi $unici,
        private readonly RimborsiVolontari $rimborsi,
        private readonly DonazioneService $donazioni,
        private readonly AccreditiOnline $accrediti,
        private readonly BonificiInUscita $bonifici,
    ) {}

    /**
     * Salva le righe nuove. Due righe uguali nello stesso file sono due
     * movimenti diversi, la stessa riga in un file importato dopo no. Lo
     * stesso canone su due conti sono due movimenti.
     *
     * @param  list<array{data: string, importo: float, descrizione: string, iban?: string, riferimento?: string}>  $righe
     * @param  Conto|null  $scelto  null = dall'IBAN del file, se è di un conto censito
     * @param  bool  $sposta  falso per una chiave API che può solo importare: i movimenti di una riga già abbinata restano sul loro conto
     * @return array{nuove: int, doppie: int, spostati: int} spostati = movimenti di righe già abbinate, portati ora sul loro conto
     */
    public function importa(array $righe, string $nomeFile, ?Utente $utente, ?Conto $scelto = null, bool $sposta = true): array
    {
        // Con più conti una riga senza conto si confonderebbe con quella uguale di un altro
        if ($scelto === null && collect($righe)->contains(fn (array $r) => ! isset($r['iban'])) && Conto::query()->where('attivo', true)->where('tipo', '!=', Conto::CASSA)->count() > 1) {
            throw new InvalidArgumentException('Il file non dice di quale conto è: scegli il conto accanto al file.');
        }
        $conti = Conto::query()->withoutGlobalScope('sede')->get();
        $perIban = $conti->filter(fn (Conto $c) => filled($c->iban))->keyBy(fn (Conto $c) => self::iban($c->iban));
        foreach (array_unique(array_column($righe, 'iban')) as $iban) {
            if ($scelto !== null && self::iban($scelto->iban) !== $iban && ($perIban->has($iban) || filled($scelto->iban))) {
                throw new InvalidArgumentException("Nel file c'è il conto {$iban}, che non è quello di {$scelto->nome}. Scegli «Riconosci dal file» o controlla l'IBAN in Conti.");
            }
        }

        $viste = [];
        $nuove = 0;
        $spostati = 0;
        foreach ($righe as $riga) {
            $iban = $riga['iban'] ?? null;
            $conto = $scelto ?? ($iban !== null ? $perIban->get($iban) : null);
            unset($riga['iban']);
            $base = $riga['data'].'|'.number_format($riga['importo'], 2, '.', '').'|'.Str::lower($riga['descrizione']);
            $chi = $conto->id ?? $iban ?? '';
            $volta = $viste[$base.'|'.$chi] = ($viste[$base.'|'.$chi] ?? 0) + 1;
            $nuove += $this->salva($riga + ['nome_file' => mb_substr($nomeFile, 0, 255)], $base.'|'.$volta, $conto, $iban, $conti, $utente, $spostati, $sposta) ? 1 : 0;
        }

        return ['nuove' => $nuove, 'doppie' => count($righe) - $nuove, 'spostati' => $spostati];
    }

    /**
     * Vero se la riga è nuova.
     *
     * @param  array{data: string, importo: float, descrizione: string, nome_file: string, riferimento?: string}  $riga
     * @param  Collection<int, Conto>  $conti
     */
    private function salva(array $riga, string $chiave, ?Conto $conto, ?string $iban, Collection $conti, ?Utente $utente, int &$spostati, bool $sposta): bool
    {
        $impronta = fn (?string $chi): string => hash('sha256', $chiave.($chi === null ? '' : '|'.$chi));
        if ($conto === null && $iban !== null) {
            // Un IBAN che non è in Conti è comunque un altro conto
            return RigaBanca::query()->where('impronta', $impronta(null))->doesntExist()
                && RigaBanca::query()->firstOrCreate(['impronta' => $impronta($iban)], $riga)->wasRecentlyCreated;
        }
        if ($conto === null) {
            // Il file non dice il conto: la riga può essere già arrivata con uno
            return ! RigaBanca::query()->whereIn('impronta', $conti->map(fn (Conto $c) => $impronta($c->id)))->exists()
                && RigaBanca::query()->firstOrCreate(['impronta' => $impronta(null)], $riga)->wasRecentlyCreated;
        }
        if (RigaBanca::query()->where('impronta', $impronta($conto->id))->exists()) {
            return false;
        }
        // Importata senza conto, o prima che il suo IBAN fosse in Conti: è lei, e da ora ha il suo conto
        $vecchia = RigaBanca::query()->whereIn('impronta', [$impronta(null), $impronta($iban ?? self::iban($conto->iban))])->first();
        if ($vecchia !== null) {
            try {
                $spostati += DB::transaction(function () use ($vecchia, $conto, $impronta, $utente, $sposta): int {
                    $vecchia->update(['impronta' => $impronta($conto->id), 'conto_id' => $conto->id]);
                    if (! $sposta && $this->movimentiDi($vecchia->movimento_id, $vecchia->distinta_id, $vecchia->pagamento_cumulativo_id, $vecchia->distinta_bonifici_id)->exists()) {
                        throw new AuthorizationException;
                    }

                    return $this->portaSulConto($vecchia, true, $utente);
                });
            } catch (ValidationException|AuthorizationException) {
                // Il suo movimento non si può spostare: resta senza conto anche la riga, o i due direbbero cose diverse
            }

            return false;
        }

        return RigaBanca::query()->firstOrCreate(['impronta' => $impronta($conto->id)], $riga + ['conto_id' => $conto->id])->wasRecentlyCreated;
    }

    private static function iban(?string $iban): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', (string) $iban));
    }

    /**
     * Proposte per riga, le più probabili per prime.
     *
     * @param  Collection<int, RigaBanca>  $righe
     * @param  bool  $conChiave  le chiede una chiave API, che non ha i permessi di un utente
     * @return array<string, list<Proposta>>
     */
    public function proposte(Collection $righe, bool $conChiave = false): array
    {
        $vede = fn (string $modello): bool => $conChiave || Gate::allows('viewAny', $modello);
        $importi = $righe->map(fn (RigaBanca $r) => number_format(abs((float) $r->importo), 2, '.', ''))->unique()->values()->all();
        if ($importi === []) {
            return [];
        }

        $dal = $righe->min('data')->copy()->subDays(self::GIORNI);
        $al = $righe->max('data')->copy()->addDays(self::GIORNI)->endOfDay();
        $movimenti = Movimento::query()->with('conto')->whereIn('importo', $importi)->whereBetween('data', [$dal, $al])
            // I contanti non passano dal conto
            ->where(fn ($q) => $q->whereNull('metodo')->orWhere('metodo', '!=', 'contanti'))
            ->whereNotIn('id', RigaBanca::query()->whereNotNull('movimento_id')->select('movimento_id'))
            // Le quote di un bonifico unico si abbinano tutte insieme. Un movimento scritto
            // a mano non ha origine: il confronto con NULL lo toglierebbe dall'elenco
            ->where(fn ($q) => $q->whereNull('origine_id')->orWhere('origine_type', '!=', (new Quota)->getMorphClass())->orWhereNotIn('origine_id', PagamentoCumulativoRiga::query()
                ->where('esito', PagamentoCumulativoRiga::PAGATA)->whereNotNull('quota_id')
                ->whereIn('pagamento_cumulativo_id', PagamentoCumulativo::query()->where('gateway', 'bonifico')->select('id'))->select('quota_id')))
            // I pagamenti di una distinta già abbinata stanno tutti nel suo addebito unico
            ->where(fn ($q) => $q->whereNull('origine_id')->orWhereNotIn('origine_id', Bonifico::query()->where('esito', Bonifico::ESITO_ESEGUITO)
                ->whereIn('distinta_id', RigaBanca::query()->whereNotNull('distinta_bonifici_id')->select('distinta_bonifici_id'))->select('documento_id')))
            ->get();
        $distinte = DistintaSepa::query()->with('addebiti')->whereNotNull('esito_il')->whereBetween('addebito_il', [$dal, $al])
            ->whereNotIn('id', RigaBanca::query()->whereNotNull('distinta_id')->select('distinta_id'))->get();
        // Con un bonifico solo si abbina il suo documento
        $uscite = $vede(DistintaBonifici::class)
            ? DistintaBonifici::query()->with('bonifici')->whereBetween('esecuzione_il', [$dal, $al])
                ->whereNotIn('id', RigaBanca::query()->whereNotNull('distinta_bonifici_id')->select('distinta_bonifici_id'))->get()
                ->filter(fn (DistintaBonifici $d) => $d->bonifici->whereNotIn('esito', [Bonifico::ESITO_RESPINTO, Bonifico::ESITO_ANNULLATO])->count() > 1
                    // Già registrati uno per uno: la banca non addebita anche il totale
                    && ($d->eseguita_il !== null || $d->bonifici->doesntContain('esito', Bonifico::ESITO_ESEGUITO)))
            : collect();
        // Documenti dei bonifici che la banca cita con il nostro identificativo
        $citati = Bonifico::query()->whereKey($righe->map(fn (RigaBanca $r) => self::bonificoCitato($r))->filter()->values()->all())->pluck('documento_id', 'id');
        $quote = $vede(Quota::class)
            ? Quota::query()->with(['socio' => fn ($q) => $q->withTrashed()])->whereNull('data_pagamento')->whereIn('importo', $importi)->orderBy('data_scadenza')->limit(2000)->get()
            : collect();
        // Da incassare, o già incassati con un bonifico non ancora abbinato; solo se si vedono tutte le quote
        $cumulativi = $vede(Quota::class)
            ? PagamentoCumulativo::query()->with('righe.quota')->whereIn('importo', $importi)
                ->where(fn ($q) => $q->whereNull('incassato_il')->orWhere('gateway', 'bonifico'))
                ->whereNotIn('id', RigaBanca::query()->whereNotNull('pagamento_cumulativo_id')->select('pagamento_cumulativo_id'))
                ->whereDoesntHave('righe', fn ($q) => $q->whereNotNull('quota_id')->whereNotIn('quota_id', Quota::query()->conAnnullate()->select('id')))->get()
            : collect();
        // L'importo da incassare cambia con la scissione dei pagamenti e le note di credito: si confronta dopo
        $emesse = FatturaEmessa::query()->with('noteCredito')->where('stato', FatturaEmessa::STATO_EMESSA)->whereNull('incassata_il')->get();
        $ricevute = FatturaRicevuta::query()->whereNull('pagata_il')->get();

        $rimborsi = $vede(RimborsoSpese::class)
            ? RimborsoSpese::query()->with(['socio' => fn ($q) => $q->withTrashed()])->where('stato', RimborsoSpese::STATO_APPROVATO)->whereIn('totale', $importi)->get()
            : collect();

        $ricorrenti = PropostaMovimento::query()->daRegistrare()->with('ricorrente')->whereBetween('data', [$dal, $al])->get()
            ->filter(fn (PropostaMovimento $p) => $p->ricorrente !== null && mb_strtolower((string) $p->ricorrente->metodo) !== 'contanti');

        // Movimenti automatici che finiscono con il nome di chi paga ("Quota 2026 — Bianchi Lucia")
        $intestati = array_map(fn (Model $m) => $m->getMorphClass(), [new Quota, new Donazione, new FatturaEmessa, new FatturaRicevuta, new RimborsoSpese]);
        // Anche le quote pagate, annullate, di altre sedi o di importo diverso: chi cita un codice sta pagando quella
        $codici = $quote->isEmpty() ? [] : Quota::ovunque()->conAnnullate()->where('associazione_id', $quote->firstOrFail()->associazione_id)
            ->whereNotNull('codice_pagamento')->pluck('codice_pagamento')
            ->concat(PagamentoCumulativo::query()->pluck('codice'))->mapWithKeys(fn (string $c) => [strtolower($c) => true])->all();
        $proposte = [];
        foreach ($righe as $riga) {
            $importo = abs((float) $riga->importo);
            $entrata = (float) $riga->importo > 0;
            $testo = self::parole($riga->descrizione);
            $uguale = fn (float $altro) => abs($importo - $altro) < 0.005;
            $voci = [];
            $registrati = [];
            $cita = $citati[self::bonificoCitato($riga) ?? ''] ?? null;

            foreach ($movimenti as $m) {
                $giorni = (int) abs($m->data->diffInDays($riga->data));
                if ($uguale((float) $m->importo) && ($m->tipo === Movimento::TIPO_ENTRATA) === $entrata && $giorni <= self::GIORNI) {
                    // La data e l'importo non bastano: due soci pagano la stessa quota lo stesso giorno
                    $conNome = in_array($m->origine_type, $intestati, true) && str_contains((string) $m->descrizione, ' — ') && ! str_ends_with((string) $m->descrizione, ' — Anonimo');
                    // "Rimborso spese — Lucia Bianchi, turno in mensa": il nome sta prima della virgola
                    $intestatario = $m->origine_type === (new RimborsoSpese)->getMorphClass() ? Str::before(Str::after((string) $m->descrizione, ' — '), ', ') : Str::afterLast((string) $m->descrizione, ' — ');
                    $nominato = self::nomina($testo, $conNome ? $intestatario : preg_replace('/^(Quota \d+|Donazione) — /u', '', (string) $m->descrizione));
                    // Il metodo di pagamento può averlo messo sul conto sbagliato: si propone, ma decide una persona
                    $altrove = $m->conto_id !== null && $riga->conto_id !== null && $m->conto_id !== $riga->conto_id;
                    $trovato = $cita !== null ? $m->origine_id === $cita && ! $altrove : $giorni <= 3 && $nominato && ! $altrove;
                    // Se il movimento dice di chi è e quel nome non è nel testo, è di un altro
                    $altrui = ! $nominato && ($conNome || in_array($m->metodo, self::GATEWAY, true));
                    $registrati[] = [$m, $altrui];
                    $voci[] = ['valore' => 'movimento:'.$m->id, 'etichetta' => 'Movimento del '.$m->data->format('d/m/Y').': '.Str::limit((string) $m->descrizione, 70).($altrove ? ' (ora su '.($m->conto->nome ?? 'un altro conto').', si sposterà qui)' : ''), 'sicura' => $trovato, 'peso' => $trovato ? 0 : 1 + $giorni + ($altrui ? 20 : 0)];
                }
            }
            // Il bonifico può essere già in prima nota, a nome della stessa persona o
            // senza dire di chi è (scritto a mano, prenotazione, donazione anonima):
            // pagarci un'altra quota o fattura lo conterebbe due volte
            $dubbia = fn (?string $nome): bool => collect($registrati)->contains(fn (array $r) => ! $r[1] || self::nomina(self::parole($r[0]->descrizione), $nome));
            foreach ($ricorrenti as $p) {
                $giorni = (int) abs($p->data->diffInDays($riga->data));
                $nominato = self::nomina($testo, $p->ricorrente->descrizione);
                // Una bolletta cambia importo ogni volta: allora conta il nome, ma decide una persona
                if (($p->ricorrente->tipo === Movimento::TIPO_ENTRATA) === $entrata && $giorni <= self::GIORNI && ($nominato || $uguale((float) $p->ricorrente->importo))) {
                    $trovato = $nominato && $giorni <= 3 && $uguale((float) $p->ricorrente->importo);
                    $voci[] = ['valore' => 'ricorrente:'.$p->id, 'etichetta' => 'Da registrare: '.Str::limit($p->ricorrente->descrizione, 70).', '.$p->data->format('d/m/Y'), 'sicura' => $trovato, 'dubbia' => $dubbia($p->ricorrente->descrizione), 'peso' => $trovato ? 0 : 2 + $giorni];
                }
            }
            foreach ($entrata ? $distinte : [] as $d) {
                $giorni = (int) abs($d->addebito_il->diffInDays($riga->data));
                if ($uguale($d->incassato()) && $giorni <= self::GIORNI) {
                    $altrove = $this->altrove($riga, distinta: $d->id);
                    $trovato = $altrove === '' && $giorni <= 5 && (self::nomina($testo, 'sdd') || self::nomina($testo, 'sepa') || self::nomina($testo, $d->messaggio));
                    $voci[] = ['valore' => 'distinta:'.$d->id, 'etichetta' => 'Addebiti SEPA del '.$d->addebito_il->format('d/m/Y').', totale incassato'.$altrove, 'sicura' => $trovato, 'peso' => $trovato ? 0 : 2];
                }
            }
            $compatto = str_replace(' ', '', $testo);
            foreach ($entrata ? [] : $uscite as $d) {
                $giorni = (int) abs(($d->eseguita_il ?? $d->esecuzione_il)->diffInDays($riga->data));
                if ($uguale($d->addebitato()) && $giorni <= self::GIORNI) {
                    $citata = str_starts_with((string) $riga->riferimento, $d->messaggio) || str_contains($compatto, strtolower($d->messaggio));
                    $altrove = $this->altrove($riga, bonifici: $d->id);
                    $trovato = $altrove === '' && ($citata || ($giorni <= 5 && (self::nomina($testo, 'distinta') || self::nomina($testo, 'bonifici') || self::nomina($testo, 'sepa'))));
                    $voci[] = ['valore' => 'bonifici:'.$d->id, 'etichetta' => 'Distinta di bonifici del '.$d->esecuzione_il->format('d/m/Y').($d->eseguita_il === null ? ', da segnare eseguita' : '').$altrove, 'sicura' => $trovato, 'peso' => $citata ? -2 : ($trovato ? 0 : 2)];
                }
            }
            foreach ($entrata ? $cumulativi : [] as $c) {
                // Solo con il codice: due famiglie possono dovere la stessa somma
                if ($uguale((float) $c->importo) && str_contains($compatto, strtolower($c->codice))) {
                    // Se una quota è già pagata, forse il bonifico è stato registrato a mano: decide una persona
                    $intero = $c->incassato_il !== null || $c->righe->every(fn (PagamentoCumulativoRiga $r) => PaymentService::parteNonAccreditabile($r->quota, $r) === null);
                    $altrove = $this->altrove($riga, unico: $c->id);
                    $voci[] = ['valore' => 'cumulativo:'.$c->id, 'etichetta' => 'Pagamento unico '.$c->codice.' ('.$c->righe->count().' quote'.($intero ? '' : ', alcune già pagate, annullate o cambiate').')'.$altrove, 'sicura' => $intero && $altrove === '', 'peso' => -2];
                }
            }
            $citata = $quote->first(fn (Quota $q) => $q->codice_pagamento !== null && $uguale((float) $q->importo) && str_contains($compatto, strtolower($q->codice_pagamento)))?->id;
            $citaAltra = $citata === null && $codici !== [] && collect(range(0, max(0, strlen($compatto) - 8)))->contains(fn (int $i) => isset($codici[substr($compatto, $i, 8)]));
            foreach ($entrata ? $quote : [] as $q) {
                // Il codice nella causale vince sui nomi: può pagare un familiare o chiunque altro
                $conCodice = $q->id === $citata;
                // La quota aperta di chi è nel cestino si propone solo con il suo codice
                $perNome = $q->socio?->deleted_at === null;
                if ($uguale((float) $q->importo) && ($conCodice || $perNome && self::nomina($testo, $q->socio?->cognome))) {
                    $trovato = $conCodice || ($citata === null && ! $citaAltra && (self::nomina($testo, $q->socio?->nome) || self::nomina($testo, $q->socio?->codice_fiscale)));
                    $voci[] = ['valore' => 'quota:'.$q->id, 'etichetta' => 'Quota '.$q->annoScritto().' di '.$q->socio?->nome_completo, 'sicura' => $trovato, 'dubbia' => $dubbia($q->socio?->cognome), 'peso' => $conCodice ? -1 : ($trovato ? 0 : 5)];
                }
            }
            foreach ($emesse as $f) {
                if (($f->tipo === FatturaEmessa::TIPO_FATTURA) === $entrata && $f->isDaSaldare() && $uguale($f->daIncassare())) {
                    $trovato = self::nomina($testo, $f->cliente['nome'] ?? null) || self::cita($riga->descrizione, $f->numeroCompleto());
                    $voci[] = ['valore' => 'emessa:'.$f->id, 'etichetta' => ucfirst($f->etichetta()).' a '.($f->cliente['nome'] ?? ''), 'sicura' => $trovato, 'dubbia' => $dubbia($f->cliente['nome'] ?? null), 'peso' => $trovato ? 0 : 6];
                }
            }
            foreach ($ricevute as $f) {
                if ($f->isNotaCredito() === $entrata && $uguale($f->daPagare())) {
                    $trovato = $cita !== null ? $cita === $f->id : self::nomina($testo, $f->fornitore);
                    $voci[] = ['valore' => 'ricevuta:'.$f->id, 'etichetta' => 'Fattura '.$f->numero.' di '.$f->fornitore, 'sicura' => $trovato, 'dubbia' => $cita !== $f->id && $dubbia($f->fornitore), 'peso' => $trovato ? 0 : (self::cita($riga->descrizione, $f->numero) ? 3 : 6)];
                }
            }

            foreach ($entrata ? [] : $rimborsi as $r) {
                if ($uguale((float) $r->totale)) {
                    // Un bonifico di prima della spesa paga altro: si propone, ma decide una persona
                    $ultima = (string) collect($r->voci)->max('data');
                    $prima = $riga->data->toDateString() < $ultima;
                    $trovato = $cita !== null ? $cita === $r->id : ! $prima && self::nomina($testo, $r->socio?->nome_completo);
                    $voci[] = ['valore' => 'rimborso:'.$r->id, 'etichetta' => 'Rimborso a '.($r->socio->nome_completo ?? 'un volontario').': '.Str::limit($r->descrizione, 60).($prima ? ' (spesa del '.Carbon::parse($ultima)->format('d/m/Y').', dopo questa riga)' : ''), 'sicura' => $trovato, 'dubbia' => $cita !== $r->id && $dubbia($r->socio?->cognome), 'peso' => $trovato ? 0 : 6];
                }
            }

            usort($voci, fn (array $a, array $b) => $a['peso'] <=> $b['peso']);
            // Sicura solo se è l'unica: con due candidate decide una persona
            $sicure = count(array_filter($voci, fn (array $v) => $v['sicura']));
            // La prima voce è quella preselezionata: le dubbie vanno in fondo, ma con il posto riservato
            [$dubbie, $altre] = collect($voci)->partition(fn (array $v) => $v['dubbia'] ?? false);
            $dubbie = $dubbie->take(self::VOCI_DUBBIE);
            $voci = $altre->take(self::VOCI - $dubbie->count())->concat($dubbie)->values()->all();
            $proposte[$riga->id] = array_map(fn (array $v) => ['valore' => $v['valore'], 'etichetta' => $v['etichetta'], 'sicura' => $v['sicura'] && $sicure === 1 && ! ($v['dubbia'] ?? false)], $voci);
        }

        // E solo se nessun'altra riga la reclama
        $contese = array_count_values(array_column(array_filter(array_merge(...array_values($proposte)), fn (array $v) => $v['sicura']), 'valore'));

        return array_map(fn (array $voci) => array_map(fn (array $v) => ['sicura' => $v['sicura'] && $contese[$v['valore']] === 1] + $v, $voci), $proposte);
    }

    /**
     * Abbina tutte le righe con una sola proposta sicura.
     *
     * @param  bool  $automatico  come i pagamenti registrati dall'API: attiva anche chi aspettava solo di pagare
     * @return int righe abbinate
     */
    public function abbinaSicure(?Utente $utente, bool $automatico = false): int
    {
        $sicure = [];
        RigaBanca::query()->where('stato', RigaBanca::STATO_NUOVA)->orderBy('data')->orderBy('id')->chunk(200, function (Collection $righe) use (&$sicure, $utente): void {
            foreach ($this->proposte($righe, $utente === null) as $id => $proposte) {
                $sicura = collect($proposte)->firstWhere('sicura', true);
                if ($sicura !== null) {
                    $sicure[$id] = $sicura['valore'];
                }
            }
        });

        $volte = array_count_values($sicure);
        $abbinate = 0;
        foreach (array_filter($sicure, fn (string $valore) => $volte[$valore] === 1) as $id => $valore) {
            try {
                $this->abbina(RigaBanca::query()->findOrFail($id), $valore, $utente, $automatico);
                $abbinate++;
            } catch (ValidationException|AuthorizationException|ModelNotFoundException|QuotaGiaPagataException) {
                // La riga resta da abbinare a mano
            }
        }

        return $abbinate;
    }

    /** Id del bonifico nostro citato dalla banca, se il riferimento ne ha la forma. */
    private static function bonificoCitato(RigaBanca $riga): ?string
    {
        return preg_match('/^([0-9a-f]{8})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{12})$/i', (string) $riga->riferimento, $m) === 1
            ? strtolower(implode('-', array_slice($m, 1))) : null;
    }

    /** Testo ridotto a parole separate da uno spazio, con uno spazio ai lati. */
    private static function parole(?string $testo): string
    {
        return ' '.trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $testo)))).' ';
    }

    /** Vero se il testo contiene tutte le parole del nome, intere e in qualunque ordine. */
    private static function nomina(string $testo, ?string $nome): bool
    {
        $parole = array_filter(explode(' ', trim(self::parole($nome))), fn (string $p) => strlen($p) > 1 && ! in_array($p, self::FORME, true));

        return $parole !== [] && collect($parole)->every(fn (string $p) => str_contains($testo, ' '.$p.' '));
    }

    /** Vero se il testo riporta il numero di documento così com'è scritto ("12/2027" non è in "01/12/2027"). */
    private static function cita(string $testo, string $numero): bool
    {
        return strlen($numero) > 2 && preg_match('#(?<![\w/.\-])'.preg_quote($numero, '#').'(?![\w/])#i', $testo) === 1;
    }

    /** @param  string  $valore  "movimento:{id}", "ricorrente:{id}", "distinta:{id}", "cumulativo:{id}", "quota:{id}", "emessa:{id}", "ricevuta:{id}", "bonifici:{id}" o "rimborso:{id}" */
    public function abbina(RigaBanca $riga, string $valore, ?Utente $utente, bool $automatico = false): void
    {
        [$tipo, $id] = array_pad(explode(':', $valore, 2), 2, '');
        $data = $riga->data->toDateString();
        $importo = abs((float) $riga->importo);
        $entrata = (float) $riga->importo > 0;

        $this->registra($riga, function () use ($riga, $tipo, $id, $data, $importo, $entrata, $utente, $automatico): ?string {
            if ($tipo === 'distinta') {
                $distinta = DistintaSepa::query()->whereNotNull('esito_il')->lockForUpdate()->findOrFail($id);
                $this->pretendi($entrata && abs($distinta->incassato() - $importo) < 0.005, 'La distinta ha un altro totale incassato.');
                $this->pretendi(RigaBanca::query()->where('distinta_id', $id)->doesntExist(), 'La distinta è già abbinata a un\'altra riga.');
                RigaBanca::query()->whereKey($riga->id)->update(['distinta_id' => $distinta->id]);

                return null;
            }
            if ($tipo === 'bonifici') {
                $uscite = DistintaBonifici::query()->with('bonifici')->lockForUpdate()->findOrFail($id);
                $this->autorizza($utente, 'update', $uscite);
                $this->pretendi(! $entrata && abs($uscite->addebitato() - $importo) < 0.005, 'La distinta di bonifici ha un altro totale.');
                $this->pretendi(RigaBanca::query()->where('distinta_bonifici_id', $id)->doesntExist(), 'La distinta è già abbinata a un\'altra riga.');
                if ($uscite->eseguita_il === null) {
                    // Tutto o niente: la banca ha addebitato il totale
                    $avvisi = $this->bonifici->esegui($uscite, $data, [], $utente?->id);
                    $this->pretendi($avvisi === [], implode(' ', $avvisi));
                }
                RigaBanca::query()->whereKey($riga->id)->update(['distinta_bonifici_id' => $uscite->id]);

                return null;
            }
            if ($tipo === 'cumulativo') {
                $unico = PagamentoCumulativo::query()->lockForUpdate()->findOrFail($id);
                $this->pretendi($entrata && abs((float) $unico->importo - $importo) < 0.005, 'Il pagamento unico ha un altro importo.');
                $this->pretendi(RigaBanca::query()->where('pagamento_cumulativo_id', $id)->doesntExist(), 'Il pagamento unico è già abbinato a un\'altra riga.');
                if ($unico->gateway !== 'bonifico') {
                    $this->unici->registraBonifico($unico, $data, $utente, $automatico);
                }
                RigaBanca::query()->whereKey($riga->id)->update(['pagamento_cumulativo_id' => $unico->id]);

                return null;
            }
            if ($tipo === 'movimento') {
                $movimento = Movimento::query()->lockForUpdate()->findOrFail($id);
                $this->pretendi(($movimento->tipo === Movimento::TIPO_ENTRATA) === $entrata && abs((float) $movimento->importo - $importo) < 0.005, 'Il movimento ha un altro importo.');
                $this->pretendi(RigaBanca::query()->where('movimento_id', $id)->doesntExist(), 'Il movimento è già abbinato a un\'altra riga.');

                return $movimento->id;
            }
            if ($tipo === 'ricorrente') {
                $proposta = PropostaMovimento::query()->findOrFail($id);
                $ricorrente = $proposta->ricorrente()->firstOrFail();
                $this->autorizza($utente, 'registra', $ricorrente);
                $this->pretendi(($ricorrente->tipo === Movimento::TIPO_ENTRATA) === $entrata, 'Il movimento ricorrente ha il segno opposto.');

                // Giorno e importo veri sono quelli della banca
                return $this->ricorrenti->registra($proposta, $data, number_format($importo, 2, '.', ''), $utente?->id, $riga->metodo())->id;
            }
            if ($tipo === 'quota') {
                // Quota e socio bloccati prima di ogni altra lettura: i pagamenti
                // dello stesso socio si mettono in fila invece di incrociarsi
                $quota = Quota::query()->lockForUpdate()->findOrFail($id);
                Socio::query()->withoutGlobalScopes()->whereKey($quota->socio_id)->lockForUpdate()->first();
                $this->autorizza($utente, 'registraPagamento', $quota);
                $this->pretendi($entrata && abs((float) $quota->importo - $importo) < 0.005, 'La quota ha un altro importo.');
                $automatico ? $this->pagamenti->registraIncassoAutomatico($quota, 'bonifico', $data, $utente) : $this->pagamenti->registerOfflinePayment($quota, 'bonifico', $data, $utente);

                return $quota->movimento()->value('id');
            }
            if ($tipo === 'rimborso') {
                $rimborso = RimborsoSpese::query()->findOrFail($id);
                $this->autorizza($utente, 'update', $rimborso);
                $this->pretendi(! $entrata && abs((float) $rimborso->totale - $importo) < 0.005, 'Il rimborso ha un altro importo.');
                $this->rimborsi->paga($rimborso, $data, $riga->metodo(), $utente?->id, conBonifico: true);

                return Movimento::query()->withoutGlobalScope('sede')->where('origine_type', $rimborso->getMorphClass())->where('origine_id', $rimborso->id)->value('id');
            }
            $fattura = $tipo === 'emessa' ? FatturaEmessa::query()->findOrFail($id) : FatturaRicevuta::query()->findOrFail($id);
            $this->autorizza($utente, 'update', $fattura);
            if ($fattura instanceof FatturaEmessa) {
                $this->pretendi(($fattura->tipo === FatturaEmessa::TIPO_FATTURA) === $entrata && abs($fattura->daIncassare() - $importo) < 0.005, 'La fattura ha un altro importo.');
                $this->fatture->incassa($fattura, $data, $riga->metodo(), $utente?->id);
            } else {
                $this->pretendi($fattura->isNotaCredito() === $entrata && abs($fattura->daPagare() - $importo) < 0.005, 'La fattura ha un altro importo.');
                $this->fatture->paga($fattura, $data, $riga->metodo(), $fattura->categoria_id, $utente?->id, conBonifico: true);
            }

            return Movimento::query()->where('origine_type', $fattura->getMorphClass())->where('origine_id', $fattura->id)->value('id');
        }, in_array($tipo, ['movimento', 'distinta', 'cumulativo', 'bonifici'], true), $utente);
    }

    /** Movimento nuovo di prima nota dalla riga (spese del conto, bonifici senza quota…). */
    public function creaMovimento(RigaBanca $riga, ?string $categoriaId, string $descrizione, Utente $utente): void
    {
        $this->registra($riga, fn () => Movimento::create([
            'associazione_id' => $riga->associazione_id,
            'tipo' => (float) $riga->importo > 0 ? Movimento::TIPO_ENTRATA : Movimento::TIPO_USCITA,
            'importo' => abs((float) $riga->importo),
            'data' => $riga->data->toDateString(),
            'categoria_id' => $categoriaId,
            'descrizione' => $descrizione,
            'metodo' => $riga->metodo(),
            'conto_id' => $riga->conto_id,
            'registrato_da' => $utente->id,
        ])->id);
    }

    /**
     * Bonifico spontaneo di un donatore: donazione già pagata e movimento
     * collegato alla riga. Importo e data sono quelli della banca.
     *
     * @param  array<string, mixed>  $donatore  nome, codice fiscale, email e scelte del donatore
     */
    public function creaDonazione(RigaBanca $riga, array $donatore, bool $ricevuta): Donazione
    {
        $this->pretendi((float) $riga->importo > 0, 'Solo un\'entrata può essere una donazione.');

        $donazione = null;
        $this->registra($riga, function () use ($riga, $donatore, &$donazione): string {
            $donazione = $this->donazioni->registraPagata([
                'associazione_id' => $riga->associazione_id,
                'importo' => $riga->importo,
                'pagata_at' => $riga->data->toDateString(),
                'gateway' => $riga->metodo(),
            ] + $donatore, ricevuta: false);
            // La prima nota delle donazioni non si ferma sugli errori: qui senza movimento si annulla tutto
            $movimento = Movimento::query()->withoutGlobalScope('sede')->where('origine_type', $donazione->getMorphClass())->where('origine_id', $donazione->id)->value('id');
            $this->pretendi($movimento !== null, 'Il movimento di prima nota non si è registrato: riprova.');

            return $movimento;
        });
        /** @var Donazione $donazione */
        if ($ricevuta) {
            $this->donazioni->inviaRicevutaBestEffort($donazione);
        }

        return $donazione;
    }

    /**
     * Nome, codice fiscale ed email da proporre per la donazione, letti dalla
     * riga o dall'anagrafica dei soci. Senza l'email il riepilogo annuale
     * separerebbe il bonifico dalle altre donazioni della stessa persona. Li conferma una persona: chi ordina il
     * bonifico può non essere il donatore, e il dato finisce nel 730.
     *
     * @param  Collection<int, RigaBanca>  $righe
     * @return array<string, array{nome: string, codice_fiscale: string, email: string}>
     */
    public function donatori(Collection $righe): array
    {
        $entrate = $righe->filter(fn (RigaBanca $r) => (float) $r->importo > 0);
        if ($entrate->isEmpty()) {
            return [];
        }
        $soci = Gate::allows('viewAny', Socio::class) ? Socio::query()->toBase()->get(['nome', 'cognome', 'codice_fiscale', 'email']) : collect();

        return $entrate->mapWithKeys(function (RigaBanca $riga) use ($soci): array {
            $testo = self::parole($riga->descrizione);
            // Con l'omocodia alcune cifre diventano lettere; almeno una cifra, o sarebbe una parola qualunque
            $codice = preg_match('/\b(?=[A-Z]*\d)[A-Z]{6}[\dL-NP-V]{2}[A-Z][\dL-NP-V]{2}[A-Z][\dL-NP-V]{3}[A-Z]\b/i', $riga->descrizione, $m) === 1 ? strtoupper($m[0]) : '';
            $trovati = $codice !== ''
                ? $soci->filter(fn (\stdClass $s) => strtoupper((string) $s->codice_fiscale) === $codice)
                : $soci->filter(fn (\stdClass $s) => self::nomina($testo, $s->cognome) && self::nomina($testo, $s->nome));
            // Due omonimi: meglio niente che il nome sbagliato
            $socio = $trovati->count() === 1 ? $trovati->first() : null;

            return [$riga->id => ['nome' => trim($socio?->nome.' '.$socio?->cognome), 'codice_fiscale' => $codice !== '' ? $codice : (string) $socio?->codice_fiscale, 'email' => (string) $socio?->email]];
        })->all();
    }

    public function preparaCategorie(string $associazioneId): void
    {
        $this->primaNota->seedCategorie($associazioneId);
    }

    /**
     * Prende la riga prima di registrare, così due schede aperte non
     * incassano due volte; se la registrazione fallisce la riga torna libera.
     * L'azione può ripartire da capo: rilegge dal database ciò che modifica.
     *
     * @param  Closure(): (string|null)  $azione
     * @param  bool  $cerano  si abbinano movimenti che c'erano già, falso se nascono adesso
     */
    private function registra(RigaBanca $riga, Closure $azione, bool $cerano = false, ?Utente $utente = null): void
    {
        DB::transaction(function () use ($riga, $azione, $cerano, $utente): void {
            $presa = RigaBanca::query()->whereKey($riga->id)->where('stato', RigaBanca::STATO_NUOVA)->update(['stato' => RigaBanca::STATO_ABBINATA]);
            $this->pretendi($presa === 1, 'Questa riga è già stata trattata.');

            $movimentoId = $azione();
            $riga->refresh()->update(['movimento_id' => $movimentoId]);
            $this->portaSulConto($riga, $cerano, $utente);
        }, self::TENTATIVI);
    }

    /**
     * I movimenti abbinati stanno sul conto dell'estratto, qualunque sia il
     * metodo di pagamento. Spostare quelli che c'erano già chiede gli stessi
     * permessi di «Cambia conto» in prima nota.
     *
     * @return int movimenti spostati
     */
    private function portaSulConto(RigaBanca $riga, bool $cerano, ?Utente $utente): int
    {
        if ($riga->conto_id === null) {
            return 0;
        }

        return $this->movimentiDi($riga->movimento_id, $riga->distinta_id, $riga->pagamento_cumulativo_id, $riga->distinta_bonifici_id)
            ->where(fn ($q) => $q->whereNull('conto_id')->orWhere('conto_id', '!=', $riga->conto_id))
            ->get()->each(function (Movimento $movimento) use ($riga, $cerano, $utente): void {
                if ($cerano) {
                    $this->autorizza($utente, 'update', $movimento);
                    $this->pretendi($movimento->conto_id === null || Conto::query()->whereKey($movimento->conto_id)->exists(), 'Il movimento è sul conto di un\'altra sede.');
                }
                $movimento->update(['conto_id' => $riga->conto_id]);
                $this->accrediti->sposta($movimento);
            })->count();
    }

    /**
     * Movimenti di un abbinamento: quello della riga, o quelli delle quote
     * incassate con la distinta o con il pagamento unico, o i documenti pagati
     * con una distinta di bonifici.
     *
     * @return Builder<Movimento>
     */
    private function movimentiDi(?string $movimento, ?string $distinta, ?string $unico, ?string $bonifici = null): Builder
    {
        $quote = match (true) {
            $distinta !== null => AddebitoSepa::query()->where('distinta_id', $distinta)->where('esito', AddebitoSepa::ESITO_INCASSATO)->pluck('quota_id'),
            $unico !== null => PagamentoCumulativoRiga::query()->where('pagamento_cumulativo_id', $unico)->where('esito', PagamentoCumulativoRiga::PAGATA)->pluck('quota_id'),
            default => collect(),
        };

        $pagati = $bonifici === null ? collect() : Bonifico::query()->where('distinta_id', $bonifici)->where('esito', Bonifico::ESITO_ESEGUITO)
            ->whereNotNull('documento_id')->get(['documento_type', 'documento_id'])->groupBy('documento_type');

        return Movimento::query()->withoutGlobalScope('sede')
            ->where(function ($q) use ($movimento, $quote, $pagati): void {
                $q->whereKey($movimento)->orWhere(fn ($q) => $q->where('origine_type', (new Quota)->getMorphClass())->whereIn('origine_id', $quote->filter()));
                foreach ($pagati as $tipo => $documenti) {
                    $q->orWhere(fn ($q) => $q->where('origine_type', $tipo)->whereIn('origine_id', $documenti->pluck('documento_id')));
                }
            });
    }

    /** Avviso per la proposta se le sue quote stanno su un altro conto, vuoto altrimenti. */
    private function altrove(RigaBanca $riga, ?string $distinta = null, ?string $unico = null, ?string $bonifici = null): string
    {
        $conto = $riga->conto_id === null ? null : $this->movimentiDi(null, $distinta, $unico, $bonifici)
            ->whereNotNull('conto_id')->where('conto_id', '!=', $riga->conto_id)->value('conto_id');

        return $conto === null ? '' : ($bonifici === null ? ' (quote' : ' (movimenti').' ora su '.(Conto::query()->find($conto)->nome ?? 'un altro conto').', si sposteranno qui)';
    }

    private function autorizza(?Utente $utente, string $azione, Model $su): void
    {
        if ($utente !== null) {
            Gate::forUser($utente)->authorize($azione, $su);
        }
    }

    private function pretendi(bool $vero, string $altrimenti): void
    {
        if (! $vero) {
            throw ValidationException::withMessages(['riga' => $altrimenti]);
        }
    }
}
