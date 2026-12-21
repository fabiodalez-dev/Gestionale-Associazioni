<?php

namespace App\Http\Controllers\Concerns;

use App\Services\Calendario\CalendarioAperture;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;

/**
 * Scadenze inserite a mano (#35): la data resta quella scelta, ma se cade
 * in un giorno chiuso compare un avviso non bloccante con il motivo e il
 * primo giorno aperto.
 */
trait AvvisaGiornoChiuso
{
    protected function avvisaSeGiornoChiuso(RedirectResponse $risposta, ?CarbonInterface $data, ?string $sedeId, ?string $associazioneId): RedirectResponse
    {
        if ($data === null) {
            return $risposta;
        }

        $calendario = app(CalendarioAperture::class);
        $motivo = $calendario->motivoChiusura($data, $sedeId, $associazioneId);
        if ($motivo === null) {
            return $risposta;
        }

        return $risposta->with('warning', sprintf(
            'La scadenza del %s cade in un giorno di chiusura (%s). La data è stata salvata così; il primo giorno aperto è %s.',
            $data->format('d/m/Y'),
            $motivo,
            $calendario->primoGiornoAperto($data, $sedeId, $associazioneId)->translatedFormat('l j F Y'),
        ));
    }
}
