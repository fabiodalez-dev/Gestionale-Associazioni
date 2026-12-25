<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Conto;
use App\Models\Donazione;
use App\Models\Giroconto;
use App\Models\IncassoOnline;
use App\Models\Movimento;
use App\Models\PagamentoCumulativo;
use App\Models\PagamentoPrenotazione;
use App\Models\PaymentGatewaySetting;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Services\Pagamenti\Gateways\PayPalGatewayInterface;
use App\Services\Pagamenti\Gateways\StripeGatewayInterface;
use App\Settings\CommissioniSettings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Commissioni e accrediti dei pagamenti online. In prima nota l'incasso resta
 * lordo; la commissione è un'uscita a parte e l'accredito in banca è un
 * giroconto, così il conto del gateway torna a zero quando ha versato tutto.
 */
class AccreditiOnline
{
    /** Dopo un mese la commissione non si chiede più: si ricava dall'accredito. */
    private const GIORNI_LETTURA = 30;

    public function __construct(
        private readonly PrimaNotaService $primaNota,
        private readonly StripeGatewayInterface $stripe,
        private readonly PayPalGatewayInterface $paypal,
    ) {}

    /** Segue gli incassi online già in prima nota, dalla data scelta in poi. */
    public function raccogli(Associazione $associazione): int
    {
        $regole = $associazione->impostazioni(CommissioniSettings::class);
        if (! $regole->attive) {
            return 0;
        }
        $numero = 0;
        Movimento::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->where('tipo', Movimento::TIPO_ENTRATA)
            ->whereIn('origine_type', array_map(fn (string $m) => (new $m)->getMorphClass(), [Quota::class, Prenotazione::class, PagamentoPrenotazione::class, Donazione::class]))
            ->whereIn('metodo', array_keys(IncassoOnline::GATEWAY))->whereDate('data', '>=', $regole->dal)
            ->whereNotIn('id', IncassoOnline::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->select('movimento_id'))
            ->chunkById(200, function (Collection $movimenti) use (&$numero): void {
                foreach ($movimenti as $movimento) {
                    $origine = $movimento->origine()->withoutGlobalScopes()->first();
                    $transazione = $origine?->getAttribute($origine instanceof Donazione ? 'transaction_id' : 'gateway_transaction_id');
                    if (blank($transazione)) {
                        continue;
                    }
                    IncassoOnline::query()->withoutGlobalScopes()->createOrFirst(['movimento_id' => $movimento->id], [
                        'associazione_id' => $movimento->associazione_id,
                        'gateway' => $movimento->metodo,
                        'transazione' => $transazione,
                        'data' => $movimento->data,
                        'lordo' => $movimento->importo,
                    ]);
                    $numero++;
                }
            });

        return $numero;
    }

    /** Chiede ai gateway le commissioni che mancano. Satispay non le comunica. */
    public function leggi(Associazione $associazione): int
    {
        $config = PaymentGatewaySetting::forTenant($associazione->id);
        if ($config === null || ! $associazione->impostazioni(CommissioniSettings::class)->attive) {
            return 0;
        }
        $lette = 0;
        $mancanti = IncassoOnline::query()->withoutGlobalScopes()->where('associazione_id', $associazione->id)->whereNull('commissione')
            ->whereIn('gateway', ['stripe', 'paypal'])->where('created_at', '>=', now()->subDays(self::GIORNI_LETTURA))->orderBy('created_at')->limit(200)->get();
        $delleTransazioni = [];
        foreach ($mancanti as $incasso) {
            $chiave = $incasso->gateway.'|'.$incasso->transazione;
            if (! array_key_exists($chiave, $delleTransazioni)) {
                $delleTransazioni[$chiave] = $incasso->gateway === 'stripe'
                    ? $this->stripe->commissione($config, $incasso->transazione)
                    : $this->paypal->commissione($config, $incasso->transazione);
            }
            $commissione = $this->parte($incasso, $delleTransazioni[$chiave]);
            if ($commissione !== null && $commissione >= 0 && $commissione <= (float) $incasso->lordo) {
                $this->registra($incasso, $commissione);
                $lette++;
            }
        }

        return $lette;
    }

    /**
     * La commissione è della transazione: se con quella si sono pagate più
     * quote, ogni incasso ne prende la parte in proporzione al suo importo.
     * Le parti finite fra i pagamenti da verificare non sono in prima nota, e
     * nemmeno la loro commissione.
     */
    private function parte(IncassoOnline $incasso, ?float $commissione): ?float
    {
        $unico = $commissione === null ? null : PagamentoCumulativo::allTenants()->with('righe')->where('associazione_id', $incasso->associazione_id)
            ->where('gateway', $incasso->gateway)->where('gateway_transaction_id', $incasso->transazione)->first();
        if ($unico === null || $commissione > (float) $unico->importo) {
            return $commissione;
        }
        $centesimi = $unico->ripartisci((int) round($commissione * 100))[(string) $incasso->movimento()->withoutGlobalScopes()->value('origine_id')] ?? null;

        return $centesimi === null ? null : $centesimi / 100;
    }

    /**
     * Incassi non ancora arrivati in banca, delle sole sedi di chi guarda.
     *
     * @return Collection<int, IncassoOnline>
     */
    public function daAccreditare(): Collection
    {
        return IncassoOnline::query()->with('movimento.conto')->whereHas('movimento')->whereNull('giroconto_id')->orderBy('data')->orderBy('id')->get();
    }

