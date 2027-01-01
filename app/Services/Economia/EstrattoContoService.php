<?php

namespace App\Services\Economia;

use App\Models\Account;
use App\Models\EstrattoContoRiga;
use App\Models\Evento;
use App\Models\PagamentoDaVerificare;
use App\Models\PagamentoPrenotazione;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\OraItaliana;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Estratto conto del socio (issue #61): addebiti, pagamenti e storni in un
 * registro a sola aggiunta. Le righe nascono dalle quote (QuotaObserver),
 * dalle prenotazioni a pagamento degli eventi (PrenotazioneObserver) e dai
 * pagamenti doppi tenuti come credito (PagamentiDaVerificareController),
 * dentro la stessa transazione della modifica; le correzioni sono storni.
 *
 * Le prenotazioni contano solo se l'account è collegato a un socio della
 * stessa associazione; quando il collegamento cambia, AccountObserver
 * riallinea le prenotazioni dell'account.
 */
class EstrattoContoService
{
    /** Stati in cui una prenotazione a pagamento è dovuta dal socio. */
    public const STATI_PRENOTAZIONE_DOVUTA = [
        Prenotazione::STATO_IN_ATTESA_PAGAMENTO,
        Prenotazione::STATO_ACCONTO_PAGATO,
        Prenotazione::STATO_CONFERMATA,
    ];

    /**
     * Allinea le righe di una quota al suo stato: un addebito con l'importo e
     * il socio attuali, e un pagamento se è pagata. Quello che non torna più
     * (importo o socio cambiati, pagamento annullato, quota eliminata) viene
     * stornato e, se serve, registrato di nuovo. Idempotente.
     */
    public function sincronizzaQuota(Quota $quota, bool $eliminata = false, ?string $registratoDa = null): void
    {
        $importo = round((float) $quota->importo, 2);
        $dovuta = ! $eliminata && ! $quota->isAnnullata() && $importo > 0;

        $this->allinea(
            $quota,
            (string) $quota->associazione_id,
            $quota->socio_id,
            $dovuta ? ['importo' => $importo, 'data' => $this->dataAddebito($quota), 'descrizione' => "Quota {$quota->annoScritto()}".($quota->tipo ? " ({$quota->tipo})" : ''), 'metodo' => null] : null,
            $dovuta && $quota->isPagata() ? [
                'importo' => $importo,
                'data' => ($quota->data_pagamento ?? OraItaliana::oggi())->toDateString(),
                'descrizione' => "Pagamento quota {$quota->annoScritto()}",
                'metodo' => $quota->metodo_pagamento,
            ] : null,
            fn (EstrattoContoRiga $riga) => $this->motivoQuota($quota, $riga, $eliminata),
            $registratoDa,
        );
    }

    /**
     * Allinea le righe di una prenotazione a pagamento di un evento. Conta
     * solo se l'account che ha prenotato è collegato a un socio della stessa
     * associazione. L'addebito c'è finché la prenotazione è dovuta (in attesa
     * di pagamento o confermata), il pagamento quando risulta pagata: una
     * prenotazione pagata e poi annullata lascia il socio a credito finché il
     * rimborso non viene registrato con uno storno del pagamento.
     */
    public function sincronizzaPrenotazione(Prenotazione $prenotazione, bool $eliminata = false, ?string $registratoDa = null): void
    {
        $importo = round((float) $prenotazione->importo_totale, 2);
        $socioId = $this->socioDellaPrenotazione($prenotazione);
        $evento = Evento::query()->withoutGlobalScopes()->withTrashed()->find($prenotazione->evento_id);
        $titolo = $evento !== null ? "«{$evento->titolo}» del ".$evento->data_evento->format('d/m/Y') : 'evento';
        $dovuta = ! $eliminata && $importo > 0
            && in_array($prenotazione->stato, self::STATI_PRENOTAZIONE_DOVUTA, true);
        // Con acconto e saldo ogni versamento ha la sua riga
        $parziali = $prenotazione->pagamenti()->withoutGlobalScopes()->whereNotNull('pagato_at')->get();
        $pagata = ! $eliminata && $importo > 0 && $prenotazione->pagata_at !== null && $parziali->isEmpty();

        $this->allinea(
            $prenotazione,
            (string) $prenotazione->associazione_id,
            $socioId,
            $dovuta ? [
                'importo' => $importo,
                'data' => $this->dataAddebito($prenotazione),
                'descrizione' => "Evento {$titolo} (prenotazione {$prenotazione->codice}, ".$prenotazione->posti.' '.($prenotazione->posti === 1 ? 'posto' : 'posti').')',
                'metodo' => null,
            ] : null,
            $pagata ? [
                'importo' => $importo,
                'data' => OraItaliana::di($prenotazione->pagata_at)->toDateString(),
                'descrizione' => "Pagamento prenotazione {$prenotazione->codice} (evento {$titolo})",
                'metodo' => $prenotazione->gateway,
            ] : null,
            fn (EstrattoContoRiga $riga) => $this->motivoPrenotazione($prenotazione, $riga, $socioId, $eliminata),
            $registratoDa,
        );
        foreach ($parziali as $pagamento) {
            $this->sincronizzaPagamentoPrenotazione($pagamento, $eliminata, $registratoDa);
        }
    }

    /** Acconto o saldo versato: una riga di pagamento a testa, sull'addebito della prenotazione. */
    public function sincronizzaPagamentoPrenotazione(PagamentoPrenotazione $pagamento, bool $eliminata = false, ?string $registratoDa = null): void
    {
        $prenotazione = Prenotazione::query()->withoutGlobalScopes()->find($pagamento->prenotazione_id);
        $eliminata = $eliminata || $prenotazione === null;
        $evento = $prenotazione === null ? null : Evento::query()->withoutGlobalScopes()->withTrashed()->find($prenotazione->evento_id);
        $socioId = $prenotazione === null ? null : $this->socioDellaPrenotazione($prenotazione);

        $this->allinea(
            $pagamento,
            (string) $pagamento->associazione_id,
            $socioId,
            null,
            ! $eliminata && $pagamento->pagato_at !== null ? [
                'importo' => (float) $pagamento->importo,
                'data' => OraItaliana::di($pagamento->pagato_at)->toDateString(),
                'descrizione' => ucfirst($pagamento->tipo)." della prenotazione {$prenotazione->codice}".($evento !== null ? " (evento «{$evento->titolo}» del ".$evento->data_evento->format('d/m/Y').')' : ''),
                'metodo' => $pagamento->gateway,
            ] : null,
            fn (EstrattoContoRiga $riga) => match (true) {
                $eliminata => 'prenotazione eliminata',
                $riga->socio_id !== $socioId => 'prenotazione non più collegata a questo socio',
                default => $pagamento->tipo.' della prenotazione annullato',
            },
            $registratoDa,
        );
    }

    /**
     * Pagamento doppio tenuto come credito (issue #62): un incasso in più
     * sulla quota, che lascia il socio a credito. Conta solo quando
     * l'operatore lo risolve come credito; rimborsato o archiviato non
     * lasciano righe.
     */
    public function sincronizzaCredito(PagamentoDaVerificare $pagamento, ?string $registratoDa = null): void
    {
        $quota = $pagamento->quota_id !== null
            ? Quota::query()->withoutGlobalScopes()->find($pagamento->quota_id)
            : null;
        $importo = round((float) ($pagamento->importo ?? $quota->importo ?? 0), 2);
        $socioId = $pagamento->socio_id ?? $quota?->socio_id;
        $credito = $pagamento->stato === PagamentoDaVerificare::STATO_CREDITO && $importo > 0;
        $riferimento = match (true) {
            $quota !== null => "quota {$quota->annoScritto()}",
            $pagamento->diPrenotazione() => 'prenotazione',
            default => 'quota',
        };
        $quale = match (true) {
            $pagamento->inRitardo() => 'Pagamento in ritardo',
            $pagamento->suAnnullata() => 'Pagamento dopo l\'annullo',
            default => 'Pagamento doppio',
        };

        $this->allinea(
            $pagamento,
            (string) $pagamento->associazione_id,
            $socioId !== null ? (string) $socioId : null,
            null,
            $credito ? [
                'importo' => $importo,
                'data' => OraItaliana::di($pagamento->ricevuto_il ?? now())->toDateString(),
                'descrizione' => "{$quale} della {$riferimento} tenuto come credito",
                'metodo' => $pagamento->gateway,
            ] : null,
            fn (EstrattoContoRiga $riga) => lcfirst($quale)." della {$riferimento} non più tenuto come credito",
            $registratoDa,
        );
    }

    /**
     * Riallinea tutte le prenotazioni di un account, per esempio quando
     * l'account viene collegato a un socio o scollegato.
     */
    public function sincronizzaPrenotazioniAccount(string $accountId): void
    {
        Prenotazione::query()->withoutGlobalScopes()
            ->where('account_id', $accountId)
            ->where('importo_totale', '>', 0)
            ->get()
            ->each(fn (Prenotazione $prenotazione) => $this->sincronizzaPrenotazione($prenotazione));
    }

    /**
     * Socio a cui va l'estratto conto della prenotazione: quello collegato
     * all'account, se è della stessa associazione.
     */
    public function socioDellaPrenotazione(Prenotazione $prenotazione): ?string
    {
        $socioId = $prenotazione->socio_tutelato_id
            ?? Account::query()->withoutGlobalScopes()->whereKey($prenotazione->account_id)->value('socio_id');

        if ($socioId === null) {
            return null;
        }

        $stessaAssociazione = Socio::query()->withoutGlobalScopes()->withTrashed()
            ->whereKey($socioId)
            ->where('associazione_id', $prenotazione->associazione_id)
            ->exists();

        return $stessaAssociazione ? (string) $socioId : null;
    }

    /**
     * Confronta le righe attive di un'origine con quelle attese e storna o
     * registra la differenza. Ogni riga attesa ha importo positivo: il
     * pagamento si registra con il segno opposto.
     *
     * Uno storno manuale è una decisione dell'operatore (quota condonata,
     * rimborso della prenotazione annullata): se l'ultima riga di quel tipo
     * per l'origine è stata stornata a mano, la sincronizzazione non la
     * registra di nuovo, qualunque cosa cambi dopo sull'origine.
     *
     * @param  array{importo: float, data: string, descrizione: string, metodo: ?string}|null  $addebito
     * @param  array{importo: float, data: string, descrizione: string, metodo: ?string}|null  $pagamento
     * @param  callable(EstrattoContoRiga): string  $motivo
     */
    private function allinea(Model $origine, string $associazioneId, ?string $socioId, ?array $addebito, ?array $pagamento, callable $motivo, ?string $registratoDa): void
    {
        if ($socioId === null) {
            $addebito = $pagamento = null;
        }

        DB::transaction(function () use ($origine, $associazioneId, $socioId, $addebito, $pagamento, $motivo, $registratoDa): void {
            $this->bloccaOrigine($origine);
            $attive = $this->righeAttiveDi($origine);

            foreach ([EstrattoContoRiga::TIPO_ADDEBITO => $addebito, EstrattoContoRiga::TIPO_PAGAMENTO => $pagamento] as $tipo => $attesa) {
                $importo = $attesa === null ? null : ($tipo === EstrattoContoRiga::TIPO_PAGAMENTO ? -$attesa['importo'] : $attesa['importo']);
                $riga = $attive->firstWhere('tipo', $tipo);

                if ($riga !== null && ($importo === null || $riga->socio_id !== $socioId || round((float) $riga->importo, 2) !== round($importo, 2))) {
                    $this->registraStorno($riga, $motivo($riga), $registratoDa);
                    $riga = null;
                }

                if ($riga === null && $attesa !== null && $socioId !== null && ! $this->stornataAMano($origine, $tipo)) {
                    $this->nuovaRiga($origine, $associazioneId, $socioId, $tipo, $importo, $attesa, $registratoDa);
                }
            }
        });
    }

    /**
     * Storno manuale di una riga con motivo obbligatorio. Uno storno non si
     * storna e una riga si storna una volta sola.
     */
    public function storna(EstrattoContoRiga $riga, string $motivo, ?Utente $utente = null): EstrattoContoRiga
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new InvalidArgumentException('Il motivo dello storno è obbligatorio.');
        }

        return DB::transaction(function () use ($riga, $motivo, $utente): EstrattoContoRiga {
            // Stesso lock della sincronizzazione (bloccaOrigine), preso prima
            // della riga: storno manuale e observer non calcolano in parallelo
            // lo stesso progressivo
            $classe = $riga->origine_type !== null ? (Relation::getMorphedModel($riga->origine_type) ?? $riga->origine_type) : null;
            if ($classe !== null && $riga->origine_id !== null && is_subclass_of($classe, Model::class)) {
                $modello = new $classe;
                $modello->newQueryWithoutScopes()->whereKey($riga->origine_id)->lockForUpdate()->value($modello->getKeyName());
            }

            $bloccata = EstrattoContoRiga::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($riga->id);

            if ($bloccata->isStorno()) {
                throw new InvalidArgumentException('Uno storno non si può stornare.');
            }

            if (EstrattoContoRiga::query()->withoutGlobalScopes()->where('storno_di_id', $bloccata->id)->exists()) {
                throw new InvalidArgumentException('Questa riga è già stata stornata.');
            }

            return $this->registraStorno($bloccata, $motivo, $utente?->id, manuale: true);
        });
    }

    /**
     * Saldo del socio: positivo = deve pagare, negativo = a credito.
     *
     * @api usato dalla scheda soci.partials.estratto-conto
     */
    public function saldo(Socio $socio): float
    {
        return round((float) EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->sum('importo'), 2);
    }

    /**
     * @return Collection<int, EstrattoContoRiga>
     */
    public function righe(Socio $socio): Collection
    {
        return EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->with(['storno', 'stornoDi'])
            ->orderBy('data')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /**
     * Serializza le sincronizzazioni della stessa origine con il lock sulla
     * sua riga (quota, prenotazione, pagamento doppio): un lock di record
     * sulla chiave primaria, già tenuto da chi ha appena salvato l'origine.
     *
     * Non un SELECT FOR UPDATE sulle righe dell'estratto conto: in
     * REPEATABLE READ prende gap lock sull'indice uq_estratto_conto_origine
     * e due transazioni su origini vicine (es. pagamenti concorrenti di soci
     * diversi) inserendo poi nello stesso gap vanno in deadlock. Un'origine
     * appena eliminata non si blocca: la riga è già sotto il lock del DELETE.
     */
    private function bloccaOrigine(Model $origine): void
    {
        if (! $origine->exists) {
            return;
        }

        $origine->newQueryWithoutScopes()
            ->whereKey($origine->getKey())
            ->lockForUpdate()
            ->value($origine->getKeyName());
    }

    /**
     * Lettura senza lock: la serializzazione per origine la dà bloccaOrigine
     * (e storna, che prende lo stesso lock). Il vincolo
     * uq_estratto_conto_origine resta la rete di sicurezza contro un doppio
     * inserimento se la lettura vede uno snapshot precedente al commit di
     * un'altra sincronizzazione della stessa origine.
     *
     * @return Collection<int, EstrattoContoRiga>
     */
    private function righeAttiveDi(Model $origine): Collection
    {
        return EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $origine->getKey())
            ->attive()
            ->get();
    }

    /**
     * @param  array{importo: float, data: string, descrizione: string, metodo: ?string}  $attesa
     */
    private function nuovaRiga(Model $origine, string $associazioneId, string $socioId, string $tipo, float $importo, array $attesa, ?string $registratoDa): EstrattoContoRiga
    {
        $socio = Socio::query()->withoutGlobalScopes()->withTrashed()->find($socioId);

        return EstrattoContoRiga::query()->create([
            'associazione_id' => $associazioneId,
            'socio_id' => $socioId,
            'sede_id' => $socio?->sede_id,
            'tipo' => $tipo,
            'importo' => $importo,
            'data' => $attesa['data'],
            'descrizione' => mb_substr($attesa['descrizione'], 0, 255),
            'metodo' => $attesa['metodo'],
            'origine_type' => $origine->getMorphClass(),
            'origine_id' => $origine->getKey(),
            'progressivo' => $this->prossimoProgressivo($origine->getMorphClass(), (string) $origine->getKey(), $tipo),
            'registrato_da' => $registratoDa ?? auth()->id(),
        ]);
    }

    private function registraStorno(EstrattoContoRiga $riga, string $motivo, ?string $registratoDa, bool $manuale = false): EstrattoContoRiga
    {
        return EstrattoContoRiga::query()->create([
            'associazione_id' => $riga->associazione_id,
            'socio_id' => $riga->socio_id,
            'sede_id' => $riga->sede_id,
            'tipo' => EstrattoContoRiga::TIPO_STORNO,
            'importo' => -1 * (float) $riga->importo,
            'data' => OraItaliana::oggi()->toDateString(),
            'descrizione' => 'Storno: '.$motivo,
            'metodo' => null,
            'origine_type' => $riga->origine_type,
            'origine_id' => $riga->origine_id,
            'progressivo' => $riga->origine_type !== null
                ? $this->prossimoProgressivo($riga->origine_type, (string) $riga->origine_id, EstrattoContoRiga::TIPO_STORNO)
                : 1,
            'storno_di_id' => $riga->id,
            'manuale' => $manuale,
            'registrato_da' => $registratoDa ?? auth()->id(),
        ]);
    }

    /**
     * Data dell'addebito: quella di creazione dell'origine, come nel backfill,
     * anche quando l'addebito viene registrato di nuovo dopo un cambio di
     * importo o di socio, così l'ordine delle righe e il saldo progressivo
     * restano coerenti.
     */
    private function dataAddebito(Model $origine): string
    {
        $creata = $origine->getAttribute('created_at');

        return OraItaliana::di($creata instanceof DateTimeInterface ? $creata : now())->toDateString();
    }

    /**
     * L'ultima riga di questo tipo registrata per l'origine è stata stornata
     * a mano da un operatore.
     */
    private function stornataAMano(Model $origine, string $tipo): bool
    {
        $ultima = EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $origine->getMorphClass())
            ->where('origine_id', $origine->getKey())
            ->where('tipo', $tipo)
            ->orderByDesc('progressivo')
            ->value('id');

        return $ultima !== null && EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('storno_di_id', $ultima)
            ->where('manuale', true)
            ->exists();
    }

    private function prossimoProgressivo(string $tipoOrigine, string $idOrigine, string $tipo): int
    {
        return 1 + (int) EstrattoContoRiga::query()->withoutGlobalScopes()
            ->where('origine_type', $tipoOrigine)
            ->where('origine_id', $idOrigine)
            ->where('tipo', $tipo)
            ->max('progressivo');
    }

    private function motivoQuota(Quota $quota, EstrattoContoRiga $riga, bool $eliminata): string
    {
        if ($eliminata) {
            return "quota {$quota->annoScritto()} eliminata";
        }

        if ($quota->isAnnullata()) {
            return "quota {$quota->annoScritto()} annullata";
        }

        if ($riga->socio_id !== $quota->socio_id) {
            return "quota {$quota->annoScritto()} spostata su un altro socio";
        }

        if ($riga->tipo === EstrattoContoRiga::TIPO_PAGAMENTO && ! $quota->isPagata()) {
            return "pagamento della quota {$quota->annoScritto()} annullato";
        }

        return "importo della quota {$quota->annoScritto()} cambiato in € ".number_format((float) $quota->importo, 2, ',', '.');
    }

    private function motivoPrenotazione(Prenotazione $prenotazione, EstrattoContoRiga $riga, ?string $socioId, bool $eliminata): string
    {
        $codice = $prenotazione->codice;

        if ($eliminata) {
            return "prenotazione {$codice} eliminata";
        }

        if ($riga->socio_id !== $socioId) {
            return "prenotazione {$codice} non più collegata a questo socio";
        }

        if ($riga->tipo === EstrattoContoRiga::TIPO_PAGAMENTO && $prenotazione->pagata_at === null) {
            return "pagamento della prenotazione {$codice} annullato";
        }

        if (in_array($prenotazione->stato, [Prenotazione::STATO_ANNULLATA, Prenotazione::STATO_SCADUTA], true)) {
            return "prenotazione {$codice} ".($prenotazione->stato === Prenotazione::STATO_SCADUTA ? 'scaduta' : 'annullata');
        }

        if ($riga->tipo === EstrattoContoRiga::TIPO_ADDEBITO && ! in_array($prenotazione->stato, self::STATI_PRENOTAZIONE_DOVUTA, true)) {
            return "prenotazione {$codice} non più dovuta";
        }

        return "importo della prenotazione {$codice} cambiato in € ".number_format((float) $prenotazione->importo_totale, 2, ',', '.');
    }
}
