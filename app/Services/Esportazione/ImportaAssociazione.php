<?php

namespace App\Services\Esportazione;

use App\Http\Controllers\AllegatiController;
use App\Jobs\ProseguiImportazione;
use App\Models\DiscussioneMessaggio;
use App\Models\Utente;
use App\Services\Rinnovi\StampaMassivaInCoda;
use App\Support\RuoliAssociazione;
use App\Support\SpazioDisco;
use finfo;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;
use ZipArchive;

/**
 * Riporta un archivio completo in questa installazione come nuova
 * associazione. L'archivio arriva da fuori: ogni riga è forzata su questa
 * associazione, i collegamenti verso altri dati si tolgono, i ruoli sono solo
 * quelli di un'associazione e i percorsi dei file li decide il gestionale.
 */
class ImportaAssociazione
{
    public const CARTELLA = 'importa-associazione';

    private const STATO = self::CARTELLA.'/stato.json';

    private const DA_COPIARE = self::CARTELLA.'/da-copiare.jsonl';

    private const SECONDI_PER_GIRO = 40;

    /** Il manifesto è un elenco di numeri; una riga porta al massimo il testo di una pagina. */
    private const BYTE_MANIFESTO = 5 * 1024 * 1024;

    private const BYTE_RIGA = 16 * 1024 * 1024;

    /** Spazio da lasciare libero oltre ai file da copiare (anteprime, database, log). */
    private const BYTE_MARGINE = 100 * 1024 * 1024;

    private const DISCHI = ['local', 'public', 'media_private'];

    /** Di una persona: senza di lei la riga si toglie, con il campo vuoto diventerebbe di tutti. */
    private const PERSONALI = ['modelli_esportazione.user_id', 'saved_filters.user_id'];

    private const IMMAGINI = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** @var array<string, ZipArchive> */
    private array $aperti = [];

    public function __construct(private readonly MappaDati $mappa, private readonly PulisciImportati $pulisci, private readonly SpazioDisco $spazio) {}

    /** @param  list<UploadedFile>  $file */
    public function carica(array $file): void
    {
        foreach ($file as $parte) {
            $parte->storeAs(self::CARTELLA, Str::uuid().'.zip', 'local');
        }
    }

    public function annulla(): void
    {
        $this->disco()->deleteDirectory(self::CARTELLA);
    }

    /** @return array{fase: string, nome?: string, associazione_id?: string, fatti?: int, errore?: string, righe?: int, file?: int, saltati?: int, scollegati?: int}|null */
    public function stato(): ?array
    {
        $stato = $this->disco()->exists(self::STATO) ? json_decode((string) $this->disco()->get(self::STATO), true) : null;

        return is_array($stato) && isset($stato['fase']) ? $stato : null;
    }

    /**
     * Cosa c'è nella cartella e perché, eventualmente, non si può importare.
     *
     * @return array{nome: string, manifesto: array<string, mixed>, problemi: list<string>}|null null se non ci sono archivi
     */
    public function esamina(): ?array
    {
        // I file possono essere cambiati dall'ultima volta
        $this->aperti = [];
        if ($this->parti() === []) {
            return null;
        }
        $this->contenitore('');
        try {
            return $this->controlla();
        } catch (RuntimeException $e) {
            return ['nome' => '', 'manifesto' => [], 'problemi' => [$e->getMessage()]];
        }
    }

