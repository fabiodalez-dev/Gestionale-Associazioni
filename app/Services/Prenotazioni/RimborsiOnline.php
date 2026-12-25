<?php

namespace App\Services\Prenotazioni;

use App\Models\PaymentGatewaySetting;
use App\Models\RimborsoPrenotazione;
use App\Models\Utente;
use App\Services\Pagamenti\EsitoRimborso;
use App\Services\Pagamenti\Gateways\PayPalGateway;
use App\Services\Pagamenti\Gateways\RimborsaOnline;
use App\Services\Pagamenti\Gateways\SatispayGateway;
use App\Services\Pagamenti\Gateways\StripeGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Rimborsi degli eventi chiesti al gateway con cui si era pagato.
 *
 * Prima di chiamare il gateway il rimborso è già segnato «da verificare»: se
 * la risposta si perde, o il server si ferma, resta così e nessuno lo ripete
 * da solo. Le scritture si fanno quando il gateway conferma.
 */
class RimborsiOnline
{
    /** Stripe conserva la chiave di idempotenza almeno per un giorno. */
    private const ORE_CHIAVE = 24;

    /** Dopo due mesi un rimborso in sospeso si guarda nella dashboard. */
    private const GIORNI_CONTROLLO = 60;

    /** Se per tanti giorni il gateway non dice com'è finito, decide una persona. */
    private const GIORNI_ILLEGGIBILE = 7;

    public function __construct(
        private readonly RimborsiPrenotazioni $rimborsi,
        private readonly StripeGateway $stripe,
        private readonly PayPalGateway $paypal,
        private readonly SatispayGateway $satispay,
    ) {}

    /** @throws ValidationException */
    public function avvia(RimborsoPrenotazione $rimborso, Utente $utente): RimborsoPrenotazione
    {
        $config = PaymentGatewaySetting::forTenant($rimborso->associazione_id);
        $ripreso = false;
        $rimborso = DB::transaction(function () use ($rimborso, $config, $utente, &$ripreso): RimborsoPrenotazione {
            $bloccato = $this->blocca($rimborso);
            $gateway = $bloccato->gatewayOnline();
            if (! $bloccato->rimborsabileOnline() || $config === null || ! $config->puoRimborsare($gateway)) {
                throw ValidationException::withMessages(['rimborso' => 'Questo rimborso non si può chiedere online adesso: aggiorna la pagina.']);
            }
            // Dopo un esito incerto si ripete con la stessa chiave: se il primo
            // era partito, il gateway risponde con quello
            $ripreso = $bloccato->online_chiave !== null && $bloccato->online_avviato_at?->gt(now()->subHours(self::ORE_CHIAVE)) === true;
            $bloccato->update([
                'online_stato' => RimborsoPrenotazione::ONLINE_VERIFICA,
                'online_id' => null,
                'online_chiave' => $ripreso ? $bloccato->online_chiave : (string) Str::uuid(),
                'online_avviato_at' => now(),
                'online_messaggio' => null,
                'metodo' => $gateway,
                'chiuso_da' => $utente->id,
            ]);

            return $bloccato;
        });
        /** @var PaymentGatewaySetting $config */
        $esito = $this->gateway($rimborso)->rimborsa($config, $rimborso, $this->transazione($rimborso));
        if ($ripreso && $esito->stato === EsitoRimborso::RIFIUTATO) {
            // Un rifiuto adesso non dice niente della prima richiesta
            $esito = EsitoRimborso::incerto($esito->messaggio.' La prima richiesta resta da verificare.');
        }

        return $this->applica($rimborso, $esito);
    }

    /** Rilegge dal gateway com'è finito. Non chiede altro denaro. */
    public function controlla(RimborsoPrenotazione $rimborso): RimborsoPrenotazione
    {
        $config = PaymentGatewaySetting::forTenant($rimborso->associazione_id);
        $aperto = in_array($rimborso->online_stato, [RimborsoPrenotazione::ONLINE_IN_CORSO, RimborsoPrenotazione::ONLINE_VERIFICA], true);
        if ($rimborso->stato !== RimborsoPrenotazione::DA_FARE || ! $aperto) {
            return $rimborso;
        }
        if ($config === null || ! $config->haChiavi($rimborso->gatewayOnline())) {
            return $this->applica($rimborso, EsitoRimborso::incerto('Le chiavi per leggerlo da qui non ci sono più.'), true);
        }

        return $this->applica($rimborso, $this->gateway($rimborso)->statoRimborso($config, $rimborso, $this->transazione($rimborso)));
    }

    /**
     * Una persona ha guardato nella dashboard e il rimborso non c'è: si può
     * richiedere, o chiudere a mano.
     *
     * @throws ValidationException
     */
    public function nonPartito(RimborsoPrenotazione $rimborso, Utente $utente): void
    {
        DB::transaction(function () use ($rimborso, $utente): void {
            $bloccato = $this->blocca($rimborso);
            if ($bloccato->stato !== RimborsoPrenotazione::DA_FARE || $bloccato->online_stato !== RimborsoPrenotazione::ONLINE_VERIFICA || $bloccato->inMano()) {
                throw ValidationException::withMessages(['rimborso' => 'Aspetta qualche minuto e controlla di nuovo com\'è finito.']);
            }
            $bloccato->update([
                'online_stato' => RimborsoPrenotazione::ONLINE_RIFIUTATO,
                'online_messaggio' => 'Non partito, secondo il controllo di '.$utente->nome_completo.'.',
            ]);
        });
    }

