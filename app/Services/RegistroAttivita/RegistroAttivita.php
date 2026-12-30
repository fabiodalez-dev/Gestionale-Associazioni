<?php

namespace App\Services\RegistroAttivita;

use App\Models\Abilitazione;
use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\ComunicazioneProgrammata;
use App\Models\Esportazione;
use App\Models\Istruttore;
use App\Models\ModelloEsportazione;
use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\TipoAbilitazione;
use App\Models\Utente;
use App\Policies\ComunicazioneProgrammataPolicy;
use App\Support\OraItaliana;
use App\Support\PerimetroSedi;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

/**
 * Registro modifiche di un'associazione, visto da un operatore: solo i tipi
 * di cui ha il permesso, e di quelli solo le righe che vedrebbe nel loro
 * modulo. Il controllo sta nella query, così elenco, conteggi ed
 * esportazione dicono la stessa cosa.
 */
final class RegistroAttivita
{
    /** Azioni offerte dal filtro: ognuna trova tutte quelle con la stessa etichetta. */
    public const AZIONI = ['created', 'updated', 'deleted', 'restored', 'riaperto', 'scaricato', 'esportato', 'inviato', 'cariche_cambiate', 'domanda_approvata', 'domanda_rifiutata'];

    public const ETICHETTE_AZIONI = [
        'created' => 'Creazione', 'updated' => 'Modifica', 'deleted' => 'Eliminazione', 'restored' => 'Ripristino', 'riaperto' => 'Riapertura',
        'scaricato' => 'Scarico', 'esportato' => 'Esportazione', 'esportazione' => 'Esportazione', 'consultato' => 'Consultazione', 'eliminato' => 'Eliminazione',
        'proroga' => 'Proroga', 'conto' => 'Cambio del conto', 'promemoria_inviato' => 'Promemoria inviato', 'pagante_codice_fiscale' => 'Dati di chi ha pagato', 'detrazione_completata' => 'Nota per la detrazione',
        'dati_personali_esportati' => 'Esportazione', 'dati_personali_richiesti' => 'Richiesta dei dati', 'dati_personali_scaricati' => 'Scarico',
        'inviato' => 'Invio', 'cariche_cambiate' => 'Cambio di cariche o sedi', 'domanda_approvata' => 'Approvazione', 'domanda_rifiutata' => 'Rifiuto',
        'tutela_registrata' => 'Registrazione', 'tutela_revocata' => 'Revoca', 'rinnovo_tutela' => 'Avvio del rinnovo',
    ];

    private const COLORI = [
        'created' => 'success', 'updated' => 'primary', 'deleted' => 'danger', 'eliminato' => 'danger', 'restored' => 'info', 'riaperto' => 'warning',
    ];

    /** Segreti e gettoni registrati nelle righe: valgono come chiavi, non si mostrano a nessuno. */
    private const SEGRETI = '/token|hash|secret|segreto|password|api_key|impronta/';

    private const RECAPITI = '/email|codice_fiscale|telefono|indirizzo|iban|\bpec\b/';

    /**
     * Relazioni che portano un elemento sotto una sede, per i modelli senza uno
     * scope loro: i moduli ne nascondono il nome, qui si nasconde la riga.
     */
    public const PERIMETRO = ['socio', 'capofamiglia', 'proponente', 'autore', 'delegante', 'delegato', 'quota', 'prenotazione', 'evento', 'corso'];

    /** @var array<string, array<string, TipoAttivita>> area => etichetta => tipo */
    public readonly array $aree;

    /** @var array<string, TipoAttivita> */
    private readonly array $tipi;

    private readonly Associazione $associazione;

    /** @var array<string, string> tipo di riga => etichetta */
    private array $etichette = [];

    /** @var array<class-string<Model>, TipoAttivita> per gli elementi a cui altri appartengono */
    private readonly array $padri;

    /** @var array<string, bool> */
    private array $rotteAperte = [];

