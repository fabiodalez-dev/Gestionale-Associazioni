<?php

namespace App\Services\Prenotazioni;

use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Models\Socio;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Chi porta con sé l'accompagnatore di un'uscita: una riga per persona, con
 * chi ha prenotato dal sito e i soci iscritti dalla segreteria.
 *
 * @phpstan-type Riga array{nome: string, tariffa: string|null, telefono: string|null, nascita: string|null, cf: string|null, emergenza: string|null, posizione: string|null}
 */
class FoglioAccompagnatore
{
    /**
     * @param  bool  $datiSoci  telefono e dati anagrafici dei soci, per chi può vederli
     * @return array{confermati: list<Riga>, da_saldare: list<Riga>, posizioni: array<string, int>|null, in_sospeso: int, lista_attesa: int}
     */
    public function per(Evento $evento, bool $datiSoci): array
    {
        $prenotazioni = Prenotazione::query()->where('evento_id', $evento->id)
            ->with(['partecipanti' => fn ($q) => $q->orderBy('posto'), 'account' => fn ($q) => $q->withTrashed(), 'account.socio' => fn ($q) => $q->withoutGlobalScope('sede'), 'socioTutelato' => fn ($q) => $q->withoutGlobalScope('sede')])
            ->orderBy('created_at')->orderBy('id')->get();
        $di = fn (string ...$stati) => $prenotazioni->whereIn('stato', $stati);
        $confermate = $di(Prenotazione::STATO_CONFERMATA);
        $nominativi = $confermate->merge($di(Prenotazione::STATO_ACCONTO_PAGATO))->flatMap(fn (Prenotazione $p) => $p->partecipanti);

        // Chi può vedere i soci vede anche chi, tra i partecipanti, lo è
        $posizioni = $datiSoci ? PosizionePartecipanti::per($evento, $nominativi) : null;
        $segreteria = $this->soloSegreteria($evento, $nominativi);
        // Chi è prenotato senza un account ha il telefono solo nella scheda
        $senzaAccount = $prenotazioni->whereNull('account_id')->map(fn (Prenotazione $p): ?Socio => $p->socioTutelato)->filter()->toBase();
        $visibili = $datiSoci ? $this->visibili($segreteria->concat($senzaAccount)) : new Collection;
        $soci = $segreteria
            ->map(fn (Socio $s): array => [
                'nome' => $s->cognome.' '.$s->nome, 'tariffa' => 'Iscritto dalla segreteria',
                'telefono' => $visibili->has($s->id) ? $s->telefono : null,
                'nascita' => $visibili->has($s->id) ? $s->data_nascita?->format('d/m/Y') : null,
                'cf' => $visibili->has($s->id) ? $s->codice_fiscale : null,
                'emergenza' => null,
                'posizione' => $posizioni?->delSocio($s),
            ]);
        $righe = fn (Prenotazione $p): array => $this->righe($p, $posizioni, $visibili);
        $confermati = $this->ordina([...$confermate->flatMap($righe), ...$soci]);
        $daSaldare = $this->ordina($di(Prenotazione::STATO_ACCONTO_PAGATO)->flatMap($righe)->all());

        return [
            'confermati' => $confermati,
            'da_saldare' => $daSaldare,
            'posizioni' => $datiSoci ? PosizionePartecipanti::conta(array_column([...$confermati, ...$daSaldare], 'posizione')) : null,
            'in_sospeso' => (int) $di(Prenotazione::STATO_IN_ATTESA_PAGAMENTO, Prenotazione::STATO_IN_APPROVAZIONE)->sum('posti'),
            'lista_attesa' => (int) $di(Prenotazione::STATO_LISTA_ATTESA)->sum('posti'),
        ];
    }

