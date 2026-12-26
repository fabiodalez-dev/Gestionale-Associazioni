<?php

namespace App\Http\Controllers\Membri;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Documento;
use App\Models\PresaVisione;
use App\Models\RichiestaConsultazione;
use App\Models\Socio;
use App\Models\Utente;
use App\Models\Verbale;
use App\Models\VersioneTesto;
use App\Notifications\Struttura\ConsultazioneNotification;
use App\Services\Privacy\PreseVisione;
use App\Services\Verbali\PdfVerbale;
use App\Settings\ConsultazioneSettings;
use App\Support\SocioInPagina;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pagina «Documenti» dei soci: documenti e verbali che l'associazione mostra
 * loro, e richiesta di vedere i libri sociali. L'associazione arriva solo
 * dalle rotte del sito: nell'area soci manca.
 */
class DocumentiSociController extends Controller
{
    /** Richieste aperte insieme per lo stesso socio. */
    private const RICHIESTE_APERTE = 3;

    public function index(Request $request, PreseVisione $prese, ?Associazione $associazione = null): View
    {
        $pagina = SocioInPagina::da($request);
        $id = $pagina->socio->associazione_id;

        $lette = PresaVisione::query()->withoutGlobalScopes()->where('socio_id', $pagina->socio->id)->pluck('confermata_at', 'versione_id');

        return view('membri.documenti', $pagina->vista() + [
            'testi' => $prese->leggibili($id)->map(fn (VersioneTesto $v): array => ['versione' => $v, 'letta' => $lette[$v->id] ?? null]),
            'consensi' => $prese->consensiCambiati($pagina->socio),
            'puoConfermare' => $pagina->puoConfermare(),
            'documenti' => Documento::forAssociazione($id)->perSoci()->orderByDesc('created_at')->get()
                ->groupBy(fn (Documento $d): string => $d->categoria ?: __(ucfirst($d->categoria_pubblica ?? 'Altri documenti')))->sortKeys(),
            'verbali' => Verbale::forAssociazione($id)->perSoci()->orderByDesc('data_riunione')->get(),
            'impostazioni' => $pagina->associazione()->impostazioni(ConsultazioneSettings::class),
            'libri' => RichiestaConsultazione::LIBRI,
            'esiti' => RichiestaConsultazione::ESITI,
            'richieste' => RichiestaConsultazione::forAssociazione($id)->where('socio_id', $pagina->socio->id)->latest()->limit(20)->get()
                ->map(function (RichiestaConsultazione $r) use ($pagina): array {
                    // Degli altri che seguono lo stesso socio si vede solo a che punto è la richiesta
                    $mia = $pagina->scrittaDaMe($r->account_id, $r->da_tutore);

                    return ['richiesta' => $r, 'mia' => $mia, 'copia' => $mia && $r->copiaAperta($pagina->account === null) ? self::linkCopia($r, $pagina->account === null) : null];
                }),
        ]);
    }

    public function documento(Request $request, ?Associazione $associazione = null): BinaryFileResponse|StreamedResponse
    {
        $pagina = SocioInPagina::da($request);

        return Documento::forAssociazione($pagina->socio->associazione_id)->perSoci()->findOrFail((string) $request->route('documento'))->scarica();
    }

    public function verbale(Request $request, PdfVerbale $pdf, ?Associazione $associazione = null): Response
    {
        $pagina = SocioInPagina::da($request);

        return $pdf->scarica(Verbale::forAssociazione($pagina->socio->associazione_id)->perSoci()->findOrFail((string) $request->route('verbale')));
    }

    public function richiedi(Request $request, ?Associazione $associazione = null): RedirectResponse
    {
        $pagina = SocioInPagina::da($request);
        $impostazioni = $pagina->associazione()->impostazioni(ConsultazioneSettings::class);
        abort_unless($impostazioni->attiva, 404);
        $dati = $request->validate([
            'libro' => ['required', Rule::in(array_keys(RichiestaConsultazione::LIBRI))],
            'dettagli' => ['nullable', 'string', 'max:2000'],
        ], [], ['libro' => __('libro'), 'dettagli' => __('cosa ti serve')]);

        $richiesta = DB::transaction(function () use ($pagina, $dati, $impostazioni): ?RichiestaConsultazione {
            // Il blocco sul socio mette in fila i doppi clic
            Socio::query()->withoutGlobalScope('sede')->lockForUpdate()->findOrFail($pagina->socio->id);
            $aperte = RichiestaConsultazione::forAssociazione($pagina->socio->associazione_id)->where('socio_id', $pagina->socio->id)->whereNull('chiusa_il')->pluck('libro');
            if ($aperte->contains($dati['libro']) || $aperte->count() >= self::RICHIESTE_APERTE) {
                return null;
            }

            return RichiestaConsultazione::create($dati + [
                'associazione_id' => $pagina->socio->associazione_id,
                'socio_id' => $pagina->socio->id,
                'account_id' => $pagina->account?->id,
                'da_tutore' => $pagina->tutela !== null,
                'richiedente' => mb_substr($pagina->nome(), 0, 200),
                'entro_il' => $impostazioni->giorni_risposta === null ? null : now('Europe/Rome')->addDays($impostazioni->giorni_risposta)->toDateString(),
            ]);
        });

        if ($richiesta === null) {
            return redirect($pagina->rotta('documenti'))->with('warning', __('C\'è già una richiesta aperta: attendi la risposta della segreteria.'));
        }
        Notification::send(
            Utente::query()->where('associazione_id', $richiesta->associazione_id)->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get(),
            new ConsultazioneNotification($richiesta),
        );

        return redirect($pagina->rotta('documenti'))->with('success', __('Richiesta inviata: la segreteria ti risponderà qui e per email.'));
    }

    /** Copia a tempo di un verbale: il link vale solo per questo file e si ricontrolla a ogni apertura. */
    public function copia(Request $request, string $id, PdfVerbale $pdf): Response
    {
        $richiesta = RichiestaConsultazione::allTenants()->findOrFail($id);
        $verbale = $richiesta->verbale()->withoutGlobalScope('associazione')->first();
        abort_unless($verbale !== null && $richiesta->copiaAperta($request->query('da') === 'area-soci'), 404);

        return $pdf->scarica($verbale, sprintf(
            'Copia per %s, valida fino al %s. Uso personale: non si può diffondere.',
            $richiesta->richiedente,
            $richiesta->copia_scade_il?->timezone('Europe/Rome')->format('d/m/Y H:i'),
        ))->header('Cache-Control', 'private, no-store');
    }

    public static function linkCopia(RichiestaConsultazione $richiesta, bool $nellAreaSoci = false): string
    {
        return URL::temporarySignedRoute('consultazioni.copia', $richiesta->copia_scade_il ?? now(), ['id' => $richiesta->id] + ($nellAreaSoci ? ['da' => 'area-soci'] : []));
    }
}