    public function __construct(private readonly Utente $utente, private readonly string $associazioneId)
    {
        $this->associazione = Associazione::query()->findOrFail($associazioneId);
        $this->aree = array_filter(array_map(fn (array $tipi): array => array_filter($tipi, $this->puoLeggere(...)), TipiAttivita::perArea()));
        $this->tipi = array_merge(...array_values($this->aree));
        $padri = array_filter(TipiAttivita::tutti(), fn (TipoAttivita $t): bool => ! $t->riservato);
        $this->padri = array_combine(array_column($padri, 'classe'), $padri);
    }

    /**
     * Filtri puliti: ciò che questa persona non può leggere vale come non scelto.
     *
     * @param  array<string, mixed>  $richiesta
     * @return array{area: string, modello: string, azione: string, utente_id: string, dal: string, al: string}
     */
    public function filtri(array $richiesta): array
    {
        $testo = fn (string $chiave): string => is_string($richiesta[$chiave] ?? null) ? $richiesta[$chiave] : '';
        $tra = fn (string $chiave, array $ammessi): string => in_array($testo($chiave), $ammessi, true) ? $testo($chiave) : '';
        $giorno = fn (string $chiave): string => CarbonImmutable::canBeCreatedFromFormat($testo($chiave), 'Y-m-d') ? $testo($chiave) : '';

        $modello = $tra('modello', array_keys($this->tipi));

        return [
            'area' => $modello === '' ? $tra('area', array_keys($this->aree)) : $this->areaDi($modello),
            'modello' => $modello,
            'azione' => $tra('azione', self::AZIONI),
            'utente_id' => $testo('utente_id'),
            'dal' => $giorno('dal'),
            'al' => $giorno('al'),
        ];
    }

    /**
     * @param  array{area: string, modello: string, azione: string, utente_id: string, dal: string, al: string}  $filtri
     * @return Builder<Activity>
     */
    public function query(array $filtri): Builder
    {
        $tipi = match (true) {
            $filtri['modello'] !== '' => [$filtri['modello'] => $this->tipi[$filtri['modello']]],
            $filtri['area'] !== '' => $this->aree[$filtri['area']],
            default => $this->tipi,
        };
        $mezzanotte = fn (string $giorno): CarbonImmutable => CarbonImmutable::parse($giorno, OraItaliana::FUSO)->startOfDay();

        return Activity::query()
            ->with('causer')
            ->where(function (Builder $q) use ($tipi): void {
                // Senza nessun tipo leggibile non resta niente, non tutto
                $q->whereRaw('1 = 0');
                foreach ($tipi as $tipo) {
                    $q->orWhere(fn (Builder $w) => $this->righe($w, $tipo));
                }
            })
            ->when($filtri['azione'] !== '', fn (Builder $q) => $q->whereIn('event', array_keys(self::ETICHETTE_AZIONI, self::ETICHETTE_AZIONI[$filtri['azione']], true)))
            ->when($filtri['utente_id'] !== '', fn (Builder $q) => $q->where('causer_type', Utente::class)->where('causer_id', $filtri['utente_id']))
            ->when($filtri['dal'] !== '', fn (Builder $q) => $q->where('created_at', '>=', $mezzanotte($filtri['dal'])->utc()))
            ->when($filtri['al'] !== '', fn (Builder $q) => $q->where('created_at', '<', $mezzanotte($filtri['al'])->addDay()->utc()));
    }

