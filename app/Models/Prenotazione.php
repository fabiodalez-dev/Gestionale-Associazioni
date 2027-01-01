<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\NelPerimetroSedeTramite;
use App\Services\Pagamenti\ConPagatore;
use App\Services\Pagamenti\Pagabile;
use App\Services\Prenotazioni\DestinatarioPrenotazione;
use App\Support\OraItaliana;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Prenotazione di un evento dal frontend pubblico.
 *
 * Macchina a stati:
 * - creazione → confermata (gratuito, posti ok) | in_attesa_pagamento
 *   (a pagamento, posti riservati, scadenza +30') | lista_attesa (pieno)
 *   | in_approvazione (evento con richiede_approvazione, posti riservati,
 *   nessuna scadenza: il flusso pagamento parte solo dopo l'approvazione);
 * - in_approvazione → confermata | in_attesa_pagamento (approvazione admin)
 *   | annullata (rifiuto con motivo);
 * - in_attesa_pagamento → confermata (webhook) | scaduta (scheduler) | annullata;
 * - confermata → annullata (utente entro la finestra, admin sempre).
 * Il check-in NON è uno stato: è checkin_at su una confermata.
 *
 * Check-in per posto: posti_entrati conta i posti già entrati (0..posti) e
 * checkin_at è l'orario del primo ingresso (valorizzato <=> posti_entrati
 * > 0). Biglietto e presenze in blocco registrano tutti i posti rimanenti;
 * il check-in con la tessera del socio collegato all'account (backoffice,
 * kiosk, API v1) ne registra uno solo, con origine "sincronizzata"
 * (tessera|api): se il partecipante socio viene poi rimosso o non è più
 * Confermato quel check-in si annulla (PresenzeSociService). Una
 * registrazione manuale successiva (biglietto, presenze in blocco) completa i
 * posti e diventa l'origine: il check-in non è più sincronizzato.
 *
 * I posti occupati di un evento sono SEMPRE SUM(posti) sulle prenotazioni
 * attive (nessun contatore denormalizzato); le scritture concorrenti vanno
 * serializzate con lockForUpdate() sulla riga eventi (PrenotazioneService).
 */
class Prenotazione extends Model implements Pagabile
{
    use NelPerimetroSedeTramite;

    /** Perimetro per sede tramite l'evento. */
    public const PERIMETRO_TRAMITE = 'evento';

    use BelongsToAssociazione;
    use ConPagatore;
    use HasFactory;
    use HasUuids;
    use LogsActivity;

    public const STATO_IN_ATTESA_PAGAMENTO = 'in_attesa_pagamento';

    public const STATO_IN_APPROVAZIONE = 'in_approvazione';

    public const STATO_CONFERMATA = 'confermata';

    /** Acconto versato: posti riservati, niente biglietto finché manca il saldo. */
    public const STATO_ACCONTO_PAGATO = 'acconto_pagato';

    public const STATO_LISTA_ATTESA = 'lista_attesa';

    public const STATO_ANNULLATA = 'annullata';

    public const STATO_SCADUTA = 'scaduta';

    public const STATI = [
        self::STATO_IN_ATTESA_PAGAMENTO,
        self::STATO_IN_APPROVAZIONE,
        self::STATO_ACCONTO_PAGATO,
        self::STATO_CONFERMATA,
        self::STATO_LISTA_ATTESA,
        self::STATO_ANNULLATA,
        self::STATO_SCADUTA,
    ];

    /**
     * Colore e nome, per la segreteria.
     *
     * @api usato dalle viste
     *
     * @var array<string, array{string, string}>
     */
    public const ETICHETTE = [
        self::STATO_CONFERMATA => ['bg-success', 'Confermata'],
        self::STATO_IN_ATTESA_PAGAMENTO => ['bg-warning text-dark', 'In attesa di pagamento'],
        self::STATO_IN_APPROVAZIONE => ['bg-primary', 'In approvazione'],
        self::STATO_ACCONTO_PAGATO => ['bg-warning text-dark', 'Acconto pagato'],
        self::STATO_LISTA_ATTESA => ['bg-info text-dark', "Lista d'attesa"],
        self::STATO_ANNULLATA => ['bg-secondary', 'Annullata'],
        self::STATO_SCADUTA => ['bg-dark', 'Scaduta'],
    ];

