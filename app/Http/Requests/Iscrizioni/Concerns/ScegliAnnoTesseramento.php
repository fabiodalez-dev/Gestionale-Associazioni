<?php

namespace App\Http\Requests\Iscrizioni\Concerns;

use App\Models\Associazione;
use App\Services\Iscrizioni\AnnoProssimo;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Validation\Rule;

/**
 * Anno di quota e tessera (#268): si sceglie solo se la delibera è di un anno
 * già finito, fra quello e l'anno in corso; oppure verso la fine dell'anno, fra
 * quello in corso e il prossimo (#286).
 */
trait ScegliAnnoTesseramento
{
    /** @return array<string, list<mixed>> */
    private function regoleAnno(): array
    {
        $annoSociale = AnnoSociale::delTenant();
        $inCorso = $annoSociale->inCorso();
        $dellaDelibera = $annoSociale->dellaDelibera($this->input('delibera_data'));
        $creaQuota = $this->boolean('genera_quota', true);

        return [
            // La pagina può essere stata aperta prima del cambio d'anno: senza la scelta non si decide da soli
            'anno_tesseramento' => ['nullable', Rule::requiredIf($dellaDelibera !== $inCorso && ($creaQuota || $this->boolean('genera_tessera'))), 'integer', Rule::in(array_filter([$dellaDelibera, $inCorso, $this->annoProssimo()]))],
            // Nell'anno in corso è facoltativa: senza, vale il termine dell'associazione (#286)
            'quota_scadenza' => [Rule::excludeIf(! $creaQuota), Rule::requiredIf((int) ($this->input('anno_tesseramento') ?? $inCorso) < $inCorso), 'nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Europe/Rome')->toDateString()],
        ];
    }

    /** @return array<string, string> */
    private function messaggiAnno(): array
    {
        return [
            'delibera_data.before_or_equal' => 'La data della delibera non può essere futura.',
            'anno_tesseramento.required' => 'La delibera è di un anno già finito: scegli per quale anno creare quota e tessera.',
            'anno_tesseramento.*' => $this->annoProssimo() === null ? 'Scegli fra l\'anno della delibera e quello in corso.' : 'Scegli fra l\'anno in corso e il prossimo.',
            'quota_scadenza.required' => 'Scrivi entro quando va pagata la quota.',
            'quota_scadenza.*' => 'La scadenza della quota deve essere una data da oggi in poi.',
        ];
    }

    /** L'anno dopo, se ora si può scegliere e la delibera è dell'anno in corso. */
    private function annoProssimo(): ?int
    {
        $annoSociale = AnnoSociale::delTenant();

        return $annoSociale->dellaDelibera($this->input('delibera_data')) === $annoSociale->inCorso()
            ? AnnoProssimo::sceglibile(Associazione::query()->find(session('associazione_id')))
            : null;
    }

    /** Anno scelto; quello in corso se non c'era niente da scegliere. */
    public function annoTesseramento(): int
    {
        return (int) ($this->validated('anno_tesseramento') ?? AnnoSociale::delTenant()->inCorso());
    }
}
