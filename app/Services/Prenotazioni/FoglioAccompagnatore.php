<?php

namespace App\Services\Prenotazioni;

use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Models\Socio;
use Illuminate\Support\Str;

/**
 * Chi porta con sé l'accompagnatore di un'uscita: una riga per persona, con
 * chi ha prenotato dal sito e i soci iscritti dalla segreteria.
 *
 * @phpstan-type Riga array{nome: string, tariffa: string|null, telefono: string|null, nascita: string|null, cf: string|null}
 */
class FoglioAccompagnatore
{
    /**
     * @param  bool  $datiSoci  telefono e dati anagrafici dei soci, per chi può vederli
     * @return array{confermati: list<Riga>, da_saldare: list<Riga>, in_sospeso: int, lista_attesa: int}
     */
    public function per(Evento $evento, bool $datiSoci): array
    {
        $prenotazioni = Prenotazione::query()->where('evento_id', $evento->id)
            ->with(['partecipanti' => fn ($q) => $q->orderBy('posto'), 'account' => fn ($q) => $q->withTrashed(), 'account.socio' => fn ($q) => $q->withoutGlobalScope('sede'), 'socioTutelato' => fn ($q) => $q->withoutGlobalScope('sede')])
            ->orderBy('created_at')->orderBy('id')->get();
        $di = fn (string ...$stati) => $prenotazioni->whereIn('stato', $stati);
        $confermate = $di(Prenotazione::STATO_CONFERMATA);
        $nominativi = $confermate->merge($di(Prenotazione::STATO_ACCONTO_PAGATO))->flatMap(fn (Prenotazione $p) => $p->partecipanti);

        $soci = EventoPartecipante::query()->where('evento_id', $evento->id)->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')])->get()
            ->map(fn (EventoPartecipante $p): ?Socio => $p->socio)->filter()
            // Uno che ha anche il posto prenotato è già in elenco, ma solo se c'è il suo nome: si può prenotare per altri
            ->reject(fn (Socio $s): bool => $nominativi->contains(fn (PrenotazionePartecipante $n): bool => $this->stessaPersona($s, $n)))
            ->map(fn (Socio $s): array => [
                'nome' => $s->cognome.' '.$s->nome, 'tariffa' => 'Iscritto dalla segreteria',
                'telefono' => $datiSoci ? $s->telefono : null,
                'nascita' => $datiSoci ? $s->data_nascita?->format('d/m/Y') : null,
                'cf' => $datiSoci ? $s->codice_fiscale : null,
            ]);

        return [
            'confermati' => $this->ordina([...$confermate->flatMap($this->righe(...)), ...$soci]),
            'da_saldare' => $this->ordina($di(Prenotazione::STATO_ACCONTO_PAGATO)->flatMap($this->righe(...))->all()),
            'in_sospeso' => (int) $di(Prenotazione::STATO_IN_ATTESA_PAGAMENTO, Prenotazione::STATO_IN_APPROVAZIONE)->sum('posti'),
            'lista_attesa' => (int) $di(Prenotazione::STATO_LISTA_ATTESA)->sum('posti'),
        ];
    }

    /**
     * Una riga per posto: quelli senza nominativo (non chiesto, o chiesto dopo)
     * portano il nome di chi ha prenotato, così nessuno manca dal conto.
     *
     * @return list<Riga>
     */
    private function righe(Prenotazione $prenotazione): array
    {
        $telefono = $prenotazione->telefono ?? $prenotazione->account?->telefono;
        $righe = [];
        foreach ($prenotazione->partecipanti as $p) {
            $righe[] = ['nome' => $p->cognome.' '.$p->nome, 'tariffa' => $p->tariffa, 'telefono' => $telefono, 'nascita' => $p->data_nascita?->format('d/m/Y'), 'cf' => $p->codice_fiscale];
        }
        $chi = $prenotazione->socioTutelato ?? $prenotazione->account->socio ?? $prenotazione->account;
        $chi = $chi === null ? $prenotazione->codice : trim($chi->cognome.' '.$chi->nome);
        for ($i = count($righe) + 1; $i <= $prenotazione->posti; $i++) {
            $righe[] = ['nome' => $chi.($prenotazione->posti > 1 ? " (posto {$i} di {$prenotazione->posti})" : ''), 'tariffa' => null, 'telefono' => $telefono, 'nascita' => null, 'cf' => null];
        }

        return $righe;
    }

    /** Il codice fiscale, se c'è da tutte e due le parti; altrimenti nome, cognome e, se c'è, la data di nascita. */
    private function stessaPersona(Socio $socio, PrenotazionePartecipante $nominativo): bool
    {
        if (filled($socio->codice_fiscale) && filled($nominativo->codice_fiscale)) {
            return strcasecmp($socio->codice_fiscale, $nominativo->codice_fiscale) === 0;
        }
        $uguali = fn (?string $a, ?string $b): bool => Str::slug((string) $a) === Str::slug((string) $b);

        return $uguali($socio->nome, $nominativo->nome) && $uguali($socio->cognome, $nominativo->cognome)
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
