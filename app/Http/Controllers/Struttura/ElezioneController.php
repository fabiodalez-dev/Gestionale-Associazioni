<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Models\Candidatura;
use App\Models\Carica;
use App\Models\Elezione;
use App\Models\Riunione;
use App\Models\SchedaElezione;
use App\Models\Socio;
use App\Services\Struttura\AssembleaService;
use App\Services\Struttura\ConflittiService;
use App\Services\Struttura\ElezioneNonValidaException;
use App\Services\Struttura\ElezioniService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Elezioni e rinnovo delle cariche, lato segreteria (issue #9): creazione
 * dall'assemblea, candidature, apertura del voto, scrutinio con le schede
 * cartacee e proclamazione. Governance: RiunionePolicy sull'assemblea;
 * la conferma delle cariche dopo la proclamazione segue CaricaPolicy::create.
 */
class ElezioneController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ElezioniService $elezioni,
        private readonly AssembleaService $assemblea,
        private readonly ConflittiService $conflitti,
    ) {}

    public function store(Request $request, Riunione $riunione): RedirectResponse
    {
        $this->authorize('update', $riunione);

        if (! $riunione->isAssemblea() || $riunione->stato !== Riunione::STATO_PIANIFICATA) {
            return redirect()->route('riunioni.show', $riunione)->with('warning', 'Le elezioni si organizzano in un\'assemblea non ancora svolta.');
        }

        $dati = $request->validate([
            'organo' => ['required', Rule::in(array_keys(Elezione::ORGANI))],
            'posti' => ['required', 'integer', 'min:1', 'max:50'],
            'max_preferenze' => ['required', 'integer', 'min:1', 'lte:posti'],
            'durata_mandato_mesi' => ['required', 'integer', 'min:1', 'max:120'],
            'candidature_dal' => ['required', 'date'],
            'candidature_al' => ['required', 'date', 'after_or_equal:candidature_dal', 'before_or_equal:'.$riunione->data_ora->toDateString()],
            'anzianita_minima_mesi' => ['nullable', 'integer', 'min:0', 'max:600'],
            'regola_parita' => ['required', Rule::in(array_keys(Elezione::REGOLE_PARITA))],
        ], [
            'max_preferenze.lte' => 'Le preferenze non possono superare i posti.',
            'candidature_al.before_or_equal' => 'Le candidature devono chiudersi entro il giorno dell\'assemblea.',
        ]);

        $elezione = Elezione::create($dati + [
            'associazione_id' => $riunione->associazione_id,
            'riunione_id' => $riunione->id,
            'anzianita_minima_mesi' => (int) ($dati['anzianita_minima_mesi'] ?? 0),
        ]);

        // Candidature già aperte: avviso subito ai soci con diritto di voto;
        // altrimenti parte il primo giorno del periodo (elezioni:avvisa-candidature)
        $avvisati = $this->elezioni->avvisaCandidatureAperte($elezione);
        $messaggio = 'Elezione creata: le candidature si raccolgono nel periodo indicato.';

        if ($avvisati > 0) {
            $messaggio .= " Avviso dell'apertura inviato a {$avvisati} soci.";
        } elseif (! $elezione->candidatureAperte()) {
            $messaggio .= ' I soci con diritto di voto riceveranno l\'avviso il primo giorno del periodo.';
        }

        return redirect()->route('elezioni.show', $elezione)->with('success', $messaggio);
    }

    public function show(Elezione $elezione): View
    {
        $this->authorize('view', $elezione->riunione);

        $elezione->load([
            'riunione',
            'candidature' => fn ($q) => $q->orderByRaw('posizione IS NULL')->orderBy('posizione')->orderBy('created_at'),
            'candidature.socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(),
        ]);

        return view('struttura.elezioni.show', [
            'elezione' => $elezione,
            'riunione' => $elezione->riunione,
            // Solo le schede del turno corrente: al ballottaggio quelle del
            // primo turno sono già scrutinate
            'schedeOnline' => SchedaElezione::query()->where('elezione_id', $elezione->id)->where('turno', $elezione->turno)->count(),
            'quorum' => $this->assemblea->quorum($elezione->riunione),
        ]);
    }

    public function destroy(Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        if ($elezione->stato !== Elezione::STATO_CANDIDATURE) {
            return $this->indietro($elezione, 'warning', 'Un\'elezione con il voto già aperto non si elimina.');
        }

        $riunione = $elezione->riunione;
        $elezione->delete();

        return redirect()->route('riunioni.show', $riunione)->with('success', 'Elezione eliminata.');
    }

    public function candida(Request $request, Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        $dati = $request->validate([
            'codice' => ['required', 'string', 'max:255'],
            'presentazione' => ['nullable', 'string', 'max:2000'],
            'lista' => ['nullable', 'string', 'max:100'],
            'accettata' => ['nullable', 'boolean'],
        ]);

        $socioId = $this->assemblea->socioIdDaCodice($dati['codice']);
        $socio = $socioId !== null ? Socio::query()->withoutGlobalScope('sede')->find($socioId) : null;

        if ($socio === null) {
            return $this->indietro($elezione, 'error', "Nessun socio corrisponde al codice \"{$dati['codice']}\".");
        }

        return $this->esegui($elezione, fn () => $this->elezioni->candida(
            $elezione,
            $socio,
            'segreteria',
            $dati['presentazione'] ?? null,
            (bool) ($dati['accettata'] ?? false),
            $dati['lista'] ?? null,
        ), "Candidatura di {$socio->nome_completo} registrata.");
    }

    public function accetta(Elezione $elezione, Candidatura $candidatura): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);
        abort_unless($candidatura->elezione_id === $elezione->id, 404);

        return $this->esegui($elezione, fn () => $this->elezioni->accetta($candidatura), 'Accettazione della candidatura registrata.');
    }

    public function ritira(Elezione $elezione, Candidatura $candidatura): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);
        abort_unless($candidatura->elezione_id === $elezione->id, 404);

        return $this->esegui($elezione, fn () => $this->elezioni->ritira($candidatura), 'Candidatura ritirata.');
    }

    public function apriVoto(Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        return $this->esegui($elezione, fn () => $this->elezioni->apriVoto($elezione), 'Voto aperto.');
    }

    public function scrutinio(Request $request, Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        $dati = $request->validate([
            'preferenze' => ['nullable', 'array'],
            'preferenze.*' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'schede_valide' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'schede_bianche' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'schede_nulle' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        $preferenze = array_map('intval', array_filter($dati['preferenze'] ?? [], fn ($v) => $v !== null && $v !== ''));

        try {
            $this->elezioni->scrutina(
                $elezione,
                $preferenze,
                (int) ($dati['schede_valide'] ?? 0),
                (int) ($dati['schede_bianche'] ?? 0),
                (int) ($dati['schede_nulle'] ?? 0),
            );
        } catch (ElezioneNonValidaException $e) {
            return $this->indietro($elezione, 'error', $e->getMessage());
        }

        if ($elezione->refresh()->stato === Elezione::STATO_BALLOTTAGGIO) {
            $posti = $elezione->posti_ballottaggio === 1 ? '1 posto' : "{$elezione->posti_ballottaggio} posti";

            return $this->indietro($elezione, 'warning', "Scrutinio completato con una parità sull'ultimo posto: apri il ballottaggio tra i candidati a pari preferenze per {$posti}.");
        }

        return $this->indietro($elezione, 'success', 'Scrutinio completato: controlla i risultati e proclama gli eletti.');
    }

    public function apriBallottaggio(Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        return $this->esegui($elezione, fn () => $this->elezioni->apriBallottaggio($elezione), 'Ballottaggio aperto: si vota tra i soli candidati a pari preferenze.');
    }

    public function proclama(Request $request, Elezione $elezione): RedirectResponse
    {
        $this->authorize('update', $elezione->riunione);

        try {
            $eletti = $this->elezioni->proclama($elezione, $request->user());
        } catch (ElezioneNonValidaException $e) {
            return $this->indietro($elezione, 'error', $e->getMessage());
        }

        if ($this->elezioni->caricheDaConfermare($elezione->refresh())) {
            return $this->indietro($elezione, 'success', "Eletti proclamati: {$eletti}. L'aggiornamento delle cariche nel registro degli organi sociali va confermato da un amministratore dell'associazione, che è stato avvisato.");
        }

        return $this->indietro($elezione, 'success', "Eletti proclamati: {$eletti} nuove cariche registrate, cariche uscenti chiuse. Assegna ora i ruoli interni dalla pagina degli organi sociali.".$this->richiediDichiarazioni($elezione));
    }

    /**
     * Conferma della sostituzione delle cariche dopo una proclamazione fatta
     * da chi non gestisce le cariche: riservata a chi può crearle
     * (CaricaPolicy::create, admin_associazione).
     */
    public function confermaCariche(Elezione $elezione): RedirectResponse
    {
        $this->authorize('view', $elezione->riunione);
        $this->authorize('create', Carica::class);

        try {
            $create = $this->elezioni->confermaCariche($elezione);
        } catch (ElezioneNonValidaException $e) {
            return $this->indietro($elezione, 'error', $e->getMessage());
        }

        return $this->indietro($elezione, 'success', "Cariche aggiornate: {$create} nuove cariche registrate, cariche uscenti chiuse. Assegna ora i ruoli interni dalla pagina degli organi sociali.".$this->richiediDichiarazioni($elezione));
    }

    /**
     * Conflitti di interesse (issue #11): con la raccolta dell'anno in corso
     * le cariche appena create dall'elezione chiedono la dichiarazione ai
     * nuovi titolari che non l'hanno presentata. Restituisce il testo da
     * aggiungere al messaggio (vuoto se non c'è nulla da dire).
     */
    private function richiediDichiarazioni(Elezione $elezione): string
    {
        $eletti = Candidatura::query()->where('elezione_id', $elezione->id)->where('eletta', true)->pluck('socio_id');

        $cariche = Carica::query()
            ->withoutGlobalScope('sede')
            ->whereIn('socio_id', $eletti)
            ->where('ruolo', $elezione->ruoloEletti())
            ->whereDate('inizio', $elezione->riunione->data_ora->toDateString())
            ->get();

        $esiti = $cariche->map(fn (Carica $carica) => $this->conflitti->richiediANuovoTitolare($carica))->countBy();
        $richieste = (int) ($esiti[ConflittiService::NOMINA_RICHIESTA] ?? 0) + (int) ($esiti[ConflittiService::NOMINA_GIA_RICHIESTA] ?? 0);
        $senzaEmail = (int) ($esiti[ConflittiService::NOMINA_SENZA_EMAIL] ?? 0);

        $testo = '';

        if ($richieste > 0) {
            $testo .= " Dichiarazione sui conflitti di interesse richiesta a {$richieste} ".($richieste === 1 ? 'nuovo titolare' : 'nuovi titolari').'.';
        }

        if ($senzaEmail > 0) {
            $testo .= " {$senzaEmail} ".($senzaEmail === 1 ? 'eletto non ha' : 'eletti non hanno').' un indirizzo email: registra la dichiarazione dal registro dei conflitti.';
        }

        $falliti = (int) ($esiti[ConflittiService::NOMINA_INVIO_FALLITO] ?? 0);

        if ($falliti > 0) {
            $testo .= " Richiesta della dichiarazione sui conflitti di interesse non inviata a {$falliti} ".($falliti === 1 ? 'eletto' : 'eletti').': verrà ritentata con il promemoria mensile.';
        }

        return $testo;
    }

    private function esegui(Elezione $elezione, callable $azione, string $successo): RedirectResponse
    {
        try {
            $azione();
        } catch (ElezioneNonValidaException $e) {
            return $this->indietro($elezione, 'error', $e->getMessage());
        }

        return $this->indietro($elezione, 'success', $successo);
    }

    private function indietro(Elezione $elezione, string $tipo, string $messaggio): RedirectResponse
    {
        return redirect()->route('elezioni.show', $elezione)->with($tipo, $messaggio);
    }
}
