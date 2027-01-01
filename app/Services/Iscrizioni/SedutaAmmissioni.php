<?php

namespace App\Services\Iscrizioni;

use App\Models\CandidatoSeduta;
use App\Models\RichiestaIscrizione;
use App\Models\Riunione;
use App\Models\SedutaAmmissione;
use App\Models\Utente;
use App\Models\VotazioneRiunione;
use App\Services\Struttura\ConflittiService;
use App\Support\LockNominato;
use App\Support\OraItaliana;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Ammissione dei soci in una riunione del direttivo: si portano le domande,
 * si registra una delibera sola e l'esito si applica con
 * ApprovazioneIscrizioneService, una domanda per volta. Prima si salva la
 * decisione, poi la si applica: se il tempo della richiesta non basta o
 * qualcosa si interrompe, il lavoro riprende da dove era rimasto.
 */
class SedutaAmmissioni
{
    /** Testo per il verbale del punto. Il punto si riconosce da SedutaAmmissione::punto_indice: il testo si può togliere. */
    public const MODELLO = 'ammissione_soci';

    public const PUNTO_ODG = 'Ammissione di nuovi soci';

    /** Oltre questi secondi la pagina risponde e poi riprende. */
    private const SECONDI = 15;

    public function __construct(
        private readonly ApprovazioneIscrizioneService $approvazioni,
        private readonly ConflittiService $conflitti,
    ) {}

    /**
     * Porta le domande in attesa nella riunione. Una domanda sta in una sola
     * seduta da decidere: se era in un'altra, si sposta.
     *
     * @param  list<string>  $richieste
     */
    public function porta(Riunione $riunione, array $richieste): int
    {
        return DB::transaction(function () use ($riunione, $richieste): int {
            $riunione = Riunione::query()->lockForUpdate()->findOrFail($riunione->id);
            if ($riunione->isAssemblea() || $riunione->stato === Riunione::STATO_ANNULLATA) {
                throw ValidationException::withMessages(['riunione_id' => 'Scegli una riunione del direttivo non annullata.']);
            }
            $seduta = SedutaAmmissione::query()->firstOrCreate(['riunione_id' => $riunione->id], ['associazione_id' => $riunione->associazione_id]);
            if ($seduta->registrata()) {
                throw ValidationException::withMessages(['riunione_id' => 'La delibera di ammissione di questa riunione è già registrata: scegli un\'altra riunione.']);
            }
            $ids = RichiestaIscrizione::query()->inAttesa()->whereKey($richieste)
                // Già decise in un'altra seduta, ma non ancora applicate
                ->whereDoesntHave('sedute', fn ($q) => $q->whereNotNull('esito')->whereNull('conclusa_at'))
                ->lockForUpdate()->pluck('id');
            if ($ids->isEmpty()) {
                throw ValidationException::withMessages(['richieste' => 'Le domande scelte sono già state decise.']);
            }
            CandidatoSeduta::query()->whereIn('richiesta_id', $ids)->whereNull('esito')->where('seduta_id', '!=', $seduta->id)->delete();
            SedutaAmmissione::query()->whereNull('registrata_at')->whereKeyNot($seduta->id)->whereDoesntHave('candidati')->delete();
            foreach ($ids as $id) {
                CandidatoSeduta::query()->firstOrCreate(['seduta_id' => $seduta->id, 'richiesta_id' => $id], ['associazione_id' => $riunione->associazione_id]);
            }
            $this->assicuraPunto($seduta, $riunione);

            return $ids->count();
        });
    }

    /** Toglie una domanda non ancora decisa, o che non si è potuta decidere. */
    public function togli(SedutaAmmissione $seduta, string $candidatoId): void
    {
        DB::transaction(function () use ($seduta, $candidatoId): void {
            $seduta = SedutaAmmissione::query()->lockForUpdate()->findOrFail($seduta->id);
            CandidatoSeduta::query()->where('seduta_id', $seduta->id)->whereNull('conclusa_at')
                ->where(fn ($q) => $q->whereNull('esito')->orWhereNotNull('errore'))
                ->findOrFail($candidatoId)->delete();
            if ($seduta->candidati()->doesntExist()) {
                if ($seduta->registrata()) {
                    // Una delibera senza domande non ha deciso nulla
                    VotazioneRiunione::query()->where('riunione_id', $seduta->riunione_id)->where('punto_indice', $seduta->punto_indice)->delete();
                }
                $seduta->delete();
            } elseif ($seduta->registrata()) {
                $this->scriviVotazione($seduta);
            }
        });
    }

