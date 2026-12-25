<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Economia\PrimaNotaService;
use App\Settings\AsdFiscoSettings;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Categoria di movimento della prima nota (f.13 del piano "Gestione 2"):
 * seedata per tenant (es. Quote, Eventi, Donazioni, Utenze, ...),
 * tipizzata entrata/uscita.
 *
 * IVA (modalità ASD/SSD, issue #83): una categoria commerciale ha
 * un'aliquota (vuota = quella predefinita delle impostazioni fiscali)
 * oppure, con l'aliquota 0, un codice di esenzione; per le uscite anche la
 * percentuale di IVA detraibile. I movimenti ne copiano i valori al
 * salvataggio (IvaMovimento): cambiarli qui non riscrive quelli registrati.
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

    protected $table = 'categorie_movimento';

    /** @var array<string, mixed> */
    protected $attributes = [
        'natura' => AsdFiscoSettings::NATURA_ISTITUZIONALE,
        'detraibilita_iva' => 100,
        'natura_scelta' => false,
    ];

    protected $fillable = [
        'associazione_id',
        'nome',
        'tipo',
        // Natura fiscale (modalità ASD, fase 6): istituzionale di default
        'natura',
        // Falso finché la natura è solo quella di partenza
        'natura_scelta',
        // IVA delle categorie commerciali (modalità ASD)
        'aliquota_iva',
        'natura_iva',
        'detraibilita_iva',
        // Voce dei Modelli D ed E (VociRendiconto); vuota = da classificare
        'voce_rendiconto',
    ];

    protected function casts(): array
    {
        return [
            'aliquota_iva' => 'decimal:2',
            'detraibilita_iva' => 'integer',
            'natura_scelta' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // Passando da entrata a uscita lo stesso codice indica un'altra voce
        static::updating(function (CategoriaMovimento $categoria): void {
            if ($categoria->isDirty('tipo') && ! $categoria->isDirty('voce_rendiconto')) {
                $categoria->voce_rendiconto = null;
            }
        });
    }

    public function isCommerciale(): bool
    {
        return $this->natura === AsdFiscoSettings::NATURA_COMMERCIALE;
    }

    /** @api usato nella vista. Una commerciale l'ha scelta qualcuno: di partenza sono istituzionali. */
    public function naturaAssegnata(): bool
    {
        return $this->natura_scelta || $this->isCommerciale();
    }

    /**
     * Categoria usata dai movimenti automatici (quote, prenotazioni,
     * donazioni, compensi): nome e tipo non si cambiano e non si elimina,
     * altrimenti PrimaNotaService ne creerebbe un'altra al pagamento dopo.
     */
    public function isAutomatica(): bool
    {
        return in_array($this->nome, PrimaNotaService::CATEGORIE_AUTOMATICHE[$this->tipo] ?? [], true);
    }

    /**
     * Trattamento IVA della categoria: "Istituzionale", "IVA 22%" (con
     * l'aliquota predefinita se non ne ha una) o il codice di esenzione.
     */
    public function etichettaIva(float $aliquotaPredefinita): string
    {
        if (! $this->isCommerciale()) {
            return 'Istituzionale';
        }

        return Movimento::etichettaTrattamentoIva(
            $this->aliquota_iva !== null ? (float) $this->aliquota_iva : $aliquotaPredefinita,
            $this->natura_iva,
        );
    }

    /**
     * @return HasMany<Movimento, $this>
     */
    public function movimenti(): HasMany
    {
        return $this->hasMany(Movimento::class, 'categoria_id');
    }

    /**
     * @return HasMany<MovimentoRicorrente, $this>
     */
    public function ricorrenti(): HasMany
    {
        return $this->hasMany(MovimentoRicorrente::class, 'categoria_id');
    }
}
