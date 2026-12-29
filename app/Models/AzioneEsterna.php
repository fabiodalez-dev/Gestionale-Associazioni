<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Pulsante dell'associazione che manda una richiesta firmata a un altro programma.
 */
class AzioneEsterna extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** @var array<string, string> */
    public const POSIZIONI = [
        'menu' => 'Menu laterale',
        'scheda' => 'Scheda del socio',
        'elenco' => 'Elenco dei soci, su quelli scelti',
        'evento' => 'Elenco degli eventi, su ogni evento',
        'iscrizione' => 'Domande di iscrizione in attesa',
        'progetto' => 'Scheda del progetto',
    ];

    /**
     * «Da dove» nel registro.
     *
     * @var array<string, string>
     *
     * @api usato dalle viste
     */
    public const ORIGINI = ['menu' => 'Menu', 'scheda' => 'Scheda', 'elenco' => 'Elenco', 'evento' => 'Evento', 'iscrizione' => 'Domanda di iscrizione', 'progetto' => 'Progetto'];

    /** @var array<string, class-string<Model>> posizioni che non riguardano soci scelti */
    public const RISORSE = ['evento' => Evento::class, 'iscrizione' => RichiestaIscrizione::class, 'progetto' => Progetto::class];

    /** @var array<string, string> */
    public const ICONE = [
        'bi-box-arrow-up-right' => 'Programma esterno',
        'bi-send' => 'Invio',
        'bi-envelope' => 'Busta',
        'bi-megaphone' => 'Megafono',
        'bi-printer' => 'Stampante',
        'bi-file-earmark-text' => 'Documento',
        'bi-receipt' => 'Ricevuta',
        'bi-credit-card' => 'Carta',
        'bi-person-badge' => 'Tesserino',
        'bi-calendar-event' => 'Calendario',
        'bi-bar-chart' => 'Grafico',
        'bi-arrow-repeat' => 'Sincronizzazione',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['segreto'];

    protected $hidden = ['segreto'];

    protected $table = 'azioni_esterne';

    protected $attributes = [
        'attivo' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'nome',
        'icona',
        'posizioni',
        'url',
        'segreto',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'posizioni' => 'array',
            'segreto' => 'encrypted',
            'attivo' => 'boolean',
        ];
    }
}
