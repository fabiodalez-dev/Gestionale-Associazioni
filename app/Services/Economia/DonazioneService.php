<?php

namespace App\Services\Economia;

use App\Models\Donazione;
use App\Models\Movimento;
use App\Models\Ricevuta;
use App\Notifications\Economia\RicevutaDonazioneNotification;
use App\Services\Pagamenti\RicevutaService;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use App\Support\RilanciaConflitti;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Donazioni online (f.15 del piano "Gestione 2"): post-pagamento dal
 * webhook Stripe/PayPal con dispatch tipo 'donazione'. Idempotente sul
 * replay (già pagata o transazione registrata → ack senza effetti);
 * la donazione pagata genera il movimento automatico in prima nota e
 * la ricevuta email al donatore (entrambi best-effort).
 */
class DonazioneService
{
    use RilanciaConflitti;

    public function __construct(
        protected PrimaNotaService $primaNota,
        private readonly RicevutaService $ricevute,
        private readonly DocumentoVerificaService $verifiche,
    ) {}

    /**
     * Marca la donazione come pagata (webhook). Ack SEMPRE al gateway
     * (true) anche per donazione inesistente: il retry non servirebbe.
     */
    public function onPagamentoCompletato(string $donazioneId, string $associazioneId, string $gateway, string $transactionId): bool
    {
        $pagataOra = DB::transaction(function () use ($donazioneId, $associazioneId, $gateway, $transactionId): bool {
            /** @var Donazione|null $donazione */
            $donazione = Donazione::allTenants()
                ->where('id', $donazioneId)
                ->where('associazione_id', $associazioneId)
                ->lockForUpdate()
                ->first();

            if ($donazione === null) {
                Log::warning('DonazioneService: pagamento per donazione inesistente', [
                    'donazione_id' => $donazioneId,
                    'associazione_id' => $associazioneId,
                    'gateway' => $gateway,
                ]);

                return false;
            }

            // Idempotenza: già pagata o transazione registrata → ack senza ripetere
            if ($donazione->isPagata() || filled($donazione->transaction_id)) {
                return false;
            }

            $donazione->forceFill([
                'stato' => Donazione::STATO_PAGATA,
                'gateway' => $gateway,
                'transaction_id' => $transactionId,
                'pagata_at' => now(),
            ])->save();

            return true;
        });

        if ($pagataOra) {
            /** @var Donazione|null $donazione */
            $donazione = Donazione::allTenants()->find($donazioneId);

            if ($donazione !== null) {
                $this->dopoIncasso($donazione);
            }
        }

        return true;
    }

    /**
     * Donazione ricevuta fuori dal sito (bonifico, contanti, assegno…) o da
     * un addebito ricorrente: già pagata.
     *
     * @param  array<string, mixed>  $dati
     */
    public function registraPagata(array $dati, bool $ricevuta = true): Donazione
    {
        $donazione = Donazione::create(['stato' => Donazione::STATO_PAGATA] + $dati);
        $this->dopoIncasso($donazione, $ricevuta);

        return $donazione;
    }

    /**
     * Donazione restituita: resta nell'elenco con la data del rimborso e in
     * prima nota nasce l'uscita. Il denaro lo restituisce l'associazione.
     */
    public function rimborsa(Donazione $donazione, string $data, ?string $utenteId): void
    {
        DB::transaction(function () use ($donazione, $data, $utenteId): void {
            $bloccata = Donazione::query()->lockForUpdate()->findOrFail($donazione->id);
            if (! $bloccata->isPagata() || $bloccata->rimborsata_il !== null) {
                throw ValidationException::withMessages(['data' => 'Questa donazione non è pagata o è già stata rimborsata.']);
            }
            $bloccata->update(['rimborsata_il' => $data]);
            // La ricevuta già consegnata, alla verifica, risulta annullata
            $ricevuta = Ricevuta::allTenants()->where('donazione_id', $bloccata->id)->first();
            if ($ricevuta !== null) {
                $this->verifiche->annullaPerOrigine($ricevuta);
            }
            Movimento::create([
                'associazione_id' => $bloccata->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => $bloccata->importo,
                'data' => $data,
                'categoria_id' => $this->primaNota->categoria($bloccata->associazione_id, PrimaNotaService::CATEGORIA_RIMBORSI_DONAZIONI, Movimento::TIPO_USCITA)?->id,
                'descrizione' => 'Rimborso donazione del '.OraItaliana::di($bloccata->pagata_at)?->format('d/m/Y').' di '.$bloccata->nomePubblico(),
                'metodo' => $bloccata->gateway,
                'registrato_da' => $utenteId,
                // Nel rendiconto della raccolta dove sta l'incasso, che la segreteria può aver spostato
                'raccolta_id' => $bloccata->movimento()->withoutGlobalScope('sede')->value('raccolta_id'),
            ]);
        });
    }

    private function dopoIncasso(Donazione $donazione, bool $ricevuta = true): void
    {
        // Movimento automatico in prima nota (f.13/f.15)
        $this->primaNota->registraDonazioneBestEffort($donazione);

        // Prima dell'email, che la porta in allegato
        $this->emettiRicevutaBestEffort($donazione);

        // Ricevuta email al donatore (best-effort)
        if ($ricevuta) {
            $this->inviaRicevutaBestEffort($donazione);
        }
    }

    /** Ricevuta numerata, se l'associazione la vuole per ogni donazione (#379). */
    private function emettiRicevutaBestEffort(Donazione $donazione): void
    {
        try {
            if ($donazione->associazione?->datiDonazioni()->ricevute === true) {
                $this->ricevute->emettiPerDonazione($donazione);
            }
        } catch (\Throwable $e) {
            $this->rilanciaConflitto($e);
            Log::warning('DonazioneService::emettiRicevutaBestEffort', ['donazione_id' => $donazione->id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Ricevuta email on-demand al donatore (se ha lasciato un'email).
     * Best-effort: mai bloccante per il flusso webhook.
     */
    public function inviaRicevutaBestEffort(Donazione $donazione): void
    {
        if (blank($donazione->donatore_email)) {
            return;
        }

        try {
            Notification::route('mail', (string) $donazione->donatore_email)
                ->notify(new RicevutaDonazioneNotification($donazione));
        } catch (\Throwable $e) {
            Log::warning('DonazioneService::inviaRicevutaBestEffort', [
                'donazione_id' => $donazione->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
