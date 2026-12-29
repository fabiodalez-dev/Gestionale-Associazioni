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
        'traduzioni',
    ];

    /**
     * Oggetto e testo in una lingua: la traduzione scritta dall'associazione,
     * poi quella del programma se il modello non è stato toccato, altrimenti
     * l'italiano. `lingua` dice quale è uscita.
     *
     * @return array{oggetto: string, corpo_html: string, lingua: string}
     */
    public function nella(string $lingua): array
    {
        $testo = $this->traduzioni[$lingua] ?? (DefaultEmailTemplates::intatto($this) ? DefaultEmailTemplates::tradotto($this->codice, $lingua) : null);

        return $testo === null
            ? ['oggetto' => (string) $this->oggetto, 'corpo_html' => (string) $this->corpo_html, 'lingua' => 'it']
            : ['oggetto' => $testo['oggetto'], 'corpo_html' => $testo['corpo_html'], 'lingua' => $lingua];
    }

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
            'traduzioni' => 'array',
        ];
    }
}
