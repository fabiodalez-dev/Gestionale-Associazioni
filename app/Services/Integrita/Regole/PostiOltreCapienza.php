<?php

namespace App\Services\Integrita\Regole;

use App\Models\Prenotazione;
use App\Services\Integrita\RegolaIntegrita;
use App\Support\OraItaliana;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Eventi non ancora iniziati con più posti occupati (prenotazioni confermate
 * o riservate) della capienza. Succede quando un pagamento arriva dopo la
 * scadenza della prenotazione: l'incasso la riconferma anche in overbooking.
 * Non riparabile in automatico: alzare la capienza o annullare qualcuno è
 * una scelta dell'associazione. Gli eventi già passati non contano più.
 */
class PostiOltreCapienza implements RegolaIntegrita
{
    public function codice(): string
    {
        return 'posti-oltre-capienza';
    }

    public function titolo(): string
    {
        return 'Eventi con posti occupati oltre la capienza';
    }

    public function query(?string $associazioneId): Builder
    {
        $occupati = DB::table('prenotazioni')
            ->whereIn('stato', Prenotazione::STATI_ATTIVI)
            ->groupBy('evento_id')
            ->select('evento_id', DB::raw('SUM(posti) as occupati'));

        return DB::table('eventi')
            ->joinSub($occupati, 'occupazione', 'occupazione.evento_id', '=', 'eventi.id')
            ->whereNull('eventi.deleted_at')
            ->whereNotNull('eventi.capienza')
            ->where('eventi.data_evento', '>=', OraItaliana::adesso())
            ->whereColumn('occupazione.occupati', '>', 'eventi.capienza')
            ->when($associazioneId !== null, fn ($q) => $q->where('eventi.associazione_id', $associazioneId))
            ->select('eventi.id', 'eventi.associazione_id', 'eventi.titolo', 'eventi.data_evento', 'eventi.capienza', 'occupazione.occupati')
            ->orderBy('eventi.data_evento');
    }

    public function descrivi(object $riga): string
    {
        return sprintf('«%s» del %s: %d posti occupati su %d', (string) $riga->titolo, substr((string) $riga->data_evento, 0, 10), (int) $riga->occupati, (int) $riga->capienza);
    }

    public function riparabile(): bool
    {
        return false;
    }

    public function ripara(string $associazioneId): int
    {
        return 0;
    }

    public function istruzioniManuali(): string
    {
        return 'Dalla pagina dell\'evento aumenta la capienza oppure annulla le prenotazioni in eccesso (con il rimborso, se pagate).';
    }
}
