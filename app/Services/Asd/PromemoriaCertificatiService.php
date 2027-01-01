<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\Asd\CertificatiDigestNotification;
use App\Notifications\Asd\CertificatoMedicoInScadenzaNotification;
use App\Settings\AsdSettings;
use App\Support\OraItaliana;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Promemoria dei certificati medici (modalità ASD/SSD, issue #83), sul
 * modello di PromemoriaRinnoviService.
 *
 * Step configurabili prima della scadenza (default -30 e -7 giorni) e dopo
 * (default +1). Per ogni certificato corrente di un socio attivo parte al
 * massimo UNA email per esecuzione, al socio e, se minorenne, al tutore;
 * tutti gli step già raggiunti vengono registrati, così un giorno saltato
 * non manda due email il giorno dopo. Agli admin dell'associazione arriva
 * un riepilogo nei giorni in cui un certificato raggiunge uno step, con
 * segnati i soci a cui non è partita l'email (opt-out, invio fallito).
 * Come per i rinnovi, lo step si consuma prima dell'invio: al massimo una
 * email per step, mai doppioni; un invio fallito non si ripete.
 *
 * Deduplica applicativa su promemoria_inviati con riferimento_id = id del
 * documento e tessera_id NULL (l'unique a DB non scatta con i NULL):
 * - certificato_scadenza, step = giorni prima della scadenza;
 * - certificato_scaduto, step = giorni dopo la scadenza (la colonna step è
 *   unsigned, per questo i due versi sono due tipi distinti).
 */
class PromemoriaCertificatiService
{
    /**
     * Giorni di recupero oltre l'ultimo step "dopo": un certificato scaduto
     * da più tempo non genera promemoria (es. all'attivazione della modalità
     * ASD con un archivio di certificati vecchi).
     */
    public const GIORNI_RECUPERO = 7;

    public function __construct(private readonly CertificatiMedici $certificati) {}

    /**
     * Elabora un'associazione con la modalità ASD attiva: restituisce il
     * numero di certificati per cui è partito un promemoria.
     */
    public function processa(Associazione $associazione): int
    {
        $asd = $associazione->asd();
        if (! $asd->attiva) {
            return 0;
        }

        $prima = $asd->certificati_promemoria_prima;
        $dopo = $asd->certificati_promemoria_dopo;
        if ($prima === [] && $dopo === []) {
            return 0;
        }

        $oggi = OraItaliana::giorno();
        $dal = $oggi->copy()->subDays(($dopo !== [] ? max($dopo) : 0) + self::GIORNI_RECUPERO);
        $al = $oggi->copy()->addDays($prima !== [] ? max($prima) : 0);

        /** @var list<CertificatoSocio> $inviati */
        $inviati = [];

        DocumentoSocio::allTenants()
            ->where('associazione_id', $associazione->id)
            ->where('tipo_documento', DocumentoSocio::TIPO_CERTIFICATO_MEDICO)
            ->whereDate('data_scadenza', '>=', $dal->toDateString())
            ->whereDate('data_scadenza', '<=', $al->toDateString())
            ->with(['socio' => fn ($q) => $q->withoutGlobalScopes()])
            // Solo l'ordine per id: chunkById pagina con id > ultimo id, un
            // altro ordinamento prima dell'id farebbe saltare dei certificati
            ->chunkById(200, function ($documenti) use ($asd, $oggi, &$inviati): void {
                foreach ($documenti as $documento) {
                    $esito = $this->invia($asd, $documento, $oggi);
                    if ($esito !== null) {
                        $inviati[] = $esito;
                    }
                }
            });

        if ($inviati !== []) {
            $this->riepilogoAgliAdmin($associazione, $inviati);
        }

        return count($inviati);
    }

    /**
     * Un certificato: registra gli step raggiunti e invia al massimo una
     * email. Null se non c'era nulla da inviare.
     */
    private function invia(AsdSettings $asd, DocumentoSocio $documento, Carbon $oggi): ?CertificatoSocio
    {
        /** @var Socio|null $socio */
        $socio = $documento->socio;

        // Solo soci attivi (niente promemoria a sospesi, cessati, cestinati)
        if ($socio === null || $socio->deleted_at !== null || ! $socio->isAttivo()) {
            return null;
        }

        // Certificato superato da uno più recente: il promemoria riguarda solo il corrente
        $corrente = $this->certificati->documentoCorrente($socio);
        if ($corrente === null || $corrente->id !== $documento->id) {
            return null;
        }

        // Esente per età alla scadenza del certificato (o oggi, se è già
        // passata): chi compie gli anni prima della scadenza riceve i
        // promemoria, il certificato gli servirà. Oppure esente con una
        // dichiarazione di esenzione valida
        $scadenza = Carbon::parse($documento->data_scadenza)->startOfDay();
        $allaScadenza = $scadenza->lt($oggi) ? $oggi : $scadenza;
        if ($this->certificati->esentePerEta($socio, $asd, $allaScadenza, $documento)
            || $this->certificati->statoDocumento($documento, $asd, $oggi) === CertificatiMedici::STATO_ESENTE) {
            return null;
        }

        $giorniResidui = (int) $oggi->diffInDays($documento->data_scadenza->copy()->startOfDay(), false);

        $giaInviati = PromemoriaInviato::allTenants()
            ->where('socio_id', $socio->id)
            ->where('riferimento_id', $documento->id)
            ->whereNull('tessera_id')
            ->whereIn('tipo', [PromemoriaInviato::TIPO_CERTIFICATO_SCADENZA, PromemoriaInviato::TIPO_CERTIFICATO_SCADUTO])
            ->get(['tipo', 'step'])
            ->map(fn (PromemoriaInviato $p) => $p->tipo.':'.$p->step)
            ->all();

        $daTracciare = [];
        foreach ($asd->certificati_promemoria_prima as $step) {
            if ($giorniResidui <= $step && ! in_array(PromemoriaInviato::TIPO_CERTIFICATO_SCADENZA.':'.$step, $giaInviati, true)) {
                $daTracciare[] = [PromemoriaInviato::TIPO_CERTIFICATO_SCADENZA, $step];
            }
        }
        foreach ($asd->certificati_promemoria_dopo as $step) {
            if (-$giorniResidui >= $step && ! in_array(PromemoriaInviato::TIPO_CERTIFICATO_SCADUTO.':'.$step, $giaInviati, true)) {
                $daTracciare[] = [PromemoriaInviato::TIPO_CERTIFICATO_SCADUTO, $step];
            }
        }

        if ($daTracciare === []) {
            return null;
        }

        foreach ($daTracciare as [$tipo, $step]) {
            PromemoriaInviato::create([
                'associazione_id' => $documento->associazione_id,
                'socio_id' => $socio->id,
                'tessera_id' => null,
                'riferimento_id' => $documento->id,
                'tipo' => $tipo,
                'step' => $step,
                'inviato_at' => now(),
            ]);
        }

        $avviato = $this->notificaSocioETutore($socio, $documento);

        return new CertificatoSocio(
            $socio,
            $documento,
            $giorniResidui < 0 ? CertificatiMedici::STATO_SCADUTO : CertificatiMedici::STATO_IN_SCADENZA,
            senzaEmail: ! $avviato,
        );
    }

    /**
     * Email al socio e, per un minorenne, al tutore (se ha un indirizzo
     * diverso). L'opt-out email del socio vale per entrambi. I due invii
     * sono indipendenti: un errore sull'uno non salta l'altro. True se è
     * partito almeno un invio.
     */
    private function notificaSocioETutore(Socio $socio, DocumentoSocio $documento): bool
    {
        if ($socio->email_opt_out) {
            return false;
        }

        $avviato = false;

        if ($socio->riceveEmail()) {
            $avviato = $this->notifica($socio, $documento, fn () => $socio->notify(new CertificatoMedicoInScadenzaNotification($socio, $documento)));
        }

        $tutore = trim((string) $socio->tutore_email);
        if ($socio->isMinorenne() && $tutore !== '' && mb_strtolower($tutore) !== mb_strtolower((string) $socio->email)) {
            $avviato = $this->notifica($socio, $documento, fn () => Notification::route('mail', $tutore)
                ->notify(new CertificatoMedicoInScadenzaNotification($socio, $documento, perTutore: true))) || $avviato;
        }

        return $avviato;
    }

    private function notifica(Socio $socio, DocumentoSocio $documento, \Closure $invio): bool
    {
        try {
            $invio();

            return true;
        } catch (\Throwable $e) {
            Log::warning('PromemoriaCertificatiService: notifica fallita', [
                'socio_id' => $socio->id,
                'documento_id' => $documento->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  list<CertificatoSocio>  $inviati
     */
    private function riepilogoAgliAdmin(Associazione $associazione, array $inviati): void
    {
        $admins = Utente::query()
            ->where('associazione_id', $associazione->id)
            ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
            ->where('attivo', true)
            ->get();

        if ($admins->isEmpty()) {
            return;
        }

        try {
            Notification::send($admins, new CertificatiDigestNotification($associazione, $inviati));
        } catch (\Throwable $e) {
            Log::warning('PromemoriaCertificatiService: riepilogo agli admin fallito', [
                'associazione_id' => $associazione->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
