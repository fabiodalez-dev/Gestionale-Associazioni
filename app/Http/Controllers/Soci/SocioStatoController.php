<?php

namespace App\Http\Controllers\Soci;

use App\Http\Controllers\Controller;
use App\Http\Requests\Soci\ConfermaPagamentoRequest;
use App\Models\Quota;
use App\Models\Socio;
use App\Services\Calendario\CalendarioAperture;
use App\Services\Pagamenti\PaymentService;
use App\Services\Quote\CalcoloQuota;
use App\Services\Quote\TermineQuota;
use App\Services\Soci\EmailBenvenutoService;
use App\Services\Soci\SocioActivityLogger;
use App\Services\Soci\TesseraAutomaticaService;
use App\Services\Tessere\AnnoSociale;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Macchina a stati del flusso pre-iscrizione (spec soci §2):
 * In Attesa → [Approva] → In Attesa di Pagamento → [Conferma] → Attivo
 * In Attesa / In Attesa di Pagamento → [Rifiuta] → eliminazione definitiva.
 */
class SocioStatoController extends Controller
{
    use AuthorizesRequests;

    /** L'ammissione ha una strada sola: con una domanda in attesa decide quella (#260). */
    public const DOMANDA_IN_ATTESA = 'C\'è una domanda di iscrizione da decidere per questa persona: approvala o rifiutala da «Richieste iscrizione».';

    /**
     * Servizi per le transizioni di stato del socio (storico, tessera,
     * email di benvenuto, pagamenti).
     */
    public function __construct(
        private readonly SocioActivityLogger $activityLogger,
        private readonly TesseraAutomaticaService $tessere,
        private readonly EmailBenvenutoService $emailBenvenuto,
        private readonly PaymentService $payments,
    ) {}

    /**
     * Approvazione pre-iscrizione (spec §2.3): In Attesa → In Attesa di Pagamento.
     */
    public function approva(Socio $socio): RedirectResponse
    {
        $this->authorize('update', $socio);

        if ($socio->domandaDaDecidere()) {
            return back()->with('error', self::DOMANDA_IN_ATTESA);
        }

        // Transizione atomica: verifica dello stato di partenza nell'UPDATE stesso
        $aggiornati = Socio::query()
            ->whereKey($socio->id)
            ->where('stato', Socio::STATO_IN_ATTESA)
            ->update(['stato' => Socio::STATO_IN_ATTESA_DI_PAGAMENTO]);

        if ($aggiornati === 0) {
            return back()->with('error', 'Socio non trovato o stato non valido.');
        }

        $this->activityLogger->log(
            $socio->refresh(),
            SocioActivityLogger::TIPO_APPROVAZIONE,
            'Pre-iscrizione approvata, in attesa di pagamento.'
        );

        return back()->with('success', "Pre-iscrizione di {$socio->nome_completo} approvata: in attesa di pagamento.");
    }

