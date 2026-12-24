<?php

namespace App\Http\Controllers\EmailConferme;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Associazione;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\Tutela;
use App\Services\Asd\NotaFiscaleRicevuta;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\RicevutaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Download della ricevuta quota numerata (f.21 PIANO-VITA-SOCIALE)
 * dalle aree riservate:
 *
 * - area soci (guard 'socio'): solo le proprie quote pagate;
 * - area account del frontend pubblico (guard 'account'): solo le quote
 *   del socio collegato all'account e quelle di un minore che l'account ha
 *   pagato online come tutore, anche a tutela finita.
 *
 * Le stesse due aree scaricano anche la ricevuta di una prenotazione pagata
 * di un evento (issue #61): in area soci quelle dell'estratto conto del
 * socio, nell'area account quelle dell'account, comprese quelle che ha
 * pagato come tutore prima della fine della tutela.
 *
 * 404 uniforme per quote altrui o non pagate (nessun information leak).
 * La ricevuta viene emessa on demand (idempotente) per coprire i
 * pagamenti registrati prima della funzionalità.
 */
class RicevutaAreaRiservataController extends Controller
{
    public function __construct(private readonly RicevutaService $ricevute) {}

    /**
     * GET /area-soci/quote/{quota}/ricevuta
     */
    public function areaSoci(Request $request, Quota $quota): Response
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        abort_if($quota->socio_id !== $socio->id, 404);

        return $this->pdf($quota);
    }

    /**
     * GET /a/{slug}/account/quote/{quota}/ricevuta
     */
    public function account(Request $request, Associazione $associazione, Quota $quota): Response
    {
        /** @var Account $account */
        $account = $request->user('account');

        if ($account->socio_id === null || $quota->socio_id !== $account->socio_id) {
            abort_unless(Quota::allTenants()->pagateInTutelaDa($account)->whereKey($quota->id)->exists(), 404);
            $this->verificaSocioDellEmissione($quota);
        }

        return $this->pdf($quota);
    }

    /**
     * GET /area-soci/prenotazioni/{prenotazione}/ricevuta
     */
    public function prenotazioneAreaSoci(Request $request, string $prenotazione, EstrattoContoService $estrattoConto): Response
    {
        /** @var Socio $socio */
        $socio = $request->user('socio');

        $record = Prenotazione::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->find($prenotazione);

        abort_if($record === null || $estrattoConto->socioDellaPrenotazione($record) !== $socio->id, 404);

        return $this->pdfPrenotazione($record, $socio->id, $request);
    }

    /**
     * GET /a/{slug}/account/prenotazioni/{prenotazione}/ricevuta
     */
    public function prenotazioneAccount(Request $request, Associazione $associazione, string $prenotazione): Response
    {
        /** @var Account $account */
        $account = $request->user('account');

        $record = Prenotazione::query()->withoutGlobalScopes()
            ->where('associazione_id', $associazione->id)
            ->find($prenotazione);

        abort_if($record === null || ! Gate::forUser($account)->allows('scaricaRicevuta', $record), 404);

        return $this->pdfPrenotazione($record, app(EstrattoContoService::class)->socioDellaPrenotazione($record), $request);
    }

    public function tutela(Request $request, Associazione $associazione, string $tutela, Quota $quota): Response
    {
        $rapporto = $request->attributes->get(Tutela::class);
        abort_unless($rapporto instanceof Tutela
            && $quota->socio_id === $rapporto->socio_id
            && $quota->associazione_id === $associazione->id, 404);

        $this->verificaSocioDellEmissione($quota);

        return $this->pdf($quota);
    }

    /** Una ricevuta emessa a un altro socio, prima che la quota cambiasse, non si serve al tutore. */
    private function verificaSocioDellEmissione(Quota $quota): void
    {
        $ricevuta = Ricevuta::allTenants()->where('quota_id', $quota->id)->first();

        abort_if($ricevuta !== null
            && app(NotaFiscaleRicevuta::class)->socioDellEmissione($ricevuta, $quota)?->id !== $quota->socio_id, 404);
    }

    protected function pdf(Quota $quota): Response
    {
        abort_unless($quota->isPagata(), 404);

        $ricevuta = $this->ricevute->emettiPerQuota($quota);

        abort_if($ricevuta === null, 404);

        return $this->download($ricevuta);
    }

    /**
     * La ricevuta di una prenotazione resta del socio a cui è stata emessa:
     * se l'account è poi passato a un altro socio o è stato scollegato, la
     * ricevuta già emessa (nome e codice fiscale del primo) non si serve
     * (404). Una ricevuta emessa senza socio è intestata all'account e
     * resta scaricabile dall'account.
     */
    protected function pdfPrenotazione(Prenotazione $prenotazione, ?string $socioCorrente, Request $request): Response
    {
        $ricevuta = $this->ricevute->emettiPerPrenotazione($prenotazione, $request->filled('pagamento') ? $request->string('pagamento')->toString() : null);

        abort_if($ricevuta === null, 404);
        abort_if($ricevuta->socio_id !== null && $ricevuta->socio_id !== $socioCorrente, 404);

        return $this->download($ricevuta);
    }

    protected function download(Ricevuta $ricevuta): Response
    {
        return response($this->ricevute->pdfContent($ricevuta), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->ricevute->nomeFile($ricevuta).'"',
        ]);
    }
}
