<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una cosa da passare o da sistemare. Titolo e nomi sono copiati: il verbale
 * resta leggibile anche se poi la riga collegata o la persona non ci sono più.
 */
class VocePassaggioConsegne extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const DA_FARE = 'da_fare';

    public const FATTA = 'fatta';

    public const PASSATA = 'passata';

    public const NON_SERVE = 'non_serve';

    public const ESITI = [
        self::DA_FARE => 'Da fare',
        self::FATTA => 'Fatta',
        self::PASSATA => 'Passata',
        self::NON_SERVE => 'Non serve',
    ];

    /** Aggiunta a mano, senza una riga del gestionale. */
    public const ALTRO = 'altro';

    public const TIPI = [
        'accesso' => 'Accesso al gestionale',
        'scadenza' => 'Scadenze',
        'attivita' => 'Attività e promemoria',
        'progetto' => 'Progetti',
        'trattativa' => 'Contatti e sponsor da seguire',
        'procedura' => 'Pagine del manuale',
        'richiesta' => 'Richieste dei soci',
        'prestito' => 'Attrezzature in prestito',
        'materiale' => 'Materiale da rendere',
        'firma' => 'Verbali da firmare',
        self::ALTRO => 'Altro',
    ];

    protected $table = 'passaggi_consegne_voci';

    protected $attributes = ['esito' => self::DA_FARE];

    protected $fillable = [
        'associazione_id', 'passaggio_id', 'tipo', 'riferimento_id', 'titolo', 'dettaglio',
        'esito', 'passata_a', 'nota', 'fatta_il', 'fatta_da',
    ];

    protected function casts(): array
    {
        return ['fatta_il' => 'datetime'];
    }

    /** @return BelongsTo<PassaggioConsegne, $this> */
    public function passaggio(): BelongsTo
    {
        return $this->belongsTo(PassaggioConsegne::class, 'passaggio_id');
    }
}