    /**
     * Abbina un accredito in banca agli incassi che lo compongono. Se di
     * qualcuno manca la commissione, è la differenza fra lordo e versato.
     *
     * @param  list<string>  $ids
     * @param  array{data: string, importo: string, trattenuto?: string|null, residuo?: string|null}  $dati
     */
    public function accredita(Conto $da, Conto $a, array $ids, array $dati, string $utenteId): void
    {
        DB::transaction(function () use ($da, $a, $ids, $dati, $utenteId): void {
            IncassoOnline::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $incassi = $this->daAccreditare()->whereIn('id', $ids)->filter(fn (IncassoOnline $i) => $i->movimento?->conto_id === $da->id)->values();
            if ($incassi->count() !== count($ids) || $incassi->pluck('gateway')->unique()->count() !== 1) {
                throw ValidationException::withMessages(['incassi' => 'Scegli incassi dello stesso gateway, ancora da accreditare.']);
            }
            if ($incassi->max(fn (IncassoOnline $i) => $i->data->toDateString()) > $dati['data']) {
                throw ValidationException::withMessages(['data' => 'L\'accredito è precedente a uno degli incassi scelti.']);
            }
            $centesimi = fn (string|float|null $importo): int => (int) round((float) $importo * 100);
            $lordo = $incassi->sum(fn (IncassoOnline $i) => $centesimi($i->lordo));
            $note = $incassi->sum(fn (IncassoOnline $i) => $centesimi($i->commissione));
            $mancanti = $incassi->whereNull('commissione')->values();
            $resto = $lordo - $note - $centesimi($dati['trattenuto'] ?? 0) + $centesimi($dati['residuo'] ?? 0) - $centesimi($dati['importo']);
            $lordoMancanti = $mancanti->sum(fn (IncassoOnline $i) => $centesimi($i->lordo));
            // Oltre il 10% più 50 centesimi a pagamento non è una commissione: manca o avanza un incasso
            if ($resto < 0 || $resto > $lordoMancanti * 0.1 + $mancanti->count() * 50 || $resto > $lordoMancanti || ($mancanti->isEmpty() && $resto !== 0)) {
                throw ValidationException::withMessages(['importo' => 'L\'importo non torna: gli incassi scelti fanno '.number_format($lordo / 100, 2, ',', '.').' €, le commissioni note '.number_format($note / 100, 2, ',', '.').' €. Controlla la scelta e gli eventuali rimborsi trattenuti.']);
            }
            foreach ($mancanti as $indice => $incasso) {
                // Divisa in proporzione al lordo; l'ultimo prende il centesimo che avanza
                $parte = $indice === $mancanti->count() - 1 ? $resto : min($resto, intdiv($resto * $centesimi($incasso->lordo), max(1, $lordoMancanti)));
                $resto -= $parte;
                $lordoMancanti -= $centesimi($incasso->lordo);
                $this->registra($incasso, $parte / 100, ricavata: true);
            }
            $giroconto = Giroconti::registra($da, $a, [
                'data' => $dati['data'],
                'importo' => $dati['importo'],
                'descrizione' => 'Accredito '.IncassoOnline::GATEWAY[$incassi->firstOrFail()->gateway].', '.($incassi->count() === 1 ? 'un incasso' : $incassi->count().' incassi'),
            ], $utenteId);
            IncassoOnline::query()->whereKey($ids)->update(['giroconto_id' => $giroconto->id]);
        });
    }

    /**
     * Da chiamare prima di eliminare il giroconto di un accredito: le
     * commissioni ricavate da quell'importo si tolgono, così si può rifare con
     * l'importo giusto. Quelle comunicate dal gateway restano.
     */
    public function scollega(Giroconto $giroconto): void
    {
        IncassoOnline::query()->withoutGlobalScopes()->where('giroconto_id', $giroconto->id)->where('commissione_ricavata', true)->lockForUpdate()->get()
            ->each(function (IncassoOnline $incasso): void {
                $this->primaNota->annullaDocumento($incasso);
                $incasso->update(['commissione' => null, 'commissione_ricavata' => false]);
            });
    }

    /** L'incasso passa su un altro conto: la sua commissione lo segue. */
    public function sposta(Movimento $movimento): void
    {
        $incasso = IncassoOnline::query()->withoutGlobalScopes()->where('movimento_id', $movimento->id)->first();
        if ($incasso !== null) {
            Movimento::allTenants()->where('origine_type', $incasso->getMorphClass())->where('origine_id', $incasso->id)
                ->get()->each->update(['conto_id' => $movimento->conto_id]);
        }
    }

    /** Scrive la commissione una volta sola, con la sua uscita sullo stesso conto dell'incasso. */
    private function registra(IncassoOnline $incasso, float $commissione, bool $ricavata = false): void
    {
        DB::transaction(function () use ($incasso, $commissione, $ricavata): void {
            $bloccato = IncassoOnline::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($incasso->id);
            if ($bloccato->commissione !== null) {
                return;
            }
            $bloccato->update(['commissione' => $commissione, 'commissione_ricavata' => $ricavata]);
            if ($commissione <= 0) {
                return;
            }
            $this->primaNota->registraDocumento($bloccato, [
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => $commissione,
                'data' => $bloccato->data->toDateString(),
                'pagamento_tardivo' => true,
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_COMMISSIONI, Movimento::TIPO_USCITA)?->id,
                'descrizione' => 'Commissione '.IncassoOnline::GATEWAY[$bloccato->gateway].' — '.$bloccato->movimento()->withoutGlobalScopes()->value('descrizione'),
                'metodo' => $bloccato->gateway,
                'conto_id' => $bloccato->movimento()->withoutGlobalScopes()->value('conto_id'),
            ]);
        });
    }
}
