<?php

namespace App\Services\Prenotazioni;

use App\Models\Associazione;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Services\Asd\AreaIstruttore;
use App\Services\Economia\SollecitoQuoteService;
use App\Services\Email\EmailLayout;
use App\Services\Email\EmailService;
use Illuminate\Support\Collection;

/**
 * Avvisa dell'annullo o del rinvio i soci che contavano di esserci senza una
 * prenotazione: chi frequenta il corso, o chi è fra i partecipanti. Chi ha
 * prenotato riceve già la notifica della sua prenotazione. I messaggi passano
 * dalla coda delle email, che li manda anche come notifica sul telefono.
 */
class AvvisiCambioEvento
{
    public function __construct(
        private readonly AreaIstruttore $lezioni,
        private readonly EmailService $email,
        private readonly EmailLayout $layout,
    ) {}

    /**
     * Da calcolare prima di spostare la data: per una lezione conta chi
     * frequenta quel giorno.
     *
     * @return Collection<int, Socio>
     */
    public function soci(Evento $evento): Collection
    {
        if ($evento->corso_id !== null) {
            return $this->lezioni->elenco($evento);
        }

        $partecipanti = EventoPartecipante::allTenants()->where('evento_id', $evento->id)
            ->where('stato_partecipazione', '!=', EventoPartecipante::STATO_NON_PARTECIPA)->select('socio_id');
        $prenotati = Prenotazione::allTenants()->where('evento_id', $evento->id)
            ->whereNotIn('stato', [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA])
            ->with(['account' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->map(fn (Prenotazione $p) => $p->socio_tutelato_id ?? $p->account?->socio_id)->filter()->unique()->values();

        return Socio::allTenants()->where('associazione_id', $evento->associazione_id)
            ->whereIn('id', $partecipanti)->whereNotIn('id', $prenotati)
            ->orderBy('cognome')->orderBy('nome')->get();
    }

    /**
     * Mette in coda un messaggio per ognuno, al tutore per i minori senza
     * email. Chi non ha un indirizzo che funziona resta fuori.
     *
     * @param  Collection<int, Socio>  $soci
     * @return int messaggi in coda
     */
    public function accoda(Evento $evento, Collection $soci): int
    {
        $associazione = Associazione::query()->findOrFail($evento->associazione_id);
        $titolo = $evento->titolo;
        $quando = fn (?\DateTimeInterface $data): string => $data?->format('d/m/Y H:i') ?? '';
        [$oggetto, $testo] = $evento->isAnnullato()
            ? ['Annullato: '.$titolo, '"'.$titolo.'" del '.$quando($evento->data_evento).' è annullato.']
            : ['Nuova data: '.$titolo, '"'.$titolo.'" è rinviato: non più il '.$quando($evento->rinviato_dal).', ma il '.$quando($evento->data_evento).'.'];

        $accodati = 0;
        foreach ($soci as $socio) {
            $indirizzo = SollecitoQuoteService::indirizzo($socio);
            if ($indirizzo === null) {
                continue;
            }
            $corpo = '<p>Ciao '.e($socio->nome).',</p><p>'.e($testo).'</p>'
                .(filled($evento->avviso_cambio) ? '<p>'.nl2br(e($evento->avviso_cambio)).'</p>' : '');
            $this->email->queueEmail(
                $associazione->id,
                $indirizzo,
                trim($socio->nome.' '.$socio->cognome),
                mb_substr($oggetto, 0, 200),
                $this->layout->wrap($corpo, $associazione, $socio),
                $socio->id,
            );
            $accodati++;
        }

        return $accodati;
    }
}
