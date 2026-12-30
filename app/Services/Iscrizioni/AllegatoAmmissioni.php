<?php

namespace App\Services\Iscrizioni;

use App\Models\Associazione;
use App\Models\CandidatoSeduta;
use App\Models\RichiestaIscrizione;
use App\Models\SedutaAmmissione;
use App\Models\Verbale;
use App\Services\ApiV1\WebhookInUscita;
use App\Services\Struttura\LogoAssociazione;
use App\Support\PerimetroSedi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** «Allegato al verbale: ammissione di nuovi soci», in PDF: bozza finché la delibera non è applicata a tutti. */
class AllegatoAmmissioni
{
    /** Proprietà del file che lo riconosce fra gli allegati del verbale. */
    private const PROPRIETA = 'seduta_ammissione';

    /** Proprietà del file: dentro ci sono i motivi dei rigetti. */
    private const CON_MOTIVI = 'con_motivi';

    public function __construct(private readonly SedutaAmmissioni $sedute) {}

    /** Il PDF elenca tutti i candidati: lo mette nel verbale solo chi gestisce le domande di tutta l'associazione. */
    public function consentito(): bool
    {
        return Gate::allows('gestisci', new RichiestaIscrizione) && ! PerimetroSedi::limitato();
    }

    public function pdf(SedutaAmmissione $seduta): string
    {
        $riunione = $seduta->riunione()->with(['verbale', 'partecipanti' => fn ($q) => $q->confermati()->orderBy('carica_ruolo'), 'partecipanti.socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed(), 'partecipanti.utente'])->firstOrFail();
        $associazione = Associazione::query()->findOrFail($seduta->associazione_id);
        $candidati = $this->sedute->candidati($seduta);

        return Pdf::loadView('iscrizioni.allegato-ammissioni-pdf', [
            'seduta' => $seduta,
            'riunione' => $riunione,
            'associazione' => $associazione,
            'candidati' => $candidati,
            'bozza' => ! $seduta->completa(),
            'motivi' => $associazione->iscrizioni()->seduta_motivo_rifiuto ? $this->motivi($candidati) : [],
            'conNascita' => $associazione->iscrizioni()->seduta_data_nascita,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4')->output();
    }

    /**
     * Motivi dei rigetti già applicati, per numero di riga. Si leggono dalla
     * domanda: se lì sono stati cancellati, non ci sono più nemmeno qui.
     *
     * @param  Collection<int, CandidatoSeduta>  $candidati
     * @return array<int, array{nome: string, motivo: string}>
     */
    private function motivi(Collection $candidati): array
    {
        $motivi = [];
        foreach ($candidati->values() as $i => $candidato) {
            $motivo = trim((string) $candidato->richiesta?->motivo_rifiuto);
            if ($candidato->applicato(CandidatoSeduta::RESPINTO) && $motivo !== '') {
                $motivi[$i + 1] = ['nome' => (string) $candidato->richiesta?->nomeCandidato(), 'motivo' => $motivo];
            }
        }

        return $motivi;
    }

    /**
     * L'allegato già nel verbale ha dati di domande respinte che sono stati
     * cancellati: rifarlo toglierebbe i motivi, o metterebbe un altro nome
     * (quello di chi ha compilato la domanda) accanto a «Respinto».
     */
    public function perderebbeDati(SedutaAmmissione $seduta, Verbale $verbale): bool
    {
        $allegati = $this->allegati($seduta, $verbale);
        if ($allegati->isEmpty()) {
            return false;
        }
        $candidati = $this->sedute->candidati($seduta);
        // Un rigetto ha sempre il motivo: se manca insieme ai dati del modulo, la domanda è stata svuotata
        if ($candidati->contains(fn (CandidatoSeduta $c): bool => $c->applicato(CandidatoSeduta::RESPINTO) && blank($c->richiesta?->dati_form) && blank($c->richiesta?->motivo_rifiuto))) {
            return true;
        }
        $scritti = (int) $allegati->max(fn (Media $m): int => (int) $m->getCustomProperty(self::CON_MOTIVI, 0));

        return Associazione::query()->findOrFail($seduta->associazione_id)->iscrizioni()->seduta_motivo_rifiuto
            && count($this->motivi($candidati)) < $scritti;
    }

    /** @return Collection<int, Media> */
    private function allegati(SedutaAmmissione $seduta, Verbale $verbale): Collection
    {
        return $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI, fn (Media $m): bool => $m->getCustomProperty(self::PROPRIETA) === $seduta->id);
    }

    public function nomeFile(SedutaAmmissione $seduta): string
    {
        $data = $seduta->riunione?->data_ora->format('Y-m-d');

        return ($seduta->completa() ? '' : 'bozza-').'allegato-ammissione-soci-'.$data.'.pdf';
    }

    /** Mette l'allegato fra quelli del verbale, al posto di quello di prima. */
    public function allega(SedutaAmmissione $seduta, Verbale $verbale, ?string $utenteId): void
    {
        $pdf = $this->pdf($seduta);
        $conMotivi = Associazione::query()->findOrFail($seduta->associazione_id)->iscrizioni()->seduta_motivo_rifiuto ? count($this->motivi($this->sedute->candidati($seduta))) : 0;
        DB::transaction(function () use ($seduta, $verbale, $utenteId, $pdf, $conMotivi): void {
            $verbale = Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            $vecchi = $this->allegati($seduta, $verbale);
            $verbale->addMediaFromString($pdf)
                ->usingName('Allegato ammissione soci')
                ->usingFileName(Str::random(40).'.pdf')
                ->withCustomProperties(['caricato_da' => $utenteId, 'nome_originale' => $this->nomeFile($seduta), self::PROPRIETA => $seduta->id, self::CON_MOTIVI => $conMotivi])
                ->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);
            $vecchi->each->delete();
            app(WebhookInUscita::class)->allegatiCambiati($verbale);
        });
    }
}
