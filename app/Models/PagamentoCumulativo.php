<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Services\Pagamenti\Pagabile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pagamento unico di più quote. L'importo è la somma delle righe, fermata
 * all'avvio: all'incasso ogni riga paga la sua quota, che conserva ricevuta e
 * movimento propri; ciò che non si può più accreditare va fra i pagamenti da
 * verificare.
 *
 * @property-read Collection<int, PagamentoCumulativoRiga> $righe
 */
class PagamentoCumulativo extends Model implements Pagabile
{
    use BelongsToAssociazione;
    use HasUuids;

    /** Le quote degli spazi hanno un termine di pagamento loro e restano fuori. */
    public const CATEGORIE = [Quota::CATEGORIA_ASSOCIATIVA, Quota::CATEGORIA_CORSO, Quota::CATEGORIA_CARNET, Quota::CATEGORIA_CENTRO_ESTIVO, Quota::CATEGORIA_ALTRO];

    protected $table = 'pagamenti_cumulativi';

    protected $fillable = ['associazione_id', 'account_id', 'socio_id', 'codice', 'importo', 'gateway', 'gateway_transaction_id', 'incassato_il', 'riepilogo_il'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'incassato_il' => 'datetime', 'riepilogo_il' => 'datetime'];
    }

    /** @return HasMany<PagamentoCumulativoRiga, $this> */
    public function righe(): HasMany
    {
        return $this->hasMany(PagamentoCumulativoRiga::class, 'pagamento_cumulativo_id')->orderBy('posizione');
    }

    /** @return BelongsTo<Associazione, $this> */
    public function associazione(): BelongsTo
    {
        return $this->belongsTo(Associazione::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }

    /**
     * Divide una somma (la commissione) fra le righe in proporzione al loro
     * importo. L'ultima prende i centesimi che avanzano: il totale torna sempre.
     *
     * @return array<string, int> id della quota => centesimi
     */
    public function ripartisci(int $centesimi): array
    {
        $parti = [];
        $resto = $centesimi;
        $daDividere = $this->righe->sum(fn (PagamentoCumulativoRiga $r): int => $r->centesimi());
        foreach ($this->righe as $riga) {
            $parte = $riga->centesimi() >= $daDividere ? $resto : intdiv($resto * $riga->centesimi(), $daDividere);
            $resto -= $parte;
            $daDividere -= $riga->centesimi();
            $parti[$riga->quota_id ?? $riga->id] = $parte;
        }

        return $parti;
    }

    public function getPagabileId(): string
    {
        return (string) $this->id;
    }

    public function getPagabileTipo(): string
    {
        return Pagabile::TIPO_CUMULATIVO;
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
        return ($this->associazione->nome ?? 'Associazione')." - {$this->righe->count()} quote (codice {$this->codice})";
    }

    public function getEmailPagatore(): ?string
    {
        $email = $this->account->email ?? $this->socio?->email;

        return filled($email) ? (string) $email : null;
    }

    public function getPagatoreAccountId(): ?string
    {
        return $this->account_id;
    }
}