    /**
     * Come si mostrano le righe di una pagina, con una lettura per tipo.
     *
     * @param  Collection<int, Activity>  $righe
     * @return array<int, array{data: string, operatore: string, azione: string, colore: string, area: string, tipo: string, nome: ?string, url: ?string, riservato: bool, testo: ?string, campi: list<array{campo: string, prima: ?string, dopo: ?string}>}>
     */
    public function presenta(Collection $righe): array
    {
        $schede = [];
        foreach ($righe->groupBy(fn (Activity $a): string => $this->etichetta($a)) as $etichetta => $gruppo) {
            $tipo = $this->tipi[$etichetta];
            if (! $tipo->riservato) {
                $schede[$etichetta] = $this->schede($tipo)->with([...(array) $tipo->di, ...($tipo->classe === RichiestaIscrizione::class ? ['sedute.seduta'] : [])])
                    ->whereKey($gruppo->pluck('subject_id')->unique()->all())->get()->keyBy(fn (Model $m): string => (string) $m->getKey());
            }
        }

        $presentate = [];
        foreach ($righe as $riga) {
            $etichetta = $this->etichetta($riga);
            $tipo = $this->tipi[$etichetta];
            $scheda = ($schede[$etichetta] ?? null)?->get((string) $riga->subject_id);
            // Di un elenco esportato o di un invio a più persone il testo non dice niente dei singoli
            $chiuso = $tipo->riservato && ($riga->subject_id !== null || ! in_array($riga->event, ['esportato', 'inviato'], true));
            $presentate[$riga->id] = [
                'data' => (string) $riga->created_at?->timezone(OraItaliana::FUSO)->format('d/m/Y H:i:s'),
                'operatore' => $this->operatore($riga, $tipo),
                'azione' => self::ETICHETTE_AZIONI[$riga->event] ?? 'Altra attività',
                'colore' => self::COLORI[$riga->event] ?? 'secondary',
                'area' => $this->areaDi($etichetta),
                'tipo' => $etichetta,
                'nome' => $chiuso ? null : $this->nome($tipo, $scheda, $riga),
                'url' => $scheda === null ? null : $this->url($tipo, $scheda),
                'riservato' => $chiuso,
                'testo' => $chiuso ? null : $this->testo($riga, $scheda),
                'campi' => $chiuso ? [] : $this->campi($tipo, $riga),
            ];
        }

        return $presentate;
    }

    private function puoLeggere(TipoAttivita $tipo): bool
    {
        if ($tipo->tutteLeSedi && PerimetroSedi::limitato()) {
            return false;
        }
        foreach ((array) $tipo->permesso as $permesso) {
            if (! str_contains($permesso, '\\')) {
                $puo = $this->utente->isSuperAdmin() || $this->utente->can($permesso);
            } else {
                [$abilita, $classe] = str_contains($permesso, '@') ? explode('@', $permesso) : ['viewAny', $permesso];
                $puo = $this->utente->can($abilita, $classe === Associazione::class ? $this->associazione : $classe);
            }
            if (! $puo) {
                return false;
            }
        }

        return true;
    }

    /**
     * Righe di un tipo. Chi è limitato a delle sedi, o vede solo una parte del
     * modulo, trova le righe degli elementi che apre: di quelli eliminati, e
     * delle attività senza un elemento, non si può sapere e non si mostrano.
     *
     * @param  Builder<Activity>  $query
     */
    private function righe(Builder $query, TipoAttivita $tipo): void
    {
        $query->where('subject_type', $tipo->classe)
            ->when($tipo->letture === true, fn (Builder $q) => $q->where('log_name', 'accessi'))
            ->when($tipo->letture === false, fn (Builder $q) => $q->where(fn (Builder $l) => $l->whereNull('log_name')->orWhere('log_name', '!=', 'accessi')));

        $visibili = $this->schede($tipo);
        if ($this->restringe($tipo, $visibili) || PerimetroSedi::limitato()) {
            // Gli invii immediati non hanno una comunicazione programmata da aprire
            $immediate = $tipo->classe === ComunicazioneProgrammata::class && ! PerimetroSedi::limitato()
                && in_array(ComunicazioneProgrammata::TIPO_COMUNICAZIONE, ComunicazioneProgrammataPolicy::tipiVisibili($this->utente), true);
            $query->where(fn (Builder $q) => $q->whereIn('subject_id', $visibili->select($visibili->getModel()->getQualifiedKeyName()))
                ->when($immediate, fn (Builder $s) => $s->orWhere(fn (Builder $i) => $i->whereNull('subject_id')->where('associazione_id', $this->associazioneId))))
                ->where(fn (Builder $q) => $q->whereNull('associazione_id')->orWhere('associazione_id', $this->associazioneId));

            return;
        }

        $query->where(fn (Builder $q) => AssociazioneDellaRiga::filtra($q, $tipo->classe, $this->associazioneId));
    }

