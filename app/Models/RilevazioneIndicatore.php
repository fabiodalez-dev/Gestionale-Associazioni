<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Quanto si è fatto in una data. La nota resta dentro il gestionale: è testo libero e può nominare qualcuno. */
class RilevazioneIndicatore extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'progetti_rilevazioni';

    protected $fillable = ['associazione_id', 'indicatore_id', 'data', 'valore', 'nota'];

    /** @var list<string> */
    protected array $activityLogExcept = ['nota'];

    protected function casts(): array
    {
        return ['data' => 'date', 'valore' => 'decimal:2'];
    }

    /** @return BelongsTo<IndicatoreProgetto, $this> */
    public function indicatore(): BelongsTo
    {
        return $this->belongsTo(IndicatoreProgetto::class, 'indicatore_id');
    }
}
