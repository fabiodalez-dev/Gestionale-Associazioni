<?php

namespace App\Services\Iscrizioni;

use App\Models\RichiestaIscrizione;
use App\Models\Socio;
use App\Models\Utente;
use App\Services\Soci\SocioActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Domande presentate su carta o di persona (#260): la segreteria ha già
 * inserito la scheda «In Attesa» e qui nasce la domanda collegata, che poi
 * segue la strada di quelle arrivate dal sito.
 */
class DomandeCartacee
{
    public function __construct(private readonly SocioActivityLogger $storico) {}

    /** @return Builder<Socio> schede «In Attesa» che non hanno ancora una domanda da decidere */
    public function schede(): Builder
    {
        return Socio::query()->where('stato', Socio::STATO_IN_ATTESA)
            ->whereDoesntHave('domandeIscrizione', fn (Builder $q) => $q->where('stato', RichiestaIscrizione::STATO_IN_ATTESA));
    }

    /**
     * @param  array<string, string>  $date  scheda => data scritta sul foglio
     * @return int domande registrate
     */
    public function registra(array $date, Utente $utente): int
    {
        return DB::transaction(function () use ($date, $utente): int {
            // Il blocco sulle schede ferma il doppio clic; lo stato si rilegge dopo
            Socio::query()->whereKey(array_keys($date))->lockForUpdate()->pluck('id');
            $schede = $this->schede()->whereKey(array_keys($date))->get();
            foreach ($schede as $socio) {
                RichiestaIscrizione::create([
                    'associazione_id' => $socio->associazione_id,
                    'socio_id' => $socio->id,
                    'stato' => RichiestaIscrizione::STATO_IN_ATTESA,
                    'presentata_il' => $date[$socio->id],
                    'dati_form' => self::dati($socio),
                ]);
                $this->storico->log($socio, SocioActivityLogger::TIPO_ISCRIZIONE, sprintf('Domanda di iscrizione su carta del %s, registrata da %s.', Carbon::parse($date[$socio->id])->format('d/m/Y'), $utente->nome_completo));
            }

            return $schede->count();
        });
    }

    /** Toglie una domanda registrata per errore: la scheda resta «In Attesa». */
    public function togli(RichiestaIscrizione $richiesta): bool
    {
        return DB::transaction(function () use ($richiesta): bool {
            $richiesta = RichiestaIscrizione::query()->lockForUpdate()->findOrFail($richiesta->id);
            if (! $richiesta->isCartacea() || ! $richiesta->isInAttesa() || $richiesta->sedute()->exists()) {
                return false;
            }

            return (bool) $richiesta->delete();
        });
    }

    /**
     * Quello che serve a riconoscere la domanda se la scheda non c'è più.
     *
     * @return array<string, string>
     */
    public static function dati(Socio $socio): array
    {
        return array_filter([
            'nome' => $socio->nome,
            'cognome' => $socio->cognome,
            'email' => $socio->email,
            'data_nascita' => $socio->data_nascita?->toDateString(),
        ], fn (?string $valore): bool => filled($valore));
    }
}