    /** @return array{nome: string, manifesto: array<string, mixed>, problemi: list<string>} */
    private function controlla(): array
    {
        // Solo la prima parte ha il manifesto: due vuol dire due archivi, o lo stesso caricato due volte
        if (count(array_filter($this->aperti, fn (ZipArchive $z): bool => $z->locateName('manifesto.json') !== false)) > 1) {
            return ['nome' => '', 'manifesto' => [], 'problemi' => ['Ci sono due archivi insieme: togli quelli caricati e carica le parti di uno solo.']];
        }
        $manifesto = json_decode((string) $this->leggi('manifesto.json'), true);
        $associazione = $this->righe('associazioni')->first();
        if (! is_array($manifesto) || ! is_array($associazione) || ! Str::isUuid($manifesto['associazione_id'] ?? null) || ($associazione['id'] ?? null) !== $manifesto['associazione_id']) {
            return ['nome' => '', 'manifesto' => [], 'problemi' => ['Non è un archivio completo del gestionale, o manca la prima parte.']];
        }

        $problemi = [];
        $qui = DB::table('migrations')->orderByDesc('migration')->value('migration');
        if (($manifesto['formato'] ?? null) !== EsportaAssociazione::FORMATO || ($manifesto['migrazione'] ?? null) !== $qui) {
            $problemi[] = 'L\'archivio viene dalla versione '.(is_string($manifesto['versione'] ?? null) ? $manifesto['versione'] : 'sconosciuta').'. Le due installazioni devono avere la stessa versione: aggiorna quella più vecchia e rifai l\'archivio.';
        } else {
            $problemi = [...$this->pluginMancanti($manifesto), ...$this->doppioni($manifesto['associazione_id']), ...$this->fileDaCopiare()];
        }

        return ['nome' => (string) ($associazione['nome'] ?? ''), 'manifesto' => $manifesto, 'problemi' => $problemi];
    }

    public function avvia(): void
    {
        $stato = $this->stato();
        // Fermata mentre copiava i file: i dati ci sono già, si riprende da lì
        if ($stato !== null && $stato['fase'] === 'errore' && isset($stato['fatti'])) {
            $this->salva(['fase' => 'file'] + $stato);
        } else {
            $esame = $this->esamina();
            if ($stato !== null && in_array($stato['fase'], ['in_coda', 'dati', 'file'], true)) {
                throw ValidationException::withMessages(['archivio' => 'L\'importazione è già in corso.']);
            }
            if ($esame === null || $esame['problemi'] !== []) {
                throw ValidationException::withMessages(['archivio' => $esame['problemi'][0] ?? 'Nessun archivio da importare.']);
            }
            $this->salva(['fase' => 'in_coda', 'nome' => $esame['nome'], 'associazione_id' => $esame['manifesto']['associazione_id']]);
        }
        ProseguiImportazione::dispatch()->onQueue(StampaMassivaInCoda::CODA);
    }

    /** Fa un pezzo di lavoro. Vero quando non resta niente da fare. */
    public function prosegui(): bool
    {
        $stato = $this->stato();
        if ($stato === null || ! in_array($stato['fase'], ['in_coda', 'dati', 'file'], true) || ! isset($stato['associazione_id'])) {
            return true;
        }
        if ($stato['fase'] !== 'file') {
            $esame = $this->esamina();
            if ($esame === null || $esame['problemi'] !== []) {
                throw new RuntimeException($esame['problemi'][0] ?? 'Archivio non trovato.');
            }
            $this->salva(['fase' => 'dati'] + $stato);
            $stato = ['fase' => 'file', 'fatti' => 0, 'file' => 0, 'saltati' => 0] + $this->importaDati($stato['associazione_id']) + $stato;
            $this->salva($stato);
        }

        return $this->copiaFile($stato);
    }

    public function fallita(string $errore): void
    {
        $stato = $this->stato();
        if ($stato !== null) {
            $this->salva(['fase' => 'errore', 'errore' => Str::limit($errore, 300)] + $stato);
        }
    }

