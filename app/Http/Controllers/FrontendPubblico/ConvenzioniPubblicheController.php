<?php

namespace App\Http\Controllers\FrontendPubblico;

use App\Http\Controllers\Controller;
use App\Models\Associazione;
use App\Models\Convenzione;
use App\Support\PaginaIncorporata;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Convenzioni che l'associazione mostra sul sito.
 */
class ConvenzioniPubblicheController extends Controller
{
    public function __invoke(Request $request, Associazione $associazione): View
    {
        $convenzioni = Convenzione::allTenants()->where('associazione_id', $associazione->id)->where('sul_sito', true)->valide()->orderBy('nome')->get();
        // Nel sito dell'associazione una frase, non una pagina di errore
        abort_if($convenzioni->isEmpty() && PaginaIncorporata::origine($request) === null, 404);

        return view('pubblico.convenzioni', ['associazione' => $associazione, 'convenzioni' => $convenzioni]);
    }
}