    /**
     * Registra la delibera. Le domande decise nel frattempo da altri escono
     * dalla seduta: tornano i loro nomi. Null se era già registrata.
     *
     * @param  array<string, mixed>  $dati  già convalidati da RegistraAmmissioniRequest
     * @return list<string>|null
     */
    public function registra(Riunione $riunione, array $dati, Utente $utente): ?array
    {
        return DB::transaction(function () use ($riunione, $dati, $utente): ?array {
            $riunione = Riunione::query()->lockForUpdate()->findOrFail($riunione->id);
            $seduta = SedutaAmmissione::query()->where('riunione_id', $riunione->id)->lockForUpdate()->firstOrFail();
            if ($seduta->registrata()) {
                return null;
            }
            if (! $riunione->isSvolta()) {
                throw ValidationException::withMessages(['delibera' => 'La delibera si registra quando la riunione è svolta: cambia prima lo stato della riunione.']);
            }
            if ($dati['delibera_data'] < $riunione->data_ora->toDateString()) {
                throw ValidationException::withMessages(['delibera_data' => 'La delibera non può essere precedente alla riunione.']);
            }

            $candidati = $this->candidati($seduta);
            // Stato riletto sotto blocco: un collega può averle appena decise
            $inAttesa = RichiestaIscrizione::query()->inAttesa()->whereKey($candidati->pluck('richiesta_id'))->lockForUpdate()->pluck('id')->flip();
            [$daDecidere, $giaDecise] = $candidati->partition(fn (CandidatoSeduta $c): bool => $inAttesa->has($c->richiesta_id));
            if ($daDecidere->isEmpty()) {
                throw ValidationException::withMessages(['delibera' => 'In questa seduta non c\'è nessuna domanda da decidere.']);
            }

            $punto = $this->assicuraPunto($seduta, $riunione);
            $votanti = $this->votanti($riunione, $punto);
            $comune = ['favorevoli' => (int) $dati['favorevoli'], 'contrari' => (int) $dati['contrari'], 'astenuti' => (int) $dati['astenuti']];
            $errori = $this->erroreVoti($comune, $votanti);
            $errori = $errori === null ? [] : ['favorevoli' => $errori];
            $righe = [];
            foreach ($daDecidere as $candidato) {
                $riga = $dati['candidati'][$candidato->id] ?? null;
                $nome = $candidato->richiesta?->nomeCandidato() ?? '';
                if ($riga === null) {
                    $errori["candidati.{$candidato->id}.esito"] = "Scegli l'esito per {$nome}.";

                    continue;
                }
                $suo = isset($riga['favorevoli']) ? ['favorevoli' => (int) $riga['favorevoli'], 'contrari' => (int) $riga['contrari'], 'astenuti' => (int) $riga['astenuti']] : null;
                $errore = $suo === null ? null : $this->erroreVoti($suo, $votanti);
                $voto = $suo ?? $comune;
                // Il voto è sull'ammissione di questa persona. In parità decide lo statuto, che può dare voto doppio a chi presiede
                if ($errore === null && $riga['esito'] === CandidatoSeduta::AMMESSO && ($voto['favorevoli'] === 0 || $voto['favorevoli'] < $voto['contrari'])) {
                    $errore = 'i voti non bastano per l\'ammissione.';
                } elseif ($errore === null && $riga['esito'] === CandidatoSeduta::RESPINTO && $voto['favorevoli'] > $voto['contrari']) {
                    $errore = ($suo === null ? 'il voto comune è a favore dell\'ammissione.' : 'i voti sono a favore dell\'ammissione.')
                        .' Per respingere la domanda scrivi in «Voto diverso per questo candidato» i voti su questa persona.';
                }
                if ($errore === null && $riga['esito'] !== CandidatoSeduta::RINVIATO && $candidato->richiesta?->dataDomanda()?->toDateString() > $dati['delibera_data']) {
                    $errore = 'la domanda è arrivata dopo la data della delibera.';
                }
                if ($errore !== null) {
                    $errori["candidati.{$candidato->id}.esito"] = $nome.': '.$errore;
                }
                $righe[$candidato->id] = [
                    'esito' => $riga['esito'],
                    'motivo' => $riga['esito'] === CandidatoSeduta::RESPINTO ? $riga['motivo'] : null,
                    'conserva_scheda' => $riga['esito'] === CandidatoSeduta::RESPINTO && ((bool) ($riga['conserva'] ?? $candidato->richiesta?->isCartacea() ?? false) || $candidato->richiesta?->puoEliminareScheda($utente) === false),
                    'tipo_socio' => $candidato->richiesta?->socio?->tipoSocio?->nome,
                    // Un rinvio non cambia la domanda: è già a posto così
                    'conclusa_at' => $riga['esito'] === CandidatoSeduta::RINVIATO ? now() : null,
                ] + ($suo ?? []);
            }
            if ($errori !== []) {
                throw ValidationException::withMessages($errori);
            }

            foreach ($daDecidere as $candidato) {
                $candidato->update($righe[$candidato->id]);
            }
            $fuori = $giaDecise->map(fn (CandidatoSeduta $c): string => $c->richiesta?->nomeCandidato() ?? '')->values()->all();
            CandidatoSeduta::query()->whereKey($giaDecise->pluck('id'))->delete();
            $seduta->update($comune + [
                'delibera_numero' => $dati['delibera_numero'],
                'delibera_data' => $dati['delibera_data'],
                'genera_tessera' => (bool) $dati['genera_tessera'],
                'genera_quota' => (bool) $dati['genera_quota'],
                'anno_tesseramento' => $dati['anno_tesseramento'] ?? null,
                'quota_scadenza' => $dati['quota_scadenza'] ?? null,
                'registrata_da' => $utente->id,
                'registrata_at' => now(),
            ]);
            $votati = $daDecidere->where('esito', '!=', CandidatoSeduta::RINVIATO);
            if ($votati->isNotEmpty() && $votati->every(fn (CandidatoSeduta $c): bool => $c->favorevoli !== null)) {
                // Il voto comune non vale per nessuno: nel PDF e nel verbale sarebbe falso
                $seduta->update($this->votoPrevalente($seduta, $votati));
            }
            $this->scriviVotazione($seduta);

            return $fuori;
        });
    }

