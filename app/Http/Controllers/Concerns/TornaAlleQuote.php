<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Quota;
use App\Models\Socio;
use Illuminate\Http\RedirectResponse;

/**
 * Pagina a cui tornare dopo un'azione su una quota: l'elenco delle quote o,
 * se la richiesta parte dalla scheda del socio (`da=socio`), quella scheda.
 * L'indirizzo si costruisce qui: dal client arriva solo il valore `da`.
 */
trait TornaAlleQuote
{
    protected function tornaAlleQuote(Quota $quota): RedirectResponse
    {
        if ($this->dallaSchedaSocio()) {
            $socio = Socio::query()->find($quota->socio_id);
            if ($socio !== null && auth()->user()?->can('view', $socio)) {
                return redirect()->route('soci.show', ['socio' => $socio, 'tab' => 'quote-tessere']);
            }
        }

        return redirect()->route('quote.index');
    }

    protected function dallaSchedaSocio(): bool
    {
        return request()->input('da') === 'socio';
    }
}
