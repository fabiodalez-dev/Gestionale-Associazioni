<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Evento;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\View\View;

/**
 * Home del mini-sito pubblico (/a/{slug}): hero brandizzato del tenant
 * + anteprima dei prossimi eventi pubblicati.
 */
class HomeController extends Controller
{
    public function show(Associazione $associazione): View
    {
        $prossimiEventi = Evento::query()
            ->where('associazione_id', $associazione->id)
            ->pubblicati()
            ->with('media')
            ->where('data_evento', '>=', OraItaliana::adesso())
            ->orderBy('data_evento')
            ->withExists(['tariffe' => fn (Builder $q) => $q->where('attiva', true)->where('extra', false)])
            ->limit(6)
            ->get();

        return view('pubblico.home', [
            'associazione' => $associazione,
            'prossimiEventi' => $prossimiEventi,
        ]);
    }
}
