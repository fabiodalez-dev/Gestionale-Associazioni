<?php

namespace App\Services\Integrita\Regole;

use App\Models\Prenotazione;
use App\Services\Integrita\RegolaIntegrita;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Prenotazioni ancora attive (o in lista d'attesa) su un evento nel cestino:
 * occupano posti e compaiono negli elenchi del socio. Riparazione: annullate,
 * solo se non hanno un movimento di prima nota (pagamento da gestire a mano).
 */
class PrenotazioniSuEventoEliminato implements RegolaIntegrita
{
    public const STATI_ATTIVI = [
        Prenotazione::STATO_CONFERMATA,
        Prenotazione::STATO_LISTA_ATTESA,
        Prenotazione::STATO_IN_ATTESA_PAGAMENTO,
        Prenotazione::STATO_IN_APPROVAZIONE,
        Prenotazione::STATO_ACCONTO_PAGATO,
    ];

    public function codice(): string
    {
        return 'prenotazioni-evento-eliminato';
    }

    public function titolo(): string
    {
        return 'Prenotazioni attive su eventi eliminati';
    }

    public function query(?string $associazioneId): Builder
    {
        return DB::table('prenotazioni')
            ->join('eventi', 'eventi.id', '=', 'prenotazioni.evento_id')
            ->whereNotNull('eventi.deleted_at')
            ->whereIn('prenotazioni.stato', self::STATI_ATTIVI)
            ->when($associazioneId !== null, fn ($q) => $q->where('prenotazioni.associazione_id', $associazioneId))
            ->select('prenotazioni.id', 'prenotazioni.associazione_id', 'prenotazioni.stato', 'eventi.titolo as evento')
            ->orderBy('prenotazioni.id');
    }

    public function descrivi(object $riga): string
    {
        return sprintf('Prenotazione %s sull\'evento eliminato «%s»', str_replace('_', ' ', (string) $riga->stato), (string) $riga->evento);
    }

    public function riparabile(): bool
    {
        return true;
    }

    public function ripara(string $associazioneId): int
    {
        $ids = $this->query($associazioneId)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('movimenti')
                ->where('movimenti.origine_type', (new Prenotazione)->getMorphClass())
                ->whereColumn('movimenti.origine_id', 'prenotazioni.id'))
            // Acconto o saldo già incassato
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('pagamenti_prenotazione')
                ->whereColumn('pagamenti_prenotazione.prenotazione_id', 'prenotazioni.id')->whereNotNull('pagamenti_prenotazione.pagato_at'))
            ->pluck('prenotazioni.id');

        // Salvataggio sul modello: l'estratto conto del socio storna l'addebito
        $prenotazioni = Prenotazione::query()->withoutGlobalScopes()->whereIn('id', $ids)->get();
        foreach ($prenotazioni as $prenotazione) {
            $prenotazione->forceFill([
                'stato' => Prenotazione::STATO_ANNULLATA,
                'annullata_at' => $prenotazione->annullata_at ?? now(),
            ])->save();
        }

        return $prenotazioni->count();
    }

    public function istruzioniManuali(): string
    {
        return 'Le prenotazioni con un pagamento registrato vanno annullate e rimborsate a mano dalla pagina dell\'evento (ripristinandolo dal cestino).';
    }
}