    /**
     * Stati che consumano posti (riservati o confermati).
     * Le 'in_approvazione' riservano il posto come le in_attesa_pagamento.
     */
    public const STATI_ATTIVI = [
        self::STATO_CONFERMATA,
        self::STATO_ACCONTO_PAGATO,
        self::STATO_IN_ATTESA_PAGAMENTO,
        self::STATO_IN_APPROVAZIONE,
    ];

    /** Risposta di chi aveva prenotato un evento poi rinviato. Il silenzio lascia la prenotazione com'è. */
    public const RINVIO_ATTESA = 'attesa';

    public const RINVIO_CONFERMA = 'conferma';

    public const RINVIO_RINUNCIA = 'rinuncia';

    public const CHECKIN_ORIGINE_BIGLIETTO = 'biglietto';

    public const CHECKIN_ORIGINE_PRESENZE_BLOCCO = 'presenze_blocco';

    public const CHECKIN_ORIGINE_TESSERA = 'tessera';

    public const CHECKIN_ORIGINE_API = 'api';

    /**
     * Origini del check-in riportate dalla partecipazione del socio: le sole
     * annullate quando il partecipante viene rimosso o non è più Confermato.
     */
    public const CHECKIN_ORIGINI_SINCRONIZZATE = [
        self::CHECKIN_ORIGINE_TESSERA,
        self::CHECKIN_ORIGINE_API,
    ];

    /** Alfabeto base32 non ambiguo (niente 0/1/I/L/O/U) per i codici prenotazione. */
    public const ALFABETO_CODICE = '23456789ABCDEFGHJKMNPQRSTVWXYZ';

    protected $table = 'prenotazioni';

    /** Nel registro modifiche ciò che cambia la prenotazione, senza chi l'ha fatta, codici e note. */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['evento_id', 'stato', 'posti', 'importo_totale', 'pagata_at'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /** @param Builder<self> $query */
    public function scopeDelSocio(Builder $query, Socio $socio): Builder
    {
        return $query->delBeneficiario($socio->associazione_id, $socio->id);
    }

    /** @param Builder<self> $query */
    public function scopeDelBeneficiario(Builder $query, string $associazioneId, string $socioId): Builder
    {
        return $query->where('prenotazioni.associazione_id', $associazioneId)
            ->where(fn (Builder $q) => $q->where('socio_tutelato_id', $socioId)
                ->orWhere(fn (Builder $diretta) => $diretta->whereNull('socio_tutelato_id')
                    ->whereIn('account_id', Account::forAssociazione($associazioneId)
                        ->where('socio_id', $socioId)->select('id'))));
    }

    /**
     * Prenotazioni pagate dall'account: la ricevuta resta sua anche dopo la
     * revoca, la scadenza o i 18 anni del minore. Se non si sa chi ha pagato
     * (pagamenti precedenti o registrati a mano) vale chi ha prenotato, ma
     * solo se la tutela era valida al momento del pagamento. Vale anche con il
     * solo acconto versato.
     *
     * @param  Builder<self>  $query
     */
    public function scopePagateDa(Builder $query, Account $account): Builder
    {
        $pagata = 'COALESCE(prenotazioni.pagata_at, (SELECT MAX(p.pagato_at) FROM pagamenti_prenotazione p WHERE p.prenotazione_id = prenotazioni.id))';

        // I giorni della tutela sono italiani, il pagamento è un istante UTC
        $tutele = Tutela::forAssociazione($account->associazione_id)->where('account_id', $account->id)->get();

        return $query->where('prenotazioni.associazione_id', $account->associazione_id)
            ->whereRaw("{$pagata} IS NOT NULL")
            ->where('prenotazioni.importo_totale', '>', 0)
            ->where(fn (Builder $chi) => $chi->where('prenotazioni.pagata_da_account_id', $account->id)
                ->orWhere(fn (Builder $q) => $q->whereNull('prenotazioni.pagata_da_account_id')
                    ->where('prenotazioni.account_id', $account->id)
                    ->where(function (Builder $valide) use ($tutele, $pagata): void {
                        $valide->whereRaw('1 = 0');
                        foreach ($tutele as $tutela) {
                            [$dal, $al] = OraItaliana::periodo($tutela->valida_dal, $tutela->valida_al ?? $tutela->valida_dal);
                            $valide->orWhere(fn (Builder $t) => $t->where('prenotazioni.socio_tutelato_id', $tutela->socio_id)
                                ->whereRaw("{$pagata} >= ?", [$dal])
                                ->when($tutela->valida_al !== null, fn (Builder $q) => $q->whereRaw("{$pagata} <= ?", [$al]))
                                ->when($tutela->revocata_at !== null, fn (Builder $q) => $q->whereRaw("{$pagata} <= ?", [$tutela->revocata_at])));
                        }
                    })));
    }

    /** @return BelongsTo<Socio, $this> */
    public function socioTutelato(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'socio_tutelato_id');
    }