    /**
     * Elementi che questa persona vede nel modulo, cestino compreso.
     *
     * @return Builder<Model>
     */
    private function schede(TipoAttivita $tipo): Builder
    {
        $query = $tipo->classe::query()->withoutGlobalScope(SoftDeletingScope::class);
        $query->whereIn($query->getModel()->getQualifiedKeyName(), AssociazioneDellaRiga::elementi($tipo->classe, $this->associazioneId));

        if (! PerimetroSedi::limitato()) {
            return $query;
        }
        if ($tipo->sede !== null) {
            [$colonna, $classe] = $tipo->sede;
            $query->where(fn (Builder $q) => $q->whereNull($colonna)->orWhereIn($colonna, $classe::query()->select('id')));
        }
        foreach (self::legami($query->getModel()) as $relazione => $chiave) {
            $query->where(fn (Builder $q) => $q->whereNull($chiave)->orWhereHas($relazione));
        }

        return $query;
    }

    /**
     * Relazioni di PERIMETRO che il modello ha, se non ha già un suo scope per sede.
     *
     * @return array<string, string> relazione => chiave
     */
    public static function legami(Model $modello): array
    {
        if ($modello::hasGlobalScope('sede')) {
            return [];
        }
        $legami = [];
        foreach (self::PERIMETRO as $relazione) {
            $legame = method_exists($modello, $relazione) ? $modello->{$relazione}() : null;
            if ($legame instanceof BelongsTo) {
                $legami[$relazione] = $legame->getQualifiedForeignKeyName();
            }
        }

        return $legami;
    }

    /**
     * Regole dei moduli più strette del permesso di lettura: le stesse delle
     * loro pagine.
     *
     * @param  Builder<Model>  $visibili
     */
    private function restringe(TipoAttivita $tipo, Builder $visibili): bool
    {
        if ($tipo->classe === ModelloEsportazione::class) {
            $visibili->whereKey(ModelloEsportazione::query()->get()->filter(fn (ModelloEsportazione $m): bool => $this->utente->can('view', $m))->modelKeys());

            return true;
        }
        if ($tipo->classe === ComunicazioneProgrammata::class) {
            $tipi = ComunicazioneProgrammataPolicy::tipiVisibili($this->utente);
            $visibili->whereIn('tipo', $tipi)->when(PerimetroSedi::limitato(), fn (Builder $q) => $q->where('creata_da', $this->utente->id));

            return count($tipi) < 2 || PerimetroSedi::limitato();
        }
        if ($tipo->classe === Abilitazione::class) {
            $riservate = $this->utente->can('riservate', Abilitazione::class);
            $istruttori = $this->utente->can('viewAny', Istruttore::class);
            $visibili->when(! $riservate, fn (Builder $q) => $q->whereRelation('tipo', 'riservata', false))
                ->when(! $istruttori, fn (Builder $q) => $q->whereNotNull('socio_id'));

            return ! $riservate || ! $istruttori;
        }
        if ($tipo->classe === TipoAbilitazione::class && ! $this->utente->can('riservate', Abilitazione::class)) {
            $visibili->where('riservata', false);

            return true;
        }
        if ($tipo->classe === Esportazione::class && ! $this->utente->isAdminAssociazione() && ! $this->utente->isSuperAdmin()) {
            // Il fascicolo dell'esercizio lo vede chi l'ha chiesto
            $visibili->where(fn (Builder $q) => $q->where('tipo', Esportazione::COMPLETA)->orWhere('utente_id', $this->utente->id));

            return true;
        }

        return false;
    }

    /** Un modello ha un tipo solo, tranne il socio: le letture della scheda riservata stanno a parte. */
    private function etichetta(Activity $riga): string
    {
        $lettura = $riga->log_name === 'accessi';

        return $this->etichette[$riga->subject_type.'|'.$lettura] ??= (string) array_find_key($this->tipi, fn (TipoAttivita $t): bool => $t->classe === $riga->subject_type
            && ($t->letture === null || $t->letture === $lettura));
    }

    private function areaDi(string $etichetta): string
    {
        return (string) array_find_key($this->aree, fn (array $tipi): bool => isset($tipi[$etichetta]));
    }

