<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Convenzione;
use Illuminate\View\View;

/**
 * Convenzioni che l'associazione mostra sul sito.
 */
class ConvenzioniPubblicheController extends Controller
{
    public function __invoke(Associazione $associazione): View
    {
        $convenzioni = Convenzione::allTenants()->where('associazione_id', $associazione->id)->where('sul_sito', true)->valide()->orderBy('nome')->get();
        abort_if($convenzioni->isEmpty(), 404);

        return view('pubblico.convenzioni', ['associazione' => $associazione, 'convenzioni' => $convenzioni]);
    }
}
