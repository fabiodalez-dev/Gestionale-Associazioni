<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Segnalazione riservata, anche anonima. Testo, contatto, risposta e note sono
 * cifrati; non finisce nel registro delle modifiche. Chi segnala la segue con
 * un codice, di cui si conserva solo l'impronta.
 */
class SegnalazioneSafeguarding extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const STATI = ['nuova' => 'Nuova', 'in_corso' => 'In corso', 'chiusa' => 'Chiusa'];

    protected $table = 'segnalazioni_safeguarding';

    protected $attributes = [
        'stato' => 'nuova',
    ];

    protected $fillable = [
        'associazione_id',
        'responsabile_id',
        'codice',
        'testo',
        'contatto',
        'stato',
        'risposta',
        'note',
        'chiusa_il',
    ];

    protected function casts(): array
    {
        return [
            'testo' => 'encrypted',
            'contatto' => 'encrypted',
            'risposta' => 'encrypted',
            'note' => 'encrypted',
            'chiusa_il' => 'datetime',
        ];
    }

    /**
     * Responsabile a cui è stata inviata: la legge solo il suo utente.
     *
     * @return BelongsTo<ResponsabileSafeguarding, $this>
     */
    public function responsabile(): BelongsTo
    {
        return $this->belongsTo(ResponsabileSafeguarding::class, 'responsabile_id');
    }

    public static function impronta(string $codice): string
    {
        return hash('sha256', strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $codice)));
    }
}
