<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Http\Requests\Economia\DonaRequest;
use App\Models\Associazione;
use App\Models\Donazione;
use App\Models\DonazioneRicorrente;
use App\Models\PaymentGatewaySetting;
use App\Models\RaccoltaFondi;
use App\Services\Economia\DonazioniRicorrenti;
use App\Services\Pagamenti\PaymentService;
use App\Support\RitornoSito;
use App\Support\VersoIlPagamento;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Donazioni online dal mini-sito pubblico /a/{slug}/dona (f.15 del
 * piano "Gestione 2"): importo libero con minimo, donatore con email
 * (per la ricevuta), anonimato opzionale, checkout Stripe/PayPal via
 * interfaccia Pagabile. La conferma reale arriva SEMPRE dal webhook
 * (dispatch tipo 'donazione'), mai dal redirect di ritorno.
 *
 * La pagina di esito mostra importo ed email del donatore: è raggiungibile
 * solo con l'URL firmato (APP_KEY) consegnato al gateway come URL di
 * ritorno, non con il solo UUID della donazione.
 */
class DonazionePubblicaController extends Controller
{
    public function __construct(protected PaymentService $paymentService, private readonly DonazioniRicorrenti $ricorrenti) {}

    /**
     * GET /a/{slug}/dona — form di donazione.
     */
    public function show(Request $request, Associazione $associazione): View
    {
        return view('pubblico.dona.show', $this->datiModulo($request, $associazione) + [
            'raccolta' => null,
            'raccolte' => RaccoltaFondi::query()->forAssociazione($associazione->id)->aperte()->orderBy('al')->orderBy('nome')->get(),
        ]);
    }

    /** Pagina di una raccolta fondi: obiettivo, quanto manca e donazione. I nomi di chi dona non ci sono mai. */
    public function raccolta(Request $request, Associazione $associazione, string $raccolta): View
    {
        $modello = $this->raccoltaSulSito($associazione, $raccolta);

        return view('pubblico.dona.raccolta', $this->datiModulo($request, $associazione) + [
            'raccolta' => $modello,
            'raccolto' => $modello->raccolto(),
        ]);
    }

    public function fotoRaccolta(Associazione $associazione, string $raccolta): StreamedResponse
    {
        $foto = $this->raccoltaSulSito($associazione, $raccolta)->getFirstMedia(RaccoltaFondi::COLLEZIONE_FOTO);
        abort_if($foto === null, 404);

        return Storage::disk($foto->disk)->response($foto->getPathRelativeToRoot(), $foto->file_name, ['Content-Type' => $foto->mime_type]);
    }

