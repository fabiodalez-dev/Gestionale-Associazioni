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

        return $this->aggiungiAvviso($risposta, sprintf(
            'La scadenza del %s cade in un giorno di chiusura (%s). La data è stata salvata così; il primo giorno aperto è %s.',
            $data->format('d/m/Y'),
            $motivo,
            $calendario->primoGiornoAperto($data, $sedeId, $associazioneId)->translatedFormat('l j F Y'),
        ));
    }

    /** Un avviso in più: quello già messo in questa risposta resta. */
    protected function aggiungiAvviso(RedirectResponse $risposta, string $avviso): RedirectResponse
    {
        // Solo quelli di questa richiesta, non quello della pagina precedente
        $prima = in_array('warning', (array) session('_flash.new', []), true) ? session('warning').' ' : '';

        return $risposta->with('warning', $prima.$avviso);
    }
}