    protected $fillable = [
        'associazione_id',
        'evento_id',
        'account_id',
        'socio_tutelato_id',
        'codice',
        'qr_token',
        'stato',
        'posti',
        'prezzo_unitario',
        'importo_totale',
        'gateway',
        'gateway_transaction_id',
        'pagata_at',
        'scadenza_pagamento_at',
        'approvata_at',
        'approvata_da',
        'motivo_rifiuto',
        'promossa_at',
        'annullata_at',
        'motivo_annullamento',
        'checkin_at',
        'posti_entrati',
        'checkin_origine',
        'checkin_utente_id',
        'note',
    ];

    /**
     * Cast dei posti (anche quelli entrati), degli importi e degli orari.
     */
    protected function casts(): array
    {
        return [
            'posti' => 'integer',
            'posti_entrati' => 'integer',
            'prezzo_unitario' => 'decimal:2',
            'importo_totale' => 'decimal:2',
            'pagata_at' => 'datetime',
            'scadenza_pagamento_at' => 'datetime',
            'approvata_at' => 'datetime',
            'promossa_at' => 'datetime',
            'annullata_at' => 'datetime',
            'checkin_at' => 'datetime',
            'rinvio_risposta_at' => 'datetime',
            'presa_visione' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Evento, $this>
     */
    public function evento(): BelongsTo
    {
        return $this->belongsTo(Evento::class, 'evento_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'account_id');
    }

    /**
     * Operatore che ha effettuato il check-in.
     *
     * @return BelongsTo<Utente, $this>
     */
    public function checkinUtente(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'checkin_utente_id');
    }

    /**
     * Admin che ha approvato la prenotazione (eventi con richiede_approvazione).
     *
     * @return BelongsTo<Utente, $this>
     */
    public function approvataDa(): BelongsTo
    {
        return $this->belongsTo(Utente::class, 'approvata_da');
    }

    /**
     * Movimento di prima nota generato dall'incasso della prenotazione
     * (f.13 — piano "Gestione 2", hook idempotente del modulo).
     *
     * @return MorphOne<Movimento, $this>
     */
    public function movimento(): MorphOne
    {
        return $this->morphOne(Movimento::class, 'origine');
    }

    /**
     * Prenotazioni che consumano posti (confermate o in attesa di pagamento).
     *
     * @param  Builder<Prenotazione>  $query
     * @return Builder<Prenotazione>
     */
    public function scopeAttive(Builder $query): Builder
    {
        return $query->whereIn('stato', self::STATI_ATTIVI);
    }

    /**
     * @param  Builder<Prenotazione>  $query
     * @return Builder<Prenotazione>
     */
    public function scopeConfermate(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_CONFERMATA);
    }

    /**
     * Lista d'attesa in ordine FIFO stretto.
     *
     * @param  Builder<Prenotazione>  $query
     * @return Builder<Prenotazione>
     */
    public function scopeInListaAttesa(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_LISTA_ATTESA)->orderBy('created_at');
    }

