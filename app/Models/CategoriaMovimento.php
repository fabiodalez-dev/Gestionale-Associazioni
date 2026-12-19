<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Economia\PrimaNotaService;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Categoria di movimento della prima nota (f.13 del piano "Gestione 2"):
 * seedata per tenant (es. Quote, Eventi, Donazioni, Utenze, ...),
 * tipizzata entrata/uscita.
 *
 * Natura (#114): istituzionale (predefinita) o commerciale. Le commerciali
 * hanno un'aliquota IVA oppure, con aliquota 0, un codice di esenzione o non
 * imponibilità della fattura elettronica; per le uscite anche la percentuale
 * di IVA detraibile. I movimenti ne copiano i valori al salvataggio
 * (DatiFiscaliMovimento): cambiarli qui non riscrive i movimenti registrati.
 */
class CategoriaMovimento extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasFactory;
    use HasUuids;

    public const TIPO_ENTRATA = 'entrata';

    public const TIPO_USCITA = 'uscita';

    public const TIPI = [
        self::TIPO_ENTRATA,
        self::TIPO_USCITA,
    ];

    public const NATURA_ISTITUZIONALE = 'istituzionale';

    public const NATURA_COMMERCIALE = 'commerciale';

    public const NATURE = [
        self::NATURA_ISTITUZIONALE,
        self::NATURA_COMMERCIALE,
    ];

    /** Aliquote IVA ammesse; 0 vuole un codice di esenzione (NATURE_IVA). */
    public const ALIQUOTE_IVA = [22, 10, 5, 4, 0];

    /**
     * Sottoinsieme dei codici "Natura" della fattura elettronica utili a
     * un'associazione: le operazioni senza IVA più frequenti (esenti come le
     * prestazioni didattiche e sportive, escluse, non soggette, regime del
     * margine). Restano fuori le esportazioni (N3.x), l'inversione contabile
     * (N6.x, che un'imposta ce l'ha) e l'IVA assolta in un altro Stato UE (N7).
     *
     * @var array<string, string>
     */
    public const NATURE_IVA = [
        'N1' => 'N1 — Escluse ex art. 15 (es. rimborsi anticipati in nome e per conto)',
        'N2.1' => 'N2.1 — Non soggette (artt. da 7 a 7-septies)',
        'N2.2' => 'N2.2 — Non soggette, altri casi',
        'N3.6' => 'N3.6 — Non imponibili, altre operazioni',
        'N4' => 'N4 — Esenti (art. 10)',
        'N5' => 'N5 — Regime del margine',
    ];

    protected $table = 'categorie_movimento';

    protected $fillable = [
        'associazione_id',
        'nome',
        'tipo',
        'natura',
        'aliquota_iva',
        'natura_iva',
        'detraibilita_iva',
    ];

    protected $attributes = [
        'natura' => self::NATURA_ISTITUZIONALE,
        'detraibilita_iva' => 100,
    ];

    protected function casts(): array
    {
        return [
            'aliquota_iva' => 'decimal:2',
            'detraibilita_iva' => 'integer',
        ];
    }

    public function isCommerciale(): bool
    {
        return $this->natura === self::NATURA_COMMERCIALE;
    }

    /**
     * Categoria usata dai movimenti automatici (quote, prenotazioni,
     * donazioni): nome e tipo non si cambiano e non si elimina, altrimenti
     * PrimaNotaService ne creerebbe una nuova al pagamento successivo.
     */
    public function isAutomatica(): bool
    {
        return $this->tipo === self::TIPO_ENTRATA
            && in_array($this->nome, PrimaNotaService::CATEGORIE_AUTOMATICHE, true);
    }

    /**
     * Etichetta del trattamento IVA: "Istituzionale", "IVA 22%" o il codice
     * di esenzione. Usata dalle viste della prima nota e delle categorie.
     *
     * @api
     */
    public function etichettaIva(): string
    {
        return Movimento::etichettaTrattamentoIva($this->natura, $this->aliquota_iva, $this->natura_iva);
    }

    /**
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'categoria_id');
    }
}