    /**
     * Valori che devono essere unici in tutta l'installazione e ci sono già.
     *
     * @return list<string>
     */
    private function doppioni(string $associazioneId): array
    {
        if (DB::table('associazioni')->where('id', $associazioneId)->exists()) {
            return ['Questa associazione c\'è già.'];
        }
        $problemi = [];
        foreach ($this->mappa->tabelle() as $tabella) {
            $legati = array_merge(...array_column(Schema::getForeignKeys($tabella), 'columns') ?: [[]]);
            foreach (Schema::getIndexes($tabella) as $indice) {
                $colonna = $indice['columns'][0] ?? '';
                // Lo slug si cambia da solo; i collegamenti restano dentro l'archivio
                if (! $indice['unique'] || count($indice['columns']) !== 1 || $colonna === 'slug' || in_array($colonna, $legati, true) || in_array($colonna, MappaDati::SEGRETE[$tabella] ?? [], true) || Schema::getColumnType($tabella, 'id') === 'bigint') {
                    continue;
                }
                $doppi = [];
                // Solo la colonna che serve: le righe intere possono portare pagine lunghe
                foreach ($this->righe($tabella)->map(fn (array $r): mixed => $r[$colonna] ?? null)->filter()->chunk(500) as $blocco) {
                    $valori = $blocco->values()->all();
                    $doppi = [...$doppi, ...($valori === [] ? [] : DB::table($tabella)->whereIn($colonna, $valori)->limit(5)->pluck($colonna)->all())];
                }
                if ($doppi !== []) {
                    $problemi[] = 'Già usati in questa installazione ('.$tabella.', '.$colonna.'): '.implode(', ', array_slice($doppi, 0, 5)).'.';
                }
            }
        }

        return $problemi;
    }

    /**
     * Le tabelle che qui non ci sono si saltano: senza dirlo, i dati di un
     * plugin non installato andrebbero persi.
     *
     * @param  array<string, mixed>  $manifesto
     * @return list<string>
     */
    private function pluginMancanti(array $manifesto): array
    {
        $righe = array_filter(is_array($manifesto['righe'] ?? null) ? $manifesto['righe'] : []);
        $mancano = preg_grep('/^plugin_/', array_diff(array_keys($righe), $this->mappa->tabelle())) ?: [];

        return $mancano === [] ? [] : ['L\'archivio contiene dati di plugin che qui non ci sono ('.implode(', ', $mancano).'). Installa e accendi gli stessi plugin, poi riprova.'];
    }

    /**
     * Ci sono tutti, e c'è posto per copiarli: meglio dirlo prima che fermarsi a metà.
     *
     * @return list<string>
     */
    private function fileDaCopiare(): array
    {
        $servono = self::BYTE_MARGINE;
        // Per riga e non per voce dello zip: due righe possono copiare lo stesso file
        foreach ($this->righe('file') as $file) {
            $nome = is_string($file['disco'] ?? null) && is_string($file['percorso'] ?? null) ? 'file/'.$file['disco'].'/'.$file['percorso'] : '';
            $zip = $nome === '' ? null : $this->contenitore($nome);
            if ($zip === null) {
                return ['Mancano dei file: carica tutte le parti dell\'archivio.'];
            }
            $servono += $zip->statName($nome)['size'] ?? 0;
        }
        $libero = $this->spazio->libero($this->disco()->path(''));

        return $libero === null || $libero >= $servono ? [] : ['Spazio insufficiente sul server: servono almeno '.Number::fileSize($servono, 1).', liberi '.Number::fileSize($libero, 1).'.'];
    }

    /** @return array{righe: int, scollegati: int} */
    private function importaDati(string $associazioneId): array
    {
        $this->disco()->delete(self::DA_COPIARE);
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        if (! $sqlite) {
            Schema::disableForeignKeyConstraints();
        }
        try {
            return DB::transaction(function () use ($associazioneId, $sqlite): array {
                if ($sqlite) {
                    DB::statement('PRAGMA defer_foreign_keys = ON');
                }
                $righe = 0;
                // Prima le tabelle dell'associazione, poi quelle legate alle loro righe
                foreach (array_diff($this->mappa->tabelle(), array_keys(MappaDati::COLLEGATE)) as $tabella) {
                    $righe += $this->tabella($tabella, $associazioneId);
                }
                foreach (array_keys(MappaDati::COLLEGATE) as $tabella) {
                    $righe += $this->tabella($tabella, $associazioneId);
                }
                $this->ruoli($associazioneId);
                $scollegati = $this->togliCollegamentiEsterni($associazioneId);
                $this->file($associazioneId);

                return ['righe' => $righe, 'scollegati' => $scollegati];
            });
        } finally {
            if (! $sqlite) {
                Schema::enableForeignKeyConstraints();
            }
        }
    }