    /**
     * In attesa di pagamento con finestra scaduta (candidate a 'scaduta').
     *
     * @param  Builder<Prenotazione>  $query
     * @return Builder<Prenotazione>
     */
    public function scopePagamentoScaduto(Builder $query): Builder
    {
        return $query->where('stato', self::STATO_IN_ATTESA_PAGAMENTO)
            ->where('scadenza_pagamento_at', '<', now());
    }

    public function isAttiva(): bool
    {
        return in_array($this->stato, self::STATI_ATTIVI, true);
    }

    /**
     * Posti della prenotazione non ancora entrati.
     */
    public function postiDaEntrare(): int
    {
        return max(0, (int) $this->posti - (int) $this->posti_entrati);
    }

    /**
     * Tutti i posti risultano entrati (biglietto completamente utilizzato).
     */
    public function isEntrataCompleta(): bool
    {
        return $this->checkin_at !== null && $this->postiDaEntrare() === 0;
    }

    /**
     * Posti occupati di un evento: SUM(posti) sulle prenotazioni attive.
     * Sola lettura: per le scritture il conteggio va rifatto DENTRO la
     * transazione con lockForUpdate() sulla riga eventi.
     */
    public static function postiOccupati(string $eventoId): int
    {
        return (int) static::query()
            ->withoutGlobalScope('associazione')
            ->where('evento_id', $eventoId)
            ->whereIn('stato', self::STATI_ATTIVI)
            ->sum('posti');
    }

    /**
     * Genera un codice prenotazione leggibile, es. PRN-7K3M2A.
     */
    public static function generaCodice(): string
    {
        $alfabeto = self::ALFABETO_CODICE;
        $codice = '';

        for ($i = 0; $i < 6; $i++) {
            $codice .= $alfabeto[random_int(0, strlen($alfabeto) - 1)];
        }

        return 'PRN-'.$codice;
    }

    /**
     * Genera il token QR del biglietto (64 hex, unique globale).
     */
    public static function generaQrToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    // ------------------------------------------------------------------
    // Pagabile (checkout Stripe/PayPal)
    // ------------------------------------------------------------------

    public function getPagabileId(): string
    {
        return (string) $this->id;
    }

    public function getPagabileTipo(): string
    {
        return Pagabile::TIPO_PRENOTAZIONE;
    }

    public function getAssociazioneId(): string
    {
        return (string) $this->associazione_id;
    }

    public function getImporto(): float
    {
        return (float) $this->importo_totale;
    }

    /** Giorno e ora italiani in cui chi prenota ha confermato di aver letto le condizioni. */
    public function presaVisioneIl(): ?string
    {
        $il = $this->presa_visione['il'] ?? null;

        return is_string($il) ? Carbon::parse($il)->timezone('Europe/Rome')->format('d/m/Y H:i') : null;
    }

    /**
     * Cancella i dati di chi ha partecipato e il telefono lasciato per l'uscita; la prenotazione resta.
     *
     * @param  Builder<self>  $prenotazioni
     */
    public static function togliPartecipanti(Builder $prenotazioni): void
    {
        PrenotazionePartecipante::allTenants()->whereIn('prenotazione_id', (clone $prenotazioni)->select('prenotazioni.id'))->toBase()->delete();
        (clone $prenotazioni)->toBase()->update(['telefono' => null]);
    }

    /** @return HasMany<PrenotazionePartecipante, $this> */
    public function partecipanti(): HasMany
    {
        return $this->hasMany(PrenotazionePartecipante::class, 'prenotazione_id')->orderBy('posto');
    }

    /** @return HasMany<PrenotazioneRiga, $this> */
    public function righe(): HasMany
    {
        return $this->hasMany(PrenotazioneRiga::class, 'prenotazione_id')->orderBy('extra')->orderByDesc('prezzo')->orderBy('id');
    }

    /**
     * Acconto e saldo, in quest'ordine; vuoto se si paga tutto insieme.
     *
     * @return HasMany<PagamentoPrenotazione, $this>
     */
    public function pagamenti(): HasMany
    {
        return $this->hasMany(PagamentoPrenotazione::class, 'prenotazione_id')->orderBy('tipo');
    }