    /**
     * Conferma pagamento (spec §2.4): metodo manuale → quota pagata + attivazione
     * + tessera + email benvenuto; metodo online → quota da pagare + link pagamento
     * (il socio resta In Attesa di Pagamento, lo attiverà il webhook).
     */
    public function confermaPagamento(ConfermaPagamentoRequest $request, Socio $socio): RedirectResponse
    {
        // L'ammissione è già decisa: chi tiene la cassa incassa e il socio si
        // attiva, senza poterne cambiare i dati. Serve vederlo e il permesso
        // puntuale dell'incasso allo sportello: né l'anagrafica né la modifica
        // delle quote esistenti bastano
        $this->authorize('view', $socio);
        abort_unless($request->user()?->can('iscrizioni.incasso'), 403);

        if ($socio->domandaDaDecidere()) {
            return back()->with('error', self::DOMANDA_IN_ATTESA);
        }

        if ($socio->stato !== Socio::STATO_IN_ATTESA_DI_PAGAMENTO) {
            return back()->with('error', 'Socio non trovato o stato non valido.');
        }

        $importo = (float) $request->validated('importo');
        // L'importo proposto porta con sé il motivo della riduzione, uno scritto a mano no
        $proposta = app(CalcoloQuota::class)->ingresso($socio);
        $dovuto = abs($proposta['importo'] - $importo) < 0.005 ? $proposta : ['importo' => $importo];
        $metodo = (string) $request->validated('metodo');
        $tipo = $request->validated('tipo') ?: 'Quota Associativa';
        $dataPagamento = $request->validated('data_pagamento') ?: OraItaliana::oggi()->toDateString();
        // Fine dell'anno sociale (31/12, o fine della stagione sportiva per le
        // ASD, issue #83), o il primo giorno aperto dopo se la sede del socio è chiusa (#35)
        $annoSociale = AnnoSociale::delSocio($socio);
        $anno = $annoSociale->corrente();
        $associazione = $socio->associazione()->first();
        $termine = $associazione === null ? null : app(TermineQuota::class)->ammissione($associazione, $socio->sede_id);
        $scadenza = $termine ?? app(CalendarioAperture::class)
            ->slittaSeChiuso($annoSociale->fine($anno), $socio->sede_id, $socio->associazione_id)
            ->toDateString();

        if ($request->isMetodoOnline()) {
            $quota = Quota::create([
                'socio_id' => $socio->id,
                'associazione_id' => $socio->associazione_id,
                'anno' => $anno,
                ...$dovuto,
                'data_scadenza' => $scadenza,
                'stato' => Quota::STATO_DA_PAGARE,
                'tipo' => $tipo,
                'metodo_pagamento' => $metodo,
                'gateway' => $metodo,
            ]);

            // Token nel formato della rotta pubblica (64 char esadecimali),
            // valido 7 giorni
            $this->payments->generatePaymentToken($quota, 24 * 7);
            $link = $this->payments->paymentUrl($quota);

            return back()
                ->with('success', 'Quota creata: invia al socio il link di pagamento. Il socio sarà attivato automaticamente al pagamento.')
                ->with('payment_link', $link);
        }

        $quota = DB::transaction(function () use ($socio, $importo, $dovuto, $metodo, $tipo, $dataPagamento, $scadenza, $anno): ?Quota {
            $quota = null;

            if ($importo > 0) {
                $quota = Quota::create([
                    'socio_id' => $socio->id,
                    'associazione_id' => $socio->associazione_id,
                    'anno' => $anno,
                    ...$dovuto,
                    'data_scadenza' => $scadenza,
                    'data_pagamento' => $dataPagamento,
                    'stato' => Quota::STATO_PAGATA,
                    'tipo' => $tipo,
                    'metodo_pagamento' => $metodo,
                ]);
            }

            // La data di iscrizione viene sovrascritta con oggi (comportamento legacy, spec §2.4)
            $socio->update([
                'stato' => Socio::STATO_ATTIVO,
                'data_iscrizione' => OraItaliana::oggi()->toDateString(),
            ]);

            $this->activityLogger->log(
                $socio,
                SocioActivityLogger::TIPO_PAGAMENTO_CONFERMATO,
                sprintf('Pagamento confermato (€%s, %s) e socio attivato.', number_format($importo, 2, ',', '.'), $metodo)
            );

            $this->tessere->creaPerAnnoCorrente($socio);

            return $quota;
        });

        // Incasso allo sportello come ogni altro pagamento offline: conferma
        // di pagamento, ricevuta numerata e prima nota (fuori transazione)
        if ($quota !== null) {
            $this->payments->completaPagamentoOffline($quota, $socio);
        }

        $this->emailBenvenuto->accoda($socio);

        return back()->with('success', "Pagamento confermato: {$socio->nome_completo} è ora Attivo.");
    }

    /**
     * Rifiuto pre-iscrizione (spec §2.5): eliminazione definitiva,
     * ammessa solo negli stati pending.
     */
    public function rifiuta(Socio $socio): RedirectResponse
    {
        $this->authorize('delete', $socio);

        $statiPending = [Socio::STATO_IN_ATTESA, Socio::STATO_IN_ATTESA_DI_PAGAMENTO];

        if (! in_array($socio->stato, $statiPending, true)) {
            return back()->with('error', 'Socio non trovato o stato non valido.');
        }

        if ($socio->domandaDaDecidere()) {
            return back()->with('error', self::DOMANDA_IN_ATTESA);
        }

        $nome = $socio->nome_completo;
        $socio->forceDelete(); // il rifiuto è una cancellazione definitiva (legacy)

        return back()->with('success', "Pre-iscrizione di {$nome} rifiutata ed eliminata.");
    }
}