    private function operatore(Activity $riga, TipoAttivita $tipo): string
    {
        $chi = $riga->causer;
        if ($riga->causer_id === null) {
            return 'Sistema';
        }
        if ($riga->causer_type === Utente::class) {
            return $chi instanceof Utente ? ($chi->nome_completo ?: $chi->email) : 'Operatore non più presente';
        }

        // Il socio dalla sua area o l'account del sito: nelle righe riservate direbbe di chi sono
        $da = $riga->causer_type === Socio::class ? 'area soci' : 'account del sito';
        $nome = $chi !== null && ! $tipo->riservato && $this->utente->can('viewAny', Socio::class) ? (string) $chi->getAttribute('nome_completo') : '';

        return $nome === '' ? Str::ucfirst($da) : "{$nome} ({$da})";
    }

    /**
     * Il nome si legge adesso dalla scheda: chi è stato anonimizzato resta
     * senza nome. Solo per ciò che non c'è più si usano i valori registrati,
     * che l'anonimizzazione cancella.
     */
    private function nome(TipoAttivita $tipo, ?Model $scheda, Activity $riga): ?string
    {
        if ($scheda === null) {
            $valori = (array) ($riga->attribute_changes['old'] ?? $riga->attribute_changes['attributes'] ?? []);

            return $this->unisci(array_map(fn (string $c): mixed => $valori[$c] ?? null, $tipo->nome));
        }

        $proprio = $this->unisci(array_map(fn (string $c): mixed => $scheda->getAttribute($c), $tipo->nome));
        $padre = $this->padre($tipo, $scheda);
        $suo = $padre === null ? null : $this->unisci(array_map(fn (string $c): mixed => $padre[1]->getAttribute($c), $padre[0]->nome));

        if ($scheda instanceof RichiestaIscrizione) {
            // La domanda respinta non ha più un socio; se c'è, vale solo il nome di adesso
            $suo ??= $this->unisci([$scheda->dati_form['nome'] ?? null, $scheda->dati_form['cognome'] ?? null]);
        }

        return implode(' · ', array_filter([$proprio, $suo], filled(...))) ?: null;
    }

    /** @return array{0: TipoAttivita, 1: Model}|null l'elemento a cui appartiene, con il suo tipo */
    private function padre(TipoAttivita $tipo, Model $scheda): ?array
    {
        // Si carica un livello solo: di un elemento a sua volta «figlio» basta il nome
        $padre = $tipo->di === null || ! $scheda->relationLoaded($tipo->di) ? null : $scheda->getRelation($tipo->di);
        if (! $padre instanceof Model) {
            return null;
        }
        $suo = $this->padri[$padre::class] ?? null;

        return $suo === null ? null : [$suo, $padre];
    }

    private function url(TipoAttivita $tipo, Model $scheda): ?string
    {
        if ($tipo->rotta === null) {
            $padre = $this->padre($tipo, $scheda);

            return $padre === null || $padre[0]->rotta === null ? null : $this->url(...$padre);
        }
        $nelCestino = method_exists($scheda, 'trashed') && $scheda->trashed();

        return ! $nelCestino && $this->rottaAperta($tipo->rotta) && $this->utente->can($tipo->apre, $scheda) ? route($tipo->rotta, $scheda) : null;
    }

    /** Le pagine di corsi e sport esistono solo con la loro modalità accesa. */
    private function rottaAperta(string $rotta): bool
    {
        return $this->rotteAperte[$rotta] ??= (function () use ($rotta): bool {
            $filtri = Route::getRoutes()->getByName($rotta)?->gatherMiddleware() ?? [];

            return (! in_array('corsi', $filtri, true) || $this->associazione->corsi() !== null)
                && (! in_array('asd', $filtri, true) || $this->associazione->asd()->attiva);
        })();
    }

    private function testo(Activity $riga, ?Model $scheda): ?string
    {
        if ($scheda instanceof RichiestaIscrizione) {
            return $this->decisione($riga, $scheda);
        }
        if ($riga->event === 'riaperto') {
            $firme = array_map(fn (array $f): string => trim(($f['firmatario'] ?? '').' ('.($f['firma'] ?? '').')'), (array) ($riga->properties['firme_annullate'] ?? []));

            return 'Firme annullate: '.(implode('; ', $firme) ?: 'nessuna');
        }

        // Le righe automatiche ripetono solo il nome dell'evento
        $testo = $riga->description === $riga->event ? null : $riga->description;
        if ($riga->event !== 'esportato') {
            return $testo;
        }
        $righe = $riga->properties['righe'] ?? null;
        $filtri = (array) ($riga->properties['filtri'] ?? []);

        return $testo.($righe === null ? '' : ($righe === 1 ? ' (1 riga)' : " ({$righe} righe)")).($filtri === [] ? '' : '. Filtri: '.implode(', ', $filtri));
    }

