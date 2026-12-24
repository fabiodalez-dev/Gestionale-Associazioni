<?php

namespace App\Http\Controllers\Asd;

use App\Http\Controllers\Concerns\TornaAlleQuote;
use App\Http\Controllers\Controller;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Services\Asd\NotaFiscaleRicevuta;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Codice fiscale di chi ha pagato una quota (modalità ASD/SSD, issue #83),
 * quando la nota per la detrazione della ricevuta lo aspetta: il pagante
 * scritto all'incasso senza codice fiscale (es. uno zio) non è il tutore
 * della scheda e non c'era altro modo di completarlo.
 *
 * Si inserisce solo il codice fiscale: il nome è già nel testo della nota
 * composto all'emissione. Stesso permesso della modifica della quota; il
 * dato va sulla ricevuta e sulla quota (se il pagante è lo stesso) e resta
 * nel registro attività della ricevuta.
 */
class PaganteRicevutaController extends Controller
{
    use AuthorizesRequests;
    use TornaAlleQuote;

    public function __construct(private readonly NotaFiscaleRicevuta $fisco) {}

    public function edit(Quota $quota): View
    {
        $this->authorize('update', $quota);

        return view('asd.ricevute.pagante', ['quota' => $quota, 'ricevuta' => $this->ricevutaInAttesa($quota)]);
    }

    public function update(Request $request, Quota $quota): RedirectResponse
    {
        $this->authorize('update', $quota);
        $ricevuta = $this->ricevutaInAttesa($quota);

        $request->merge(['pagante_codice_fiscale' => strtoupper(trim((string) $request->input('pagante_codice_fiscale')))]);
        $cf = (string) $request->validate(
            ['pagante_codice_fiscale' => ['required', 'string', 'max:16', 'codice_fiscale']],
            [],
            ['pagante_codice_fiscale' => 'codice fiscale di chi ha pagato'],
        )['pagante_codice_fiscale'];

        DB::transaction(function () use ($ricevuta, $quota, $cf, $request): void {
            $bloccata = Ricevuta::query()->whereKey($ricevuta->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($this->fisco->attendeCodiceFiscalePagante($bloccata), 404);

            $bloccata->forceFill(['pagante_codice_fiscale' => $cf])->save();

            // Anche sulla quota, se il pagante è lo stesso e non ne ha uno
            if (blank($quota->pagante_codice_fiscale)
                && mb_strtolower(trim((string) $quota->pagante_nome)) === mb_strtolower(trim((string) $bloccata->pagante_nome))) {
                $quota->forceFill(['pagante_codice_fiscale' => $cf])->save();
            }

            activity()
                ->performedOn($bloccata)
                ->causedBy($request->user())
                ->withProperties(['pagante' => $bloccata->pagante_nome, 'codice_fiscale' => $cf])
                ->event('pagante_codice_fiscale')
                ->log("Codice fiscale di chi ha pagato inserito sulla ricevuta n. {$bloccata->numero_completo}");
        });

        $ricevuta->refresh();
        $mancanti = $this->fisco->completaDetrazione($ricevuta);
        $da = $this->dallaSchedaSocio() ? ['da' => 'socio'] : [];
        if ($mancanti !== []) {
            // Manca ancora altro: il download ripete l'avviso con cosa manca
            return redirect()->route('quote.ricevuta', ['quota' => $quota] + $da);
        }

        $socio = Socio::query()->find($ricevuta->socio_id ?? $quota->socio_id);

        return redirect()->to($socio !== null ? route('soci.show', ['socio' => $socio] + ($da !== [] ? ['tab' => 'quote-tessere'] : [])) : route('quote.index'))
            ->with('success', "Nota per la detrazione aggiunta alla ricevuta n. {$ricevuta->numero_completo}. "
                .'Una copia già inviata per email o scaricata prima non ha la nota: va mandata di nuovo.');
    }

    /**
     * Ricevuta della quota con la nota in attesa del codice fiscale del
     * pagante; 404 altrimenti (anche con la nota per la detrazione spenta).
     */
    private function ricevutaInAttesa(Quota $quota): Ricevuta
    {
        $associazione = $quota->associazione;
        abort_if($associazione === null || ! $associazione->asdFisco()->detrazione_attiva, 404);

        $ricevuta = Ricevuta::query()->where('quota_id', $quota->id)->first();
        abort_if($ricevuta === null || ! $this->fisco->attendeCodiceFiscalePagante($ricevuta), 404);

        return $ricevuta;
    }
}
