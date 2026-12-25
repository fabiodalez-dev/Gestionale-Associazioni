<?php

namespace App\Services\Integrita\Regole;

use App\Models\Prenotazione;
use App\Services\Integrita\RegolaIntegrita;
use App\Services\Prenotazioni\PrenotazioneService;
use App\Support\OraItaliana;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Eventi non ancora iniziati con la lista d'attesa ferma mentre il primo in
 * coda entrerebbe nei posti liberi (per esempio dopo un aumento di capienza
 * o un annullamento finito male). La regola usa lo stesso FIFO stretto della
 * promozione: conta solo il primo della coda. Riparazione: la promozione
 * normale di PrenotazioneService, con le sue notifiche.
 */
class ListaAttesaPromuovibile implements RegolaIntegrita
{
    public function __construct(private readonly PrenotazioneService $prenotazioni) {}

    public function codice(): string
    {
        return 'lista-attesa-promuovibile';
    }

    public function titolo(): string
    {
        return 'Liste d\'attesa con posti liberi non promossi';
    }

    public function query(?string $associazioneId): Builder
    {
        $primoInCoda = DB::table('prenotazioni as coda')
            ->whereColumn('coda.evento_id', 'eventi.id')
            ->where('coda.stato', Prenotazione::STATO_LISTA_ATTESA)
            ->orderBy('coda.created_at')
            ->orderBy('coda.id')
            ->limit(1)
            ->select('coda.posti');

        $occupati = DB::table('prenotazioni as attive')
            ->whereColumn('attive.evento_id', 'eventi.id')
            ->whereIn('attive.stato', Prenotazione::STATI_ATTIVI)
            ->selectRaw('COALESCE(SUM(attive.posti), 0)');

        $eventi = DB::table('eventi')
            ->whereNull('eventi.deleted_at')
            ->whereNull('eventi.annullato_at')
            ->where('eventi.data_evento', '>=', OraItaliana::adesso())
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('prenotazioni as attesa')
                ->whereColumn('attesa.evento_id', 'eventi.id')
                ->where('attesa.stato', Prenotazione::STATO_LISTA_ATTESA))
            ->when($associazioneId !== null, fn ($q) => $q->where('eventi.associazione_id', $associazioneId))
            ->select('eventi.id', 'eventi.associazione_id', 'eventi.titolo', 'eventi.data_evento', 'eventi.capienza')
            ->selectSub($primoInCoda, 'posti_primo')
            ->selectSub($occupati, 'occupati');

        return DB::query()
            ->fromSub($eventi, 'eventi_in_attesa')
            ->where(fn ($q) => $q->whereNull('capienza')->orWhereRaw('capienza - occupati >= posti_primo'))
            ->orderBy('data_evento');
    }

    public function descrivi(object $riga): string
    {
        $liberi = $riga->capienza === null ? 'capienza illimitata' : ((int) $riga->capienza - (int) $riga->occupati).' posti liberi';

        return sprintf('«%s» del %s: %s, il primo in lista d\'attesa chiede %d posti', (string) $riga->titolo, substr((string) $riga->data_evento, 0, 10), $liberi, (int) $riga->posti_primo);
    }

    public function riparabile(): bool
    {
        return true;
    }

    public function ripara(string $associazioneId): int
    {
        $promosse = 0;

        foreach ($this->query($associazioneId)->pluck('id') as $eventoId) {
            $promosse += count($this->prenotazioni->promuoviListaAttesa((string) $eventoId));
        }

        return $promosse;
    }

    public function istruzioniManuali(): string
    {
        return 'Dalla pagina dell\'evento promuovi la lista d\'attesa.';
    }
}
