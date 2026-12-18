<?php

namespace App\Console\Commands;

use App\Models\DocumentoSocio;
use App\Models\PromemoriaInviato;
use App\Models\Socio;
use App\Models\Utente;
use App\Notifications\AnagraficaPro\DocumentiInScadenzaNotification;
use App\Settings\CertificatiMediciSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * Promemoria documenti socio in scadenza (f.23 PIANO-VITA-SOCIALE):
 * per ogni socio con documenti la cui finestra promemoria è aperta
 * (oggi >= data_scadenza - 30 giorni; per i certificati medici gli step
 * dell'associazione, di default 30, 7 e 0 giorni, issue #83) invia UNA
 * notifica digest agli admin del tenant (database+mail) e al socio se ha
 * email (solo mail). Niente promemoria per il certificato di un socio che
 * alla scadenza non avrà ancora 6 anni, se l'esenzione è attiva (#101).
 *
 * Anti-duplicazione via tabella promemoria_inviati (tipo documento_scadenza,
 * tessera_id NULL, step = giorni preavviso): un documento è considerato già
 * notificato se esiste un promemoria del socio inviato DOPO sia l'apertura
 * della sua finestra sia il caricamento del documento (il digest inviato in
 * quel momento lo conteneva di sicuro).
 *
 * NB: comando NON registrato nello scheduler (lo farà la fase Rifiniture).
 */
class DocumentiPromemoriaScadenze extends Command
{
    protected $signature = 'documenti:promemoria-scadenze';

    protected $description = 'Invia i promemoria per i documenti socio in scadenza (digest per socio, dedup su promemoria_inviati)';

    /** Giorni in cui l'ultimo promemoria di un certificato può ancora partire. */
    private const GIORNI_GRAZIA_ULTIMO_STEP = 30;

    /** @var array<string, CertificatiMediciSettings> impostazioni dei certificati per associazione */
    private array $impostazioniCertificati = [];

    public function handle(): int
    {
        $oggi = Carbon::today();
        $inviati = 0;

        DocumentoSocio::allTenants()
            ->whereNotNull('data_scadenza')
            // finestra più ampia possibile (inclusi gli scaduti): lo step
            // effettivo di ogni documento si calcola dopo
            ->whereDate('data_scadenza', '<=', $oggi->copy()->addDays(365))
            ->with('socio.associazione')
            ->orderBy('data_scadenza')
            ->get()
            ->filter(fn (DocumentoSocio $d) => $d->socio !== null)
            ->groupBy('socio_id')
            ->each(function ($documenti) use (&$inviati, $oggi) {
                /** @var Socio $socio */
                $socio = $documenti->first()->socio;

                // documento => step della finestra aperta, solo quelli non ancora notificati
                $daNotificare = collect();
                $stepNotificati = [];
                foreach ($documenti as $documento) {
                    $step = $this->stepAperto($documento, $oggi);
                    if ($step === null || $this->giaNotificato($documento, $step)) {
                        continue;
                    }
                    $daNotificare->push($documento);
                    $stepNotificati[$step] = true;
                }

                if ($daNotificare->isEmpty()) {
                    return;
                }

                $admins = Utente::query()
                    ->where('associazione_id', $socio->associazione_id)
                    ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)
                    ->where('attivo', true)
                    ->get();

                $notifica = new DocumentiInScadenzaNotification($socio, $daNotificare);

                if ($admins->isNotEmpty()) {
                    Notification::send($admins, $notifica);
                }

                // Promemoria anche al socio, se raggiungibile via email (f.23)
                if (filled($socio->email) && ! $socio->email_opt_out) {
                    $socio->notify($notifica);
                }

                foreach (array_keys($stepNotificati) as $step) {
                    PromemoriaInviato::create([
                        'associazione_id' => $socio->associazione_id,
                        'socio_id' => $socio->id,
                        'tessera_id' => null,
                        'tipo' => PromemoriaInviato::TIPO_DOCUMENTO_SCADENZA,
                        'step' => $step,
                        'inviato_at' => now(),
                    ]);
                }

                $inviati++;
            });

        $this->info("Promemoria documenti inviati: {$inviati} (digest per socio)");

        return self::SUCCESS;
    }

    /**
     * Step di promemoria la cui finestra è aperta oggi: il più vicino alla
     * scadenza tra quelli già raggiunti, null se nessuna finestra è aperta.
     * I certificati medici seguono gli step dell'associazione (#83), gli
     * altri documenti il preavviso fisso di 30 giorni.
     */
    private function stepAperto(DocumentoSocio $documento, Carbon $oggi): ?int
    {
        $impostazioni = $documento->isCertificatoMedico() ? $this->impostazioniCertificati($documento) : null;

        // Socio esente (#101) alla scadenza del certificato, o oggi se è già
        // passata: il certificato non gli serve, il promemoria nemmeno. Un
        // certificato agonistico dice già che l'attività è agonistica.
        $agonistico = $documento->tipo_documento === DocumentoSocio::TIPO_CERTIFICATO_AGONISTICO ? true : null;
        if ($impostazioni !== null && $documento->socio !== null
            && $impostazioni->esente($documento->socio, $documento->data_scadenza->max($oggi), $agonistico)) {
            return null;
        }

        $steps = match (true) {
            ! $documento->isCertificatoMedico() => [DocumentoSocio::GIORNI_PREAVVISO_SCADENZA],
            $impostazioni !== null => $impostazioni->promemoria,
            default => CertificatiMediciSettings::PROMEMORIA_DEFAULT,
        };

        $aperti = array_filter($steps, fn (int $giorni) => $oggi->gte($documento->data_scadenza->copy()->startOfDay()->subDays($giorni)));
        if ($aperti === []) {
            return null;
        }
        $step = min($aperti);

        // Ultimo step di un certificato: solo entro GIORNI_GRAZIA_ULTIMO_STEP
        // dall'apertura della finestra (o dal caricamento, se dopo). Senza
        // questo limite i certificati scaduti da stagioni, avvisati prima
        // degli step multipli solo con lo step 30, riceverebbero ora il
        // promemoria della scadenza.
        if ($documento->isCertificatoMedico() && $step === min($steps)) {
            $inizio = $documento->data_scadenza->copy()->startOfDay()->subDays($step);
            if ($documento->created_at !== null && $documento->created_at->copy()->startOfDay()->gt($inizio)) {
                $inizio = $documento->created_at->copy()->startOfDay();
            }
            if ($oggi->gt($inizio->addDays(self::GIORNI_GRAZIA_ULTIMO_STEP))) {
                return null;
            }
        }

        return $step;
    }

    private function impostazioniCertificati(DocumentoSocio $documento): ?CertificatiMediciSettings
    {
        $associazione = $documento->socio?->associazione;
        if ($associazione === null) {
            return null;
        }

        return $this->impostazioniCertificati[(string) $associazione->getKey()] ??= $associazione->certificatiMedici();
    }

    /**
     * Un documento è già stato notificato per uno step se esiste un
     * promemoria documento_scadenza del socio con quello step inviato dopo
     * l'apertura della finestra E dopo il caricamento del documento.
     */
    private function giaNotificato(DocumentoSocio $documento, int $giorni): bool
    {
        $aperturaFinestra = $documento->data_scadenza->copy()->startOfDay()->subDays($giorni);
        $soglia = $documento->created_at !== null && $documento->created_at->gt($aperturaFinestra)
            ? $documento->created_at
            : $aperturaFinestra;

        return PromemoriaInviato::allTenants()
            ->where('socio_id', $documento->socio_id)
            ->where('tipo', PromemoriaInviato::TIPO_DOCUMENTO_SCADENZA)
            ->where('step', $giorni)
            ->whereNull('tessera_id')
            ->where('inviato_at', '>=', $soglia)
            ->exists();
    }
}
