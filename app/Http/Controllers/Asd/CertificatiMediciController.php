<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Services\Asd\CertificatiMedici;
use App\Services\Asd\CertificatoSocio;
use App\Services\RegistroAttivita\Annota;
use App\Support\CellaSicura;
use App\Support\OraItaliana;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Certificati medici dei soci attivi (modalità ASD/SSD, issue #83): stato
 * per socio con filtro e ricerca, export CSV. Stessa autorizzazione dei
 * documenti del fascicolo (documenti.view + soci.view) e stesso perimetro
 * di sede dei soci.
 *
 * Fase 5: i certificati caricati dai moduli pubblici sono "da verificare"
 * finché chi può caricare documenti del socio non li verifica (verifica()):
 * solo allora valgono per il controllo al check-in.
 */
class CertificatiMediciController extends Controller
{
    use AuthorizesRequests;

    private const PER_PAGINA = 50;

    public function index(Request $request, CertificatiMedici $certificati): View
    {
        $this->authorize('viewAny', DocumentoSocio::class);

        [$stato, $cerca] = $this->filtri($request);
        $elenco = $certificati->elenco($this->associazione()->asd());
        $righe = $this->filtra($elenco, $stato, $cerca);

        $pagina = LengthAwarePaginator::resolveCurrentPage();
        $paginati = new LengthAwarePaginator(
            $righe->forPage($pagina, self::PER_PAGINA)->values(),
            $righe->count(),
            self::PER_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('asd.certificati.index', [
            'righe' => $paginati,
            'conteggi' => $certificati->conteggi($elenco),
            'etichette' => CertificatiMedici::ETICHETTE,
            'badge' => CertificatiMedici::BADGE,
            'totale' => $elenco->count(),
            'stato' => $stato,
            'cerca' => $cerca,
        ]);
    }

    public function export(Request $request, CertificatiMedici $certificati): StreamedResponse
    {
        $this->authorize('viewAny', DocumentoSocio::class);

        [$stato, $cerca] = $this->filtri($request);
        $righe = $this->filtra($certificati->elenco($this->associazione()->asd()), $stato, $cerca);

        Annota::esportazione(DocumentoSocio::class, 'Certificati medici', $righe->count(), ['stato' => $stato, 'ricerca' => $cerca]);

        return response()->streamDownload(function () use ($righe): void {
            $out = fopen('php://output', 'w');
            // BOM UTF-8 per Excel. Escape vuoto: le virgolette si raddoppiano
            // sempre (RFC 4180), anche dopo un backslash nel valore
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, CellaSicura::riga(['Cognome', 'Nome', 'Numero socio', 'Data di nascita', 'Stato', 'Tipo', 'Rilascio', 'Scadenza']), ';', escape: '');

            foreach ($righe as $riga) {
                $socio = $riga->socio;
                $documento = $riga->documento;
                fputcsv($out, CellaSicura::riga([
                    $socio->cognome,
                    $socio->nome,
                    $socio->numero_socio,
                    $socio->data_nascita?->format('d/m/Y'),
                    CertificatiMedici::ETICHETTE[$riga->stato],
                    $documento?->etichettaSottotipo(),
                    $documento?->data_rilascio?->format('d/m/Y'),
                    $documento?->data_scadenza?->format('d/m/Y'),
                ]), ';', escape: '');
            }

            fclose($out);
        }, 'certificati-medici-'.OraItaliana::oggi()->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Certificato caricato dal modulo pubblico controllato dalla segreteria:
     * da ora vale per il controllo al check-in. Serve poter caricare
     * documenti del socio (documenti.create + soci.update); il binding con
     * gli scope di tenant e di sede dà 404 fuori dal perimetro.
     */
    public function verifica(Request $request, DocumentoSocio $documento): RedirectResponse
    {
        $this->authorize('create', DocumentoSocio::class);
        abort_unless($documento->isCertificatoMedico(), 404);

        if ($documento->isVerificato()) {
            return back()->with('success', 'Il certificato era già verificato.');
        }

        $documento->forceFill([
            'verificato_at' => now(),
            'verificato_da' => $request->user()?->id,
        ])->save();

        // Verificato ma già scaduto (pagina rimasta aperta): la verifica resta
        // registrata, ma al check-in il certificato non vale
        if ($documento->data_scadenza !== null && $documento->data_scadenza->lt(OraItaliana::giorno())) {
            return back()->with('warning', 'Certificato verificato, ma è scaduto il '.$documento->data_scadenza->format('d/m/Y').': al check-in non vale.');
        }

        return back()->with('success', 'Certificato verificato: ora vale per il controllo al check-in.');
    }

    /**
     * @return array{0: string|null, 1: string}
     */
    private function filtri(Request $request): array
    {
        $stato = (string) $request->query('stato', '');

        return [
            array_key_exists($stato, CertificatiMedici::ETICHETTE) ? $stato : null,
            trim((string) $request->query('cerca', '')),
        ];
    }

    /**
     * Righe per stato e testo (cognome, nome o numero socio). Senza filtro di
     * stato prima i certificati da sistemare: scaduti, mancanti, da
     * verificare, in scadenza.
     *
     * @param  Collection<int, CertificatoSocio>  $elenco
     * @return Collection<int, CertificatoSocio>
     */
    private function filtra(Collection $elenco, ?string $stato, string $cerca): Collection
    {
        $ago = mb_strtolower($cerca);
        $priorita = array_flip([
            CertificatiMedici::STATO_SCADUTO,
            CertificatiMedici::STATO_MANCANTE,
            CertificatiMedici::STATO_DA_VERIFICARE,
            CertificatiMedici::STATO_IN_SCADENZA,
            CertificatiMedici::STATO_VALIDO,
            CertificatiMedici::STATO_ESENTE,
        ]);

        return $elenco
            ->filter(fn (CertificatoSocio $riga) => $stato === null || $riga->stato === $stato)
            ->filter(function (CertificatoSocio $riga) use ($ago): bool {
                if ($ago === '') {
                    return true;
                }
                $socio = $riga->socio;

                return str_contains(mb_strtolower($socio->cognome.' '.$socio->nome.' | '.$socio->nome.' '.$socio->cognome), $ago)
                    || str_contains(mb_strtolower((string) $socio->numero_socio), $ago);
            })
            // sortBy è stabile: a parità di stato resta l'ordine alfabetico
            ->sortBy(fn (CertificatoSocio $riga) => $priorita[$riga->stato])
            ->values();
    }

    private function associazione(): Associazione
    {
        return Associazione::query()->findOrFail(session('associazione_id'));
    }
}
