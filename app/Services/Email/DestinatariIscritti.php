<?php

namespace App\Services\Email;

use App\Models\Account;
use App\Models\Corso;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Models\Squadra;
use App\Models\SquadraMembro;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Tutela;
use App\Services\Asd\AreaIstruttore;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Chi è iscritto a un corso, un evento, una squadra o un turno, per gli avvisi
 * di servizio («domani si comincia alle 9»). Riguardano qualcosa a cui la
 * persona si è iscritta: arrivano anche a chi non vuole le comunicazioni
 * dell'associazione. Per i minorenni scrive a chi ne ha la tutela.
 */
class DestinatariIscritti
{
    /** @var array<string, array{0: class-string<Model>, 1: string, 2: string}> modello, colonna del nome, etichetta */
    public const TIPI = [
        'corso' => [Corso::class, 'nome', 'Iscritti al corso'],
        'evento' => [Evento::class, 'titolo', 'Iscritti all\'evento'],
        'squadra' => [Squadra::class, 'nome', 'Squadra'],
        'turno' => [Turno::class, 'titolo', 'Volontari del turno'],
    ];

    public function __construct(private readonly AreaIstruttore $lezioni) {}

    /**
     * Quello che la persona collegata può vedere, da mostrare nel modulo.
     *
     * @return array{tipo: string, id: string, nome: string, etichetta: string}|null
     */
    public static function scelto(mixed $tipo, mixed $id): ?array
    {
        if (! is_string($tipo) || ! is_string($id) || ! isset(self::TIPI[$tipo])) {
            return null;
        }
        [$modello, $colonna, $etichetta] = self::TIPI[$tipo];
        $record = $modello::query()->find($id);

        return $record !== null && Gate::allows('view', $record)
            ? ['tipo' => $tipo, 'id' => $id, 'nome' => (string) $record->getAttribute($colonna), 'etichetta' => $etichetta]
            : null;
    }

    /**
     * Una voce per persona con un indirizzo che funziona. Non dipende da chi è
     * collegato: gli invii programmati partono senza nessuno.
     *
     * @param  list<string>|null  $sedi
     * @return list<array{email: string, nome: string, cognome: string, socio: ?Socio}>
     */
    public function elenco(string $associazioneId, string $tipo, ?string $id, ?array $sedi = null): array
    {
        $evento = $tipo === 'evento' ? Evento::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('associazione_id', $associazioneId)->find($id) : null;
        $ids = match ($tipo) {
            'corso' => IscrizioneCorso::query()->withoutGlobalScopes()->where('corso_id', $id)->where('stato', IscrizioneCorso::STATO_ATTIVA)->pluck('socio_id')->all(),
            'squadra' => SquadraMembro::query()->withoutGlobalScopes()->where('squadra_id', $id)->pluck('socio_id')->all(),
            'turno' => TurnoAssegnazione::query()->withoutGlobalScopes()->where('turno_id', $id)->where('stato', '!=', TurnoAssegnazione::STATO_RINUNCIATO)->pluck('socio_id')->all(),
            'evento' => $evento === null ? [] : $this->sociEvento($evento),
            default => [],
        };

        $voci = [];
        $aggiungi = function (Collection $soci) use (&$voci): void {
            /** @var Collection<int, Socio> $soci */
            foreach ($soci as $socio) {
                $email = $this->indirizzo($socio);
                if ($email !== null) {
                    $voci[] = ['email' => $email, 'nome' => $socio->nome, 'cognome' => $socio->cognome, 'socio' => $socio];
                }
            }
        };
        $soci = $this->soci($associazioneId, $ids, $sedi);
        $aggiungi($soci);

        // Le prenotazioni del sito: chi vede solo alcune sedi raggiunge quelle dei loro eventi
        if ($evento !== null && ($sedi === null || in_array($evento->sede_id, $sedi, true))) {
            // Il posto di un minorenne riguarda chi ne ha la tutela oggi, non chi l'aveva quando ha prenotato
            $aggiungi($this->soci($associazioneId, $this->prenotazioni($evento)->whereNotNull('socio_tutelato_id')->whereNotIn('socio_tutelato_id', $soci->modelKeys())->pluck('socio_tutelato_id')->all(), null));
            $gia = array_map(fn (array $v): string => mb_strtolower($v['email']), $voci);
            foreach ($this->prenotati($evento) as $account) {
                if (! in_array(mb_strtolower($account->email), $gia, true)) {
                    $voci[] = ['email' => $account->email, 'nome' => $account->nome, 'cognome' => $account->cognome, 'socio' => null];
                }
            }
        }

        return $voci;
    }

    /** @return array<int, string> */
    private function sociEvento(Evento $evento): array
    {
        $partecipanti = EventoPartecipante::query()->withoutGlobalScopes()->where('evento_id', $evento->id)
            ->where('stato_partecipazione', '!=', EventoPartecipante::STATO_NON_PARTECIPA)->pluck('socio_id')->all();

        // Una lezione riguarda chi frequenta il corso quel giorno
        return $evento->corso_id === null ? $partecipanti : [...$partecipanti, ...$this->lezioni->elenco($evento)->modelKeys()];
    }

    /**
     * Chi ha il posto: non chi aspetta in lista, deve ancora pagare o essere approvato.
     *
     * @return Builder<Prenotazione>
     */
    private function prenotazioni(Evento $evento): Builder
    {
        return Prenotazione::query()->withoutGlobalScopes()->where('evento_id', $evento->id)
            ->whereIn('stato', [Prenotazione::STATO_CONFERMATA, Prenotazione::STATO_ACCONTO_PAGATO]);
    }

    /** @return Collection<int, Account> chi ha prenotato per sé */
    private function prenotati(Evento $evento): Collection
    {
        return Account::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $evento->associazione_id)->where('attivo', true)->whereNotNull('email')->whereNotNull('email_verified_at')
            ->whereIn('id', $this->prenotazioni($evento)->whereNull('socio_tutelato_id')->select('account_id'))
            ->orderBy('cognome')->orderBy('nome')->orderBy('id')->get();
    }

    /**
     * @param  array<int, string>  $ids
     * @param  list<string>|null  $sedi
     * @return Collection<int, Socio>
     */
    private function soci(string $associazioneId, array $ids, ?array $sedi): Collection
    {
        return Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $associazioneId)->whereIn('id', $ids)->whereNotIn('stato', Socio::STATI_FUORI)
            ->when($sedi !== null, fn ($q) => $q->whereIn('sede_id', $sedi))
            ->orderBy('cognome')->orderBy('nome')->orderBy('id')->get();
    }

    /**
     * Per un minorenne l'indirizzo del tutore scritto nella scheda, o quello
     * dell'account che lo segue dal sito. Se una tutela è finita, un indirizzo
     * della scheda può essere di chi l'ha persa: vale solo se è di chi ce l'ha oggi.
     */
    private function indirizzo(Socio $socio): ?string
    {
        $suo = filled($socio->email) && ! $socio->emailNonFunziona() ? $socio->email : null;
        if (! $socio->isMinorenne()) {
            return $suo;
        }
        $tutore = trim((string) $socio->tutore_email);
        if ($tutore !== '' && Tutela::indirizzoAffidabile($socio, $tutore)) {
            return $tutore;
        }
        $tutore = Account::query()->withoutGlobalScopes()->whereKey(Tutela::perSocio($socio)?->account_id)->value('email');

        return filled($tutore) ? $tutore : ($suo !== null && Tutela::indirizzoAffidabile($socio, $suo) ? $suo : null);
    }
}
