<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * Richiesta di iscrizione socio inviata dal form pubblico /a/{slug}/iscriviti.
 *
 * Macchina a stati: in_attesa → approvata | rifiutata.
 * In modalità 'diretta' la richiesta nasce già approvata (gestita_da null:
 * nessun intervento admin). dati_form è lo snapshot JSON di tutti i valori
 * inviati; socio_id punta al preiscritto creato dal FormIscrizioneService
 * (null se il socio viene eliminato al rifiuto).
 */
class RichiestaIscrizione extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasFactory;
    use HasUuids;
    use NelPerimetroSedeTramite;

    public const STATO_IN_ATTESA = 'in_attesa';

    public const STATO_APPROVATA = 'approvata';

    public const STATO_RIFIUTATA = 'rifiutata';

    /** Chiusa perché il titolare dell'email si è iscritto da sé: nessuno l'ha rifiutata. */
    public const MOTIVO_SOSTITUITA = 'Sostituita dalla domanda inviata dal titolare dell\'email.';

    /** Chiusa unendo la scheda a quella che la persona aveva già. */
    public const MOTIVO_UNITA = 'Chiusa unendo due schede della stessa persona: nessuno l\'ha rifiutata.';

    public const RICORSO_ACCOLTO = 'accolto';

    public const RICORSO_RESPINTO = 'respinto';

    protected $table = 'richieste_iscrizione';

    protected $fillable = [
        'associazione_id',
        'account_id',
        'socio_id',
        'stato',
        'dati_form',
        'presentata_il',
        'motivo_rifiuto',
        'gestita_da',
        'gestita_at',
        'delibera_numero',
        'delibera_data',
        'referral_codice',
    ];

    protected function casts(): array
    {
        return [
            'dati_form' => 'array',
            'presentata_il' => 'date',
            'gestita_at' => 'datetime',
            'delibera_data' => 'date',
            'ricorso_entro' => 'date',
            'ricorso_chiesto_il' => 'datetime',
            'ricorso_deciso_il' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * Il socio preiscritto creato dal form (null dopo un rifiuto con eliminazione).
     *
     * @return BelongsTo<Socio, $this>
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_id');
    }

    /**
     * Admin che ha gestito la richiesta (approvazione/rifiuto).
     *
     * @return BelongsTo<Utente, $this>
     */
    /**
     * Socio "ambasciatore" che ha invitato il richiedente con il proprio
     * codice referral (f.23 — piano "Organizzazione 3").
     *
     * @return BelongsTo<Socio, $this>
     */
    public function socioReferente(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'referral_codice', 'codice_referral');
    }

    public function gestore(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'gestita_da');
    }

    /**
     * @param  Builder<RichiestaIscrizione>  $query
     * @return Builder<RichiestaIscrizione>
     */
    public function scopeInAttesa(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_IN_ATTESA);
    }

    /**
     * In ordine di arrivo della domanda.
     *
     * @param  Builder<RichiestaIscrizione>  $query
     * @return Builder<RichiestaIscrizione>
     */
    public function scopePerDataDomanda(Builder $query): Builder
    {
        return $query->orderByRaw('COALESCE(presentata_il, created_at)')->orderBy('created_at');
    }

    public function isInAttesa(): bool
    {
        return $this->stato === self::STATO_IN_ATTESA;
    }

    public function isApprovata(): bool
    {
        return $this->stato === self::STATO_APPROVATA;
    }

    public function isRifiutata(): bool
    {
        return $this->stato === self::STATO_RIFIUTATA;
    }

    /** Registrata dalla segreteria da un foglio firmato (#260). */
    public function isCartacea(): bool
    {
        return $this->presentata_il !== null;
    }

    /**
     * Una scheda inserita dalla segreteria la elimina solo chi può eliminare i
     * soci, come dall'elenco: respingere la domanda su carta non lo aggira.
     */
    public function puoEliminareScheda(Utente $utente, ?Socio $socio = null): bool
    {
        $socio ??= $this->socio;

        return ! $this->isCartacea() || $socio === null || $utente->can('delete', $socio);
    }

    /** Giorno della domanda, in Italia: quello del foglio o quello dell'invio dal sito. */
    public function dataDomanda(): ?CarbonInterface
    {
        return $this->presentata_il !== null
            ? Carbon::parse($this->presentata_il->toDateString(), 'Europe/Rome')
            : $this->created_at?->copy()->timezone('Europe/Rome')->startOfDay();
    }

    /** Chiusa dall'unione di due schede: a chi l'ha inviata non si dice che è stata rifiutata. */
    public function isUnita(): bool
    {
        return $this->isRifiutata() && $this->motivo_rifiuto === self::MOTIVO_UNITA;
    }

    /** Chi ha presentato la domanda su carta e non ha un'email: l'esito va comunicato a voce o per posta. */
    public function esitoDaComunicare(): bool
    {
        return ! $this->isUnita() && $this->isCartacea() && $this->account_id === null && $this->dati_form !== [] && blank($this->dati_form['email'] ?? null);
    }

    /** Ultimo giorno per decidere sulla domanda; null se non c'è un termine. */
    public function decidereEntro(int $giorni): ?CarbonInterface
    {
        return $giorni > 0 ? $this->dataDomanda()?->addDays($giorni) : null;
    }

    /** Il richiedente può ancora presentare il ricorso. */
    public function ricorsoAperto(?string $giorno = null): bool
    {
        return $this->isRifiutata() && $this->ricorso_chiesto_il === null && $this->ricorso_entro !== null
            && ($giorno ?? now('Europe/Rome')->toDateString()) <= $this->ricorso_entro->toDateString();
    }

    public function ricorsoDaDecidere(): bool
    {
        return $this->isRifiutata() && $this->ricorso_chiesto_il !== null && $this->ricorso_esito === null;
    }

    /** Pagina del ricorso, valida fino alla fine dell'ultimo giorno utile. */
    public function linkRicorso(string $rotta = 'iscrizione.ricorso'): ?string
    {
        return $this->exists && $this->ricorso_entro !== null
            ? URL::temporarySignedRoute($rotta, Carbon::parse($this->ricorso_entro->toDateString(), 'Europe/Rome')->endOfDay(), ['richiesta' => $this->id])
            : null;
    }

    public function nomeRichiedente(): string
    {
        $persona = $this->account()->withoutGlobalScopes()->first() ?? $this->socio()->withoutGlobalScopes()->first();
        $dati = $this->dati_form ?? [];
        $nome = trim(($persona->nome ?? $dati['nome'] ?? '').' '.($persona->cognome ?? $dati['cognome'] ?? ''));

        return $nome !== '' ? $nome : 'un richiedente';
    }

    /** Chi entra, non chi ha compilato: la domanda di un minore la manda il genitore. */
    public function nomeCandidato(): string
    {
        return $this->socio->nome_completo ?? (trim(($this->dati_form['nome'] ?? '').' '.($this->dati_form['cognome'] ?? '')) ?: $this->nomeRichiedente());
    }

    /**
     * Sedute del direttivo in cui è stata portata la domanda.
     *
     * @return HasMany<CandidatoSeduta, $this>
     */
    public function sedute(): HasMany
    {
        return $this->hasMany(CandidatoSeduta::class, 'richiesta_id');
    }

    /**
     * Assemblea a cui è stato portato il ricorso.
     *
     * @return BelongsTo<Riunione, $this>
     */
    public function ricorsoRiunione(): BelongsTo
    {
        return $this->belongsTo(Riunione::class, 'ricorso_riunione_id');
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $giorni = Associazione::query()->find(session('associazione_id'))?->iscrizioni()->giorni_decisione ?? 0;
        $voci = [];
        foreach ($giorni > 0 ? self::query()->inAttesa()->get() : [] as $richiesta) {
            $entro = $richiesta->decidereEntro($giorni);
            if ($entro !== null && $entro->toDateString() >= $dal->format('Y-m-d') && $entro->toDateString() <= $al->format('Y-m-d')) {
                $voci[] = ['titolo' => 'Domanda di iscrizione da decidere: '.$richiesta->nomeRichiedente(), 'dettaglio' => 'Ricevuta il '.$richiesta->dataDomanda()?->format('d/m/Y'), 'data' => $entro, 'url' => route('richieste-iscrizione.index')];
            }
        }

        return $voci;
    }
}
