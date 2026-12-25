<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Models\Concerns\NelPerimetroSede;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Movimento che si ripete: affitto, utenze, canoni, contributi. A ogni data
 * nasce una proposta da registrare in prima nota (PropostaMovimento).
 */
class MovimentoRicorrente extends Model implements HaScadenze
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;
    use NelPerimetroSede;

    /** Sede vuota = di tutta l'associazione, visibile anche agli utenti limitati a una sede. */
    public const SEDE_FACOLTATIVA = true;

    public const CADENZE = [1 => 'Ogni mese', 2 => 'Ogni due mesi', 3 => 'Ogni tre mesi', 4 => 'Ogni quattro mesi', 6 => 'Ogni sei mesi', 12 => 'Ogni anno'];

    /** Date calcolate al massimo per voce: il periodo può arrivare dall'indirizzo della pagina. */
    private const MASSIMO_DATE = 120;

    protected $table = 'movimenti_ricorrenti';

    protected $attributes = ['attivo' => true, 'automatico' => false];

    protected $fillable = ['associazione_id', 'sede_id', 'tipo', 'descrizione', 'importo', 'categoria_id', 'natura', 'progetto_id', 'metodo', 'conto_id', 'ogni_mesi', 'giorno', 'prossima', 'fino_al', 'attivo', 'automatico'];

    protected function casts(): array
    {
        return ['importo' => 'decimal:2', 'ogni_mesi' => 'integer', 'giorno' => 'integer', 'prossima' => 'date', 'fino_al' => 'date', 'attivo' => 'boolean', 'automatico' => 'boolean'];
    }

    /** Data che segue: il 31 diventa 28 o 30 nei mesi corti e torna 31 appena può. */
    public function dopo(CarbonInterface $data): Carbon
    {
        $mese = Carbon::create($data->year, $data->month, 1)->addMonths($this->ogni_mesi);

        return $mese->setDay(min($this->giorno, $mese->daysInMonth));
    }

    /**
     * Prima data non ancora passata: quella salvata, o la prima utile se la
     * voce è rimasta sospesa.
     */
    public function prossimaUtile(): Carbon
    {
        $data = Carbon::parse($this->prossima);
        while (! $this->attivo && $data->toDateString() < now('Europe/Rome')->toDateString()) {
            $data = $this->dopo($data);
        }

        return $data;
    }

    public function finito(): bool
    {
        return $this->fino_al !== null && $this->prossima->gt($this->fino_al);
    }

    /**
     * Date ancora da proporre fra due giorni, estremi inclusi.
     *
     * @return list<Carbon>
     */
    public function dateFuture(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $date = [];
        $data = Carbon::parse($this->prossima);
        for ($i = 0; $this->attivo && $i < self::MASSIMO_DATE && $data->lte($al) && ($this->fino_al === null || $data->lte($this->fino_al)); $i++) {
            if ($data->gte($dal)) {
                $date[] = $data;
            }
            $data = $this->dopo($data);
        }

        return $date;
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        $voce = fn (self $r, string $titolo, CarbonInterface $data, string $url): array => [
            'titolo' => $titolo.$r->descrizione,
            'dettaglio' => ucfirst($r->tipo).', € '.number_format((float) $r->importo, 2, ',', '.'),
            'data' => $data,
            'url' => $url,
        ];
        $aperte = PropostaMovimento::query()->with('ricorrente')->daRegistrare()->whereDate('data', '>=', $dal)->whereDate('data', '<=', $al)->get()
            ->filter(fn (PropostaMovimento $p) => $p->ricorrente !== null)
            ->map(fn (PropostaMovimento $p) => $voce($p->ricorrente, 'Da registrare: ', $p->data, route('prima-nota.index')));
        $future = self::query()->where('attivo', true)->whereDate('prossima', '<=', $al)->get()
            ->flatMap(fn (self $r) => array_map(fn (Carbon $d) => $voce($r, '', $d, route('movimenti-ricorrenti.index')), $r->dateFuture($dal, $al)));

        return [...$aperte->all(), ...$future->all()];
    }

    /** @return BelongsTo<Sede, $this> */
    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    /** @return BelongsTo<CategoriaMovimento, $this> */
    public function categoria(): BelongsTo
    {
        return $this->belongsTo(CategoriaMovimento::class, 'categoria_id');
    }

    /** @return BelongsTo<Conto, $this> */
    public function conto(): BelongsTo
    {
        return $this->belongsTo(Conto::class, 'conto_id');
    }

    /** @return HasMany<PropostaMovimento, $this> */
    public function proposte(): HasMany
    {
        return $this->hasMany(PropostaMovimento::class, 'ricorrente_id');
    }
}
