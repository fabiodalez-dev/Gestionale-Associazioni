<?php

namespace App\Services\Struttura;

use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\Elezione;
use App\Models\RiunionePartecipante;
use App\Models\SchedaElezione;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\VotanteElezione;
use App\Notifications\Struttura\CaricheElezioneDaConfermareNotification;
use App\Notifications\Struttura\ElezioneCandidatureAperteNotification;
use App\Notifications\Struttura\ElezioneRisultatoNotification;
use App\Services\RegistroAttivita\Annota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Notifications\Notification as BaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Elezioni e rinnovo delle cariche (issue #9).
 *
 * - Candidature: dall'area soci nel periodo previsto (valgono subito) o dalla
 *   segreteria (valgono dopo l'accettazione del candidato o del modulo).
 *   Requisiti: socio attivo, maggiorenne, con l'anzianità minima e, se
 *   l'elenco è già calcolato, avente diritto al voto nell'assemblea.
 * - Voto: scheda segreta con al massimo N preferenze, per sé e per i
 *   deleganti (stesse regole del voto online, issue #8).
 * - Scrutinio: preferenze online + preferenze dalle schede cartacee;
 *   classifica con la regola di parità dell'elezione; eletti i primi
 *   "posti" con almeno una preferenza. Con la regola "ballottaggio" la
 *   parità sull'ultimo posto non si decide: i candidati a pari preferenze
 *   vanno al ballottaggio (secondo turno, stesse regole di voto e scrutinio
 *   limitate a loro e ai posti rimasti); un'ulteriore parità al
 *   ballottaggio si risolve con l'anzianità di iscrizione.
 * - Proclamazione: chiude le cariche attive dei ruoli dell'organo e crea
 *   la carica degli eletti per la durata del mandato; se chi proclama non
 *   gestisce le cariche (CaricaPolicy) la sostituzione aspetta la conferma
 *   di un admin dell'associazione.
 * - Avvisi ai soci con diritto di voto: email all'apertura delle
 *   candidature (dalla creazione dell'elezione o dal comando giornaliero
 *   elezioni:avvisa-candidature) e con il risultato dopo la proclamazione.
 */
class ElezioniService
{
    public function __construct(
        private readonly AssembleaService $assemblea,
        private readonly VotoAssembleaService $voto,
    ) {}

    public function candida(Elezione $elezione, Socio $socio, string $origine, ?string $presentazione = null, bool $accettata = false, ?string $lista = null): Candidatura
    {
        $daAreaSoci = $origine === 'area_soci';

        if ($elezione->stato !== Elezione::STATO_CANDIDATURE || ($daAreaSoci && ! $elezione->candidatureAperte())) {
            throw new ElezioneNonValidaException('Le candidature per questa elezione non sono aperte.');
        }

        $this->verificaRequisiti($elezione, $socio);

        $esistente = Candidatura::query()->where('elezione_id', $elezione->id)->where('socio_id', $socio->id)->first();

        if ($esistente !== null && $esistente->ritirata_at === null) {
            throw new ElezioneNonValidaException("{$socio->nome_completo} è già candidato/a.");
        }

        $dati = [
            'presentazione' => filled($presentazione) ? trim($presentazione) : null,
            'lista' => $this->normalizzaLista($elezione, $lista),
            'origine' => $origine,
            'accettata_at' => ($daAreaSoci || $accettata) ? now() : null,
            'ritirata_at' => null,
        ];

        if ($esistente !== null) {
            $esistente->update($dati);

            return $esistente;
        }

        try {
            return Candidatura::create($dati + [
                'associazione_id' => $elezione->associazione_id,
                'elezione_id' => $elezione->id,
                'socio_id' => $socio->id,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new ElezioneNonValidaException("{$socio->nome_completo} è già candidato/a.");
        }
    }

    /**
     * Nome della lista con gli spazi normalizzati e, se un'altra candidatura
     * dell'elezione indica già la stessa lista con maiuscole diverse, con la
     * sua grafia: sulla scheda i candidati si raggruppano per nome esatto.
     */
    private function normalizzaLista(Elezione $elezione, ?string $lista): ?string
    {
        $lista = trim((string) preg_replace('/\s+/u', ' ', (string) $lista));

        if ($lista === '') {
            return null;
        }

        $esistente = Candidatura::query()
            ->where('elezione_id', $elezione->id)
            ->whereNotNull('lista')
            ->pluck('lista')
            ->first(fn (string $nome) => mb_strtolower($nome) === mb_strtolower($lista));

        return $esistente ?? $lista;
    }

    public function accetta(Candidatura $candidatura): void
    {
        if ($candidatura->elezione->stato !== Elezione::STATO_CANDIDATURE) {
            throw new ElezioneNonValidaException('Le candidature sono chiuse.');
        }

        $candidatura->update(['accettata_at' => $candidatura->accettata_at ?? now()]);
    }

    public function ritira(Candidatura $candidatura): void
    {
        if ($candidatura->elezione->stato !== Elezione::STATO_CANDIDATURE) {
            throw new ElezioneNonValidaException('Le candidature sono chiuse: non è più possibile ritirarsi.');
        }

        $candidatura->update(['ritirata_at' => now()]);
    }

    public function apriVoto(Elezione $elezione): void
    {
        if ($elezione->stato !== Elezione::STATO_CANDIDATURE) {
            throw new ElezioneNonValidaException('Il voto è già stato aperto.');
        }

        if (! Candidatura::query()->where('elezione_id', $elezione->id)->valide()->exists()) {
            throw new ElezioneNonValidaException('Non ci sono candidature valide.');
        }

        if ($this->assemblea->quorum($elezione->riunione)['costituita_in'] === null) {
            throw new ElezioneNonValidaException('L\'assemblea non ha raggiunto il quorum costitutivo: il voto non può essere aperto.');
        }

        $elezione->update(['stato' => Elezione::STATO_VOTO, 'voto_aperto_at' => now()]);
    }

    /**
     * Secondo turno di voto tra i candidati in ballottaggio, per i posti
     * rimasti dopo lo scrutinio del primo turno.
     */
    public function apriBallottaggio(Elezione $elezione): void
    {
        DB::transaction(function () use ($elezione): void {
            $bloccata = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($bloccata->stato !== Elezione::STATO_BALLOTTAGGIO) {
                throw new ElezioneNonValidaException('Il ballottaggio si apre dopo uno scrutinio con parità sull\'ultimo posto.');
            }

            $bloccata->update([
                'stato' => Elezione::STATO_VOTO,
                'turno' => $bloccata->turno + 1,
                'voto_aperto_at' => now(),
            ]);
        });

        $elezione->refresh();
    }

    /**
     * Candidature votabili nel turno corrente: tutte le valide al primo
     * turno, solo quelle in ballottaggio al secondo.
     *
     * @return Builder<Candidatura>
     */
    public function candidatureDelTurno(Elezione $elezione): Builder
    {
        return Candidatura::query()
            ->where('elezione_id', $elezione->id)
            ->valide()
            ->when($elezione->isBallottaggio(), fn ($q) => $q->where('in_ballottaggio', true));
    }

    /**
     * Soci per cui il socio può votare (vedi VotoAssembleaService), esclusi
     * quelli che hanno già votato in questa elezione.
     *
     * @return Collection<string, string>
     */
    public function daVotare(Elezione $elezione, Socio $socio): Collection
    {
        $rappresentati = $this->voto->rappresentati($elezione->riunione, $socio);

        $votati = VotanteElezione::query()
            ->where('elezione_id', $elezione->id)
            ->where('turno', $elezione->turno)
            ->whereIn('rappresentato_socio_id', $rappresentati->keys())
            ->pluck('rappresentato_socio_id');

        return $rappresentati->except($votati->all());
    }

    /**
     * Schede del socio: [id rappresentato => [id candidature]]; [] = bianca.
     *
     * @param  array<string, list<string>>  $schede
     */
    public function vota(Elezione $elezione, Socio $votante, array $schede): int
    {
        if (! $elezione->riunione->voto_online) {
            throw new ElezioneNonValidaException('In questa assemblea si vota con la scheda cartacea.');
        }

        $ammessi = $this->voto->rappresentati($elezione->riunione, $votante);

        if ($ammessi->isEmpty()) {
            throw new ElezioneNonValidaException('Per votare devi risultare presente all\'assemblea con diritto di voto.');
        }

        $candidature = $this->candidatureDelTurno($elezione)->pluck('id')->all();
        $massimo = $elezione->maxPreferenzeTurno();

        foreach ($schede as $rappresentato => $preferenze) {
            $preferenze = array_values(array_unique($preferenze));

            if (! $ammessi->has($rappresentato)) {
                throw new ElezioneNonValidaException('Non puoi votare per uno dei soci indicati.');
            }

            if (count($preferenze) > $massimo) {
                throw new ElezioneNonValidaException("Puoi esprimere al massimo {$massimo} preferenze.");
            }

            if (array_diff($preferenze, $candidature) !== []) {
                throw new ElezioneNonValidaException('Una delle preferenze non corrisponde a una candidatura.');
            }

            $schede[$rappresentato] = $preferenze;
        }

        if ($schede === []) {
            throw new ElezioneNonValidaException('Compila la scheda.');
        }

        $turno = $elezione->turno;

        try {
            return DB::transaction(function () use ($elezione, $votante, $schede, $turno): int {
                $elezione = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

                // Anche il turno deve essere quello della scheda compilata
                if ($elezione->stato !== Elezione::STATO_VOTO || $elezione->turno !== $turno) {
                    throw new ElezioneNonValidaException('Il voto per questa elezione è chiuso.');
                }

                if (VotanteElezione::query()->where('elezione_id', $elezione->id)->where('turno', $turno)->whereIn('rappresentato_socio_id', array_keys($schede))->exists()) {
                    throw new ElezioneNonValidaException('La scheda è già stata votata.');
                }

                $rappresentati = array_keys($schede);
                shuffle($rappresentati);

                foreach ($rappresentati as $rappresentato) {
                    VotanteElezione::create([
                        'associazione_id' => $elezione->associazione_id,
                        'elezione_id' => $elezione->id,
                        'turno' => $turno,
                        'votante_socio_id' => $votante->id,
                        'rappresentato_socio_id' => $rappresentato,
                    ]);

                    SchedaElezione::create([
                        'associazione_id' => $elezione->associazione_id,
                        'elezione_id' => $elezione->id,
                        'turno' => $turno,
                        'preferenze' => $schede[$rappresentato],
                    ]);
                }

                return count($schede);
            });
        } catch (UniqueConstraintViolationException) {
            throw new ElezioneNonValidaException('La scheda è già stata votata.');
        }
    }

    /**
     * Chiude il voto e scrutina il turno corrente: preferenze online +
     * preferenze delle schede cartacee ([id candidatura => preferenze]).
     * Con la regola "ballottaggio" e una parità sull'ultimo posto l'elezione
     * passa in attesa di ballottaggio invece che allo scrutinio concluso.
     *
     * @param  array<string, int>  $preferenzeSala
     */
    public function scrutina(Elezione $elezione, array $preferenzeSala, int $valideSala, int $biancheSala, int $nulleSala): void
    {
        DB::transaction(function () use ($elezione, $preferenzeSala, $valideSala, $biancheSala, $nulleSala): void {
            $elezione = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($elezione->stato !== Elezione::STATO_VOTO) {
                throw new ElezioneNonValidaException('Lo scrutinio si fa a voto aperto, chiudendolo.');
            }

            $candidature = $this->candidatureDelTurno($elezione)
                ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
                ->get()
                ->keyBy('id');

            if (array_diff(array_keys($preferenzeSala), $candidature->keys()->all()) !== []) {
                throw new ElezioneNonValidaException('Le preferenze in sala indicano una candidatura non valida.');
            }

            // Ogni scheda valida dà al massimo una preferenza a un candidato
            foreach ($preferenzeSala as $candidaturaId => $preferenze) {
                if ($preferenze > $valideSala) {
                    $nome = $candidature[$candidaturaId]->socio->nome_completo;

                    throw new ElezioneNonValidaException("Le preferenze in sala per {$nome} ({$preferenze}) sono più delle schede valide in sala ({$valideSala}).");
                }
            }

            $totaleSala = array_sum($preferenzeSala);
            if ($totaleSala > $valideSala * $elezione->maxPreferenzeTurno()) {
                throw new ElezioneNonValidaException("Le preferenze in sala ({$totaleSala}) sono più di quelle possibili con {$valideSala} schede valide.");
            }

            $schedeOnline = SchedaElezione::query()
                ->where('elezione_id', $elezione->id)
                ->where('turno', $elezione->turno)
                ->get(['preferenze']);
            $schedeTotali = $schedeOnline->count() + $valideSala + $biancheSala + $nulleSala;
            $presenti = $this->assemblea->quorum($elezione->riunione)['presenti'];

            if ($schedeTotali > $presenti) {
                throw new ElezioneNonValidaException("Le schede ({$schedeTotali}) superano i presenti con diritto di voto ({$presenti}).");
            }

            $online = $schedeOnline->flatMap(fn (SchedaElezione $s) => $s->preferenze)->countBy();

            $classifica = $candidature
                ->map(fn (Candidatura $c) => [
                    'candidatura' => $c,
                    'totale' => (int) ($online[$c->id] ?? 0) + (int) ($preferenzeSala[$c->id] ?? 0),
                ])
                ->sort(fn (array $a, array $b) => $this->confronta($elezione, $a, $b))
                ->values();

            if ($elezione->isBallottaggio()) {
                $this->registraBallottaggio($elezione, $classifica, $preferenzeSala);

                $elezione->update([
                    'stato' => Elezione::STATO_SCRUTINIO,
                    'voto_chiuso_at' => now(),
                    'ballottaggio_schede_valide_sala' => $valideSala,
                    'ballottaggio_schede_bianche_sala' => $biancheSala,
                    'ballottaggio_schede_nulle_sala' => $nulleSala,
                ]);

                return;
            }

            $pari = $elezione->regola_parita === 'ballottaggio' ? $this->pariSullUltimoPosto($classifica, $elezione->posti) : [];
            $postiAssegnati = 0;

            foreach ($classifica as $i => $riga) {
                $inBallottaggio = in_array($riga['candidatura']->id, $pari, true);
                $eletta = ! $inBallottaggio && $i < $elezione->posti && $riga['totale'] > 0;
                $postiAssegnati += $eletta ? 1 : 0;

                $riga['candidatura']->update([
                    'preferenze_sala' => (int) ($preferenzeSala[$riga['candidatura']->id] ?? 0),
                    'preferenze_totali' => $riga['totale'],
                    'posizione' => $i + 1,
                    'eletta' => $eletta,
                    'in_ballottaggio' => $inBallottaggio,
                ]);
            }

            $elezione->update([
                'stato' => $pari === [] ? Elezione::STATO_SCRUTINIO : Elezione::STATO_BALLOTTAGGIO,
                'posti_ballottaggio' => $pari === [] ? null : $elezione->posti - $postiAssegnati,
                'voto_chiuso_at' => now(),
                'schede_valide_sala' => $valideSala,
                'schede_bianche_sala' => $biancheSala,
                'schede_nulle_sala' => $nulleSala,
            ]);
        });
    }

    /**
     * Candidature a pari preferenze a cavallo dell'ultimo posto (l'ultimo
     * eletto e il primo escluso hanno le stesse preferenze, almeno una):
     * vanno tutte al ballottaggio.
     *
     * @param  Collection<int, array{candidatura: Candidatura, totale: int}>  $classifica
     * @return list<string>
     */
    private function pariSullUltimoPosto(Collection $classifica, int $posti): array
    {
        if ($classifica->count() <= $posti) {
            return [];
        }

        $ultimo = $classifica[$posti - 1]['totale'];

        if ($ultimo === 0 || $classifica[$posti]['totale'] !== $ultimo) {
            return [];
        }

        return $classifica
            ->filter(fn (array $riga) => $riga['totale'] === $ultimo)
            ->map(fn (array $riga) => (string) $riga['candidatura']->id)
            ->values()
            ->all();
    }

    /**
     * Esito del ballottaggio: i candidati in ballottaggio occupano le stesse
     * posizioni del primo turno, riordinati per preferenze del secondo turno
     * (a ulteriore parità prevale chi è iscritto da più tempo); eletti i
     * primi "posti_ballottaggio". Non serve una preferenza al secondo turno:
     * i candidati in ballottaggio ne hanno già al primo, e un ballottaggio
     * senza voti (0 a 0) è anch'esso una parità decisa dall'anzianità.
     *
     * @param  Collection<int, array{candidatura: Candidatura, totale: int}>  $classifica
     * @param  array<string, int>  $preferenzeSala
     */
    private function registraBallottaggio(Elezione $elezione, Collection $classifica, array $preferenzeSala): void
    {
        $prima = (int) $classifica->min(fn (array $riga) => $riga['candidatura']->posizione);

        foreach ($classifica as $i => $riga) {
            $riga['candidatura']->update([
                'preferenze_sala_ballottaggio' => (int) ($preferenzeSala[$riga['candidatura']->id] ?? 0),
                'preferenze_ballottaggio' => $riga['totale'],
                'posizione' => $prima + $i,
                'eletta' => $i < (int) $elezione->posti_ballottaggio,
            ]);
        }
    }

    /**
     * Proclamazione: l'elezione passa a "proclamata" e, se chi proclama può
     * gestire le cariche (CaricaPolicy::create, cioè admin_associazione),
     * chiude subito le cariche uscenti il giorno prima dell'elezione e crea
     * quelle degli eletti dal giorno dell'elezione. Altrimenti (permesso
     * riunioni.update senza governance delle cariche) gli eletti restano
     * registrati sulle candidature e la sostituzione delle cariche aspetta
     * la conferma di un admin (confermaCariche), che riceve una notifica.
     * Senza utente (chiamate interne) le cariche si aggiornano subito.
     *
     * @return int eletti
     */
    public function proclama(Elezione $elezione, ?Utente $utente = null): int
    {
        if ($elezione->stato !== Elezione::STATO_SCRUTINIO) {
            throw new ElezioneNonValidaException('Si proclama dopo lo scrutinio.');
        }

        $aggiornaCariche = $utente === null || Gate::forUser($utente)->allows('create', Carica::class);

        $eletti = DB::transaction(function () use ($elezione, $aggiornaCariche): int {
            // Riletta con il lock: un doppio invio non proclama due volte
            $bloccata = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($bloccata->stato !== Elezione::STATO_SCRUTINIO) {
                throw new ElezioneNonValidaException('Si proclama dopo lo scrutinio.');
            }

            $eletti = $aggiornaCariche
                ? $this->sostituisciCariche($bloccata)
                : Candidatura::query()->where('elezione_id', $bloccata->id)->where('eletta', true)->count();

            $bloccata->forceFill([
                'stato' => Elezione::STATO_PROCLAMATA,
                'proclamata_at' => now(),
                'cariche_confermate_at' => $aggiornaCariche ? now() : null,
            ])->save();

            return $eletti;
        });

        $elezione->refresh();

        if (! $aggiornaCariche) {
            $this->notificaCaricheDaConfermare($elezione);
        }

        $this->avvisaRisultato($elezione);

        return $eletti;
    }

    /**
     * Soci da avvisare per email: gli aventi diritto al voto dell'assemblea
     * se l'elenco è già calcolato, altrimenti i soci attivi (maggiorenni
     * alla data dell'assemblea se la riunione esclude i minorenni dal voto),
     * con un indirizzo email.
     *
     * @return Collection<int, Socio>
     */
    public function elettori(Elezione $elezione): Collection
    {
        $riunione = $elezione->riunione;

        $soci = Socio::query()
            ->withoutGlobalScopes(['sede', 'associazione'])
            ->where('associazione_id', $elezione->associazione_id)
            ->whereNotNull('email')
            ->where('email', '!=', '');

        if ($riunione->aventi_diritto_at !== null) {
            $soci->whereIn('id', RiunionePartecipante::query()
                ->withoutGlobalScopes()
                ->where('riunione_id', $riunione->id)
                ->where('avente_diritto_voto', true)
                ->select('socio_id'));
        } else {
            $soci->where('stato', Socio::STATO_ATTIVO)->sociEffettivi($elezione->associazione_id);
        }

        return $soci->get()
            ->reject(fn (Socio $socio) => $riunione->aventi_diritto_at === null
                && $riunione->escludi_minorenni_voto
                && $socio->isMinorenne($riunione->data_ora))
            ->values();
    }

    /**
     * Email di apertura delle candidature ai soci con diritto di voto, una
     * sola volta per elezione e solo dal primo giorno del periodo. Restituisce
     * quanti soci sono stati avvisati (0 se non è il momento o già fatto).
     */
    public function avvisaCandidatureAperte(Elezione $elezione): int
    {
        $daAvvisare = DB::transaction(function () use ($elezione): bool {
            $bloccata = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($bloccata->candidature_avvisate_at !== null || ! $bloccata->candidatureAperte()) {
                return false;
            }

            $bloccata->forceFill(['candidature_avvisate_at' => now()])->save();

            return true;
        });

        if (! $daAvvisare) {
            return 0;
        }

        $elezione->refresh();

        return $this->avvisa($elezione, new ElezioneCandidatureAperteNotification($elezione), 'apertura delle candidature', 'candidature_avvisate_at');
    }

    /**
     * Email con il risultato dopo la proclamazione, una sola volta.
     */
    public function avvisaRisultato(Elezione $elezione): int
    {
        $daAvvisare = DB::transaction(function () use ($elezione): bool {
            $bloccata = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($bloccata->stato !== Elezione::STATO_PROCLAMATA || $bloccata->risultato_avvisato_at !== null) {
                return false;
            }

            $bloccata->forceFill(['risultato_avvisato_at' => now()])->save();

            return true;
        });

        if (! $daAvvisare) {
            return 0;
        }

        $elezione->refresh();

        return $this->avvisa($elezione, new ElezioneRisultatoNotification($elezione), 'risultato', 'risultato_avvisato_at');
    }

    /**
     * Invio best-effort (in coda): l'operazione sull'elezione è già
     * registrata e non deve fallire per la posta. Se l'invio fallisce la
     * data dell'avviso ($colonna) torna vuota, così il comando giornaliero
     * elezioni:avvisa-candidature lo ritenta.
     *
     * @param  'candidature_avvisate_at'|'risultato_avvisato_at'  $colonna
     */
    private function avvisa(Elezione $elezione, BaseNotification $notifica, string $tipo, string $colonna): int
    {
        try {
            $elettori = $this->elettori($elezione);

            if ($elettori->isNotEmpty()) {
                Notification::send($elettori, $notifica);
            }
            Annota::invio($elezione, 'Elezione: '.$tipo, $elettori->count());

            return $elettori->count();
        } catch (Throwable $e) {
            Log::error("Elezione: email di {$tipo} non inviata", [
                'elezione_id' => $elezione->id,
                'error' => $e->getMessage(),
            ]);

            Elezione::query()->withoutGlobalScopes()->whereKey($elezione->id)->update([$colonna => null]);
            $elezione->setAttribute($colonna, null);

            return 0;
        }
    }

    /**
     * Conferma (da parte di un admin) della sostituzione delle cariche di
     * un'elezione proclamata da chi non gestisce le cariche.
     *
     * @return int cariche create
     */
    public function confermaCariche(Elezione $elezione): int
    {
        return DB::transaction(function () use ($elezione): int {
            $bloccata = Elezione::query()->whereKey($elezione->id)->lockForUpdate()->firstOrFail();

            if ($bloccata->stato !== Elezione::STATO_PROCLAMATA) {
                throw new ElezioneNonValidaException('Le cariche si confermano dopo la proclamazione.');
            }

            if ($bloccata->getAttribute('cariche_confermate_at') !== null) {
                throw new ElezioneNonValidaException('Le cariche di questa elezione sono già state aggiornate.');
            }

            $create = $this->sostituisciCariche($bloccata);

            $bloccata->forceFill(['cariche_confermate_at' => now()])->save();

            return $create;
        });
    }

    /** Cariche in attesa di conferma dopo la proclamazione? */
    public function caricheDaConfermare(Elezione $elezione): bool
    {
        return $elezione->stato === Elezione::STATO_PROCLAMATA && $elezione->getAttribute('cariche_confermate_at') === null;
    }

    /**
     * Chiude le cariche attive dei ruoli dell'organo il giorno prima
     * dell'elezione e crea quelle degli eletti per la durata del mandato.
     */
    private function sostituisciCariche(Elezione $elezione): int
    {
        $inizio = $elezione->riunione->data_ora->copy()->startOfDay();
        $fineUscenti = $inizio->copy()->subDay();

        Carica::query()
            ->withoutGlobalScope('sede')
            ->attive()
            ->whereIn('ruolo', $elezione->ruoliUscenti())
            ->get()
            ->each(fn (Carica $carica) => $carica->update([
                'fine' => $carica->inizio->isAfter($fineUscenti) ? $carica->inizio : $fineUscenti,
            ]));

        $eletti = Candidatura::query()->where('elezione_id', $elezione->id)->where('eletta', true)->get();

        foreach ($eletti as $candidatura) {
            Carica::create([
                'associazione_id' => $elezione->associazione_id,
                'socio_id' => $candidatura->socio_id,
                'ruolo' => $elezione->ruoloEletti(),
                'inizio' => $inizio->toDateString(),
                'fine' => $inizio->copy()->addMonthsNoOverflow($elezione->durata_mandato_mesi)->subDay()->toDateString(),
                'note' => "Eletto/a nell'elezione del {$inizio->format('d/m/Y')} ({$elezione->organoLabel()}).",
            ]);
        }

        return $eletti->count();
    }

    /**
     * Avviso agli admin attivi dell'associazione. Best-effort: la
     * proclamazione è già registrata e non deve fallire per la posta.
     */
    private function notificaCaricheDaConfermare(Elezione $elezione): void
    {
        try {
            $admin = Utente::query()
                ->where('associazione_id', $elezione->associazione_id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                ->where('attivo', true)
                ->get();

            if ($admin->isNotEmpty()) {
                Notification::send($admin, new CaricheElezioneDaConfermareNotification($elezione));
            }
        } catch (Throwable $e) {
            Log::error('Elezione: notifica delle cariche da confermare non inviata', [
                'elezione_id' => $elezione->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Risultato dell'elezione per il verbale.
     */
    public function testoVerbale(Elezione $elezione): string
    {
        $candidature = Candidatura::query()
            ->where('elezione_id', $elezione->id)
            ->whereNotNull('posizione')
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->orderBy('posizione')
            ->get();

        $schedeOnline = SchedaElezione::query()->where('elezione_id', $elezione->id)->where('turno', 1)->get(['preferenze']);
        $biancheOnline = $schedeOnline->filter(fn (SchedaElezione $s) => $s->preferenze === [])->count();

        $righe = [sprintf(
            'Elezione %s (%d posti, massimo %d preferenze): schede %d (%d online, %d in sala), bianche %d, nulle %d.',
            $elezione->organoLabel(),
            $elezione->posti,
            $elezione->max_preferenze,
            $schedeOnline->count() + $elezione->schede_valide_sala + $elezione->schede_bianche_sala + $elezione->schede_nulle_sala,
            $schedeOnline->count(),
            $elezione->schede_valide_sala + $elezione->schede_bianche_sala + $elezione->schede_nulle_sala,
            $biancheOnline + $elezione->schede_bianche_sala,
            $elezione->schede_nulle_sala,
        )];

        if ($elezione->isBallottaggio()) {
            $schedeBallottaggio = SchedaElezione::query()->where('elezione_id', $elezione->id)->where('turno', '>', 1)->get(['preferenze']);
            $salaBallottaggio = $elezione->ballottaggio_schede_valide_sala + $elezione->ballottaggio_schede_bianche_sala + $elezione->ballottaggio_schede_nulle_sala;

            $righe[] = sprintf(
                'Parità sull\'ultimo posto: ballottaggio per %d %s tra %s; schede %d (%d online, %d in sala), bianche %d, nulle %d.',
                (int) $elezione->posti_ballottaggio,
                $elezione->posti_ballottaggio === 1 ? 'posto' : 'posti',
                $candidature->where('in_ballottaggio', true)->map(fn (Candidatura $c) => $c->socio?->nome_completo)->join(', ', ' e '),
                $schedeBallottaggio->count() + $salaBallottaggio,
                $schedeBallottaggio->count(),
                $salaBallottaggio,
                $schedeBallottaggio->filter(fn (SchedaElezione $s) => $s->preferenze === [])->count() + $elezione->ballottaggio_schede_bianche_sala,
                $elezione->ballottaggio_schede_nulle_sala,
            );
        }

        foreach ($candidature as $c) {
            $ballottaggio = $c->in_ballottaggio && $c->preferenze_ballottaggio !== null ? " ({$c->preferenze_ballottaggio} al ballottaggio)" : '';
            $righe[] = sprintf('   %d. %s: %d preferenze%s%s', $c->posizione, $c->socio?->nome_completo, $c->preferenze_totali, $ballottaggio, $c->eletta ? ' — eletto/a' : '');
        }

        return implode("\n", $righe);
    }

    private function verificaRequisiti(Elezione $elezione, Socio $socio): void
    {
        $riunione = $elezione->riunione;
        $data = $riunione->data_ora;

        if ($socio->stato !== Socio::STATO_ATTIVO) {
            throw new ElezioneNonValidaException("{$socio->nome_completo} non è un socio attivo.");
        }

        if (! $socio->isSocioEffettivo()) {
            throw new ElezioneNonValidaException("{$socio->nome_completo} è solo tesserato sportivo: non ha diritti associativi.");
        }

        if ($socio->isMinorenne($data)) {
            throw new ElezioneNonValidaException("{$socio->nome_completo} sarà minorenne alla data dell'assemblea.");
        }

        if ($elezione->anzianita_minima_mesi > 0) {
            $limite = $data->copy()->subMonthsNoOverflow($elezione->anzianita_minima_mesi);

            if ($socio->data_iscrizione->isAfter($limite)) {
                throw new ElezioneNonValidaException("Per candidarsi servono almeno {$elezione->anzianita_minima_mesi} mesi di iscrizione.");
            }
        }

        if ($riunione->aventi_diritto_at !== null) {
            $avente = RiunionePartecipante::query()
                ->where('riunione_id', $riunione->id)
                ->where('socio_id', $socio->id)
                ->where('avente_diritto_voto', true)
                ->exists();

            if (! $avente) {
                throw new ElezioneNonValidaException("{$socio->nome_completo} non è tra gli aventi diritto al voto dell'assemblea.");
            }
        }
    }

    /**
     * Ordine della classifica: preferenze decrescenti, poi la regola di
     * parità (iscrizione o nascita più remota; con il ballottaggio, per
     * l'ordine di elenco e per un'ulteriore parità al secondo turno, vale
     * l'iscrizione), poi cognome e nome.
     *
     * @param  array{candidatura: Candidatura, totale: int}  $a
     * @param  array{candidatura: Candidatura, totale: int}  $b
     */
    private function confronta(Elezione $elezione, array $a, array $b): int
    {
        if ($a['totale'] !== $b['totale']) {
            return $b['totale'] <=> $a['totale'];
        }

        $campo = $elezione->regola_parita === 'eta' ? 'data_nascita' : 'data_iscrizione';
        $da = $a['candidatura']->socio?->{$campo}?->toDateString() ?? '9999-12-31';
        $db = $b['candidatura']->socio?->{$campo}?->toDateString() ?? '9999-12-31';

        if ($da !== $db) {
            return $da <=> $db;
        }

        return [$a['candidatura']->socio?->cognome, $a['candidatura']->socio?->nome]
            <=> [$b['candidatura']->socio?->cognome, $b['candidatura']->socio?->nome];
    }
}