    /** Aggiorna i rimborsi ancora in sospeso di tutte le associazioni. */
    public function controllaAperti(): int
    {
        $chiusi = 0;
        RimborsoPrenotazione::allTenants()->where('stato', RimborsoPrenotazione::DA_FARE)
            ->whereIn('online_stato', [RimborsoPrenotazione::ONLINE_IN_CORSO, RimborsoPrenotazione::ONLINE_VERIFICA])
            ->where('online_avviato_at', '<=', now()->subMinutes(2))
            // Uno in corso da più tempo si guarda ancora una volta, poi passa a una persona
            ->where(fn ($q) => $q->where('online_avviato_at', '>=', now()->subDays(self::GIORNI_CONTROLLO))->orWhere('online_stato', RimborsoPrenotazione::ONLINE_IN_CORSO))
            ->with([
                'prenotazione' => fn ($q) => $q->withoutGlobalScopes(),
                'pagamento' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->lazyById(100)->each(function (RimborsoPrenotazione $rimborso) use (&$chiusi): void {
                try {
                    $chiusi += $this->controlla($rimborso)->stato === RimborsoPrenotazione::FATTO ? 1 : 0;
                } catch (\Throwable $e) {
                    // Un rimborso non riuscito non ferma gli altri
                    report($e);
                }
            });

        return $chiusi;
    }

    /**
     * Prima si salva che cosa ha detto il gateway, poi si scrive in prima
     * nota: se la scrittura fallisce resta l'identificativo del rimborso, e il
     * controllo successivo la rifà.
     */
    private function applica(RimborsoPrenotazione $rimborso, EsitoRimborso $esito, bool $illeggibile = false): RimborsoPrenotazione
    {
        $aperto = true;
        $salvato = DB::transaction(function () use ($rimborso, $esito, $illeggibile, &$aperto): RimborsoPrenotazione {
            $bloccato = $this->blocca($rimborso);
            // Intanto un altro controllo, o una persona, lo ha già chiuso
            if ($bloccato->stato !== RimborsoPrenotazione::DA_FARE || $bloccato->online_chiave !== $rimborso->online_chiave) {
                $aperto = false;

                return $bloccato;
            }
            $da = fn (int $giorni): bool => $bloccato->online_avviato_at?->lt(now()->subDays($giorni)) === true;
            $bloccato->update([
                'online_stato' => match ($esito->stato) {
                    EsitoRimborso::FATTO => RimborsoPrenotazione::ONLINE_IN_CORSO,
                    EsitoRimborso::IN_CORSO => $da(self::GIORNI_CONTROLLO) ? RimborsoPrenotazione::ONLINE_VERIFICA : RimborsoPrenotazione::ONLINE_IN_CORSO,
                    EsitoRimborso::RIFIUTATO => RimborsoPrenotazione::ONLINE_RIFIUTATO,
                    default => $illeggibile || $da(self::GIORNI_ILLEGGIBILE) ? RimborsoPrenotazione::ONLINE_VERIFICA : $bloccato->online_stato,
                },
                'online_id' => $esito->id ?? $bloccato->online_id,
                // Dopo un rifiuto certo la prossima richiesta è nuova
                'online_chiave' => $esito->stato === EsitoRimborso::RIFIUTATO ? null : $bloccato->online_chiave,
                'online_messaggio' => match (true) {
                    $esito->stato === EsitoRimborso::FATTO => 'Il denaro è stato restituito, manca la scrittura in prima nota.',
                    $esito->messaggio === null => null,
                    default => Str::limit($esito->messaggio, 250, '…'),
                },
            ]);

            return $bloccato->refresh();
        });
        if (! $aperto || $esito->stato !== EsitoRimborso::FATTO) {
            return $salvato;
        }

        try {
            return DB::transaction(function () use ($salvato, $esito): RimborsoPrenotazione {
                $bloccato = $this->blocca($salvato);
                if ($bloccato->stato !== RimborsoPrenotazione::DA_FARE || $bloccato->online_chiave !== $salvato->online_chiave) {
                    return $bloccato;
                }
                $bloccato->update(['online_stato' => null, 'online_messaggio' => null]);
                $data = $esito->data ?? $bloccato->online_avviato_at?->copy()->setTimezone('Europe/Rome')->toDateString() ?? today()->toDateString();
                $this->rimborsi->segnaFatto($bloccato, $data, (string) $bloccato->metodo, null, $bloccato->chiusoDa()->withoutGlobalScopes()->first());

                return $bloccato->refresh();
            }, 3);
        } catch (\Throwable $e) {
            report($e);

            return $salvato;
        }
    }

    private function blocca(RimborsoPrenotazione $rimborso): RimborsoPrenotazione
    {
        return RimborsoPrenotazione::query()->withoutGlobalScopes()->lockForUpdate()
            ->with(['prenotazione' => fn ($q) => $q->withoutGlobalScopes(), 'pagamento' => fn ($q) => $q->withoutGlobalScopes()])
            ->findOrFail($rimborso->id);
    }

    private function transazione(RimborsoPrenotazione $rimborso): string
    {
        return (string) $rimborso->versamento()?->gateway_transaction_id;
    }

    private function gateway(RimborsoPrenotazione $rimborso): RimborsaOnline
    {
        return match ($rimborso->gatewayOnline()) {
            'stripe' => $this->stripe,
            'paypal' => $this->paypal,
            'satispay' => $this->satispay,
            default => throw new \LogicException('Rimborso senza un gateway'),
        };
    }
}
