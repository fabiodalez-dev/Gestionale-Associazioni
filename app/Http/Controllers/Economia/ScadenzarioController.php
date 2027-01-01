<?php

namespace App\Http\Controllers\Economia;

use App\Http\Controllers\Controller;
use App\Models\Utente;
use App\Services\Economia\Scadenzario;
use App\Support\OraItaliana;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Scadenzario unificato (f.18 del piano "Gestione 2"): vista aggregata
 * (nessuna tabella nuova) di quote in scadenza non pagate, documenti
 * socio in scadenza, mandati cariche in scadenza e scadenze custom,
 * con filtri per tipo e range di date.
 *
 * Ogni sezione è inclusa solo se l'utente ha il permesso view del
 * modulo corrispondente (quote.view, documenti.view, soci.view,
 * scadenze.view); il super_admin vede tutto.
 */
class ScadenzarioController extends Controller
{
    public const FONTI = Scadenzario::FONTI;

    /** Range di default: da oggi a +90 giorni. */
    public const GIORNI_DEFAULT = 90;

    public function index(Request $request, Scadenzario $scadenzario): View
    {
        /** @var Utente $utente */
        $utente = $request->user();

        [$dal, $al] = $this->range($request);
        $tipo = in_array($request->query('tipo'), [...Scadenzario::TIPI, ...array_keys(self::FONTI)], true) ? (string) $request->query('tipo') : null;

        return view('economia.scadenzario.index', [
            'voci' => $scadenzario->voci($utente, $dal, $al, $tipo),
            'arretrati' => $scadenzario->arretrati($utente, $dal, $tipo),
            'dal' => $dal,
            'al' => $al,
            'filtroTipo' => $tipo,
            'badgeFonti' => array_map(fn (array $fonte) => $fonte[0], self::FONTI),
        ]);
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function range(Request $request): array
    {
        try {
            $dal = filled($request->query('dal'))
                ? Carbon::parse((string) $request->query('dal'))->startOfDay()
                : Carbon::instance(OraItaliana::oggi());
        } catch (\Throwable) {
            $dal = Carbon::instance(OraItaliana::oggi());
        }

        try {
            $al = filled($request->query('al'))
                ? Carbon::parse((string) $request->query('al'))->endOfDay()
                : Carbon::instance(OraItaliana::oggi())->addDays(self::GIORNI_DEFAULT)->endOfDay();
        } catch (\Throwable) {
            $al = Carbon::instance(OraItaliana::oggi())->addDays(self::GIORNI_DEFAULT)->endOfDay();
        }

        if ($dal->gt($al)) {
            [$dal, $al] = [$al->copy()->startOfDay(), $dal->copy()->endOfDay()];
        }

        return [$dal, $al];
    }
}
