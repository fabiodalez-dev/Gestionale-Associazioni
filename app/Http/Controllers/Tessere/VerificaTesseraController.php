<?php

namespace App\Http\Controllers\Tessere;

use App\Http\Controllers\Controller;
use App\Models\Tessera;
use App\Services\Tessere\TesseraQrService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Verifica pubblica della tessera via QR (spec §8.1).
 *
 * Nessuna autenticazione: la capability è la firma (APP_KEY) dell'URL
 * stampato nel QR, obbligatoria. Il solo UUID non basta: senza `signature`
 * valida la risposta è la stessa di una tessera inesistente (not_found),
 * decisa prima della lookup, così non rivela se l'UUID esiste.
 * Stati: no_param | not_found | valida | scaduta.
 */
class VerificaTesseraController extends Controller
{
    private const UUID_REGEX = '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i';

    public function __construct(private readonly TesseraQrService $qr) {}

    /**
     * Pagina HTML pubblica (anche JSON con ?json=1 per compatibilità legacy).
     */
    public function show(Request $request, ?string $tessera = null): View|JsonResponse
    {
        // Compat legacy: ?t={uuid}
        $tesseraId = $tessera ?? (string) $request->query('t', '');

        [$stato, $model] = $this->verifica($request, $tesseraId);

        if ($request->has('json')) {
            return $this->jsonResponse($stato, $model);
        }

        return view('tessere.verifica', [
            'stato' => $stato,
            'tessera' => $model,
        ]);
    }

    /**
     * Endpoint JSON usato dallo scanner.
     */
    public function json(Request $request, string $tessera): JsonResponse
    {
        [$stato, $model] = $this->verifica($request, $tessera);

        return $this->jsonResponse($stato, $model);
    }

    /**
     * @return array{0: string, 1: Tessera|null}
     */
    private function verifica(Request $request, string $tesseraId): array
    {
        if ($tesseraId === '') {
            return ['no_param', null];
        }

        if (! preg_match(self::UUID_REGEX, $tesseraId)) {
            return ['not_found', null];
        }

        // Firma mancante o manomessa → not_found (stessa risposta di una tessera
        // inesistente). La firma è quella dell'URL di verifica (stessa per la
        // pagina HTML e per l'endpoint JSON dello scanner, che la ricava dal QR
        // scansionato). Unica eccezione: tessere importate con QR legacy senza
        // firma (vedi TesseraQrService::qrLegacySenzaFirma).
        $firmaValida = $this->qr->firmaValida($tesseraId, $request->query('signature'));

        try {
            // La verifica è cross-tenant per design: si bypassa il global scope
            // (anche quello del socio, nel caso un utente loggato di un'altra
            // associazione scansioni la tessera).
            /** @var Tessera|null $tessera */
            $tessera = Tessera::allTenants()
                ->whereKey(strtolower($tesseraId))
                ->whereHas('socio', fn ($q) => $q->withoutGlobalScope('associazione'))
                ->with([
                    'socio' => fn ($q) => $q->withoutGlobalScope('associazione'),
                    'associazione',
                ])
                ->first();
        } catch (\Throwable $e) {
            report($e);

            return ['not_found', null];
        }

        if ($tessera === null || (! $firmaValida && ! $this->qr->qrLegacySenzaFirma($tessera))) {
            return ['not_found', null];
        }

        // Valida solo se lo è la tessera e il socio è ancora attivo: chi viene
        // messo a Radiato, Deceduto, Trasferito o Sospeso dalla scheda o
        // dall'azione massiva (senza passare dalla cessazione, che annulla le
        // tessere) non deve risultare in regola a chi verifica il QR.
        $valida = $tessera->isValida() && $tessera->socio?->isAttivo() === true;

        return [$valida ? 'valida' : 'scaduta', $tessera];
    }

    /**
     * Stato da mostrare a chi verifica: una tessera ancora Attiva di un socio
     * non più attivo appare come "Socio non attivo", senza dire il motivo
     * (radiazione, decesso, trasferimento) a un pubblico anonimo.
     */
    public static function statoMostrato(string $stato, Tessera $tessera): string
    {
        return $stato === 'scaduta' && $tessera->isValida() ? 'Socio non attivo' : (string) $tessera->stato;
    }

    private function jsonResponse(string $stato, ?Tessera $tessera): JsonResponse
    {
        $payload = ['stato' => $stato];

        if ($tessera !== null) {
            $payload['tessera'] = [
                'numero_tessera' => $tessera->numero_tessera,
                'anno_validita' => $tessera->anno_validita,
                'anno_scritto' => $tessera->annoScritto(),
                'data_scadenza' => $tessera->data_scadenza->toDateString(),
                'stato_tessera' => self::statoMostrato($stato, $tessera),
                'socio_nome' => $tessera->socio?->nome,
                'socio_cognome' => $tessera->socio?->cognome,
                'associazione_nome' => $tessera->associazione?->nome,
            ];
        }

        return response()->json($payload, 200, [], JSON_UNESCAPED_UNICODE);
    }
}
