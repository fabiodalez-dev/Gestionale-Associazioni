<?php

namespace App\Http\Controllers\Comunicazione;

use App\Http\Controllers\Controller;
use App\Models\Annuncio;
use App\Models\Associazione;
use App\Support\PaginaIncorporata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Sezione "Novità" del mini-sito pubblico (f.7 piano Gestione 2):
 * elenco paginato degli annunci pubblicati NON riservati ai soci.
 */
class NovitaPubblicheController extends Controller
{
    /** Annunci per pagina: il feed RSS lo usa per linkare la pagina giusta. */
    public const PER_PAGINA = 10;

    public function index(Request $request, Associazione $associazione): View|RedirectResponse
    {
        // Link stabile a una comunicazione (canale Telegram): porta alla pagina in cui si trova oggi
        $id = $request->query('annuncio');
        $annuncio = is_string($id) ? self::elenco($associazione)->whereKey($id)->first() : null;
        if ($annuncio !== null) {
            return redirect()->to(self::urlAnnuncio($associazione, $annuncio, self::elenco($associazione)->pluck('id')->flip()->all()));
        }

        return view('comunicazione.pubblico.novita', [
            'associazione' => $associazione,
            'annunci' => self::elenco($associazione)->paginate(self::PER_PAGINA)->appends(PaginaIncorporata::restaDentro($request, $associazione)),
        ]);
    }

    /**
     * Annunci pubblici nell'ordine della pagina (in evidenza prima, poi i
     * più recenti; l'id rende stabile l'ordine a parità di data).
     *
     * @return Builder<Annuncio>
     */
    public static function elenco(Associazione $associazione): Builder
    {
        return Annuncio::query()
            ->where('associazione_id', $associazione->id)
            ->pubblici()
            ->orderByDesc('in_evidenza')
            ->orderByDesc('pubblicato_dal')
            ->orderByDesc('id');
    }

    /**
     * URL della pagina Novità che contiene l'annuncio, con l'ancora.
     *
     * @param  array<int|string, int>  $posizioni  id annuncio => indice (da 0) nell'elenco
     */
    public static function urlAnnuncio(Associazione $associazione, Annuncio $annuncio, array $posizioni): string
    {
        $pagina = intdiv($posizioni[$annuncio->id] ?? 0, self::PER_PAGINA) + 1;
        $parametri = $pagina > 1 ? ['associazione' => $associazione->slug, 'page' => $pagina] : ['associazione' => $associazione->slug];

        return route('pubblico.novita', $parametri).'#annuncio-'.$annuncio->id;
    }
}
