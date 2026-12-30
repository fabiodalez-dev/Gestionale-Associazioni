<?php

namespace App\Console\Commands;

use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\PrenotazionePartecipante;
use App\Support\OraItaliana;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Toglie i contatti di emergenza una settimana dopo l'uscita, o appena la
 * prenotazione non vale più: sono di persone che non c'entrano con l'associazione.
 * Gli altri dati di chi partecipa seguono «Conservazione dei dati».
 */
class ContattiEmergenzaPulisci extends Command
{
    /** Giorni dopo la fine dell'evento, come per i passaggi in auto. */
    public const GIORNI_DOPO = 7;

    protected $signature = 'emergenza:pulisci';

    protected $description = 'Cancella i contatti di emergenza degli eventi finiti da una settimana';

    public function handle(): int
    {
        // Una scaduta no: un pagamento in ritardo la riconferma
        $limite = OraItaliana::adesso()->subDays(self::GIORNI_DOPO)->toDateTimeString();
        $finiti = Evento::query()->withoutGlobalScopes()->whereRaw('COALESCE(data_fine, data_evento) < ?', [$limite])->select('id');
        $prenotazioni = Prenotazione::query()->withoutGlobalScopes()
            ->where(fn (Builder $q) => $q->whereIn('evento_id', $finiti)->orWhere('stato', Prenotazione::STATO_ANNULLATA))
            ->select('id');
        $tolti = PrenotazionePartecipante::allTenants()
            ->where(fn (Builder $q) => $q->whereNotNull('emergenza_nome')->orWhereNotNull('emergenza_telefono'))
            ->whereIn('prenotazione_id', $prenotazioni)
            ->update(['emergenza_nome' => null, 'emergenza_telefono' => null]);
        $this->info('Contatti di emergenza cancellati: '.$tolti);

        return self::SUCCESS;
    }
}
