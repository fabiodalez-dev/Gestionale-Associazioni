<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\ChiestaDaUnSocio;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un posto preso nell'auto di un'altra persona. */
class PostoAuto extends Model
{
    use BelongsToAssociazione;
    use ChiestaDaUnSocio;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'passaggi_auto_posti';

    protected $attributes = ['da_tutore' => false];

    protected $fillable = ['associazione_id', 'passaggio_id', 'socio_id', 'account_id', 'da_tutore', 'telefono'];

    /** @var list<string> */
    protected array $activityLogExcept = ['telefono'];

    protected function casts(): array
    {
        return ['da_tutore' => 'boolean'];
    }

    /** @return BelongsTo<PassaggioAuto, $this> */
    public function passaggio(): BelongsTo
    {
        return $this->belongsTo(PassaggioAuto::class, 'passaggio_id');
    }

    /** @return BelongsTo<Socio, $this> */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class);
    }
}
