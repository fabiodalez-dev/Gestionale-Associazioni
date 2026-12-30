<?php

namespace App\Services\Registro;

use App\Models\Cessazione;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Utente;
use App\Notifications\Registro\RecessoNotification;
use App\Services\Soci\SocioActivityLogger;
use App\Services\VolontariTurni\RegistroVolontari;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Workflow delle cessazioni formali (f.15 del piano vita sociale).
 *
 * registra(): in transazione
 *  - scrive la riga nel registro cessazioni (tipo, data, motivo, delibera);
 *  - porta il socio allo stato coerente (Cessazione::STATO_SOCIO_PER_TIPO);
 *  - annulla le tessere ancora attive del socio;
 * poi (fail-safe, fuori transazione) traccia l'operazione nello storico
 * attività del socio. La cessazione alimenta il libro soci (f.13).
 */
class CessazioneService
{
    public const TIPO_ATTIVITA_STORICO = 'Cessazione';

    /**
     * Stati da cui è ammessa una cessazione formale: il socio non deve
     * essere una pre-iscrizione né già cessato.
     */
    public const STATI_AMMESSI = [
        Socio::STATO_ATTIVO,
        Socio::STATO_SOSPESO,
        Socio::STATO_TRASFERITO,
    ];

    public function __construct(private readonly SocioActivityLogger $activityLogger, private readonly RecessoOnline $recesso, private readonly RegistroVolontari $registro) {}

    /**
     * Chi è già cessato, per esempio da un'importazione o dalla sua scheda, ma
     * non è nel registro per questa uscita: la cessazione si può ancora scrivere.
     *
     * @param  Builder<Socio>  $query
     * @return Builder<Socio>
     */
    public static function registrabili(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereIn('stato', self::STATI_AMMESSI)
            ->orWhere(fn (Builder $c) => $c->whereIn('stato', [Socio::STATO_RADIATO, Socio::STATO_DECEDUTO])
                ->where(fn (Builder $m) => $m->where('cessazione_da_registrare', true)->orWhereDoesntHave('cessazioni'))));
    }

    /**
     * @param  array{tipo: string, data: string, motivo?: string|null, delibera_numero?: string|null, delibera_data?: string|null, recesso_id?: string|null, chiudi_registro?: bool}  $dati
     *
     * @throws CessazioneNonAmmessaException
     */
    public function registra(Socio $socio, Utente $utente, array $dati): Cessazione
    {
        if (! self::registrabili(Socio::query()->withoutGlobalScopes()->whereKey($socio->id))->exists()) {
            throw CessazioneNonAmmessaException::perStato($socio);
        }

        $nuovoStato = $socio->stato === Socio::STATO_DECEDUTO ? Socio::STATO_DECEDUTO : Cessazione::STATO_SOCIO_PER_TIPO[$dati['tipo']];

        $richieste = [];
        $cessazione = DB::transaction(function () use ($socio, $utente, $dati, $nuovoStato, &$richieste): Cessazione {
            $this->recesso->blocca($socio->id);
            $cessazione = Cessazione::create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'tipo' => $dati['tipo'],
                'data' => $dati['data'],
                'motivo' => $dati['motivo'] ?? null,
                'delibera_numero' => $dati['delibera_numero'] ?? null,
                'delibera_data' => $dati['delibera_data'] ?? null,
                'registrata_da' => $utente->id,
            ]);

            // Le dimissioni chieste online si chiudono con questa cessazione
            $richieste = $this->recesso->chiudi($cessazione, $dati['recesso_id'] ?? null);

            // Solo se chi registra l'ha scelto: chi esce può restare volontario (#381)
            if ($dati['chiudi_registro'] ?? false) {
                $this->registro->chiudi($socio, Carbon::parse($dati['data'])->toDateString());
            }

            // Tessere attive → annullate (f.15). UPDATE massiva, fuori
            // dall'hook del modello: anno_non_annullata va azzerata qui, così
            // le annullate escono dal vincolo unique socio/anno (issue #21)
            $socio->tessere()
                ->where('stato', Tessera::STATO_ATTIVA)
                ->update(['stato' => Tessera::STATO_ANNULLATA, 'anno_non_annullata' => null]);

            // Stato socio coerente con il tipo di cessazione
            $socio->forceFill(['stato' => $nuovoStato])->save();
            $socio->forceFill(['cessazione_da_registrare' => false])->saveQuietly();

            return $cessazione;
        });

        $this->activityLogger->log(
            $socio,
            self::TIPO_ATTIVITA_STORICO,
            sprintf(
                'Cessazione per %s registrata con decorrenza %s%s. Stato aggiornato a "%s", tessere attive annullate.',
                $dati['tipo'],
                Carbon::parse($dati['data'])->format('d/m/Y'),
                filled($dati['delibera_numero'] ?? null)
                    ? sprintf(' (delibera n. %s%s)', $dati['delibera_numero'], filled($dati['delibera_data'] ?? null) ? ' del '.Carbon::parse($dati['delibera_data'])->format('d/m/Y') : '')
                    : '',
                $nuovoStato
            ),
            [
                'cessazione_id' => $cessazione->id,
                'tipo' => $dati['tipo'],
                'motivo' => $dati['motivo'] ?? null,
            ]
        );

        if ($cessazione->tipo === Cessazione::TIPO_DIMISSIONI) {
            foreach ($richieste as $richiesta) {
                $this->recesso->avvisa($richiesta, RecessoNotification::REGISTRATA);
            }
        }

        return $cessazione;
    }
}
