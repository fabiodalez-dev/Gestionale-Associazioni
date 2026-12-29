<?php

namespace App\Services\ApiV1;

use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RichiestaIscrizione;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Tessera;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Modelli inventati, mai salvati, per provare un webhook (#326): passano dallo
 * stesso codice degli eventi veri, così i campi e i formati sono gli stessi.
 */
class EsempiWebhook
{
    private const ID = '00000000-0000-4000-8000-000000000001';

    private const SOCIO = '00000000-0000-4000-8000-000000000002';

    private const ALTRO = '00000000-0000-4000-8000-000000000003';

    public static function modello(string $evento): Model
    {
        $anno = now()->year;
        $iscrizione = fn (string $stato, ?string $socio = null): RichiestaIscrizione => (new RichiestaIscrizione)->forceFill([
            'stato' => $stato, 'socio_id' => $socio, 'dati_form' => ['nome' => 'Mario', 'cognome' => 'Esempio', 'email' => 'mario@example.com'],
        ]);
        $prenotazione = fn (string $stato): Prenotazione => (new Prenotazione)->forceFill(['evento_id' => self::ALTRO, 'stato' => $stato, 'posti' => 2]);
        $modello = match ($evento) {
            'socio.creato', 'socio.aggiornato' => (new Socio)->forceFill(['numero_socio' => '0001', 'nome' => 'Mario', 'cognome' => 'Esempio', 'email' => 'mario@example.com', 'stato' => Socio::STATO_ATTIVO]),
            'iscrizione.ricevuta' => $iscrizione(RichiestaIscrizione::STATO_IN_ATTESA),
            'iscrizione.approvata' => $iscrizione(RichiestaIscrizione::STATO_APPROVATA, self::SOCIO),
            'iscrizione.rifiutata' => $iscrizione(RichiestaIscrizione::STATO_RIFIUTATA),
            'socio.cessato' => (new Cessazione)->forceFill(['socio_id' => self::SOCIO, 'tipo' => Cessazione::TIPO_DIMISSIONI, 'data' => today()]),
            'tessera.emessa' => (new Tessera)->forceFill(['socio_id' => self::SOCIO, 'numero_tessera' => $anno.'-0001', 'anno_validita' => $anno, 'data_scadenza' => $anno.'-12-31']),
            'quota.pagata' => (new Quota)->forceFill(['socio_id' => self::SOCIO, 'anno' => $anno, 'importo' => 25, 'data_pagamento' => today(), 'metodo_pagamento' => 'bonifico']),
            'donazione.ricevuta' => (new Donazione)->forceFill(['importo' => 50, 'anonimo' => false, 'donatore_nome' => 'Mario Esempio', 'donatore_email' => 'mario@example.com']),
            'prenotazione.creata' => $prenotazione(Prenotazione::STATO_CONFERMATA),
            'prenotazione.annullata' => $prenotazione(Prenotazione::STATO_ANNULLATA),
            'evento.pubblicato' => (new Evento)->forceFill(['titolo' => 'Evento di esempio', 'data_evento' => $anno.'-06-15 18:30:00', 'luogo' => 'Sala di esempio']),
            'modulo.risposta_ricevuta' => (new RispostaModulo)->forceFill(['modulo_id' => self::ALTRO, 'socio_id' => self::SOCIO]),
            default => throw new InvalidArgumentException("Nessun esempio per l'evento {$evento}."),
        };

        return $modello->forceFill(['id' => self::ID]);
    }
}
