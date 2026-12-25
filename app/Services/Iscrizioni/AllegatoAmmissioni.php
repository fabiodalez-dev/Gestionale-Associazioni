<?php

namespace App\Services\Iscrizioni;

use App\Models\Associazione;
use App\Models\RichiestaIscrizione;
use App\Models\SedutaAmmissione;
use App\Models\Verbale;
use App\Services\Struttura\LogoAssociazione;
use App\Support\PerimetroSedi;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** «Allegato al verbale: ammissione di nuovi soci», in PDF: bozza finché la delibera non è applicata a tutti. */
class AllegatoAmmissioni
{
    /** Proprietà del file che lo riconosce fra gli allegati del verbale. */
    private const PROPRIETA = 'seduta_ammissione';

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

        return Pdf::loadView('iscrizioni.allegato-ammissioni-pdf', [
            'seduta' => $seduta,
            'riunione' => $riunione,
            'associazione' => $associazione,
            'candidati' => $this->sedute->candidati($seduta),
            'bozza' => ! $seduta->completa(),
            'conNascita' => $associazione->iscrizioni()->seduta_data_nascita,
            'logoImg' => app(LogoAssociazione::class)->imgPdf($associazione, 'height:50px; width:auto;'),
        ])->setOption('isRemoteEnabled', false)->setPaper('a4')->output();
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
        DB::transaction(function () use ($seduta, $verbale, $utenteId, $pdf): void {
            $verbale = Verbale::query()->lockForUpdate()->findOrFail($verbale->id);
            $vecchi = $verbale->getMedia(Verbale::COLLEZIONE_ALLEGATI, fn (Media $m): bool => $m->getCustomProperty(self::PROPRIETA) === $seduta->id);
            $verbale->addMediaFromString($pdf)
                ->usingName('Allegato ammissione soci')
                ->usingFileName(Str::random(40).'.pdf')
                ->withCustomProperties(['caricato_da' => $utenteId, 'nome_originale' => $this->nomeFile($seduta), self::PROPRIETA => $seduta->id])
                ->toMediaCollection(Verbale::COLLEZIONE_ALLEGATI);
            $vecchi->each->delete();
        });
    }
}