    /**
     * Chi ha prenotato: l'account o, se l'ha fatto la segreteria per chi non
     * ne ha uno, il socio. Null se l'account è stato rimosso o se il socio è
     * di una sede che chi guarda non vede.
     */
    public function titolare(): Account|Socio|null
    {
        return $this->account_id === null ? $this->socioTutelato : $this->account;
    }

    /** Il termine per pagare con l'ora italiana, da mostrare: salvato è un istante UTC. */
    public function pagareEntro(): ?CarbonInterface
    {
        return $this->scadenza_pagamento_at?->copy()->timezone(OraItaliana::FUSO);
    }

    /** Chi deve pagare, per gli elenchi della segreteria. */
    public function nomePagante(): string
    {
        return trim($this->titolare()?->nome.' '.$this->titolare()?->cognome);
    }

    /** Acconto o saldo ancora da versare, null se si paga tutto insieme o è già tutto pagato. */
    public function pagamentoDovuto(): ?PagamentoPrenotazione
    {
        return $this->pagamenti->firstWhere('pagato_at', null);
    }

    /** Quanto si paga adesso: l'acconto, il saldo o tutto. */
    public function importoDovuto(): float
    {
        return (float) ($this->pagamentoDovuto()->importo ?? $this->importo_totale);
    }

    /** Quanto è già stato versato. */
    public function versato(): float
    {
        return $this->pagata_at !== null ? (float) $this->importo_totale : round((float) $this->pagamenti->whereNotNull('pagato_at')->sum('importo'), 2);
    }

    /** @return HasMany<RimborsoPrenotazione, $this> */
    public function rimborsi(): HasMany
    {
        return $this->hasMany(RimborsoPrenotazione::class, 'prenotazione_id')->orderBy('created_at');
    }

    /**
     * Incassato da un gruppo di prenotazioni: quelle pagate in una volta, più
     * acconti e saldi versati delle altre, meno i rimborsi fatti.
     *
     * @param  Builder<self>  $prenotazioni
     * @param  array{0: \DateTimeInterface, 1: \DateTimeInterface}|null  $periodo  primo e ultimo giorno, in Italia
     */
    public static function incassato(Builder $prenotazioni, ?array $periodo = null): float
    {
        // I rimborsi hanno solo il giorno, gli incassi l'istante
        $istanti = $periodo === null ? null : OraItaliana::periodo(...$periodo);

        return round((float) (clone $prenotazioni)->whereNotNull('pagata_at')->when($istanti, fn ($q) => $q->whereBetween('pagata_at', $istanti))
            ->whereDoesntHave('pagamenti')->sum('importo_totale')
            + (float) PagamentoPrenotazione::query()->whereNotNull('pagato_at')->when($istanti, fn ($q) => $q->whereBetween('pagato_at', $istanti))
                ->whereIn('prenotazione_id', (clone $prenotazioni)->select('prenotazioni.id'))->sum('importo')
            - (float) RimborsoPrenotazione::query()->where('stato', RimborsoPrenotazione::FATTO)->when($periodo, fn ($q) => $q->whereDate('rimborsato_il', '>=', $periodo[0])->whereDate('rimborsato_il', '<=', $periodo[1]))
                ->whereIn('prenotazione_id', (clone $prenotazioni)->select('prenotazioni.id'))->sum('importo'), 2);
    }

    public function getDescrizioneRiga(): string
    {
        $posti = (int) $this->posti;

        return ($this->associazione->nome ?? 'Associazione')
            .' - '.($this->evento->titolo ?? 'Evento')
            ." × {$posti} ".($posti === 1 ? 'posto' : 'posti')
            ." ({$this->codice})";
    }

    public function getEmailPagatore(): ?string
    {
        if ($this->account_id === null) {
            $destinatario = DestinatarioPrenotazione::di($this);

            return $destinatario === null ? null : DestinatarioPrenotazione::email($destinatario);
        }
        $email = $this->account()->withTrashed()->first()?->email;

        return filled($email) ? $email : null;
    }
}
