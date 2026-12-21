<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\Email\DefaultEmailTemplates;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    protected $table = 'email_templates';

    protected $fillable = [
        'associazione_id',
        'codice',
        'nome',
        'oggetto',
        'corpo_html',
        'corpo_json',
        'default_hash',
        'attivo',
    ];

    /**
     * Il predefinito di questo template è cambiato rispetto a quello da cui
     * è nato, e il template è personalizzato (sincronizza() non l'ha
     * aggiornato): la pagina dei template propone il nuovo testo.
     */
    public function aggiornamentoDisponibile(): bool
    {
        $attuale = DefaultEmailTemplates::hashPredefinito($this->codice);

        return $attuale !== null
            && $this->default_hash !== null
            && $this->default_hash !== $attuale
            && DefaultEmailTemplates::hash($this) !== $attuale;
    }

    protected function casts(): array
    {
        return [
            'attivo' => 'boolean',
        ];
    }
}
