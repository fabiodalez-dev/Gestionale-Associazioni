<?php

namespace App\Services\Dashboard;

use App\Models\Associazione;
use App\Models\Conto;
use App\Models\EmailLog;
use App\Models\Evento;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Services\Economia\SaldiConti;
use App\Services\Economia\Scadenzario;
use App\Support\ContestoDiSistema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Numeri della settimana per una persona, da mandare per email: solo ciò che
 * potrebbe aprire nel pannello, con i suoi permessi e le sue sedi. Conteggi,
 * importi e titoli di eventi: mai nomi di persone.
 */
class RiepilogoSettimanale
{
    /** Giorni guardati in avanti. */
    private const GIORNI = 14;

    /** Eventi e conti scritti uno per uno; degli altri si dice il numero. */
    private const RIGHE = 5;

    public function __construct(private readonly Scadenzario $scadenzario, private readonly SaldiConti $saldi) {}

    /**
     * Righe del riepilogo; vuoto se non c'è niente da dire. I saldi da soli
     * non bastano: ci sono ogni settimana.
     *
     * @return list<array{titolo: string, testo: string, url: string}>
     */
    public function calcola(Utente $utente, Associazione $associazione): array
    {
        // Tenant e sedi li decidono gli scope dei modelli, che leggono l'utente
        // collegato e la sessione: qui si lavora come se fosse entrata la persona
        return ContestoDiSistema::esegui(function () use ($utente, $associazione): array {
            auth()->guard('web')->setUser($utente);
            session(['associazione_id' => $associazione->id]);

            $oggi = now('Europe/Rome')->startOfDay();
            $righe = array_values(array_filter([
                $utente->can('viewAny', RichiestaIscrizione::class) ? $this->iscrizioni($associazione, $oggi) : null,
                $utente->can('viewAny', Quota::class) ? $this->quoteIncassate($oggi) : null,
                $utente->can('viewAny', Quota::class) ? $this->quoteScadute() : null,
                $this->scadenze($utente, $oggi),
                $utente->can('viewAny', Evento::class) ? $this->eventi($oggi) : null,
                $utente->can('viewAny', Turno::class) ? $this->turni($oggi) : null,
                $utente->can('viewAny', EmailLog::class) && $utente->can('viewAny', Socio::class) ? $this->indirizzi() : null,
            ]));
            $conti = $righe !== [] && $utente->can('viewAny', Conto::class) ? $this->conti($oggi) : null;

            return $conti === null ? $righe : [...$righe, $conti];
        });
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function iscrizioni(Associazione $associazione, Carbon $oggi): ?array
    {
        $domande = RichiestaIscrizione::query()->inAttesa()->oldest('created_at')->get(['id', 'created_at']);
        if ($domande->isEmpty()) {
            return null;
        }
        $entro = $domande->first()->decidereEntro($associazione->iscrizioni()->giorni_decisione);
        $giorni = $entro === null ? 0 : (int) round($oggi->diffInDays($entro));

        return $this->riga('Domande di iscrizione', $this->numero($domande->count(), 'in attesa', 'in attesa').match (true) {
            $entro === null => '',
            $giorni < 0 => '. Il termine per decidere sulla prima è passato il '.$entro->format('d/m/Y'),
            $giorni === 0 => '. Il termine per decidere sulla prima è oggi',
            default => '. Per decidere sulla prima '.($giorni === 1 ? 'resta 1 giorno' : "restano {$giorni} giorni"),
        }, route('richieste-iscrizione.index'));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function quoteIncassate(Carbon $oggi): ?array
    {
        return $this->quote('Quote incassate negli ultimi 7 giorni', Quota::query()
            ->whereDate('data_pagamento', '>=', $oggi->copy()->subDays(7)->toDateString())
            ->whereDate('data_pagamento', '<', $oggi->toDateString()), Quota::STATO_PAGATA);
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function quoteScadute(): ?array
    {
        return $this->quote('Quote scadute e non pagate', Quota::query()->senzaCestinati()->conStato(Quota::STATO_SCADUTA), Quota::STATO_SCADUTA);
    }

    /**
     * @param  Builder<Quota>  $quote
     * @return array{titolo: string, testo: string, url: string}|null
     */
    private function quote(string $titolo, Builder $quote, string $stato): ?array
    {
        $numero = (clone $quote)->count();

        return $numero === 0 ? null : $this->riga($titolo, "{$numero}, per ".$this->euro((float) $quote->sum('importo')), route('quote.index', ['status' => $stato]));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function scadenze(Utente $utente, Carbon $oggi): ?array
    {
        // Giorni interi e nello stesso fuso delle date salvate, come nella pagina dello scadenzario
        $dal = Carbon::parse($oggi->toDateString());
        $al = $dal->copy()->addDays(self::GIORNI)->endOfDay();
        // Le domande di iscrizione hanno già la loro riga. I titoli contengono nomi: bastano i tipi
        $tipi = $this->scadenzario->voci($utente, $dal, $al)->where('tipo', '!=', 'iscrizione')->countBy('tipo');
        if ($tipi->isEmpty()) {
            return null;
        }

        return $this->riga('Scadenze dei prossimi '.self::GIORNI.' giorni', $tipi->sum().' in tutto: '
            .$tipi->map(fn (int $numero, string $tipo) => mb_strtolower(Scadenzario::FONTI[$tipo][0][2] ?? $tipo)." {$numero}")->implode(', '),
            route('scadenzario.index', ['dal' => $dal->toDateString(), 'al' => $al->toDateString()]));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function eventi(Carbon $oggi): ?array
    {
        // Le lezioni dei corsi si ripetono ogni settimana: qui farebbero solo rumore
        $eventi = Evento::query()->nonAnnullati()->conPostiOccupati()->whereNull('corso_id')->where('stato_pubblicazione', '!=', Evento::STATO_ARCHIVIATO)
            ->whereDate('data_evento', '>=', $oggi->toDateString())->whereDate('data_evento', '<=', $oggi->copy()->addDays(self::GIORNI)->toDateString())
            ->orderBy('data_evento')->get();
        if ($eventi->isEmpty()) {
            return null;
        }

        return $this->riga('Eventi dei prossimi '.self::GIORNI.' giorni', $this->elenco($eventi->map(fn (Evento $e): string => $e->titolo.' il '.$e->data_evento->format('d/m')
            .', '.$this->numero((int) $e->getAttribute('posti_occupati'), 'posto prenotato', 'posti prenotati'))->values()->all(), 'altri'), route('eventi.index'));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function turni(Carbon $oggi): ?array
    {
        $scoperti = Turno::query()->aperti()
            ->whereDoesntHave('evento', fn (Builder $q) => $q->withoutGlobalScopes()->whereNotNull('annullato_at'))
            ->whereDate('data', '>=', $oggi->toDateString())->whereDate('data', '<=', $oggi->copy()->addDays(self::GIORNI)->toDateString())
            // Un volontario di un'altra sede occupa il posto anche per chi non lo vede
            ->withCount(['assegnazioni as occupati' => fn (Builder $q) => $q->withoutGlobalScope('sede')->whereIn('stato', [TurnoAssegnazione::STATO_PROPOSTO, TurnoAssegnazione::STATO_CONFERMATO])])
            ->orderBy('data')->get()->filter(fn (Turno $t): bool => $t->posti > (int) $t->getAttribute('occupati'));
        if ($scoperti->isEmpty()) {
            return null;
        }

        return $this->riga('Turni scoperti dei prossimi '.self::GIORNI.' giorni', $this->numero($scoperti->count(), 'con posti liberi', 'con posti liberi')
            .'. Il primo è il '.$scoperti->first()->data->format('d/m'), route('turni.index'));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function indirizzi(): ?array
    {
        $numero = Socio::query()->where('email_errori', '>=', Socio::EMAIL_ERRORI_MASSIMI)->count();

        return $numero === 0 ? null : $this->riga('Indirizzi email da correggere', $this->numero($numero, 'socio non riceve le email', 'soci non ricevono le email'), route('email-recapiti.index'));
    }

    /** @return array{titolo: string, testo: string, url: string}|null */
    private function conti(Carbon $oggi): ?array
    {
        $saldi = [];
        foreach (Conto::query()->where('attivo', true)->orderBy('nome')->get() as $conto) {
            $saldo = $this->saldi->al($conto, $oggi);
            if ($saldo !== null) {
                $saldi[] = $conto->nome.' '.$this->euro($saldo);
            }
        }

        return $saldi === [] ? null : $this->riga('Saldi di oggi', $this->elenco($saldi, 'altri conti'), route('conti.index'));
    }

    /** @param list<string> $voci */
    private function elenco(array $voci, string $altri): string
    {
        $resto = count($voci) - self::RIGHE;

        return implode('; ', array_slice($voci, 0, self::RIGHE)).($resto > 0 ? "; {$altri}: {$resto}" : '');
    }

    private function numero(int $numero, string $uno, string $molti): string
    {
        return $numero.' '.($numero === 1 ? $uno : $molti);
    }

    private function euro(float $importo): string
    {
        return '€ '.number_format($importo, 2, ',', '.');
    }

    /** @return array{titolo: string, testo: string, url: string} */
    private function riga(string $titolo, string $testo, string $url): array
    {
        return ['titolo' => $titolo, 'testo' => $testo, 'url' => $url];
    }
}