    private function tabella(string $tabella, string $associazioneId): int
    {
        $colonne = array_flip(Schema::getColumnListing($tabella));
        $numerico = isset($colonne['id']) && ! in_array(Schema::getColumnType($tabella, 'id'), ['char', 'varchar', 'string'], true);
        $cifrate = $this->mappa->cifrate($tabella);
        $password = in_array($tabella, ['utenti', 'accounts'], true) ? Hash::make(Str::random(64)) : null;
        $fatte = 0;

        foreach ($this->righe($tabella)->chunk(max(1, intdiv(10000, max(1, count($colonne))))) as $blocco) {
            $righe = [];
            foreach ($blocco as $riga) {
                $riga = $this->pulisci->riga($tabella, array_intersect_key($riga, $colonne));
                // Gli id finiscono anche nei percorsi delle cartelle
                if (! $numerico && isset($colonne['id']) && ! Str::isUuid($riga['id'] ?? null)) {
                    continue;
                }
                if (isset($colonne['associazione_id'])) {
                    $riga['associazione_id'] = $associazioneId;
                }
                if ($numerico) {
                    unset($riga['id']);
                }
                foreach (MappaDati::SEGRETE[$tabella] ?? [] as $colonna) {
                    $riga[$colonna] = null;
                }
                foreach ($cifrate as $colonna) {
                    $riga[$colonna] = is_string($riga[$colonna] ?? null) ? Crypt::encryptString($riga[$colonna]) : null;
                }
                $riga = match ($tabella) {
                    'associazioni' => $this->associazione($riga, $associazioneId),
                    'utenti' => ['password_hash' => $password, 'senza_password' => false, 'ruolo' => ($riga['ruolo'] ?? '') === Utente::RUOLO_ADMIN_ASSOCIAZIONE ? Utente::RUOLO_ADMIN_ASSOCIAZIONE : Utente::RUOLO_OPERATORE] + $riga,
                    'accounts' => ['password' => $password] + $riga,
                    'feedback_eventi' => ['token' => Str::random(64)] + $riga,
                    'settings' => in_array($riga['group'] ?? '', MappaDati::IMPOSTAZIONI_ESCLUSE, true) ? null : $riga,
                    default => $riga,
                };
                if ($riga !== null) {
                    $righe[] = $riga;
                }
            }
            if (isset(MappaDati::COLLEGATE[$tabella])) {
                [$colonna, $padre] = MappaDati::COLLEGATE[$tabella];
                $miei = $this->mappa->query($padre, $associazioneId)->whereIn('id', array_column($righe, $colonna))->pluck('id')->flip();
                $righe = array_values(array_filter($righe, fn (array $r): bool => $miei->has($r[$colonna] ?? '')));
            }
            DB::table($tabella)->insert($righe);
            $fatte += count($righe);
        }

        return $fatte;
    }

    /**
     * @param  array<string, mixed>  $riga
     * @return array<string, mixed>|null
     */
    private function associazione(array $riga, string $associazioneId): ?array
    {
        if ($riga['id'] !== $associazioneId) {
            return null;
        }
        $slug = Str::slug((string) ($riga['slug'] ?? '')) ?: Str::slug((string) $riga['nome']);
        $libero = $slug;
        for ($i = 2; DB::table('associazioni')->where('slug', $libero)->exists(); $i++) {
            $libero = $slug.'-'.$i;
        }

        return ['slug' => $libero] + $riga;
    }

    /** Solo i ruoli che un'associazione può avere: mai quelli della piattaforma. */
    private function ruoli(string $associazioneId): void
    {
        $ruoli = DB::table('roles')->whereIn('name', [Utente::RUOLO_ADMIN_ASSOCIAZIONE, ...array_keys(RuoliAssociazione::RUOLI_STAFF)])->pluck('id', 'name');
        $miei = DB::table('utenti')->where('associazione_id', $associazioneId)->pluck('id')->flip();
        // Se l'associazione c'era già stata, qui possono esserci ancora i vecchi permessi di quegli utenti
        foreach (['model_has_roles', 'model_has_permissions'] as $tabella) {
            foreach ($miei->keys()->chunk(500) as $gruppo) {
                DB::table($tabella)->where('model_type', (new Utente)->getMorphClass())->whereIn('model_id', $gruppo->all())->delete();
            }
        }
        foreach ($this->righe('utenti_ruoli') as $riga) {
            if ($ruoli->has($riga['ruolo'] ?? '') && $miei->has($riga['utente_id'] ?? '')) {
                DB::table('model_has_roles')->insertOrIgnore(['role_id' => $ruoli[$riga['ruolo']], 'model_type' => (new Utente)->getMorphClass(), 'model_id' => $riga['utente_id']]);
            }
        }
    }

