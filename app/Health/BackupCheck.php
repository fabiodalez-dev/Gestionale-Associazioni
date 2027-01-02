<?php

namespace App\Health;

use App\Models\EsecuzioneBackup;
use App\Services\Backup\ArchiviBackup;
use App\Services\Backup\FuoriServer\CopiaFuoriServer;
use App\Services\Backup\RegistroBackup;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Spatie\Health\Enums\Status;

/**
 * Backup (#333): errore se manca un archivio completo da più di tre giorni,
 * avviso se l'ultimo tentativo o la copia esterna non sono riusciti o se
 * l'archivio ha più di 48 ore. Il motivo dell'errore non si scrive: il
 * risultato esce dal server, e può contenere percorsi e indirizzi.
 */
class BackupCheck extends Check
{
    private const ORE = 48;

    public function run(): Result
    {
        if (! config('backup.pianificato_attivo')) {
            return (new Result(Status::skipped()))->shortSummary('Backup pianificato gestito esternamente.');
        }

        $archivi = app(ArchiviBackup::class);
        $ultimo = $archivi->ultimoCompleto();
        $risultato = Result::make()
            ->meta(['ultimo_completo' => $ultimo?->toIso8601String() ?? ''])
            ->shortSummary($ultimo?->timezone('Europe/Rome')->format('d/m/Y H:i') ?? 'nessuno');

        $manca = $archivi->avviso();
        if ($manca !== null) {
            return $risultato->failed($manca);
        }

        $avvisi = array_filter([
            $this->ultimoFallito() ? 'L\'ultimo backup non è riuscito.' : null,
            app(CopiaFuoriServer::class)->avviso(),
            $ultimo?->lt(now()->subHours(self::ORE)) === true ? 'L\'ultimo backup completo ha più di '.self::ORE.' ore.' : null,
        ]);

        return $avvisi === [] ? $risultato->ok() : $risultato->warning(implode(' ', $avvisi));
    }

    /**
     * Un fallimento conta se è iniziato dopo l'ultimo backup completo
     * riuscito: uno interrotto si chiude ore dopo, quando quello della notte
     * può essere già andato bene.
     */
    private function ultimoFallito(): bool
    {
        app(RegistroBackup::class)->chiudiInterrotti();
        $riuscito = EsecuzioneBackup::query()->completi()->where('stato', EsecuzioneBackup::RIUSCITO)->max('finito_il');

        return EsecuzioneBackup::query()->completi()->where('stato', EsecuzioneBackup::FALLITO)
            ->when($riuscito, fn (Builder $q) => $q->whereRaw('COALESCE(iniziato_il, finito_il) > ?', [$riuscito]))
            ->exists();
    }
}
