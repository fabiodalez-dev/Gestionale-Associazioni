<?php

namespace App\Http\Controllers\Verifica;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\DocumentoVerificabile;
use App\Services\Verifica\DocumentoVerificaService;
use App\Support\OraItaliana;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Verifica pubblica delle ricevute e degli attestati di volontariato con
 * il codice stampato sul PDF (#77), sul modello della verifica tessera e
 * biglietto: nessuna autenticazione né tenant, ricerca su tutte le
 * associazioni, rate limit per IP.
 *
 * Stati: valido | annullato | non_trovato (anche per un codice
 * malformato). Si mostra solo l'istantanea salvata all'emissione: il
 * nominativo abbreviato, mai il cognome completo né il codice fiscale.
 * Pagina e JSON non vanno indicizzati (X-Robots-Tag e meta robots).
 */
class VerificaDocumentoController extends Controller
{
    private const NOINDEX = ['X-Robots-Tag' => 'noindex, nofollow'];

    public function __construct(private readonly DocumentoVerificaService $verifiche) {}

    /**
     * Pagina di verifica; senza codice mostra il modulo di inserimento.
     */
    public function show(Request $request, ?string $codice = null): Response
    {
        $codice ??= $request->query('codice');
        $inserito = is_string($codice) ? trim($codice) : '';

        if ($inserito === '') {
            return response()->view('pubblico.verifica-documento', [
                'stato' => null,
                'documento' => null,
                'associazione' => null,
                'inserito' => '',
            ], 200, self::NOINDEX);
        }

        $documento = $this->trova($inserito);

        return response()->view('pubblico.verifica-documento', [
            'stato' => $documento?->stato() ?? DocumentoVerificabile::STATO_NON_TROVATO,
            'documento' => $documento,
            'associazione' => $documento !== null ? $this->associazione($documento) : null,
            'inserito' => mb_substr($inserito, 0, 40),
        ], 200, self::NOINDEX);
    }

    /**
     * Esito in JSON, per app e integrazioni.
     */
    public function json(string $codice): JsonResponse
    {
        $documento = $this->trova($codice);

        if ($documento === null) {
            return response()->json(['stato' => DocumentoVerificabile::STATO_NON_TROVATO], 200, self::NOINDEX);
        }

        return response()->json([
            'stato' => $documento->stato(),
            'documento' => [
                'codice' => $documento->codice_formattato,
                'tipo' => $documento->tipo,
                'associazione' => $this->associazione($documento)?->nome,
                'intestatario' => $documento->nominativo_abbreviato,
                'riferimento' => $documento->riferimento,
                'data_documento' => $documento->data_documento?->toDateString(),
                'importo' => $documento->importo,
                'ore' => $documento->ore,
                'impronta' => $documento->impronta,
                'annullato_il' => OraItaliana::di($documento->annullato_at)?->toDateString(),
            ],
        ], 200, self::NOINDEX, JSON_UNESCAPED_UNICODE);
    }

    private function trova(string $codice): ?DocumentoVerificabile
    {
        // Input abnormi respinti prima di qualsiasi elaborazione
        if (strlen($codice) > 40) {
            return null;
        }

        try {
            return $this->verifiche->trova($codice);
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    private function associazione(DocumentoVerificabile $documento): ?Associazione
    {
        return Associazione::query()->find($documento->associazione_id, ['id', 'nome']);
    }
}
