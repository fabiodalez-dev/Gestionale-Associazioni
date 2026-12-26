<?php

namespace App\Plugin;

use App\Models\Socio;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Le persone spuntate nell'elenco dei soci, per chi ci aggiunge un pulsante.
 *
 * @api usata anche dai plugin
 */
class SociScelti
{
    /**
     * Tutti o nessuno: con un socio cancellato, di un'altra sede o di
     * un'altra associazione non parte niente.
     *
     * @return list<string> id dei soci
     */
    public static function daRichiesta(Request $request, int $massimo = 500): array
    {
        $scelti = $request->validate([
            'soci_ids' => ['required', 'array', 'min:1', 'max:'.$massimo],
            'soci_ids.*' => ['required', 'uuid', 'distinct'],
        ], ['soci_ids.required' => 'Scegli almeno un socio.'], ['soci_ids' => 'soci scelti'])['soci_ids'];

        // Gli scope lasciano solo i soci dell'associazione e delle sedi di chi preme
        $soci = Socio::query()->whereIn('id', $scelti)->pluck('id')->all();
        if (count($soci) !== count($scelti)) {
            throw ValidationException::withMessages(['soci_ids' => 'Alcuni soci scelti non ci sono più o non sono tra quelli che puoi vedere. Non è partito niente: ricarica la pagina e scegli di nuovo.']);
        }

        return $soci;
    }
}
