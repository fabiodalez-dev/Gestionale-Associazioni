<?php

namespace App\Models;

use App\Services\Backup\ArchiviBackup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/** Com'è andato un backup. Riguarda l'intera installazione, non una sola associazione. */
class EsecuzioneBackup extends Model
{
    use HasUuids;
    use MassPrunable;

    public const IN_CODA = 'in_coda';

    public const IN_CORSO = 'in_corso';

    public const RIUSCITO = 'riuscito';

    public const FALLITO = 'fallito';

    protected $table = 'esecuzioni_backup';

    protected $fillable = ['stato', 'file', 'errore', 'utente_id', 'iniziato_il', 'finito_il', 'copia_stato', 'copia_errore', 'copia_tentativi'];

    protected function casts(): array
    {
        return ['iniziato_il' => 'datetime', 'finito_il' => 'datetime'];
    }

    /**
     * Chiesti dalla pagina e non ancora finiti.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeInAttesa(Builder $query): Builder
    {
        return $query->whereIn('stato', [self::IN_CODA, self::IN_CORSO]);
    }

    /**
     * Quelli di tutto l'archivio: prima di un aggiornamento si salva il solo
     * database, che non dice com'è andato l'ultimo backup completo.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCompleti(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNull('file')->orWhere('file', 'not like', '%-'.ArchiviBackup::SOLO_DATABASE.'.zip'));
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(90));
    }
}