    /**
     * Un collegamento a una riga che non è di questa associazione si svuota;
     * se è obbligatorio la riga non può stare in piedi e si toglie.
     */
    private function togliCollegamentiEsterni(string $associazioneId): int
    {
        $tabelle = $this->mappa->tabelle();
        $tolti = $this->togliOriginiEsterne($associazioneId);
        do {
            $eliminate = 0;
            foreach ($tabelle as $tabella) {
                $obbligatorie = collect(Schema::getColumns($tabella))->where('nullable', false)->pluck('name')->flip();
                foreach (Schema::getForeignKeys($tabella) as $chiave) {
                    $colonna = $chiave['columns'][0];
                    if ($colonna === 'associazione_id') {
                        continue;
                    }
                    $orfani = $this->mappa->query($tabella, $associazioneId)->whereNotNull($colonna)
                        ->when(in_array($chiave['foreign_table'], $tabelle, true), fn ($q) => $q->whereNotIn($colonna, $this->mappa->query($chiave['foreign_table'], $associazioneId)->select($chiave['foreign_columns'][0])))
                        ->distinct()->pluck($colonna);
                    foreach ($orfani->chunk(500) as $valori) {
                        $query = $this->mappa->query($tabella, $associazioneId)->whereIn($colonna, $valori->all());
                        if ($obbligatorie->has($colonna) || in_array($tabella.'.'.$colonna, self::PERSONALI, true)) {
                            $eliminate += $n = $query->delete();
                        } else {
                            $n = $query->update([$colonna => null]);
                        }
                        $tolti += $n;
                    }
                }
            }
        } while ($eliminate > 0);

        return $tolti;
    }

    /**
     * Le coppie tipo e id (origine di un movimento, riferimento di una quota)
     * non hanno un vincolo nel database: se puntano a una riga che c'è ma è di
     * altri, o a un tipo sconosciuto, si tolgono.
     */
    private function togliOriginiEsterne(string $associazioneId): int
    {
        $tabelle = $this->mappa->tabelle();
        $modelli = [];
        foreach ($this->mappa->modelli() as $tabella => $classe) {
            $modelli[(new $classe)->getMorphClass()] = $tabella;
        }
        $tolti = 0;
        foreach ($tabelle as $tabella) {
            foreach ($this->mappa->coppie($tabella) as $tipo => $id) {
                $obbligatoria = collect(Schema::getColumns($tabella))->firstWhere('name', $id)['nullable'] === false;
                foreach ($this->mappa->query($tabella, $associazioneId)->whereNotNull($tipo)->distinct()->pluck($tipo) as $classe) {
                    $righe = $this->mappa->query($tabella, $associazioneId)->where($tipo, $classe);
                    $punta = $modelli[$classe] ?? null;
                    if ($punta !== null) {
                        $righe->whereIn($id, DB::table($punta)->select('id'));
                        if (in_array($punta, $tabelle, true)) {
                            $righe->whereNotIn($id, $this->mappa->query($punta, $associazioneId)->select('id'));
                        }
                    }
                    foreach ($righe->pluck('id')->chunk(500) as $chiavi) {
                        $query = DB::table($tabella)->whereIn('id', $chiavi->values()->all());
                        $tolti += $obbligatoria ? $query->delete() : $query->update([$tipo => null, $id => null]);
                    }
                }
            }
        }

        return $tolti;
    }

