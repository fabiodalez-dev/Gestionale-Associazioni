<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Models\Concerns\HasDefaultActivityLog;
use App\Services\ApiV1\WebhookInUscita;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Indirizzo di un altro programma da avvisare quando succede qualcosa.
 */
class WebhookUscita extends Model
{
    use BelongsToAssociazione;
    use HasDefaultActivityLog;
    use HasUuids;

    /** @var array<string, string> */
    public const EVENTI = [
        'socio.creato' => 'Nuovo socio',
        'socio.aggiornato' => 'Socio modificato',
        'iscrizione.ricevuta' => 'Richiesta di iscrizione dal sito o dall\'API',
        'iscrizione.approvata' => 'Domanda di iscrizione approvata',
        'iscrizione.rifiutata' => 'Domanda di iscrizione rifiutata',
        'socio.cessato' => 'Cessazione di un socio registrata',
        'tessera.emessa' => 'Tessera emessa',
        'quota.pagata' => 'Quota pagata',
        'donazione.ricevuta' => 'Donazione ricevuta',
        'prenotazione.creata' => 'Prenotazione a un evento',
        'prenotazione.annullata' => 'Prenotazione annullata',
        'evento.pubblicato' => 'Evento pubblicato',
        'evento.aggiornato' => 'Evento pubblicato modificato, tornato in bozza o archiviato',
        'evento.annullato' => 'Evento pubblicato annullato',
        'evento.rinviato' => 'Evento pubblicato rinviato a una nuova data',
        'evento.eliminato' => 'Evento pubblicato eliminato',
        'annuncio.pubblicato' => 'Annuncio o convocazione diventati visibili, anche programmati',
        'annuncio.aggiornato' => 'Annuncio visibile modificato o ritirato',
        'annuncio.eliminato' => 'Annuncio già visibile eliminato',
        'modulo.risposta_ricevuta' => 'Risposta a un modulo online',
        'protocollo.registrato' => 'Numero di protocollo assegnato',
        'protocollo.allegato_aggiunto' => 'Documento aggiunto a una registrazione del protocollo',
        'protocollo.annullato' => 'Registrazione del protocollo annullata',
        'verbale.approvato' => 'Verbale approvato, anche di nuovo dopo una modifica',
        'verbale.allegati_cambiati' => 'Allegato aggiunto o tolto a un verbale già approvato: il PDF e i file vanno riletti',
        'verbale.firmato' => 'Verbale firmato da tutti, anche di nuovo dopo una riapertura',
        'registro.archiviato' => 'Copia archiviata di un registro ufficiale, un avviso per ogni PDF',
        'segreteria.richiesta_aperta' => 'Nuova richiesta di un socio alla segreteria',
        'segreteria.messaggio_socio' => 'Nuovo messaggio di un socio in una richiesta già aperta',
        'appuntamento.prenotato' => 'Appuntamento con la segreteria preso',
        'appuntamento.disdetto' => 'Appuntamento con la segreteria disdetto',
    ];

    /** @var list<string> */
    protected array $activityLogExcept = ['segreto'];

    protected $hidden = ['segreto'];

    protected $table = 'webhook_uscita';

    protected $attributes = [
        'attivo' => true,
    ];

    protected $fillable = [
        'associazione_id',
        'nome',
        'url',
        'segreto',
        'eventi',
        'attivo',
    ];

    protected function casts(): array
    {
        return [
            'segreto' => 'encrypted',
            'eventi' => 'array',
            'attivo' => 'boolean',
        ];
    }

    /**
     * @return HasMany<WebhookConsegna, $this>
     */
    public function consegne(): HasMany
    {
        return $this->hasMany(WebhookConsegna::class, 'webhook_id');
    }

    protected static function booted(): void
    {
        // L'elenco è in cache: si rilegge solo dopo una modifica
        static::saved(fn (self $w) => WebhookInUscita::dimentica($w->associazione_id));
        static::deleted(fn (self $w) => WebhookInUscita::dimentica($w->associazione_id));
    }
}
