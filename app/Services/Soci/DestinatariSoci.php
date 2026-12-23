<?php

namespace App\Services\Soci;

use App\Models\IscrizioneCorso;
use App\Models\Socio;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Soci scelti nel riquadro soci._destinatari: tutti gli attivi, gli iscritti
 * a un corso o un elenco di numeri di tessera socio.
 */
class DestinatariSoci
{
    /**
     * @return Collection<int, Socio>
     *
     * @throws ValidationException
     */
    public function scelti(Request $request): Collection
    {
        $dati = $request->validate([
            'chi' => ['required', 'in:numeri,corso,tutti'],
            'numeri' => ['nullable', 'string', 'max:5000', 'required_if:chi,numeri'],
            'corso_id' => ['nullable', 'required_if:chi,corso', Rule::exists('corsi', 'id')->where('associazione_id', (string) session('associazione_id'))],
        ], ['numeri.required_if' => 'Scrivi almeno un numero socio.', 'corso_id.required_if' => 'Scegli il corso.']);

        $query = Socio::query()->where('stato', Socio::STATO_ATTIVO);
        if ($dati['chi'] === 'numeri') {
            $numeri = array_values(array_unique(preg_split('/[\s,;]+/', trim($dati['numeri'])) ?: []));
            $soci = Socio::query()->whereIn('numero_socio', $numeri)->get();
            $mancanti = array_diff($numeri, $soci->pluck('numero_socio')->map(strval(...))->all());
            if ($mancanti !== []) {
                throw ValidationException::withMessages(['numeri' => 'Numeri socio non trovati: '.implode(', ', array_slice($mancanti, 0, 10)).'.']);
            }

            return $soci;
        }
        if ($dati['chi'] === 'corso') {
            $query->whereIn('id', IscrizioneCorso::query()->where('corso_id', $dati['corso_id'])->where('stato', IscrizioneCorso::STATO_ATTIVA)->select('socio_id'));
        }
        $soci = $query->get();
        if ($soci->isEmpty()) {
            throw ValidationException::withMessages(['chi' => 'Nessun socio da questa scelta.']);
        }

        return $soci;
    }
}
