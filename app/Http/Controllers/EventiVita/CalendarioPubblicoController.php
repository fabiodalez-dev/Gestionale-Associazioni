<?php

namespace App\Http\Controllers\EventiVita;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Evento;
use App\Services\EventiVita\IcsService;
use App\Services\EventiVita\VitaSocialeService;
use App\Support\RitornoSito;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Calendario eventi del mini-sito pubblico (f.7): vista mensile dei soli
 * eventi PUBBLICATI, export .ics del singolo evento e feed calendario.ics
 * dell'intero tenant (nessun token: niente eventi riservati ai soci, come nel
 * feed RSS e nella sitemap).
 */
class CalendarioPubblicoController extends Controller
{
    public function __construct(protected IcsService $ics) {}

    /**
     * GET /a/{slug}/calendario — griglia mensile pubblica.
     */
    public function show(Request $request, Associazione $associazione): View
    {
        RitornoSito::ricorda($associazione, $request);
        $mese = CalendarioEventiController::risolviMese((string) $request->query('mese', ''));

        $eventi = Evento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblicati()
            ->whereBetween('data_evento', [
                $mese->copy()->startOfMonth(),
                $mese->copy()->endOfMonth(),
            ])
            ->orderBy('data_evento')
            ->get();

        return view('eventi-vita.pubblico.calendario', [
            'associazione' => $associazione,
            'mese' => $mese,
            'eventiPerGiorno' => VitaSocialeService::eventiPerGiorno($eventi),
            'settimane' => CalendarioEventiController::grigliaMese($mese),
            'mesePrecedente' => $mese->copy()->subMonth()->format('Y-m'),
            'meseSuccessivo' => $mese->copy()->addMonth()->format('Y-m'),
        ]);
    }

    /**
     * GET /a/{slug}/calendario.ics — feed iCalendar degli eventi aperti a
     * tutti (dagli ultimi 3 mesi in poi, per dare un feed stabile ai client
     * che si sincronizzano). Con il sito spento c'è solo se l'associazione lo
     * lascia aperto per il proprio sito.
     */
    public function feed(Associazione $associazione): Response
    {
        abort_unless($associazione->attiva && ($associazione->frontend_pubblico_attivo || $associazione->moduli()->calendario_aperto), 404);

        $eventi = Evento::query()
            ->withoutGlobalScope('sede')
            ->forAssociazione($associazione->id)
            ->pubblici()
            ->where('data_evento', '>=', now()->subMonths(3))
            ->orderBy('data_evento')
            ->get();

        return $this->rispostaIcs(
            $this->ics->calendario($eventi, $associazione),
            'calendario.ics',
            // Chi si iscrive lo rilegge da solo: non è un file da scaricare
            'inline',
            ['Cache-Control' => 'private, max-age=900'],
        );
    }

    /**
     * GET /a/{slug}/eventi/{evento}/evento.ics — .ics del singolo evento
     * pubblicato (404 uniforme per bozze/archiviati e altri tenant).
     */
    public function evento(Associazione $associazione, string $evento): Response
    {
        $evento = Evento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblicati()
            ->findOrFail($evento);

        return $this->rispostaIcs(
            $this->ics->evento($evento, $associazione),
            $this->ics->filename($evento)
        );
    }

    /** @param  array<string, string>  $intestazioni */
    protected function rispostaIcs(string $contenuto, string $filename, string $modo = 'attachment', array $intestazioni = []): Response
    {
        return response($contenuto, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => $modo.'; filename="'.$filename.'"',
        ] + $intestazioni);
    }
}
