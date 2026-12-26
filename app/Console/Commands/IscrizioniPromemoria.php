<?php

namespace App\Console\Commands;

use App\Models\Associazione;
use App\Models\PromemoriaInviato;
use App\Models\RichiestaIscrizione;
use App\Models\Utente;
use App\Notifications\Iscrizioni\AvvisoIscrizioneNotification;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Notification;

/**
 * Avvisa gli amministratori quando mancano pochi giorni al termine per
 * decidere su una domanda di iscrizione. Un solo avviso per domanda
 * (promemoria_inviati), anche se il cron salta un giorno.
 */
class IscrizioniPromemoria extends Command
{
    public const GIORNI_PRIMA = 10;

    private const TIPO = 'termine_iscrizione';

    protected $signature = 'iscrizioni:promemoria';

    protected $description = 'Avvisa gli amministratori delle domande di iscrizione vicine al termine per decidere';

    public function handle(): int
    {
        $inviati = 0;

        foreach (Associazione::query()->where('attiva', true)->get() as $associazione) {
            $giorni = $associazione->iscrizioni()->giorni_decisione;
            if ($giorni === 0) {
                continue;
            }
            $richieste = RichiestaIscrizione::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->inAttesa()
                // Le domande già scadute da tempo (prima di questa funzione) non generano una raffica di email
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $sito) => $sito->whereNull('presentata_il')->whereBetween('created_at', [now()->subDays($giorni + 1), now()->subDays(max(0, $giorni - self::GIORNI_PRIMA))]))
                    ->orWhere(fn (Builder $carta) => $carta->whereDate('presentata_il', '>=', now('Europe/Rome')->subDays($giorni + 1)->toDateString())->whereDate('presentata_il', '<=', now('Europe/Rome')->subDays(max(0, $giorni - self::GIORNI_PRIMA))->toDateString())))
                ->whereNotIn('id', PromemoriaInviato::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('tipo', self::TIPO)->select('riferimento_id'))
                ->get();
            $destinatari = $richieste->isEmpty() ? collect() : Utente::query()->where('associazione_id', $associazione->id)
                ->where('ruolo', Utente::RUOLO_ADMIN_ASSOCIAZIONE)->where('attivo', true)->get();
            if ($destinatari->isEmpty()) {
                continue;
            }

            foreach ($richieste as $richiesta) {
                Notification::send($destinatari, new AvvisoIscrizioneNotification($richiesta, 'termine_iscrizione', 'Domanda di iscrizione da decidere', [
                    'La domanda di '.$richiesta->nomeRichiedente().' va decisa entro il '.$richiesta->decidereEntro($giorni)?->format('d/m/Y').'.',
                ], route('richieste-iscrizione.index'), 'Vai alle richieste'));
                PromemoriaInviato::create(['associazione_id' => $associazione->id, 'riferimento_id' => $richiesta->id, 'tipo' => self::TIPO, 'step' => self::GIORNI_PRIMA, 'inviato_at' => now()]);
                $inviati++;
            }
        }

        $this->info("Promemoria inviati: {$inviati}");

        return self::SUCCESS;
    }
}