    /** Delibera e, per un rifiuto, motivo letto dalla domanda: tolto da lì, non si vede più neanche qui. */
    private function decisione(Activity $riga, RichiestaIscrizione $domanda): ?string
    {
        $rifiuto = $riga->event === 'domanda_rifiutata';
        // Chi è respinto in seduta ha la delibera nella seduta; quella della domanda può essere di un ricorso accolto dopo
        $delibera = $rifiuto ? $domanda->sedute->firstWhere('esito', CandidatoSeduta::RESPINTO)?->seduta : $riga->properties;
        $data = $this->valore($delibera['delibera_data'] ?? null);

        return implode('. ', array_filter([
            filled($delibera['delibera_numero'] ?? null) ? "Delibera {$delibera['delibera_numero']}".($data === null ? '' : " del {$data}") : null,
            $rifiuto && filled($domanda->motivo_rifiuto) ? "Motivo: {$domanda->motivo_rifiuto}" : null,
        ])) ?: null;
    }

    /** @return list<array{campo: string, prima: ?string, dopo: ?string}> */
    private function campi(TipoAttivita $tipo, Activity $riga): array
    {
        $dopo = (array) ($riga->attribute_changes['attributes'] ?? []);
        $prima = (array) ($riga->attribute_changes['old'] ?? []);
        $recapiti = $this->utente->vedeRecapiti();

        $campi = [];
        foreach (array_keys($dopo + $prima) as $campo) {
            if (preg_match(self::SEGRETI, $campo) === 1) {
                continue;
            }
            $nascosto = in_array($campo, $tipo->nascosti, true) || (! $recapiti && preg_match(self::RECAPITI, $campo) === 1);
            $valore = fn (array $da): ?string => match (true) {
                ! array_key_exists($campo, $da) => null,
                $nascosto => 'valore non mostrato',
                default => $this->valore(is_array($da[$campo]) ? $this->senzaRiservati($da[$campo], $recapiti) : $da[$campo]) ?? '—',
            };
            $campi[] = ['campo' => $campo, 'prima' => $nascosto && array_key_exists($campo, $dopo) ? null : $valore($prima), 'dopo' => $valore($dopo)];
        }

        return $campi;
    }

    /**
     * Un campo che contiene altri campi, come il cliente di una fattura: le
     * regole su segreti e recapiti valgono anche dentro.
     *
     * @param  array<array-key, mixed>  $valori
     * @return array<array-key, mixed>
     */
    private function senzaRiservati(array $valori, bool $recapiti): array
    {
        $visibili = array_filter($valori, fn (int|string $chiave): bool => preg_match(self::SEGRETI, (string) $chiave) !== 1
            && ($recapiti || preg_match(self::RECAPITI, (string) $chiave) !== 1), ARRAY_FILTER_USE_KEY);

        return array_map(fn (mixed $valore): mixed => is_array($valore) ? $this->senzaRiservati($valore, $recapiti) : $valore, $visibili);
    }

    /** @param  list<mixed>  $valori */
    private function unisci(array $valori): ?string
    {
        return implode(' ', array_filter(array_map($this->valore(...), $valori), filled(...))) ?: null;
    }

    private function valore(mixed $valore): ?string
    {
        return match (true) {
            $valore === null, $valore === '' => null,
            is_bool($valore) => $valore ? 'Sì' : 'No',
            $valore instanceof DateTimeInterface => $valore->format('d/m/Y'),
            $valore instanceof \BackedEnum => (string) $valore->value,
            // Le date registrate: a mezzanotte sono giorni, senza ora
            is_string($valore) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z$/', $valore) === 1 => str_replace(' 00:00', '', CarbonImmutable::parse($valore)->format('d/m/Y H:i')),
            is_array($valore) => Str::limit((string) json_encode($valore, JSON_UNESCAPED_UNICODE), 80),
            default => Str::limit((string) $valore, 80),
        };
    }
}