    /** Righe dei file con un numero nuovo, e percorsi scelti qui. */
    private function file(string $associazioneId): void
    {
        $modelli = [];
        foreach ($this->mappa->modelli() as $tabella => $classe) {
            if (is_subclass_of($classe, HasMedia::class) && ! isset(MappaDati::ESCLUSE[$tabella])) {
                $modelli[(new $classe)->getMorphClass()] = $tabella;
            }
        }
        $elenco = fopen($this->disco()->path(self::DA_COPIARE), 'w');
        if ($elenco === false) {
            throw new RuntimeException('Impossibile scrivere nella cartella dell\'importazione.');
        }
        $colonne = array_flip(array_diff(Schema::getColumnListing('media'), ['id']));
        $numeri = $percorsi = [];
        foreach ($this->righe('file') as $file) {
            $dentro = 'file/'.$file['disco'].'/'.$file['percorso'];
            $media = $file['media'];
            if (! in_array($file['disco'], self::DISCHI, true)) {
                continue;
            }
            if (is_array($media)) {
                $tabella = $modelli[$media['model_type'] ?? ''] ?? null;
                if ($tabella === null || ! $this->mappa->query($tabella, $associazioneId)->where('id', $media['model_id'] ?? '')->exists()) {
                    continue;
                }
                $nome = $this->nomeFile((string) ($media['file_name'] ?? ''));
                $id = DB::table('media')->insertGetId([
                    'file_name' => $nome, 'uuid' => (string) Str::uuid(), 'disk' => $file['disco'], 'conversions_disk' => $file['disco'],
                    'manipulations' => '[]', 'generated_conversions' => '[]', 'responsive_images' => '[]',
                ] + array_intersect_key($media, $colonne));
                $numeri[(int) $media['id']] = $id;
                $nuovo = $id.'/'.$nome;
            } elseif (str_starts_with($file['percorso'], 'discussioni/')) {
                $messaggio = basename(dirname($file['percorso']));
                if ($file['disco'] !== DiscussioneMessaggio::DISCO_ALLEGATI || ! Str::isUuid($messaggio) || ! $this->mappa->query('discussioni_messaggi', $associazioneId)->where('id', $messaggio)->exists()) {
                    continue;
                }
                $id = null;
                $nuovo = DiscussioneMessaggio::cartellaTenant($associazioneId).'/'.$messaggio.'/'.$this->nomeFile($file['percorso']);
            } else {
                $id = null;
                // Senza riga dei file, sul disco pubblico c'è solo il vecchio logo
                $nuovo = ($file['disco'] === 'public' ? 'loghi' : 'documenti').'/importati/'.$associazioneId.'/'.Str::uuid().'-'.$this->nomeFile(basename($file['percorso']));
            }
            $percorsi[$file['percorso']] = $nuovo;
            fwrite($elenco, json_encode(['dentro' => $dentro, 'disco' => $file['disco'], 'percorso' => $nuovo, 'media' => $id], JSON_THROW_ON_ERROR)."\n");
        }
        fclose($elenco);
        $this->aggiornaPercorsi($associazioneId, $percorsi, $numeri);
    }

