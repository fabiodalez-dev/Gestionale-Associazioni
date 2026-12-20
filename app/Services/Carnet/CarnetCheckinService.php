<?php

namespace App\Services\Carnet;

use App\Models\Carnet;
use App\Models\CarnetIngresso;
use App\Models\Evento;
use App\Models\Socio;
use App\Services\Tessere\SocioNonAmmessoException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Ingresso scalato dal carnet al check-in con la tessera (issue #102), per
 * gli eventi che richiedono un carnet.
 *
 * Va chiamato dentro la transazione del check-in (CheckinTesseraService),
 * dopo la scrittura della partecipazione: se il socio non ha un carnet
 * valido l'eccezione annulla anche la partecipazione.
 *
 * Concorrenza: i carnet del socio vengono bloccati (SELECT … FOR UPDATE)
 * prima di leggere il registro, quindi due check-in dello stesso socio si
 * mettono in fila e il secondo trova l'ingresso già scalato. L'indice unico
 * evento + socio di carnet_ingressi e l'aggiornamento condizionato del
 * contatore restano come ultima difesa.
 */
class CarnetCheckinService
{
    /**
     * Scala un ingresso per il socio all'evento, oppure ritrova quello già
     * scalato (secondo check-in allo stesso evento: niente di nuovo).
     *
     * @return array{carnet: Carnet, scalato: bool}
     *
     * @throws SocioNonAmmessoException nessun carnet valido per l'evento
     */
    public function scala(Evento $evento, Socio $socio, ?string $operatoreId): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Il carnet si scala dentro la transazione del check-in.');
        }

        // Tutti i carnet del socio, anche fuori dal perimetro di sede
        // dell'operatore (come per le tessere), bloccati fino al commit
        /** @var Collection<int, Carnet> $carnet */
        $carnet = Carnet::withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->inOrdineDiUtilizzo()
            ->lockForUpdate()
            ->get();

        $giaScalato = $this->ingressoRegistrato($evento, $socio);
        if ($giaScalato !== null) {
            $usato = $carnet->firstWhere('id', $giaScalato->carnet_id);
            if ($usato !== null) {
                return ['carnet' => $usato, 'scalato' => false];
            }
        }

        $scelto = $carnet->first(fn (Carnet $c) => $c->isUtilizzabilePer($evento));

        if ($scelto === null) {
            throw new SocioNonAmmessoException(
                $this->motivoRifiuto($carnet, $evento),
                SocioNonAmmessoException::CARNET_NON_VALIDO,
                400,
                $socio,
            );
        }

        try {
            CarnetIngresso::create([
                'associazione_id' => $socio->associazione_id,
                'carnet_id' => $scelto->id,
                'evento_id' => $evento->id,
                'socio_id' => $socio->id,
                'usato_at' => now(),
                'operatore_id' => $operatoreId,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Ingresso registrato in parallelo da un'altra scansione
            $giaScalato = $this->ingressoRegistrato($evento, $socio);
            $usato = $giaScalato !== null
                ? Carnet::withoutGlobalScopes()->whereKey($giaScalato->carnet_id)->first()
                : null;

            if ($usato === null) {
                throw $e;
            }

            return ['carnet' => $usato, 'scalato' => false];
        }

        // Contatore aggiornato solo se resta un ingresso: con il lock è sempre
        // così, la condizione protegge da scritture fuori da questo servizio
        $aggiornati = Carnet::withoutGlobalScopes()
            ->whereKey($scelto->id)
            ->whereColumn('ingressi_usati', '<', 'ingressi_totali')
            ->increment('ingressi_usati');

        if ($aggiornati !== 1) {
            throw new SocioNonAmmessoException(
                'Carnet esaurito: nessun ingresso rimasto.',
                SocioNonAmmessoException::CARNET_NON_VALIDO,
                400,
                $socio,
            );
        }

        $scelto->ingressi_usati++;
        $scelto->syncOriginalAttribute('ingressi_usati');

        return ['carnet' => $scelto, 'scalato' => true];
    }

    /**
     * Testo per lo scanner: ingressi rimasti dopo il check-in.
     *
     * @param  array{carnet: Carnet, scalato: bool}  $esito
     */
    public static function messaggio(array $esito): string
    {
        $rimasti = $esito['carnet']->ingressiRimasti();
        $totali = $esito['carnet']->ingressi_totali;

        $restano = match ($rimasti) {
            0 => 'nessun ingresso rimasto',
            1 => 'resta 1 ingresso su '.$totali,
            default => 'restano '.$rimasti.' ingressi su '.$totali,
        };

        return $esito['scalato']
            ? 'Carnet: '.$restano.'.'
            : 'Carnet già scalato per questo evento: '.$restano.'.';
    }

    /**
     * Dati del carnet per la risposta JSON dello scanner.
     *
     * @param  array{carnet: Carnet, scalato: bool}  $esito
     * @return array{scalato: bool, ingressi_rimasti: int, ingressi_totali: int, data_scadenza: string|null}
     */
    public static function datiRisposta(array $esito): array
    {
        return [
            'scalato' => $esito['scalato'],
            'ingressi_rimasti' => $esito['carnet']->ingressiRimasti(),
            'ingressi_totali' => $esito['carnet']->ingressi_totali,
            'data_scadenza' => $esito['carnet']->data_scadenza?->toDateString(),
        ];
    }

    private function ingressoRegistrato(Evento $evento, Socio $socio): ?CarnetIngresso
    {
        return CarnetIngresso::withoutGlobalScopes()
            ->where('evento_id', $evento->id)
            ->where('socio_id', $socio->id)
            ->lockForUpdate()
            ->first();
    }

    /**
     * Motivo del rifiuto: nessun carnet per l'evento (o per la sua serie),
     * tutti scaduti, esauriti, oppure in parte scaduti e in parte esauriti.
     *
     * @param  Collection<int, Carnet>  $carnet
     */
    private function motivoRifiuto(Collection $carnet, Evento $evento): string
    {
        $perEvento = $carnet->filter(fn (Carnet $c) => $c->valePerEvento($evento));

        if ($perEvento->isEmpty()) {
            return $carnet->isEmpty()
                ? 'Serve un carnet: il socio non ne ha.'
                : 'Serve un carnet: quelli del socio valgono per un\'altra serie di eventi.';
        }

        if ($perEvento->every(fn (Carnet $c) => $c->isScaduto())) {
            return 'Carnet scaduto.';
        }

        if ($perEvento->contains(fn (Carnet $c) => $c->isScaduto())) {
            return 'Carnet esaurito o scaduto.';
        }

        return 'Carnet esaurito: nessun ingresso rimasto.';
    }
}