    /**
     * Applica gli esiti rimasti, per qualche secondo. Un errore su una domanda
     * resta scritto sulla sua riga e non ferma le altre.
     *
     * @return bool false se lo sta già facendo un'altra richiesta (doppio clic)
     */
    public function prosegui(SedutaAmmissione $seduta, Utente $utente, bool $riprova = false, int $secondi = self::SECONDI): bool
    {
        return LockNominato::tenta('ammissioni:'.$seduta->id, function () use ($seduta, $utente, $riprova, $secondi): void {
            if ($riprova) {
                $seduta->candidati()->daApplicare()->update(['errore' => null]);
            }
            $fine = microtime(true) + $secondi;
            foreach ($seduta->candidati()->daApplicare()->whereNull('errore')->orderBy('created_at')->orderBy('id')->pluck('id') as $id) {
                $candidato = CandidatoSeduta::query()->with('richiesta')->find($id);
                if ($candidato?->richiesta !== null) {
                    $this->applica($candidato, $candidato->richiesta, $seduta, $seduta->registrataDa ?? $utente);
                }
                if (microtime(true) >= $fine) {
                    return;
                }
            }
        }, 180);
    }

    /**
     * Presenti che possono votare sul punto, senza chi è in conflitto di
     * interessi. Null se le presenze non sono state segnate.
     */
    public function votanti(Riunione $riunione, ?int $punto): ?int
    {
        $presenti = $riunione->partecipanti()->confermati()->conDirittoDiVoto()->count();

        return $presenti === 0 ? null : max(0, $presenti - ($punto === null ? 0 : $this->conflitti->presentiInConflitto($riunione, $punto)));
    }

