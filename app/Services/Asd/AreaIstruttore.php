<?php

namespace App\Services\Asd;

use App\Models\Carnet;
use App\Models\Evento;
use App\Models\EventoPartecipante;
use App\Models\IscrizioneCorso;
use App\Models\IscrizioneCorsoPeriodo;
use App\Models\Istruttore;
use App\Models\OraIstruttore;
use App\Models\PropostaOre;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Tessere\CheckinTesseraService;
use App\Services\Tessere\SocioNonAmmessoException;
use App\Settings\CorsiSettings;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Area dell'istruttore dentro l'area soci: le sue lezioni, l'appello, le sue
 * ore. Vede le stesse lezioni che contano per le sue ore: quelle affidate a
 * lui e, nei corsi assegnati, quelle senza un istruttore indicato. Mai quelle
 * di un collega.
 *
 * L'appello aggiunge presenze e non ne toglie: un ingresso scalato da un
 * carnet si restituisce dal gestionale.
 */
class AreaIstruttore
{
    /** Quanto indietro si aprono le lezioni (l'elenco contiene dati di altri soci). */
    public const GIORNI_PRIMA = 30;

    public const GIORNI_DOPO = 14;

    /** Fino a quando si può fare o completare l'appello. */
    public const GIORNI_APPELLO = 7;

    public function __construct(
        private readonly OreIstruttoriService $ore,
        private readonly CheckinTesseraService $checkin,
        private readonly CarnetService $carnet,
        private readonly CertificatiMedici $certificati,
    ) {}

    /** Scheda istruttore attiva del socio, null se l'area è spenta, il socio non insegna o non è attivo. */
    public function istruttore(Socio $socio): ?Istruttore
    {
        $associazione = $socio->associazione;
        if (! $socio->isAttivo() || $associazione?->corsi() === null || ! $associazione->impostazioni(CorsiSettings::class)->area_istruttori) {
            return null;
        }

        return Istruttore::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('attivo', true)
            ->orderBy('created_at')
            ->first();
    }

