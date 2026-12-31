<?php

namespace App\Http\Controllers\Operativita;

use App\Http\Controllers\Controller;
use App\Models\Attrezzatura;
use App\Models\Bando;
use App\Models\Documento;
use App\Models\Evento;
use App\Models\ManualePagina;
use App\Models\Prenotazione;
use App\Models\Progetto;
use App\Models\RegistrazioneProtocollo;
use App\Models\RichiestaSegreteria;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Models\Verbale;
use App\Services\Operativita\PagineDelMenu;
use App\Services\Tessere\TesseraQrService;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Endpoint JSON della ricerca globale / command palette ⌘K (f.1 del piano
 * "Gestione 2"). Tenant-scoped tramite i global scope dei modelli; throttled
 * dalle rotte. Cerca in:
 * - soci (nome/email/numero/CF) via Scout, come la lista soci, più le
 *   strategie mirate per email, CF, telefono, numero di tessera o socio e
 *   URL del QR, con le corrispondenze esatte prima delle parziali (#73);
 * - eventi (titolo) e prenotazioni (codice) via LIKE;
 * - documenti (nome file / descrizione) via LIKE;
 * - protocollo, verbali, inventario e mezzi, progetti e bandi, richieste dei
 *   soci alla segreteria: ognuno con la propria policy (#378);
 * - pagine del menu, quelle che la persona può aprire. Senza un'associazione
 *   scelta (vista globale del super admin) si cercano solo queste: i dati
 *   mescolerebbero le associazioni.
 *
 * Risultati raggruppati: [{gruppo, icona, risultati: [{titolo, sottotitolo, url}]}].
 */
class RicercaGlobaleController extends Controller
{
    private const LIMITE_PER_GRUPPO = 6;

    /** Id raccolti al massimo da ogni strategia di ricerca dei soci. */
    private const LIMITE_CANDIDATI = 20;

    public function __construct(private readonly PagineDelMenu $pagine) {}

    public function __invoke(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['query' => $q, 'gruppi' => []]);
        }

        /** @var Utente $utente */
        $utente = $request->user();

        if ($utente->isSuperAdmin() && blank(session('associazione_id'))) {
            return response()->json(['query' => $q, 'gruppi' => array_filter([$this->gruppoPagine($utente, $q)])]);
        }

        $gruppi = array_values(array_filter([
            $this->gruppoSoci($utente, $q),
            $this->gruppoEventi($utente, $q),
            $this->gruppoPrenotazioni($utente, $q),
            $this->gruppoDocumenti($utente, $q),
            $this->gruppoProtocollo($utente, $q),
            $this->gruppoVerbali($utente, $q),
            $this->gruppoInventario($utente, $q),
            $this->gruppoProgetti($utente, $q),
            $this->gruppoSegreteria($utente, $q),
            $this->gruppoManuale($utente, $q),
            $this->gruppoPagine($utente, $q),
        ]));

        return response()->json(['query' => $q, 'gruppi' => $gruppi]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function gruppoSoci(Utente $utente, string $q): ?array
    {
        if (! $this->can($utente, 'soci.view')) {
            return null;
        }

        [$esatti, $parziali] = $this->candidatiSoci($q);

        // Tutte le query passano da Socio::query() / Tessera::query(): gli id
        // raccolti vengono riletti dalla query scoped, quindi tenant e
        // perimetro di sede restano garantiti anche per le strategie mirate
        $soci = Socio::query()
            ->whereIn('id', array_values(array_unique([...$esatti, ...$parziali])))
            ->get(['id', 'nome', 'cognome', 'numero_socio', 'email', 'stato']);

        // Prima le corrispondenze esatte (nell'ordine delle strategie, poi
        // nome e cognome identici al testo cercato), poi le parziali per
        // cognome e nome come la lista soci
        $posizioneEsatta = array_flip(array_values(array_unique($esatti)));
        $testo = mb_strtolower($q);

        $chiave = fn (Socio $socio): array => [
            $posizioneEsatta[$socio->id]
                ?? (in_array($testo, $this->nomiEsatti($socio), true) ? count($posizioneEsatta) : PHP_INT_MAX),
            mb_strtolower((string) $socio->cognome),
            mb_strtolower((string) $socio->nome),
        ];

        $risultati = $soci
            ->sort(fn (Socio $a, Socio $b): int => $chiave($a) <=> $chiave($b))
            ->take(self::LIMITE_PER_GRUPPO)
            ->values()
            ->map(fn (Socio $socio) => [
                'titolo' => trim($socio->cognome.' '.$socio->nome),
                'sottotitolo' => 'N. '.$socio->numero_socio.($socio->email ? ' — '.$socio->email : ''),
                'url' => route('soci.show', $socio),
            ]);

        return $this->gruppo('Soci', 'bi-people', $risultati->all());
    }

    /**
     * Id dei soci candidati per il testo cercato, divisi in corrispondenze
     * esatte e parziali (issue #73). Riconosco il tipo di input ed eseguo
     * tutte le strategie compatibili, perché lo stesso testo può essere
     * ambiguo (un numero può essere tessera, numero socio o telefono; una
     * parola di 4-16 caratteri può essere un cognome o un pezzo di CF).
     *
     * @return array{0: list<string>, 1: list<string>}
     */
    private function candidatiSoci(string $q): array
    {
        // URL del QR della tessera: identifica una tessera precisa
        $tesseraId = app(TesseraQrService::class)->tesseraIdDaUrl($q);
        if ($tesseraId !== null) {
            $socioId = Tessera::query()->whereKey($tesseraId)->value('socio_id');

            return [$socioId !== null ? [(string) $socioId] : [], []];
        }

        $esatti = [];
        $parziali = [];
        $like = fn (string $valore): string => '%'.$this->escapeLike($valore).'%';

        // Email
        if (str_contains($q, '@')) {
            $email = mb_strtolower($q);
            $esatti[] = $this->idSoci(Socio::query()->whereRaw('LOWER(email) = ?', [$email]));
            $parziali[] = $this->idSoci(Socio::query()->whereRaw('LOWER(email) LIKE ?', [$like($email)]));
        }

        // Codice fiscale, anche parziale e in minuscolo
        if (preg_match('/^[A-Za-z0-9]{4,16}$/', $q) === 1) {
            $cf = mb_strtoupper($q);
            $esatti[] = $this->idSoci(Socio::query()->where('codice_fiscale', $cf));
            $parziali[] = $this->idSoci(Socio::query()->whereRaw('UPPER(codice_fiscale) LIKE ?', [$like($cf)]));
        }

        // Telefono: solo caratteri da numero di telefono e almeno 6 cifre
        $telefono = Telefono::normalizza($q);
        if ($telefono !== null && strlen($telefono) >= 6 && preg_match('/^[\d\s+().\/-]+$/', $q) === 1) {
            $esatti[] = $this->idSoci(Socio::query()->where('telefono_normalizzato', $telefono));
            $parziali[] = $this->idSoci(Socio::query()->where('telefono_normalizzato', 'like', $like($telefono)));
        }

        // Numero di tessera (prima l'anno più recente) e numero socio
        if (preg_match('/\s/', $q) !== 1) {
            $esatti[] = $this->idSociDaTessere(Tessera::query()->where('numero_tessera', $q));
            $esatti[] = $this->idSoci(Socio::query()->where('numero_socio', $q));
            $parziali[] = $this->idSociDaTessere(Tessera::query()->where('numero_tessera', 'like', $like($q)));
        }

        // Scout (driver database) per nome/cognome/email/CF/numero socio,
        // come la lista soci
        $parziali[] = Socio::search($q)->keys()->take(50)->map(fn ($id) => (string) $id)->all();

        return [
            array_values(array_unique(array_merge(...$esatti))),
            array_values(array_unique(array_merge(...$parziali))),
        ];
    }

    /**
     * @param  Builder<Socio>  $query
     * @return list<string>
     */
    private function idSoci(Builder $query): array
    {
        return $query->limit(self::LIMITE_CANDIDATI)->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
    }

    /**
     * @param  Builder<Tessera>  $query
     * @return list<string>
     */
    private function idSociDaTessere(Builder $query): array
    {
        return $query->orderByDesc('anno_validita')
            ->limit(self::LIMITE_CANDIDATI)
            ->pluck('socio_id')
            ->map(fn ($id) => (string) $id)
            ->values()
            ->all();
    }

    /**
     * Forme del nome che contano come corrispondenza esatta del testo cercato.
     *
     * @return list<string>
     */
    private function nomiEsatti(Socio $socio): array
    {
        $nome = mb_strtolower(trim((string) $socio->nome));
        $cognome = mb_strtolower(trim((string) $socio->cognome));

        return [$cognome, $nome, trim($cognome.' '.$nome), trim($nome.' '.$cognome)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function gruppoEventi(Utente $utente, string $q): ?array
    {
        if (! $this->can($utente, 'eventi.view')) {
            return null;
        }

        $risultati = Evento::query()
            ->where('titolo', 'like', '%'.$this->escapeLike($q).'%')
            ->orderByDesc('data_evento')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get(['id', 'titolo', 'data_evento'])
            ->map(fn (Evento $evento) => [
                'titolo' => (string) $evento->titolo,
                'sottotitolo' => $evento->data_evento->format('d/m/Y'),
                'url' => route('eventi.index', ['search' => $evento->titolo]),
            ]);

        return $this->gruppo('Eventi', 'bi-calendar-event', $risultati->all());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function gruppoPrenotazioni(Utente $utente, string $q): ?array
    {
        if (! $this->can($utente, 'eventi.view')) {
            return null;
        }

        $risultati = Prenotazione::query()
            ->with(['evento', 'account' => fn ($query) => $query->withTrashed(), 'socioTutelato'])
            ->where('codice', 'like', '%'.$this->escapeLike($q).'%')
            ->orderByDesc('created_at')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get()
            ->map(fn (Prenotazione $p) => [
                'titolo' => (string) $p->codice,
                'sottotitolo' => trim($p->evento->titolo.' — '.$p->titolare()?->nome_completo),
                'url' => route('eventi.prenotazioni.index', ['evento' => $p->evento_id, 'stato' => 'all']),
            ]);

        return $this->gruppo('Prenotazioni', 'bi-ticket-perforated', $risultati->values()->all());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function gruppoDocumenti(Utente $utente, string $q): ?array
    {
        if (! $this->can($utente, 'documenti.view') || ! Route::has('documenti.index')) {
            return null;
        }

        $like = '%'.$this->escapeLike($q).'%';

        $risultati = Documento::query()
            ->where(fn ($query) => $query
                ->where('nome_file', 'like', $like)
                ->orWhere('descrizione', 'like', $like))
            ->orderByDesc('created_at')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get(['id', 'nome_file', 'categoria'])
            ->map(fn (Documento $documento) => [
                'titolo' => (string) $documento->nome_file,
                'sottotitolo' => $documento->categoria ?: 'Documento',
                'url' => route('documenti.index', ['search' => $documento->nome_file]),
            ]);

        return $this->gruppo('Documenti', 'bi-file-earmark-text', $risultati->all());
    }

    /**
     * Pagine del manuale operativo (issue #12): titolo, sezione e testo.
     *
     * @return array<string, mixed>|null
     */
    private function gruppoManuale(Utente $utente, string $q): ?array
    {
        if (! $this->can($utente, 'manuale.view') || ! Route::has('manuale.show')) {
            return null;
        }

        $like = '%'.$this->escapeLike($q).'%';

        $risultati = ManualePagina::query()
            ->where(fn ($query) => $query
                ->where('titolo', 'like', $like)
                ->orWhere('sezione', 'like', $like)
                ->orWhere('contenuto', 'like', $like))
            ->orderBy('titolo')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get(['id', 'titolo', 'sezione'])
            ->map(fn (ManualePagina $pagina) => [
                'titolo' => (string) $pagina->titolo,
                'sottotitolo' => 'Manuale · '.$pagina->sezione,
                'url' => route('manuale.show', $pagina),
            ]);

        return $this->gruppo('Manuale operativo', 'bi-book', $risultati->all());
    }

    /**
     * Protocollo della corrispondenza: per numero, oggetto, corrispondente o riferimento (#378).
     *
     * @return array<string, mixed>|null
     */
    private function gruppoProtocollo(Utente $utente, string $q): ?array
    {
        if (! $utente->can('viewAny', RegistrazioneProtocollo::class)) {
            return null;
        }

        $numero = RegistrazioneProtocollo::daNumero($q);

        $risultati = RegistrazioneProtocollo::query()
            ->when($numero !== null, fn (Builder $query) => $query->where($numero), fn (Builder $query) => $this->contiene($query, ['oggetto', 'corrispondente', 'riferimento'], $q))
            ->orderByDesc('anno')->orderByDesc('numero')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get()
            ->map(fn (RegistrazioneProtocollo $r) => [
                'titolo' => $r->numero_completo.' — '.$r->oggetto,
                'sottotitolo' => RegistrazioneProtocollo::VERSI[$r->verso].' · '.$r->corrispondente.($r->annullata_il !== null ? ' · annullata' : ''),
                'url' => route('protocollo.index', ['anno' => $r->anno, 'cerca' => $r->numero_completo]),
            ]);

        return $this->gruppo('Protocollo', 'bi-envelope-paper', $risultati->all());
    }

    /** @return array<string, mixed>|null */
    private function gruppoVerbali(Utente $utente, string $q): ?array
    {
        if (! $utente->can('viewAny', Verbale::class)) {
            return null;
        }

        // Stessa scrittura del protocollo: «3/2026» è il numero 3 del 2026
        $numero = RegistrazioneProtocollo::daNumero($q);

        $risultati = Verbale::query()
            ->when($numero !== null, fn (Builder $query) => $query->where($numero), fn (Builder $query) => $this->contiene($query, ['titolo', 'ordine_del_giorno', 'deliberazioni'], $q))
            ->orderByDesc('data_riunione')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get()
            ->map(fn (Verbale $v) => [
                'titolo' => (string) $v->titolo,
                'sottotitolo' => ($v->numero_completo !== null ? 'N. '.$v->numero_completo.' · ' : '').$v->data_riunione->format('d/m/Y'),
                // L'elenco cerca nel titolo e non nel numero
                'url' => route('verbali.index', array_filter(['search' => $v->titolo, 'anno' => $v->anno])),
            ]);

        return $this->gruppo('Verbali', 'bi-journal-text', $risultati->all());
    }

    /** @return array<string, mixed>|null */
    private function gruppoInventario(Utente $utente, string $q): ?array
    {
        if (! $utente->can('viewAny', Attrezzatura::class)) {
            return null;
        }

        $risultati = $this->contiene(Attrezzatura::query(), ['nome', 'codice_inventario', 'targa'], $q)
            ->orderBy('nome')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get()
            ->map(fn (Attrezzatura $a) => [
                'titolo' => (string) $a->nome,
                'sottotitolo' => implode(' · ', array_filter([$a->mezzo ? 'Mezzo' : 'Inventario', $a->codice_inventario, $a->mezzo ? $a->targa : null])),
                'url' => route($a->mezzo ? 'mezzi.show' : 'attrezzature.show', $a),
            ]);

        return $this->gruppo('Inventario e mezzi', 'bi-box-seam', $risultati->all());
    }

    /** @return array<string, mixed>|null */
    private function gruppoProgetti(Utente $utente, string $q): ?array
    {
        $progetti = $utente->can('viewAny', Progetto::class)
            ? $this->contiene(Progetto::query(), ['nome'], $q)->orderBy('nome')->limit(self::LIMITE_PER_GRUPPO)->get()
                ->map(fn (Progetto $p) => ['titolo' => (string) $p->nome, 'sottotitolo' => 'Progetto', 'url' => route('progetti.show', $p)])->all()
            : [];
        // I bandi non li vede chi è limitato ad alcune sedi: decide la loro policy
        $bandi = $utente->can('viewAny', Bando::class)
            ? $this->contiene(Bando::query(), ['titolo', 'ente'], $q)->orderBy('titolo')->limit(self::LIMITE_PER_GRUPPO)->get()
                ->map(fn (Bando $b) => ['titolo' => (string) $b->titolo, 'sottotitolo' => 'Bando · '.$b->ente, 'url' => route('bandi.show', $b)])->all()
            : [];

        return $this->gruppo('Progetti e bandi', 'bi-kanban', [...$progetti, ...$bandi]);
    }

    /** @return array<string, mixed>|null */
    private function gruppoSegreteria(Utente $utente, string $q): ?array
    {
        if (! $utente->can('viewAny', RichiestaSegreteria::class)) {
            return null;
        }

        $risultati = $this->contiene(RichiestaSegreteria::query(), ['oggetto', 'richiedente'], $q)
            ->orderByDesc('ultimo_messaggio_il')
            ->limit(self::LIMITE_PER_GRUPPO)
            ->get()
            ->map(fn (RichiestaSegreteria $r) => [
                'titolo' => (string) $r->oggetto,
                'sottotitolo' => $r->richiedente.($r->da_rispondere ? ' · da rispondere' : ''),
                'url' => route('segreteria.show', $r),
            ]);

        return $this->gruppo('Richieste dei soci', 'bi-chat-left-text', $risultati->all());
    }

    /**
     * Pagine del menu che la persona può aprire: prima quelle con il titolo
     * uguale, poi quelle che lo contengono, poi quelle trovate da un sinonimo.
     *
     * @return array<string, mixed>|null
     */
    private function gruppoPagine(Utente $utente, string $q): ?array
    {
        $normale = fn (string $testo): string => Str::lower(Str::ascii($testo));
        $cercato = $normale($q);
        $parole = preg_split('/\s+/', $cercato, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $trovate = [];
        foreach ($this->pagine->per($utente) as $pagina) {
            $titolo = $normale($pagina['titolo']);
            $posto = match (true) {
                $titolo === $cercato => 0,
                str_starts_with($titolo, $cercato) => 1,
                Str::containsAll($titolo, $parole) => 2,
                Str::containsAll($titolo.' '.$normale($pagina['sezione'].' '.$pagina['parole']), $parole) => 3,
                default => null,
            };
            if ($posto !== null) {
                $trovate[$posto][] = ['titolo' => $pagina['titolo'], 'sottotitolo' => trim('Pagina · '.$pagina['sezione'], ' ·'), 'url' => $pagina['url']];
            }
        }
        ksort($trovate);

        return $this->gruppo('Pagine', 'bi-window', array_slice(array_merge(...array_values($trovate)), 0, self::LIMITE_PER_GRUPPO));
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $colonne
     * @return Builder<T>
     */
    private function contiene(Builder $query, array $colonne, string $q): Builder
    {
        return $query->whereAny($colonne, 'like', '%'.$this->escapeLike($q).'%');
    }

    /**
     * @param  list<array<string, string>>  $risultati
     * @return array<string, mixed>|null
     */
    private function gruppo(string $nome, string $icona, array $risultati): ?array
    {
        if ($risultati === []) {
            return null;
        }

        return ['gruppo' => $nome, 'icona' => $icona, 'risultati' => $risultati];
    }

    /**
     * Permesso granulare con fallback su ruolo (stessa logica delle Policy:
     * in ambienti senza RolesSeeder i permessi spatie non esistono).
     */
    private function can(Utente $utente, string $permesso): bool
    {
        if ($utente->isSuperAdmin()) {
            return true;
        }

        try {
            return $utente->hasPermissionTo($permesso);
        } catch (\Throwable) {
            return true; // permessi non seedati: la pagina di destinazione applica comunque le proprie Policy
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '%_\\');
    }
}