    /**
     * Dove finisce il punto della seduta se cambia l'ordine del giorno. Null
     * se il suo titolo non c'è più.
     *
     * @param  array<int, mixed>  $prima
     * @param  array<int, mixed>  $dopo
     */
    public function nuovoIndice(SedutaAmmissione $seduta, array $prima, array $dopo): ?int
    {
        $titolo = $prima[$seduta->punto_indice]['punto'] ?? null;
        if ($titolo === null || ($dopo[$seduta->punto_indice]['punto'] ?? null) === $titolo) {
            return $seduta->punto_indice;
        }
        $indice = array_search($titolo, array_map(fn (mixed $riga): mixed => $riga['punto'] ?? null, $dopo), true);

        return $indice === false ? null : (int) $indice;
    }

    /** @return Collection<int, CandidatoSeduta> in ordine di arrivo delle domande */
    public function candidati(SedutaAmmissione $seduta): Collection
    {
        return $seduta->candidati()
            ->with(['richiesta.socio' => fn ($q) => $q->withoutGlobalScopes(), 'richiesta.socio.tipoSocio'])
            ->get()
            ->sortBy(fn (CandidatoSeduta $c): string => $c->richiesta?->dataDomanda()?->toDateString().OraItaliana::di($c->richiesta?->created_at)?->format(' H:i:s').$c->id)->values();
    }

    /** Nomi per il testo della delibera: gli ammessi, o tutti finché non si è deciso. Null senza seduta. */
    public function nomiPerVerbale(Riunione $riunione): ?string
    {
        $seduta = $riunione->sedutaAmmissione;
        $candidati = $seduta === null ? collect() : $this->candidati($seduta)->whereNull('errore');
        if ($candidati->isEmpty()) {
            return null;
        }
        // Stesso criterio dell'esito della votazione: se non è ammesso nessuno, il testo parla dei respinti o dei rinviati
        $esito = $this->esitoPrevalente($candidati);

        return $candidati->where('esito', $esito)->map(fn (CandidatoSeduta $c): string => $c->richiesta?->nomeCandidato() ?? '')->implode(', ');
    }

    private function applica(CandidatoSeduta $candidato, RichiestaIscrizione $richiesta, SedutaAmmissione $seduta, Utente $utente): void
    {
        $numero = $seduta->delibera_numero;
        $data = $seduta->delibera_data?->toDateString();
        $ammesso = $candidato->esito === CandidatoSeduta::AMMESSO;
        try {
            $ammesso
                ? $this->approvazioni->approva($richiesta, $utente, $seduta->genera_tessera, $numero, $data, $seduta->genera_quota, $seduta->anno_tesseramento, $seduta->quota_scadenza?->toDateString())
                : $this->approvazioni->rifiuta($richiesta, $utente, (string) $candidato->motivo, $candidato->conserva_scheda);
        } catch (Throwable $e) {
            $ora = $richiesta->fresh();
            // Un giro interrotto subito dopo la decisione: la domanda porta già i dati di questa delibera
            $nostra = $ora !== null && $ora->gestita_da === $utente->id && ($ammesso
                ? $ora->isApprovata() && $ora->delibera_numero === $numero && $ora->delibera_data?->toDateString() === $data
                : $ora->isRifiutata() && $candidato->motivo !== null && $ora->motivo_rifiuto === $candidato->motivo);
            if (! $nostra) {
                if (! $e instanceof IscrizioneException) {
                    report($e);
                }
                $candidato->update([
                    'errore' => $e instanceof IscrizioneException ? $e->getMessage() : 'Errore imprevisto: riprova tra poco.',
                    // Decisa altrove: vale il motivo scritto sulla domanda
                    'motivo' => $ora?->isInAttesa() ? $candidato->motivo : null,
                ]);

                return;
            }
        }
        $candidato->update(['conclusa_at' => now(), 'errore' => null, 'motivo' => null]);
    }

