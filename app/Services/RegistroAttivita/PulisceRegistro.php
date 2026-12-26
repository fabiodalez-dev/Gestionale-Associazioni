<?php

namespace App\Services\RegistroAttivita;

use App\Models\Associazione;
use App\Settings\RegistroSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Models\Activity;

/**
 * Pulizia del registro (comando activitylog:clean): ogni associazione ha la
 * sua durata; ciò che non è di nessuna segue quella del comando.
 */
class PulisceRegistro extends CleanActivityLogAction
{
    public function execute(int $maxAgeInDays, ?string $logName = null): int
    {
        $cancellate = 0;
        foreach (Associazione::query()->withoutGlobalScopes()->get() as $associazione) {
            $giorni = $associazione->impostazioni(RegistroSettings::class)->giorni;
            // Le righe vecchie non dicono di chi sono: conta solo se la durata è diversa da quella comune
            if ($giorni !== $maxAgeInDays) {
                $this->attribuisci($associazione->id, $this->getCutOffDate(min($giorni, $maxAgeInDays)));
            }
            $cancellate += $this->scadute($this->getCutOffDate($giorni), $logName)->where('associazione_id', $associazione->id)->delete();
        }

        return $cancellate + $this->scadute($this->getCutOffDate($maxAgeInDays), $logName)->whereNull('associazione_id')->delete();
    }

    /** Quante attività del registro perderebbe l'associazione con questa durata. */
    public function quante(string $associazioneId, int $giorni): int
    {
        $limite = $this->getCutOffDate($giorni);
        $quante = 0;
        foreach ($this->tipi($limite, fn (Builder $q) => $q->whereNull('associazione_id')->orWhere('associazione_id', $associazioneId)) as $classe) {
            if (! isset(TipiAttivita::ESCLUSI[$classe])) {
                $quante += $this->scadute($limite)->where('subject_type', $classe)
                    ->where(fn (Builder $q) => AssociazioneDellaRiga::filtra($q, $classe, $associazioneId))->count();
            }
        }

        return $quante;
    }

    /**
     * Prima di eliminare un'associazione: le righe vecchie non dicono di chi
     * sono, e senza saperlo non se ne andrebbero con lei.
     */
    public function preparaEliminazione(Associazione $associazione): void
    {
        $this->attribuisci($associazione->id, now()->addSecond()->toDateTimeString());
    }

    /** Scrive l'associazione nelle righe vecchie che si stanno per guardare. */
    private function attribuisci(string $associazioneId, string $limite): void
    {
        foreach ($this->tipi($limite, fn (Builder $q) => $q->whereNull('associazione_id')) as $classe) {
            $this->scadute($limite)->where('subject_type', $classe)->whereNull('associazione_id')
                ->where(fn (Builder $q) => AssociazioneDellaRiga::filtra($q, $classe, $associazioneId))
                ->toBase()->update(['associazione_id' => $associazioneId]);
        }
    }

    /**
     * @param  callable(Builder<Activity>): mixed  $dove
     * @return list<class-string<Model>> tipi presenti, tra quelli che il programma conosce ancora
     */
    private function tipi(string $limite, callable $dove): array
    {
        $noti = [...array_column(TipiAttivita::tutti(), 'classe'), ...array_keys(TipiAttivita::ESCLUSI)];

        return array_values(array_intersect(array_unique($noti), $this->scadute($limite)->where($dove)->distinct()->pluck('subject_type')->all()));
    }

    /** @return Builder<Activity> */
    private function scadute(string $limite, ?string $logName = null): Builder
    {
        return Activity::query()->where('created_at', '<', $limite)
            ->when($logName !== null, fn (Builder $q) => $q->where('log_name', $logName));
    }
}
