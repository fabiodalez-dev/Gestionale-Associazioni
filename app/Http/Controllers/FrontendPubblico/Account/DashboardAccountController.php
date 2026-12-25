<?php

namespace App\Http\Controllers\FrontendPubblico\Account;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Prenotazione;
use App\Models\RichiestaIscrizione;
use App\Services\Prenotazioni\BigliettoService;
use App\Support\OraItaliana;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * Dashboard dell'area riservata account (/a/{slug}/account):
 * prossime prenotazioni con QR rapido (confermate) e stato della
 * richiesta di iscrizione socio (in attesa / approvata / rifiutata
 * con motivo, con link al form /iscriviti).
 */
class DashboardAccountController extends Controller
{
    public function __construct(protected BigliettoService $biglietti) {}

    public function show(Request $request, Associazione $associazione): View
    {
        /** @var Account $account */
        $account = $request->user('account');

        // Prossime prenotazioni: eventi futuri, stati "vivi"
        // (confermata / in attesa di pagamento / lista d'attesa)
        $prossime = $account->prenotazioniVisibili()
            ->whereIn('stato', [
                Prenotazione::STATO_CONFERMATA,
                Prenotazione::STATO_IN_ATTESA_PAGAMENTO,
                Prenotazione::STATO_ACCONTO_PAGATO,
                Prenotazione::STATO_LISTA_ATTESA,
            ])
            ->whereHas('evento', fn ($q) => $q->where('data_evento', '>=', OraItaliana::adesso()))
            ->with(['evento' => fn ($q) => $q->withoutGlobalScope('associazione')])
            ->get()
            ->sortBy(fn (Prenotazione $p) => $p->evento?->data_evento)
            ->take(5)
            ->values();

        // QR rapido per le confermate (data URI PNG, pronto per <img>)
        $qrRapidi = $prossime
            ->filter(fn (Prenotazione $p) => $p->stato === Prenotazione::STATO_CONFERMATA)
            ->mapWithKeys(fn (Prenotazione $p) => [$p->id => $this->biglietti->qrDataUri($p)]);

        // Ultima richiesta di iscrizione dal form /iscriviti (card socio)
        $richiestaIscrizione = RichiestaIscrizione::query()
            ->forAssociazione($associazione->id)
            ->where('account_id', $account->id)
            ->latest()
            ->first();

        return view('pubblico.account.dashboard', [
            'associazione' => $associazione,
            'account' => $account,
            'prossime' => $prossime,
            'qrRapidi' => $qrRapidi,
            'richiestaIscrizione' => $richiestaIscrizione,
        ]);
    }
}