    /**
     * @param  array<string, string>  $percorsi
     * @param  array<int, int>  $numeri
     */
    private function aggiornaPercorsi(string $associazioneId, array $percorsi, array $numeri): void
    {
        foreach (['documenti', 'documenti_socio'] as $tabella) {
            // Un percorso senza file nell'archivio non può restare: punterebbe a un file altrui
            foreach ($this->mappa->query($tabella, $associazioneId)->where('percorso_file', '!=', '')->get(['id', 'percorso_file']) as $riga) {
                DB::table($tabella)->where('id', $riga->id)->update(['percorso_file' => $percorsi[$riga->percorso_file] ?? '']);
            }
        }
        foreach ($this->mappa->query('discussioni_messaggi', $associazioneId)->whereNotNull('allegati')->get(['id', 'allegati']) as $messaggio) {
            $cartella = DiscussioneMessaggio::cartellaTenant($associazioneId).'/'.$messaggio->id;
            $allegati = array_values(array_filter(
                array_map(fn (mixed $p): string => is_string($p) ? $percorsi[$p] ?? '' : '', (array) json_decode((string) $messaggio->allegati, true)),
                fn (string $p): bool => dirname($p) === $cartella,
            ));
            DB::table('discussioni_messaggi')->where('id', $messaggio->id)->update(['allegati' => $allegati === [] ? null : json_encode($allegati)]);
        }
        $logo = (string) DB::table('associazioni')->where('id', $associazioneId)->value('logo_url');
        if (preg_match('#^https?://#', $logo) !== 1) {
            DB::table('associazioni')->where('id', $associazioneId)->update(['logo_url' => $percorsi[ltrim($logo, '/')] ?? null]);
        }
        foreach ($this->mappa->query('bilanci_sociali', $associazioneId)->whereNotNull('immagini')->get(['id', 'immagini']) as $bilancio) {
            $immagini = array_map(
                fn (mixed $ids): array => array_values(array_filter(array_map(fn (mixed $id): ?int => $numeri[(int) $id] ?? null, (array) $ids))),
                (array) json_decode((string) $bilancio->immagini, true),
            );
            DB::table('bilanci_sociali')->where('id', $bilancio->id)->update(['immagini' => json_encode($immagini)]);
        }
        foreach ($this->mappa->query('eventi', $associazioneId)->whereNotNull('dati_partecipanti')->get(['id', 'dati_partecipanti']) as $evento) {
            $scelte = json_decode((string) $evento->dati_partecipanti, true);
            if (is_array($scelte) && isset($scelte['documento_id'])) {
                // 0: il PDF non è nell'archivio, la segreteria trova l'avviso
                $scelte['documento_id'] = $numeri[(int) $scelte['documento_id']] ?? 0;
                DB::table('eventi')->where('id', $evento->id)->update(['dati_partecipanti' => json_encode($scelte)]);
            }
        }
    }

    /** @param  array<string, mixed>  $stato */
    private function copiaFile(array $stato): bool
    {
        $inizio = microtime(true);
        $elenco = $this->disco()->exists(self::DA_COPIARE) ? fopen($this->disco()->path(self::DA_COPIARE), 'r') : false;
        for ($i = 0; $elenco !== false && ($riga = fgets($elenco)) !== false; $i++) {
            if ($i < $stato['fatti']) {
                continue;
            }
            $file = json_decode($riga, true, flags: JSON_THROW_ON_ERROR);
            $this->copia($file) ? $stato['file']++ : $stato['saltati']++;
            $stato['fatti'] = $i + 1;
            if (microtime(true) - $inizio > self::SECONDI_PER_GIRO) {
                fclose($elenco);
                $this->salva($stato);

                return false;
            }
        }
        if ($elenco !== false) {
            fclose($elenco);
        }
        $this->chiudi();
        foreach ([...$this->parti(), self::DA_COPIARE] as $file) {
            $this->disco()->delete($file);
        }
        $this->salva(['fase' => 'fatta'] + $stato);

        return true;
    }

    /** @param  array{dentro: string, disco: string, percorso: string, media: int|null}  $file */
    private function copia(array $file): bool
    {
        $media = $file['media'] === null ? null : Media::query()->find($file['media']);
        $tipo = $this->tipo($file['dentro']);
        $contenuto = $tipo === null || ! $this->ammesso($file, $tipo, $media) ? null : $this->contenitore($file['dentro'])?->getStream($file['dentro']);
        if (! is_resource($contenuto)) {
            // Senza file la riga non serve
            $media?->newQuery()->whereKey($media->getKey())->toBase()->delete();

            return false;
        }
        if (Storage::disk($file['disco'])->put($file['percorso'], $contenuto) === false) {
            throw new RuntimeException('Impossibile scrivere i file: controlla lo spazio su disco e i permessi, poi riprova.');
        }
        if ($media instanceof Media) {
            $media->forceFill(['mime_type' => $tipo])->saveQuietly();
            try {
                app(FileManipulator::class)->createDerivedFiles($media);
            } catch (Throwable $e) {
                // Una miniatura che non riesce non ferma l'importazione
                report($e);
            }
        }

        return true;
    }

    /** Il tipo vero, letto dai primi byte: quello scritto nell'archivio non conta. */
    private function tipo(string $dentro): ?string
    {
        $flusso = $this->contenitore($dentro)?->getStream($dentro);
        if (! is_resource($flusso)) {
            return null;
        }
        $inizio = (string) stream_get_contents($flusso, 65536);
        fclose($flusso);

        return (new finfo(FILEINFO_MIME_TYPE))->buffer($inizio) ?: null;
    }

