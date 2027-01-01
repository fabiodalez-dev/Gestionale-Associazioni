<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Services\Economia\EstrattoContoService;
use App\Services\Pagamenti\ConPagatore;
use App\Services\Pagamenti\Pagabile;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Acconto o saldo di una prenotazione. Esiste solo quando l'evento chiede
 * l'acconto: altrimenti la prenotazione si paga intera e resta senza righe.
 * Ha importo, transazione e ricevuta propri, così un secondo incasso dello
 * stesso acconto non può passare per il saldo.
 */
class PagamentoPrenotazione extends Model implements HaScadenze, Pagabile
{
    use BelongsToAssociazione;
    use ConPagatore;
    use HasUuids;

    public const ACCONTO = 'acconto';

    public const SALDO = 'saldo';

    protected $table = 'pagamenti_prenotazione';

    protected $attributes = ['rimborsabile' => true];

    protected $fillable = ['associazione_id', 'prenotazione_id', 'tipo', 'importo', 'entro', 'rimborsabile'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'entro' => 'date', 'rimborsabile' => 'boolean', 'pagato_at' => 'datetime', 'sollecitato_il' => 'date'];
    }

    protected static function booted(): void
    {
        static::saved(function (self $pagamento): void {
            if ($pagamento->wasChanged('pagato_at')) {
                app(EstrattoContoService::class)->sincronizzaPagamentoPrenotazione($pagamento);
            }
        });
    }

    /** @return BelongsTo<Prenotazione, $this> */
    public function prenotazione(): BelongsTo
    {
        return $this->belongsTo(Prenotazione::class, 'prenotazione_id');
    }

    public function inRitardo(): bool
    {
        return $this->pagato_at === null && $this->entro !== null && $this->entro->lt(OraItaliana::giorno());
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $saldi = self::query()->where('tipo', self::SALDO)->whereNull('pagato_at')
            ->whereDate('entro', '>=', $dal)->whereDate('entro', '<=', $al)
            // Passa dagli scope della prenotazione: ognuno vede gli eventi delle sue sedi. Di un evento eliminato non si chiede il saldo
            ->whereHas('prenotazione', fn ($q) => $q->where('stato', Prenotazione::STATO_ACCONTO_PAGATO)->whereHas('evento'))
            ->with(['prenotazione.evento', 'prenotazione.account'])->orderBy('entro')->get()
            ->map(fn (self $saldo) => [
                'titolo' => 'Saldo di '.$saldo->prenotazione?->nomePagante(),
                'dettaglio' => '€ '.number_format((float) $saldo->importo, 2, ',', '.').', '.($saldo->prenotazione->evento->titolo ?? 'evento'),
                'data' => $saldo->entro,
                'url' => route('eventi.prenotazioni.index', ['evento' => $saldo->prenotazione?->evento_id, 'stato' => Prenotazione::STATO_ACCONTO_PAGATO]),
                'importo' => (float) $saldo->importo,
            ]);
        // Acconti e pagamenti interi: passato il termine il posto si libera, quindi scaduti non ce ne sono
        $attese = Prenotazione::query()->where('stato', Prenotazione::STATO_IN_ATTESA_PAGAMENTO)->where('scadenza_pagamento_at', '>=', now())
            ->where('scadenza_pagamento_at', '>=', $dal)->where('scadenza_pagamento_at', '<=', $al)
            ->whereHas('evento')->with(['evento', 'account', 'socioTutelato', 'pagamenti'])->orderBy('scadenza_pagamento_at')->get()
            ->map(fn (Prenotazione $p) => [
                'titolo' => ($p->pagamentoDovuto() === null ? 'Pagamento di ' : 'Acconto di ').$p->nomePagante(),
                'dettaglio' => '€ '.number_format($p->importoDovuto(), 2, ',', '.').', '.($p->evento->titolo ?? 'evento'),
                'data' => $p->pagareEntro(),
                'url' => route('eventi.prenotazioni.index', ['evento' => $p->evento_id, 'stato' => Prenotazione::STATO_IN_ATTESA_PAGAMENTO]),
                'importo' => $p->importoDovuto(),
            ]);

        return array_values($saldi->concat($attese)->all());
    }

    public function getPagabileId(): string
    {
        return (string) $this->id;
    }

    public function getPagabileTipo(): string
    {
        return Pagabile::TIPO_PAGAMENTO_PRENOTAZIONE;
    }

    public function getAssociazioneId(): string
    {
        return (string) $this->associazione_id;
    }

    public function getImporto(): float
    {
        return (float) $this->importo;
    }

    public function getDescrizioneRiga(): string
    {
        return ucfirst($this->tipo).' - '.$this->prenotazione?->getDescrizioneRiga();
    }

    public function getEmailPagatore(): ?string
    {
        return $this->prenotazione?->getEmailPagatore();
    }
}