    /** @param  array{favorevoli: int, contrari: int, astenuti: int}  $voti */
    private function erroreVoti(array $voti, ?int $votanti): ?string
    {
        $espressi = array_sum($voti);

        return $votanti !== null && $espressi > $votanti
            ? "i voti ({$espressi}) superano i presenti che possono votare sul punto ({$votanti})."
            : null;
    }

    /** Il punto della seduta; la prima volta usa quello già scritto con il testo sull'ammissione, o ne aggiunge uno. */
    private function assicuraPunto(SedutaAmmissione $seduta, Riunione $riunione): int
    {
        $odg = array_values($riunione->odg ?? []);
        if ($seduta->punto_indice !== null && isset($odg[$seduta->punto_indice])) {
            return $seduta->punto_indice;
        }
        $punto = array_search(self::MODELLO, array_map(fn (mixed $riga): mixed => $riga['modello'] ?? null, $odg), true);
        if ($punto === false) {
            // Senza nomi: l'ordine del giorno parte con la convocazione
            $punto = count($odg);
            $riunione->update(['odg' => [...$odg, ['punto' => self::PUNTO_ODG, 'descrizione' => null, 'modello' => self::MODELLO]]]);
        }
        $seduta->update(['punto_indice' => $punto]);

        return (int) $punto;
    }

    /** La votazione del punto riassume la seduta: da lì la leggono il verbale e l'archivio delle decisioni. */
    private function scriviVotazione(SedutaAmmissione $seduta): void
    {
        $riunione = $seduta->riunione()->firstOrFail();
        $punto = $this->assicuraPunto($seduta, $riunione);
        $candidati = $this->candidati($seduta);
        $conta = $candidati->countBy('esito');
        $voto = $this->votoPrevalente($seduta, $candidati);
        $diversi = $candidati->contains(fn (CandidatoSeduta $c): bool => ! in_array($c->voti($seduta), [null, $voto], true));
        VotazioneRiunione::query()->updateOrCreate(
            ['riunione_id' => $riunione->id, 'punto_indice' => $punto],
            [
                'associazione_id' => $riunione->associazione_id,
                'esito' => match ($this->esitoPrevalente($candidati)) {
                    CandidatoSeduta::AMMESSO => VotazioneRiunione::ESITO_APPROVATO,
                    CandidatoSeduta::RESPINTO => VotazioneRiunione::ESITO_RESPINTO,
                    default => VotazioneRiunione::ESITO_RINVIATO,
                },
                ...$voto,
                'note' => sprintf('Delibera n. %s. Domande: ammesse %d, respinte %d, rinviate %d.%s L\'elenco è nell\'allegato.',
                    $seduta->delibera_numero, $conta[CandidatoSeduta::AMMESSO] ?? 0, $conta[CandidatoSeduta::RESPINTO] ?? 0, $conta[CandidatoSeduta::RINVIATO] ?? 0,
                    $diversi ? ' Su alcune il voto è stato diverso.' : ''),
            ],
        );
    }

    /**
     * Voto da scrivere accanto all'esito prevalente: quello comune se vale per
     * qualcuno con quell'esito, altrimenti quello del primo.
     *
     * @param  Collection<int, CandidatoSeduta>  $candidati
     * @return array{favorevoli: int, contrari: int, astenuti: int}
     */
    private function votoPrevalente(SedutaAmmissione $seduta, Collection $candidati): array
    {
        $prevalenti = $candidati->where('esito', $this->esitoPrevalente($candidati));
        $candidato = $prevalenti->first(fn (CandidatoSeduta $c): bool => $c->favorevoli === null) ?? $prevalenti->first();

        return $candidato?->voti($seduta) ?? ['favorevoli' => (int) $seduta->favorevoli, 'contrari' => (int) $seduta->contrari, 'astenuti' => (int) $seduta->astenuti];
    }

    /** @param  Collection<int, CandidatoSeduta>  $candidati */
    private function esitoPrevalente(Collection $candidati): ?string
    {
        foreach (array_keys(CandidatoSeduta::ESITI) as $esito) {
            if ($candidati->contains('esito', $esito)) {
                return $esito;
            }
        }

        return null;
    }
}
