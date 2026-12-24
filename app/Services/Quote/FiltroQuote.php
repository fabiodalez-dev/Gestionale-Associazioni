<?php

namespace App\Services\Quote;

use App\Models\Quota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Filtri anno, stato e categoria dell'elenco delle quote: gli stessi nella
 * pagina delle quote, nella scheda del socio (#178) e nei due CSV.
 */
final readonly class FiltroQuote
{
    public const TUTTI = 'Tutti';

    public function __construct(
        public string $anno = self::TUTTI,
        public string $stato = self::TUTTI,
        public ?string $categoria = null,
    ) {}

    public static function daRichiesta(Request $request): self
    {
        $anno = $request->query('year');
        $stato = $request->query('status');
        $categoria = $request->query('categoria');

        return new self(
            is_string($anno) && $anno !== '' ? $anno : self::TUTTI,
            is_string($stato) && $stato !== '' ? $stato : self::TUTTI,
            is_string($categoria) && array_key_exists($categoria, Quota::CATEGORIE) ? $categoria : null,
        );
    }

    /** Anno scelto, null per tutti. */
    public function annoScelto(): ?int
    {
        return $this->anno === self::TUTTI ? null : (int) $this->anno;
    }

    public function attivo(): bool
    {
        return $this->anno !== self::TUTTI || $this->stato !== self::TUTTI || $this->categoria !== null;
    }

    /**
     * Anno e categoria, senza lo stato: è la base dei conteggi per stato.
     *
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function senzaStato(Builder $query): Builder
    {
        return $query
            ->when($this->annoScelto() !== null, fn (Builder $q) => $q->where('anno', $this->annoScelto()))
            ->when($this->categoria !== null, fn (Builder $q) => $q->where('categoria', $this->categoria));
    }

    /**
     * @param  Builder<Quota>  $query
     * @return Builder<Quota>
     */
    public function applica(Builder $query): Builder
    {
        return $this->senzaStato($query)->conStato($this->stato);
    }

    /**
     * Parametri per i link che conservano i filtri.
     *
     * @return array<string, string>
     */
    public function parametri(): array
    {
        return array_filter(['year' => $this->anno, 'status' => $this->stato, 'categoria' => $this->categoria]);
    }
}