    /**
     * @return Builder<Evento>
     */
    private function lezioni(Istruttore $istruttore): Builder
    {
        return Evento::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $istruttore->associazione_id)
            ->whereNotNull('corso_id')
            ->where('stato_pubblicazione', '!=', Evento::STATO_BOZZA)
            ->where(fn (Builder $q) => $q->where('istruttore_id', $istruttore->id)
                ->orWhere(fn (Builder $w) => $w->whereNull('istruttore_id')->whereIn('corso_id', $this->ore->corsiAssegnati($istruttore))))
            ->whereBetween('data_evento', [OraItaliana::adesso()->subDays(self::GIORNI_PRIMA)->startOfDay(), OraItaliana::adesso()->addDays(self::GIORNI_DOPO)->endOfDay()]);
    }

    /**
     * @return Collection<int, Evento>
     */
    public function calendario(Istruttore $istruttore): Collection
    {
        return $this->lezioni($istruttore)
            ->with(['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()->select('id', 'nome')])
            ->where('data_evento', '>=', OraItaliana::adesso()->subDays(self::GIORNI_APPELLO)->startOfDay())
            ->orderBy('data_evento')->get();
    }

    public function vede(Istruttore $istruttore, Evento $lezione): bool
    {
        return $this->lezioni($istruttore)->whereKey($lezione->id)->exists();
    }

    public function appelloAperto(Evento $lezione): bool
    {
        return ! $lezione->isAnnullato() && $lezione->data_evento->betweenIncluded(OraItaliana::adesso()->subDays(self::GIORNI_APPELLO)->startOfDay(), OraItaliana::adesso()->endOfDay());
    }

    /**
     * Iscritti che frequentano quel giorno, chi ha un carnet di quel corso
     * (anche finito da poco) e chi risulta già presente.
     *
     * @return Collection<int, Socio>
     */
    public function elenco(Evento $lezione): Collection
    {
        $giorno = $lezione->data_evento->toDateString();
        $periodi = fn () => IscrizioneCorsoPeriodo::query()->withoutGlobalScopes()->where('associazione_id', $lezione->associazione_id);
        $iscritti = IscrizioneCorso::query()->withoutGlobalScopes()
            ->where('associazione_id', $lezione->associazione_id)
            ->where('corso_id', $lezione->corso_id)
            ->where('stato', IscrizioneCorso::STATO_ATTIVA)
            ->where(fn ($q) => $q->whereNull('data_inizio')->orWhereDate('data_inizio', '<=', $giorno))
            ->where(fn ($q) => $q->whereNull('data_fine')->orWhereDate('data_fine', '>=', $giorno))
            ->where(fn ($q) => $q->whereNotIn('id', $periodi()->select('iscrizione_id'))
                ->orWhereIn('id', $periodi()->whereDate('data_inizio', '<=', $giorno)->whereDate('data_fine', '>=', $giorno)->select('iscrizione_id')))
            ->select('socio_id');
        $conCarnet = Carnet::query()->withoutGlobalScopes()
            ->where('associazione_id', $lezione->associazione_id)
            ->where('corso_id', $lezione->corso_id)
            // Finito o scaduto da poco: la persona può venire ancora, e va segnalata
            ->where(fn ($q) => $q->where('stato', Carnet::STATO_ATTIVO)
                ->orWhere(fn ($w) => $w->whereIn('stato', [Carnet::STATO_ESAURITO, Carnet::STATO_SCADUTO])->where('updated_at', '>=', OraItaliana::mezzanotte()->subDays(self::GIORNI_PRIMA))))
            ->select('socio_id');

        return Socio::query()->withoutGlobalScopes()->whereNull('deleted_at')
            ->where('associazione_id', $lezione->associazione_id)
            ->where(fn ($q) => $q->whereIn('id', $iscritti)->orWhereIn('id', $conCarnet)->orWhereIn('id', $this->presenti($lezione)))
            ->orderBy('cognome')->orderBy('nome')->get();
    }

    /**
     * Quello che l'istruttore deve sapere prima di far entrare la persona.
     *
     * @return list<string>
     */
    public function avvisi(Socio $socio, Evento $lezione): array
    {
        $avvisi = [];
        $associazione = $socio->associazione;
        $asd = $associazione?->asd();
        if ($asd !== null && $asd->attiva) {
            // Solo lo stato: né il file né i dettagli del certificato
            $stato = $this->certificati->valuta($socio, $this->certificati->documentoCorrente($socio), $asd);
            $avvisi[] = match ($stato) {
                CertificatiMedici::STATO_SCADUTO => 'Certificato scaduto',
                CertificatiMedici::STATO_MANCANTE => 'Certificato mancante',
                CertificatiMedici::STATO_DA_VERIFICARE => 'Certificato da verificare',
                CertificatiMedici::STATO_IN_SCADENZA => 'Certificato in scadenza',
                default => null,
            };
        }
        $avvisi[] = $this->carnet->valutaLezione($socio, $lezione)->senzaIngressi() ? 'Nessun ingresso' : null;

        return array_values(array_filter($avvisi));
    }

    /**
     * Appello: registra le presenze dei soci scelti fra quelli dell'elenco,
     * con le stesse regole del check-in (certificato, carnet).
     *
     * @param  list<string>  $socioIds
     * @return array{nuove: int, rifiuti: list<string>}
     */
    public function appello(Evento $lezione, array $socioIds): array
    {
        if (! $this->appelloAperto($lezione)) {
            throw ValidationException::withMessages(['presenti' => 'L\'appello di questa lezione non è aperto.']);
        }

        $nuove = 0;
        $rifiuti = [];
        $presenti = $this->presenti($lezione)->pluck('socio_id');
        foreach ($this->elenco($lezione)->whereIn('id', $socioIds) as $socio) {
            if ($presenti->contains($socio->id) && $this->carnet->restituito($socio, $lezione)) {
                continue;
            }
            try {
                [$giaPresente, $scalo] = $this->checkin->registraSocio($lezione, $socio, controlla: true);
                $nuove += $giaPresente && ! $scalo?->scalato() ? 0 : 1;
            } catch (CarnetSenzaIngressiException $e) {
                $rifiuti[] = $socio->nome_completo.': nessun ingresso disponibile.';
            } catch (SocioNonAmmessoException $e) {
                // Il motivo (sospensione, tessera non pagata) resta alla segreteria
                $rifiuti[] = $socio->nome_completo.': '.($e->codice === SocioNonAmmessoException::CERTIFICATO_NON_VALIDO
                    ? 'certificato medico non valido.' : 'non risulta ammesso, senti la segreteria.');
            }
        }

        return ['nuove' => $nuove, 'rifiuti' => $rifiuti];
    }

    /**
     * Soci già presenti alla lezione.
     *
     * @return Builder<EventoPartecipante>
     */
    public function presenti(Evento $lezione): Builder
    {
        return EventoPartecipante::query()->withoutGlobalScopes()
            ->where('evento_id', $lezione->id)
            ->where('stato_partecipazione', EventoPartecipante::STATO_CONFERMATO)
            ->select('socio_id');
    }

    /**
     * Chi risulta confermato dall'elenco partecipanti ma non ha ancora usato
     * l'ingresso del suo carnet: si può segnare con l'appello. Un ingresso
     * restituito dalla segreteria non si toglie di nuovo.
     *
     * @param  Collection<int, Socio>  $presenti
     * @return Collection<int, Socio>
     */
    public function daScalare(Evento $lezione, Collection $presenti): Collection
    {
        return $presenti->filter(fn (Socio $s): bool => $this->carnet->valutaLezione($s, $lezione)->daScalare() && ! $this->carnet->restituito($s, $lezione));
    }

    /** La proposta diventa ore da liquidare, una volta sola. */
    public function approva(PropostaOre $proposta, ?Utente $operatore): OraIstruttore
    {
        return DB::transaction(function () use ($proposta, $operatore): OraIstruttore {
            $proposta = $this->daValutare($proposta);
            $istruttore = Istruttore::query()->withoutGlobalScopes()->findOrFail($proposta->istruttore_id);
            $ora = $this->ore->registraManuale($istruttore, $proposta->data, (float) $proposta->ore, $proposta->corso_id, note: $proposta->note, operatore: $operatore);
            $proposta->update(['stato' => PropostaOre::STATO_APPROVATA, 'valutata_at' => now()]);

            return $ora;
        });
    }

    public function rifiuta(PropostaOre $proposta, string $motivo): void
    {
        DB::transaction(fn () => $this->daValutare($proposta)->update([
            'stato' => PropostaOre::STATO_RIFIUTATA, 'motivo' => $motivo, 'valutata_at' => now(),
        ]));
    }

    private function daValutare(PropostaOre $proposta): PropostaOre
    {
        $bloccata = PropostaOre::query()->withoutGlobalScopes()->whereKey($proposta->id)->lockForUpdate()->firstOrFail();
        if ($bloccata->stato !== PropostaOre::STATO_IN_ATTESA) {
            throw ValidationException::withMessages(['proposta' => 'La proposta è già stata valutata.']);
        }

        return $bloccata;
    }

    /**
     * Ore registrate e proposte, le più recenti per prime.
     *
     * @return array{ore: Collection<int, OraIstruttore>, proposte: Collection<int, PropostaOre>, da_liquidare: float}
     */
    public function riepilogoOre(Istruttore $istruttore): array
    {
        $corso = ['corso' => fn ($q) => $q->withoutGlobalScopes()->withTrashed()->select('id', 'nome')];

        return [
            'ore' => $istruttore->ore()->withoutGlobalScopes()->with($corso)->orderByDesc('data')->limit(30)->get(),
            'proposte' => PropostaOre::query()->withoutGlobalScopes()->with($corso)->where('istruttore_id', $istruttore->id)
                ->where('stato', '!=', PropostaOre::STATO_APPROVATA)->orderByDesc('created_at')->limit(20)->get(),
            'da_liquidare' => (float) $istruttore->ore()->withoutGlobalScopes()->whereNull('compenso_id')->sum('ore'),
        ];
    }
}