    /** Dell'associazione nell'indirizzo, anche per chi è collegato allo staff di un'altra. */
    private function raccoltaSulSito(Associazione $associazione, string $id): RaccoltaFondi
    {
        return RaccoltaFondi::query()->forAssociazione($associazione->id)->where('pubblica', true)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function datiModulo(Request $request, Associazione $associazione): array
    {
        $config = PaymentGatewaySetting::forTenant($associazione->id);

        return [
            'associazione' => $associazione,
            'hasStripe' => $config !== null && $config->isStripeOperational(),
            'ricorrenti' => $config !== null && $config->accettaDonazioniRicorrenti(),
            'hasPayPal' => $config !== null && $config->isPayPalOperational(),
            'hasSatispay' => $config !== null && $config->isSatispayOperational(),
            'importoMinimo' => DonaRequest::IMPORTO_MINIMO,
            'ritorno' => RitornoSito::richiesto($associazione, old('ritorno', $request->query('ritorno'))),
        ];
    }

    /**
     * POST /a/{slug}/dona — crea la donazione (in_attesa) e redirige
     * al checkout del gateway scelto.
     */
    public function store(DonaRequest $request, Associazione $associazione): RedirectResponse|Response
    {
        $config = PaymentGatewaySetting::forTenant($associazione->id);
        $gateway = (string) $request->input('gateway');
        $ritorno = array_filter(['ritorno' => RitornoSito::richiesto($associazione, $request->input('ritorno'))]);
        $raccolta = $request->filled('raccolta') ? $this->raccoltaSulSito($associazione, (string) $request->input('raccolta')) : null;
        $modulo = $this->urlModulo($associazione, $raccolta, $ritorno);
        if ($raccolta !== null && ! $raccolta->aperta()) {
            return redirect()->to($modulo)->with('checkout_error', __('Questa raccolta non accetta donazioni in questo momento.'));
        }

        $gatewayOperativo = $config !== null && match ($gateway) {
            'stripe' => $config->isStripeOperational(),
            'satispay' => $config->isSatispayOperational(),
            default => $config->isPayPalOperational(),
        };

        if (! $gatewayOperativo) {
            return redirect()->to($modulo)
                ->with('checkout_error', __('Metodo di pagamento non disponibile. Riprova.'))
                ->withInput();
        }

        if ($request->filled('frequenza')) {
            return $this->ricorrente($request, $associazione, $raccolta === null && $gateway === 'stripe' && $config->accettaDonazioniRicorrenti(), $modulo, $ritorno);
        }

        $donazione = Donazione::create([
            ...$request->datiDonazione(),
            'associazione_id' => $associazione->id,
            'raccolta_id' => $raccolta?->id,
        ]);

        // URL di ritorno firmati: la firma copre anche l'esito e la pagina del
        // sito, così non si indovinano dall'UUID e non si alterano
        $returnUrl = URL::signedRoute('pubblico.dona.esito', [
            'associazione' => $associazione->slug,
            'donazione' => $donazione->id,
            'esito' => 'success',
        ] + $ritorno);
        $cancelUrl = URL::signedRoute('pubblico.dona.esito', [
            'associazione' => $associazione->slug,
            'donazione' => $donazione->id,
            'esito' => 'cancel',
        ] + $ritorno);

        $url = match ($gateway) {
            'stripe' => $this->paymentService->createStripeCheckoutDonazione($donazione, $returnUrl, $cancelUrl),
            'satispay' => $this->paymentService->createSatispay($donazione, $returnUrl),
            default => $this->paymentService->createPayPalOrderDonazione($donazione, $returnUrl, $cancelUrl),
        };

        if ($url !== null) {
            return VersoIlPagamento::pagina($url);
        }

        // Checkout non creato: niente donazione orfana in elenco
        $donazione->delete();

        return redirect()->to($modulo)
            ->with('checkout_error', __('Errore nella creazione del pagamento. Riprova.'))
            ->withInput();
    }

    /** @param  array<string, string>  $ritorno */
    private function urlModulo(Associazione $associazione, ?RaccoltaFondi $raccolta, array $ritorno): string
    {
        return $raccolta === null
            ? route('pubblico.dona.show', ['associazione' => $associazione->slug] + $ritorno)
            : route('pubblico.raccolte.show', ['associazione' => $associazione->slug, 'raccolta' => $raccolta->id] + $ritorno);
    }

    /**
     * Donazione che si ripete: solo con Stripe, che fa gli addebiti successivi.
     *
     * @param  array<string, string>  $ritorno
     */
    private function ricorrente(DonaRequest $request, Associazione $associazione, bool $possibile, string $modulo, array $ritorno): RedirectResponse|Response
    {
        $indietro = redirect()->to($modulo)->withInput();
        if (! $possibile) {
            return $indietro->withErrors(['frequenza' => __('La donazione che si ripete non è disponibile con questo metodo di pagamento.')]);
        }

        $ricorrenza = DonazioneRicorrente::create([
            ...Arr::except($request->datiDonazione(), 'stato'),
            'associazione_id' => $associazione->id,
            'frequenza' => $request->input('frequenza'),
        ]);
        $url = $this->ricorrenti->avvia($ricorrenza, $this->urlRicorrente($ricorrenza, $associazione, $ritorno), $modulo);
        if ($url !== null) {
            return VersoIlPagamento::pagina($url);
        }
        $ricorrenza->delete();

        return $indietro->with('checkout_error', __('Errore nella creazione del pagamento. Riprova.'));
    }

    /** @param  array<string, string>  $ritorno */
    private function urlRicorrente(DonazioneRicorrente $ricorrenza, Associazione $associazione, array $ritorno = []): string
    {
        return URL::signedRoute('pubblico.dona.ricorrente', ['associazione' => $associazione->slug, 'ricorrenza' => $ricorrenza->id] + $ritorno);
    }

    /**
     * Pagina della donazione ricorrente, dal link firmato ricevuto per email:
     * stato e pulsante per fermarla.
     */
    public function gestisci(Request $request, Associazione $associazione, string $ricorrenza): View
    {
        abort_unless($request->hasValidSignatureWhileIgnoring(self::PARAMETRI_GATEWAY), 403);
        $modello = DonazioneRicorrente::query()->findOrFail($ricorrenza);
        $ritorno = array_filter(['ritorno' => RitornoSito::richiesto($associazione, $request->query('ritorno'))]);

        return view('pubblico.dona.ricorrente', [
            'associazione' => $associazione,
            'ricorrenza' => $modello,
            'sito' => RitornoSito::per($associazione, $request->query('ritorno')),
            'urlFerma' => URL::signedRoute('pubblico.dona.ricorrente.ferma', ['associazione' => $associazione->slug, 'ricorrenza' => $modello->id] + $ritorno),
        ]);
    }

    public function ferma(Request $request, Associazione $associazione, string $ricorrenza): RedirectResponse
    {
        abort_unless($request->hasValidSignature(), 403);
        $modello = DonazioneRicorrente::query()->findOrFail($ricorrenza);

        $risposta = redirect()->to($this->urlRicorrente($modello, $associazione, array_filter(['ritorno' => RitornoSito::richiesto($associazione, $request->query('ritorno'))])));

        return $this->ricorrenti->termina($modello)
            ? $risposta->with('success', __('Donazione fermata: non ci saranno altri addebiti.'))
            : $risposta->with('checkout_error', __('Non siamo riusciti a fermarla. Riprova fra poco o scrivi all\'associazione.'));
    }

    /**
     * Parametri che i gateway aggiungono all'URL di ritorno (PayPal: token e
     * PayerID; Stripe: session_id se usato il placeholder): esclusi dalla
     * verifica della firma.
     */
    private const PARAMETRI_GATEWAY = ['token', 'PayerID', 'session_id'];

    /**
     * GET /a/{slug}/dona/{donazione}/esito — esito con stato live
     * (lo stato reale lo decide il webhook). Solo con URL firmato.
     */
    public function esito(Request $request, Associazione $associazione, string $donazione): View
    {
        // Firma mancante o manomessa → 403, prima della lookup
        abort_unless($request->hasValidSignatureWhileIgnoring(self::PARAMETRI_GATEWAY), 403);

        // Lookup tenant-scoped (global scope via tenant.pubblico):
        // 404 uniforme cross-tenant
        /** @var Donazione $donazione */
        $donazione = Donazione::query()->findOrFail($donazione);

        return view('pubblico.dona.esito', [
            'associazione' => $associazione,
            'donazione' => $donazione,
            'annullata' => $request->query('esito') === 'cancel',
            'sito' => RitornoSito::per($associazione, $request->query('ritorno')),
            'urlModulo' => $this->urlModulo($associazione, $donazione->raccolta?->pubblica ? $donazione->raccolta : null, array_filter(['ritorno' => RitornoSito::richiesto($associazione, $request->query('ritorno'))])),
        ]);
    }
}
