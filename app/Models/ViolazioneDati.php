<?php

namespace App\Models;

use App\Contracts\HaScadenze;
use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HaAllegati;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\HasMedia;

/**
 * Violazione di dati personali (art. 33 GDPR). Si registrano tutte, anche
 * quelle che non vanno notificate al Garante.
 */
class ViolazioneDati extends Model implements HaScadenze, HasMedia
{
    use BelongsToAssociazione;
    use HaAllegati;
    use HasDefaultActivityLog;
    use HasUuids;

    public const RISCHI = ['improbabile' => 'Improbabile: nessuna notifica', 'probabile' => 'Probabile: notifica al Garante', 'elevato' => 'Elevato: notifica al Garante e avviso agli interessati'];

    private const ORE_NOTIFICA = 72;

    protected $table = 'violazioni_dati';

    protected $fillable = [
        'associazione_id',
        'scoperta_il',
        'descrizione',
        'interessati_numero',
        'dati_coinvolti',
        'conseguenze',
        'misure',
        'rischio',
        'motivazione_rischio',
        'notificata_il',
        'interessati_avvisati_il',
    ];

    protected function casts(): array
    {
        return [
            'scoperta_il' => 'datetime',
            'interessati_numero' => 'integer',
            'notificata_il' => 'datetime',
            'interessati_avvisati_il' => 'date',
        ];
    }

    /** Termine per la notifica al Garante, null se non serve. */
    public function notificareEntro(): ?Carbon
    {
        return $this->rischio === 'improbabile' ? null : Carbon::instance($this->scoperta_il->copy()->addHours(self::ORE_NOTIFICA));
    }

    public static function scadenze(\DateTimeInterface $dal, \DateTimeInterface $al): array
    {
        return self::query()->whereNull('notificata_il')->where('rischio', '!=', 'improbabile')->get()
            ->filter(fn (self $v) => $v->notificareEntro()?->betweenIncluded(Carbon::parse($dal)->startOfDay(), Carbon::parse($al)->endOfDay()) ?? false)
            ->map(fn (self $v) => ['titolo' => 'Notifica al Garante di una violazione dei dati', 'dettaglio' => 'Entro le '.$v->notificareEntro()?->format('H:i'), 'data' => $v->notificareEntro(), 'url' => route('privacy-registri.index')])
            ->values()->all();
    }
}