    /**
     * Una riga per posto: quelli senza nominativo (non chiesto, o chiesto dopo)
     * portano il nome di chi ha prenotato, così nessuno manca dal conto.
     *
     * @param  Collection<string, int>  $visibili  soci di cui si può mostrare il telefono
     * @return list<Riga>
     */
    private function righe(Prenotazione $prenotazione, ?PosizionePartecipanti $posizioni, Collection $visibili): array
    {
        $telefono = $prenotazione->telefono ?? $prenotazione->account->telefono
            ?? ($prenotazione->account_id === null && $visibili->has((string) $prenotazione->socio_tutelato_id) ? $prenotazione->socioTutelato->telefono : null);
        $righe = [];
        foreach ($prenotazione->partecipanti as $p) {
            $righe[] = ['nome' => $p->cognome.' '.$p->nome, 'tariffa' => $p->tariffa, 'telefono' => $telefono, 'nascita' => $p->data_nascita?->format('d/m/Y'), 'cf' => $p->codice_fiscale, 'emergenza' => $p->contattoEmergenza(), 'posizione' => $posizioni?->delNominativo($p)];
        }
        $chi = $prenotazione->socioTutelato ?? $prenotazione->account->socio ?? $prenotazione->account;
        $chi = $chi === null ? $prenotazione->codice : trim($chi->cognome.' '.$chi->nome);
        for ($i = count($righe) + 1; $i <= $prenotazione->posti; $i++) {
            $righe[] = ['nome' => $chi.($prenotazione->posti > 1 ? " (posto {$i} di {$prenotazione->posti})" : ''), 'tariffa' => null, 'telefono' => $telefono, 'nascita' => null, 'cf' => null, 'emergenza' => null, 'posizione' => $posizioni === null ? null : $this->senzaNome($prenotazione, $posizioni)];
        }

        return $righe;
    }

    /** Un posto solo è di chi ha prenotato; di più, senza nomi, possono essere di chiunque. */
    public function senzaNome(Prenotazione $prenotazione, PosizionePartecipanti $posizioni): string
    {
        $titolare = $prenotazione->socioTutelato ?? $prenotazione->account?->socio;

        return $titolare !== null && $prenotazione->posti === 1 ? $posizioni->delSocio($titolare) : PosizionePartecipanti::DA_VERIFICARE;
    }

    /**
     * I soci iscritti dalla segreteria che non hanno già un posto a loro nome,
     * di tutte le sedi: in viaggio ci vanno anche loro.
     *
     * @param  Collection<int, PrenotazionePartecipante>  $nominativi  di chi ha confermato o versato l'acconto
     * @return Collection<int, Socio>
     */
    public function soloSegreteria(Evento $evento, Collection $nominativi): Collection
    {
        return EventoPartecipante::query()->withoutGlobalScope('sede')->where('evento_id', $evento->id)->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')])->get()->toBase()
            ->map(fn (EventoPartecipante $p): ?Socio => $p->socio)->filter()
            // Uno che ha anche il posto prenotato è già in elenco, ma solo se c'è il suo nome: si può prenotare per altri
            ->reject(fn (Socio $s): bool => $nominativi->contains(fn (PrenotazionePartecipante $n): bool => $this->stessaPersona($s, $n)))->values();
    }

    /**
     * Di quali di questi soci si possono mostrare telefono e dati anagrafici: chi
     * è limitato ad alcune sedi, dei soci delle altre legge solo il nome.
     *
     * @param  Collection<int, Socio>  $soci
     * @return Collection<string, int>
     */
    public function visibili(Collection $soci): Collection
    {
        return Gate::allows('viewAny', Socio::class) ? Socio::query()->whereKey($soci->pluck('id')->all())->toBase()->pluck('id')->flip() : new Collection;
    }

    /** Il codice fiscale, se c'è da tutte e due le parti; altrimenti nome, cognome e, se c'è, la data di nascita. */
    private function stessaPersona(Socio $socio, PrenotazionePartecipante $nominativo): bool
    {
        if (filled($socio->codice_fiscale) && filled($nominativo->codice_fiscale)) {
            return strcasecmp($socio->codice_fiscale, $nominativo->codice_fiscale) === 0;
        }

        return PosizionePartecipanti::nome($socio->cognome, $socio->nome) === PosizionePartecipanti::nome($nominativo->cognome, $nominativo->nome)
            && ($socio->data_nascita === null || $nominativo->data_nascita === null || $socio->data_nascita->isSameDay($nominativo->data_nascita));
    }

    /**
     * @param  array<int, Riga>  $righe
     * @return list<Riga>
     */
    private function ordina(array $righe): array
    {
        return array_values(collect($righe)->sortBy(fn (array $r): string => Str::ascii(mb_strtolower($r['nome'])), SORT_NATURAL)->all());
    }
}