    /**
     * Gli stessi limiti di quando si carica un file dalle pagine.
     *
     * @param  array{dentro: string, disco: string, percorso: string, media: int|null}  $file
     */
    private function ammesso(array $file, string $tipo, ?Media $media): bool
    {
        $estensione = strtolower(pathinfo($file['percorso'], PATHINFO_EXTENSION));
        $immagine = in_array($tipo, self::IMMAGINI, true) && in_array($estensione, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
        if ($file['disco'] === 'public' || str_starts_with($file['percorso'], 'discussioni/')) {
            return $immagine;
        }
        $modello = $media?->model;
        if ($modello instanceof HasMedia) {
            $ammessi = $modello->getMediaCollection($media->collection_name)->acceptsMimeTypes ?? [];
            if ($ammessi !== []) {
                return ($immagine || ($tipo === 'application/pdf' && $estensione === 'pdf')) && in_array($tipo, $ammessi, true);
            }
        }

        return in_array($estensione, ['gif', ...explode(',', AllegatiController::ESTENSIONI)], true)
            && ! in_array($tipo, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/x-php'], true);
    }

    private function nomeFile(string $nome): string
    {
        $nome = basename(str_replace('\\', '/', $nome));
        $estensione = strtolower(pathinfo($nome, PATHINFO_EXTENSION));

        return (Str::slug(pathinfo($nome, PATHINFO_FILENAME)) ?: 'file').($estensione === '' ? '' : '.'.preg_replace('/[^a-z0-9]/', '', $estensione));
    }

    /** @return LazyCollection<int, array<string, mixed>> */
    private function righe(string $nome): LazyCollection
    {
        return LazyCollection::make(function () use ($nome) {
            $flusso = $this->contenitore("dati/{$nome}.jsonl")?->getStream("dati/{$nome}.jsonl");
            if (! is_resource($flusso)) {
                return;
            }
            while (($riga = fgets($flusso, self::BYTE_RIGA + 1)) !== false) {
                if (strlen($riga) === self::BYTE_RIGA && ! str_ends_with($riga, "\n")) {
                    throw new RuntimeException("L'archivio non è valido: una riga di {$nome} è troppo lunga.");
                }
                $dati = json_decode($riga, true);
                if (is_array($dati)) {
                    yield $dati;
                }
            }
            fclose($flusso);
        });
    }

    private function leggi(string $nome): ?string
    {
        $zip = $this->contenitore($nome);
        if ($zip === null) {
            return null;
        }
        if (($zip->statName($nome)['size'] ?? 0) > self::BYTE_MANIFESTO) {
            throw new RuntimeException("L'archivio non è valido: {$nome} è troppo grande.");
        }
        $testo = $zip->getFromName($nome, self::BYTE_MANIFESTO);

        return is_string($testo) ? $testo : null;
    }

    /** La parte dell'archivio che contiene il file. */
    private function contenitore(string $nome): ?ZipArchive
    {
        foreach ($this->parti() as $parte) {
            if (! isset($this->aperti[$parte])) {
                $zip = new ZipArchive;
                if ($zip->open($this->disco()->path($parte), ZipArchive::RDONLY) !== true) {
                    continue;
                }
                $this->aperti[$parte] = $zip;
            }
            if ($this->aperti[$parte]->locateName($nome) !== false) {
                return $this->aperti[$parte];
            }
        }

        return null;
    }

    private function chiudi(): void
    {
        foreach ($this->aperti as $zip) {
            $zip->close();
        }
        $this->aperti = [];
    }

    /** @return list<string> */
    private function parti(): array
    {
        return array_values(array_filter($this->disco()->files(self::CARTELLA), fn (string $f): bool => str_ends_with(strtolower($f), '.zip')));
    }

    /** @param  array<string, mixed>  $stato */
    private function salva(array $stato): void
    {
        $this->disco()->put(self::STATO, json_encode($stato, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function disco(): Filesystem
    {
        return Storage::disk('local');
    }
}
