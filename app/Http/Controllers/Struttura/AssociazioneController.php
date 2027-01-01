<?php

namespace App\Http\Controllers\Struttura;

use App\Http\Controllers\Controller;
use App\Http\Requests\Struttura\StoreAssociazioneRequest;
use App\Http\Requests\Struttura\UpdateAssociazioneRequest;
use App\Models\Accesso;
use App\Models\ApiKey;
use App\Models\Associazione;
use App\Models\CalendarioFeedToken;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaRegistrazione;
use App\Models\Sede;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Services\Accesso\CambioCariche;
use App\Services\Accesso\InvitoStaff;
use App\Services\Accesso\SoloSso;
use App\Services\RegistroAttivita\PulisceRegistro;
use App\Services\Struttura\CloneAssociazioneConfigService;
use App\Services\Struttura\FileAssociazione;
use App\Services\Struttura\LogoAssociazione;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use App\Support\RuoliAssociazione;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

/**
 * Gestione associazioni (tenant) — SOLO super_admin (spec struttura §1).
 */
class AssociazioneController extends Controller
{
    public function __construct(
        private readonly LogoAssociazione $logo,
        private readonly CloneAssociazioneConfigService $cloneService,
    ) {}

    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Associazione::class);

        // withCount senza scope tenant: i conteggi sono cross-tenant per definizione
        $associazioni = Associazione::query()
            ->with(['media', 'tagAssociazione'])
            ->withCount([
                'soci' => fn ($q) => $q->withoutGlobalScope('associazione'),
                'sedi' => fn ($q) => $q->withoutGlobalScope('associazione'),
            ])
            ->orderBy('nome')
            ->get();

        $tag = TagAssociazione::query()->orderBy('nome')->get();
        $tagScelto = $tag->firstWhere('id', $request->query('tag'));

        // Modalità edit via GET ?edit=<id>: la modale si apre precompilata (come nel legacy)
        $editAssociazione = null;
        if ($request->filled('edit')) {
            $editAssociazione = Associazione::find($request->query('edit'));
        }

        $adminCorrenti = $editAssociazione
            ? Utente::query()
                ->where('associazione_id', $editAssociazione->id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                ->orderBy('nome')
                ->get()
            : collect();

        // Panoramica della piattaforma (super admin): conteggi senza scope di tenant
        $anno = (int) OraItaliana::oggi()->year;
        $adminPerAssociazione = Utente::query()->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
            ->selectRaw('associazione_id, count(*) as n')->groupBy('associazione_id')->pluck('n', 'associazione_id');
        $incassiPerAssociazione = Quota::ovunque()->whereNotNull('data_pagamento')->where('anno', $anno)
            ->selectRaw('associazione_id, sum(importo) as totale')->groupBy('associazione_id')->pluck('totale', 'associazione_id');
        $moduli = RuoliAssociazione::MODULI;
        $ruoliMatrice = array_merge(['admin_associazione'], array_keys(RuoliAssociazione::RUOLI_STAFF));
        $matrice = [];
        foreach ($ruoliMatrice as $ruolo) {
            $permessi = RuoliAssociazione::permessi($ruolo);
            foreach (array_keys($moduli) as $modulo) {
                $azioni = array_values(array_intersect(
                    array_map(fn ($p) => substr($p, strlen($modulo) + 1), array_filter($permessi, fn ($p) => str_starts_with($p, $modulo.'.'))),
                    array_keys(RuoliAssociazione::AZIONI),
                ));
                $matrice[$modulo][$ruolo] = match (true) {
                    $azioni === [] => null,
                    count($azioni) === 4 => 'Completo',
                    in_array('update', $azioni, true) || in_array('create', $azioni, true) => 'Modifica',
                    default => 'Lettura',
                };
            }
        }

        return view('struttura.associazioni.index', [
            'adminPerAssociazione' => $adminPerAssociazione,
            'incassiPerAssociazione' => $incassiPerAssociazione,
            'piattaforma' => [
                'attive' => $associazioni->where('attiva', true)->count(),
                'totali' => $associazioni->count(),
                'soci' => (int) $associazioni->sum('soci_count'),
                'utenti' => Utente::query()->where('attivo', true)->count(),
                'incassi' => (float) $incassiPerAssociazione->sum(),
                'registrazione' => RichiestaRegistrazione::modalita(),
                'richieste' => RichiestaRegistrazione::query()->daEsaminare()->count(),
            ],
            'moduliMatrice' => $moduli,
            'ruoliMatrice' => $ruoliMatrice,
            'matrice' => $matrice,
            'accessiRecenti' => Accesso::query()->withoutGlobalScopes()->with('associazione:id,nome')->latest()->limit(6)->get(),
            'associazioni' => $associazioni,
            // I conteggi in alto restano di tutta la piattaforma, l'elenco segue il tag
            'elenco' => $tagScelto === null ? $associazioni : $associazioni->filter(fn (Associazione $a): bool => $a->tagAssociazione->contains($tagScelto)),
            'tag' => $tag,
            'tagScelto' => $tagScelto,
            'tagServono' => TagAssociazione::servono(),
            'editAssociazione' => $editAssociazione,
            'adminCorrenti' => $adminCorrenti,
        ]);
    }

    /**
     * Crea l'associazione con configurazione, mini-sito e admin iniziale in
     * un'unica transazione; gli avvisi non bloccanti tornano in sessione.
     */
    public function store(StoreAssociazioneRequest $request): RedirectResponse
    {
        $dati = $request->validated();
        $warnings = [];

        try {
            $associazione = DB::transaction(function () use ($request, $dati, &$warnings): Associazione {
                $associazione = Associazione::create([
                    'nome' => $dati['nome'],
                    // Slug esplicito (f.22); NULL = autogenerato dal nome (hook creating)
                    'slug' => $dati['slug'] ?? null,
                    'email' => $dati['email'],
                    'partita_iva' => $dati['partita_iva'] ?? null,
                    'codice_fiscale' => $dati['codice_fiscale'] ?? null,
                    'telefono' => $dati['telefono'] ?? null,
                    'indirizzo' => $dati['indirizzo'] ?? null,
                    'citta' => $dati['citta'] ?? null,
                    'provincia' => $dati['provincia'] ?? null,
                    'cap' => $dati['cap'] ?? null,
                    'tipo_scadenza_default' => $dati['tipo_scadenza_default'] ?? 'solare',
                    'giorni_notifica_scadenza' => $dati['giorni_notifica_scadenza'] ?? 30,
                    'costo_tessera' => $dati['costo_tessera'] ?? null,
                    'attiva' => $request->boolean('attiva'),
                    'frontend_pubblico_attivo' => $request->boolean('frontend_pubblico_attivo'),
                ]);

                // Logo (soft: un errore non annulla l'operazione principale)
                $this->salvaLogo($request, $associazione, $warnings);

                // Collegamento admin esistente (prioritario sulla creazione)
                $adminCollegato = $this->collegaAdminEsistente(
                    $request->input('link_admin_user_id'),
                    $associazione,
                    $warnings,
                    soloDisponibili: true
                );

                // Creazione nuovo admin contestuale (saltata se collegato un esistente)
                if (! $adminCollegato && $request->boolean('create_admin')) {
                    $this->creaAdmin($dati, $associazione, $warnings);
                }

                // Sede iniziale
                if ($request->boolean('create_sede')) {
                    Sede::create([
                        'associazione_id' => $associazione->id,
                        'nome' => ($dati['sede_nome'] ?? null) ?: 'Sede Principale',
                        'indirizzo' => $dati['sede_indirizzo'] ?? null,
                        'citta' => $dati['sede_citta'] ?? null,
                        'responsabile' => $dati['sede_responsabile'] ?? null,
                    ]);
                }

                $this->salvaTag($request, $associazione);

                // Clonazione configurazioni da un'altra associazione
                if ($request->boolean('clone_enable') && ! empty($dati['clone_from_assoc_id'])) {
                    $sorgente = Associazione::findOrFail($dati['clone_from_assoc_id']);
                    $this->cloneService->clone($sorgente, $associazione, $this->cloneFlags($request));
                }

                return $associazione;
            });
        } catch (\Throwable $e) {
            Log::error('Creazione associazione fallita: '.$e->getMessage());

            return back()
                ->withInput()
                ->with('error', 'Errore durante la creazione dell\'associazione. Riprova.');
        }

        return redirect()
            ->route('associazioni.index')
            ->with('success', 'Associazione "'.$associazione->nome.'" creata con successo.')
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    /**
     * Aggiorna anagrafica e configurazione; il mini-sito resta invariato se
     * il campo non arriva dal form.
     */
    public function update(UpdateAssociazioneRequest $request, Associazione $associazione): RedirectResponse
    {
        $dati = $request->validated();
        $warnings = [];

        try {
            DB::transaction(function () use ($request, $dati, $associazione, &$warnings): void {
                $associazione->update([
                    'nome' => $dati['nome'],
                    // Slug editabile (f.22): vuoto/NULL = slug corrente invariato
                    'slug' => filled($dati['slug'] ?? null) ? $dati['slug'] : $associazione->slug,
                    'email' => $dati['email'],
                    'partita_iva' => $dati['partita_iva'] ?? null,
                    'codice_fiscale' => $dati['codice_fiscale'] ?? null,
                    'telefono' => $dati['telefono'] ?? null,
                    'indirizzo' => $dati['indirizzo'] ?? null,
                    'citta' => $dati['citta'] ?? null,
                    'provincia' => $dati['provincia'] ?? null,
                    'cap' => $dati['cap'] ?? null,
                    'costo_tessera' => $dati['costo_tessera'] ?? null,
                    'attiva' => $request->boolean('attiva'),
                    // Mini-sito: invariato se il campo non arriva (il form invia sempre 0/1)
                    'frontend_pubblico_attivo' => $request->has('frontend_pubblico_attivo')
                        ? $request->boolean('frontend_pubblico_attivo')
                        : $associazione->frontend_pubblico_attivo,
                ]);

                $associazione->tesseramento()->aggiorna([
                    'tipo_scadenza_default' => $dati['tipo_scadenza_default'] ?? 'solare',
                    'giorni_notifica_scadenza' => $dati['giorni_notifica_scadenza'] ?? 30,
                ]);

                $this->salvaLogo($request, $associazione, $warnings);
                $this->salvaTag($request, $associazione);

                $adminCollegato = $this->collegaAdminEsistente(
                    $request->input('link_admin_user_id'),
                    $associazione,
                    $warnings,
                    soloDisponibili: true
                );

                if (! $adminCollegato && $request->boolean('create_admin')) {
                    $this->creaAdmin($dati, $associazione, $warnings);
                }

                if ($request->boolean('clone_enable') && ! empty($dati['clone_from_assoc_id'])) {
                    $sorgente = Associazione::findOrFail($dati['clone_from_assoc_id']);
                    $this->cloneService->clone($sorgente, $associazione, $this->cloneFlags($request));
                }
            });
        } catch (\Throwable $e) {
            Log::error('Aggiornamento associazione fallito: '.$e->getMessage());

            return back()
                ->withInput()
                ->with('error', 'Errore durante l\'aggiornamento dell\'associazione. Riprova.');
        }

        return redirect()
            ->route('associazioni.index')
            ->with('success', 'Associazione aggiornata con successo.')
            ->with('warning', $warnings ? implode(' ', $warnings) : null);
    }

    /**
     * Rimuove un admin dall'associazione: scollega (associazione_id → NULL)
     * e disattiva, il ruolo NON viene cambiato (spec §1.5). Un utente staff
     * senza associazione non ha un contesto in cui lavorare: resta
     * disattivato finché il super admin non lo ricollega a un'associazione.
     * Un super admin invece viene solo scollegato e resta attivo: lavora su
     * tutte le associazioni (issue #137). I suoi token API si revocano
     * comunque: creati mentre era collegato valevano solo per questa
     * associazione e, senza associazione, diventerebbero globali.
     */
    public function removeAdmin(Request $request, Associazione $associazione): RedirectResponse
    {
        Gate::authorize('update', $associazione);

        $request->validate(['utente_id' => ['required', 'uuid']]);

        $aggiornati = DB::transaction(function () use ($request, $associazione): int {
            $utente = Utente::query()
                ->where('id', $request->input('utente_id'))
                ->where('associazione_id', $associazione->id) // scoping difensivo
                ->first();

            if (! $utente) {
                return 0;
            }

            // I token Sanctum dell'utente scollegato vanno revocati: non
            // devono restare spendibili se l'utente viene poi riattivato.
            // Lo stesso per l'URL del calendario personale (l'UPDATE più
            // sotto non emette eventi del modello)
            $utente->tokens()->delete();
            CalendarioFeedToken::revocaTutti($utente);
            $cambio = app(CambioCariche::class);
            $cambio->registra($utente, $cambio->ruoli($utente), $request->user(), associazioneId: $associazione->id);

            if ($utente->isSuperAdmin()) {
                return Utente::query()->whereKey($utente->id)->update(['associazione_id' => null]);
            }

            return Utente::query()->whereKey($utente->id)
                ->update(['associazione_id' => null, 'attivo' => false, 'remember_token' => null]);
        });

        return redirect()
            ->route('associazioni.index', ['edit' => $associazione->id])
            ->with(
                $aggiornati ? 'success' : 'warning',
                $aggiornati ? 'Amministratore rimosso dall\'associazione.' : 'Amministratore non trovato per questa associazione.'
            );
    }

    /**
     * Eliminazione con conferma forte (digitare il nome — spec §9.16):
     * i dati figli vengono rimossi per cascade FK, gli utenti restano scollegati
     * e disattivati (con i token Sanctum revocati), le chiavi API del tenant
     * vengono eliminate. I super admin collegati (il wizard collega il primo
     * alla prima associazione) vengono solo scollegati e restano attivi:
     * disattivarli chiudeva fuori dal gestionale l'unico amministratore della
     * piattaforma (issue #137). Anche i loro token API si revocano: valevano
     * solo per questa associazione e scollegati diventerebbero globali.
     * Le prenotazioni si eliminano prima: prenotazioni.account_id è RESTRICT
     * (voluto per la cancellazione GDPR del singolo account) e su InnoDB
     * bloccherebbe la cascade associazione → accounts.
     */
    public function destroy(Request $request, Associazione $associazione, FileAssociazione $file): RedirectResponse
    {
        Gate::authorize('delete', $associazione);

        $request->validate(
            ['conferma_nome' => ['required', 'string', Rule::in([$associazione->nome])]],
            ['conferma_nome.in' => 'Il nome digitato non corrisponde: eliminazione annullata.']
        );

        $nome = $associazione->nome;

        DB::transaction(function () use ($associazione, $file): void {
            app(PulisceRegistro::class)->preparaEliminazione($associazione);

            // Prima delle righe che dicono di chi sono; dal disco spariscono solo a transazione riuscita
            $file->elimina($associazione);

            // Gli utenti collegati vengono scollegati (il cascade DB li
            // eliminerebbe) e disattivati: senza associazione non hanno un
            // contesto in cui operare. I loro token Sanctum vengono revocati.
            $collegati = Utente::query()->where('associazione_id', $associazione->id)->get();
            foreach ($collegati as $utente) {
                $utente->tokens()->delete();
                CalendarioFeedToken::revocaTutti($utente);
            }
            [$superAdmin, $utenti] = $collegati->partition(fn (Utente $utente): bool => $utente->isSuperAdmin());
            Utente::query()->whereKey($superAdmin->modelKeys())->update(['associazione_id' => null]);
            Utente::query()->whereKey($utenti->modelKeys())
                ->update(['associazione_id' => null, 'attivo' => false, 'remember_token' => null]);

            // Chiavi API del tenant eliminate esplicitamente (oltre al cascade
            // della FK): una chiave senza associazione non deve sopravvivere
            ApiKey::query()->where('associazione_id', $associazione->id)->delete();

            // Dipendenze delle prenotazioni (feedback, ...) già in cascade
            Prenotazione::allTenants()->where('associazione_id', $associazione->id)->delete();

            // Codici di verifica di ricevute e attestati (#77): restano (FK
            // SET NULL) e risultano annullati, senza il nominativo
            app(DocumentoVerificaService::class)->annullaPerAssociazione($associazione);

            $associazione->delete();
        });

        // L'associazione selezionata in sessione non esiste più
        if ($request->session()->get('associazione_id') === $associazione->id) {
            $request->session()->forget(['associazione_id', 'associazione_nome']);
        }

        return redirect()
            ->route('associazioni.index')
            ->with('success', 'Associazione "'.$nome.'" eliminata con tutti i dati collegati.');
    }

    /**
     * Upload logo soft: fallimento → warning, l'operazione principale resta valida (spec §1.3.1).
     *
     * @param  list<string>  $warnings
     */
    private function salvaLogo(Request $request, Associazione $associazione, array &$warnings): void
    {
        if (! $request->hasFile('logo_file')) {
            return;
        }

        try {
            $this->logo->salva($associazione, $request->file('logo_file'));
        } catch (\Throwable $e) {
            Log::warning('Upload logo fallito: '.$e->getMessage());
            $warnings[] = '(Logo non salvato)';
        }
    }

    /**
     * Collega un utente esistente all'associazione. Se non è super_admin il ruolo
     * viene forzato ad admin_associazione; il super_admin mantiene il proprio ruolo.
     *
     * @param  list<string>  $warnings
     */
    private function collegaAdminEsistente(?string $utenteId, Associazione $associazione, array &$warnings, bool $soloDisponibili): bool
    {
        if (blank($utenteId)) {
            return false;
        }

        $query = Utente::query()->where('id', $utenteId);
        if ($soloDisponibili) {
            $query->whereNull('associazione_id');
        }
        $utente = $query->first();

        if (! $utente) {
            $warnings[] = '(Admin esistente non collegato: non trovato o già collegato)';

            return false;
        }

        $utente->associazione_id = $associazione->id;
        if (! $utente->isSuperAdmin()) {
            $utente->ruolo = Utente::RUOLO_ADMIN_ASSOCIAZIONE;
            $utente->syncRoles([Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web')]);
        }
        $utente->save();
        app(CambioCariche::class)->fatto($utente, [], auth('web')->user());

        // Lo scollegamento disattiva l'utente, ma un utente disattivato per
        // altri motivi (es. sospeso dal super admin) non è distinguibile:
        // nessuna riattivazione automatica, che ridarebbe accesso in modo
        // silenzioso. Il super admin viene avvisato e lo riattiva in modo
        // consapevole dalla pagina Amministratori.
        if (! $utente->attivo) {
            $warnings[] = '(L\'utente '.trim($utente->nome.' '.$utente->cognome).' è collegato ma risulta disattivato: riattivalo dalla pagina Amministratori se deve poter accedere)';
        }

        return true;
    }

    /**
     * Crea un nuovo admin_associazione collegato (i dati sono già validati in modo
     * bloccante dal Form Request — semantica irrobustita rispetto al warning legacy).
     *
     * @param  array<string, mixed>  $dati
     * @param  array<int, string>  $warnings
     */
    private function creaAdmin(array $dati, Associazione $associazione, array &$warnings): void
    {
        $utente = Utente::create([
            'associazione_id' => $associazione->id,
            'nome' => $dati['admin_nome'],
            'cognome' => $dati['admin_cognome'] ?? '',
            'email' => $dati['admin_email'],
            'password_hash' => $dati['admin_password'] ?? Str::password(24), // hashed dal cast
            'ruolo' => Utente::RUOLO_ADMIN_ASSOCIAZIONE,
            'attivo' => true,
        ]);

        $utente->assignRole(Role::findOrCreate(Utente::RUOLO_ADMIN_ASSOCIAZIONE, 'web'));
        app(CambioCariche::class)->fatto($utente, [], auth('web')->user());
        if (SoloSso::attivo()) {
            // Senza password entra solo dall'invito. Dopo il salvataggio: se si annulla, l'email non parte
            DB::afterCommit(function () use ($utente, &$warnings): void {
                if (! app(InvitoStaff::class)->invia($utente)) {
                    $warnings[] = 'L\'invito a '.$utente->email.' non è partito e senza non può entrare: mandalo di nuovo da «Amministratori».';
                }
            });
        }
    }

    /**
     * @return array{tipi: bool, categorie: bool, sedi: bool, campi: bool, tags: bool, gruppi: bool, templates: bool}
     */
    private function cloneFlags(Request $request): array
    {
        return [
            'tipi' => $request->boolean('clone_tipi'),
            'categorie' => $request->boolean('clone_categorie'),
            'sedi' => $request->boolean('clone_sedi'),
            'campi' => $request->boolean('clone_campi'),
            'tags' => $request->boolean('clone_tags'),
            'gruppi' => $request->boolean('clone_gruppi'),
            'templates' => $request->boolean('clone_templates'),
        ];
    }

    /** Solo se il modulo mostrava le caselle: chi non le manda lascia i tag com'erano. */
    private function salvaTag(StoreAssociazioneRequest|UpdateAssociazioneRequest $request, Associazione $associazione): void
    {
        if (! $request->boolean('tag_presenti')) {
            return;
        }
        $cambiati = $associazione->tagAssociazione()->sync($request->validated('tag_associazione') ?? []);
        $per = fn (array $id): array => TagAssociazione::query()->whereKey($id)->orderBy('nome')->pluck('nome')->all();
        if ($cambiati['attached'] !== [] || $cambiati['detached'] !== []) {
            // Senza associazione nella riga: i tag li vede solo il super admin, il registro anche i suoi amministratori
            activity('accessi')->causedBy($request->user())->performedOn(TagAssociazione::query()->findOrFail([...$cambiati['attached'], ...$cambiati['detached']][0]))->event('updated')
                ->withProperties(['nome' => $associazione->nome, 'aggiunti' => $per($cambiati['attached']), 'tolti' => $per($cambiati['detached'])])->log('Tag di un\'associazione cambiati');
        }
    }
}
