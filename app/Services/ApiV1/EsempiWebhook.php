<?php

namespace App\Services\ApiV1;

use App\Models\Annuncio;
use App\Models\Appuntamento;
use App\Models\Cessazione;
use App\Models\Donazione;
use App\Models\Evento;
use App\Models\MessaggioSegreteria;
use App\Models\Prenotazione;
use App\Models\Quota;
use App\Models\RegistrazioneProtocollo;
use App\Models\RegistroArchiviato;
use App\Models\RichiestaIscrizione;
use App\Models\RichiestaSegreteria;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\Verbale;
use App\Support\Media\CaricaAllegato;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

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
        $richiesta = (new RichiestaSegreteria)->forceFill(['id' => self::ALTRO, 'socio_id' => self::SOCIO, 'argomento' => 'tessera', 'stato' => RichiestaSegreteria::NUOVA, 'da_rispondere' => true]);
        $appuntamento = (new Appuntamento)->forceFill(['socio_id' => self::SOCIO, 'sede_id' => self::ALTRO, 'inizio' => $anno.'-06-15 09:30:00', 'fine' => $anno.'-06-15 10:00:00']);
        $registrazione = (new RegistrazioneProtocollo)->forceFill(['id' => self::ID, 'anno' => $anno, 'numero' => 12, 'verso' => 'entrata', 'mezzo' => 'pec', 'data' => today()]);
        if ($evento === 'protocollo.allegato_aggiunto') {
            // L'unico con un identificativo numerico: è un file, non un dato del gestionale
            return (new Media)->forceFill(['id' => 1, 'model_id' => self::ID, 'size' => 20480, 'custom_properties' => [CaricaAllegato::IMPRONTA => hash('sha256', 'esempio')]])->setRelation('model', $registrazione);
        }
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
            'evento.pubblicato', 'evento.aggiornato', 'evento.annullato', 'evento.rinviato', 'evento.eliminato' => (new Evento)->forceFill(['titolo' => 'Evento di esempio', 'data_evento' => $anno.'-06-15 18:30:00', 'luogo' => 'Sala di esempio', 'stato_pubblicazione' => Evento::STATO_PUBBLICATO, 'solo_soci' => false]),
            'annuncio.pubblicato', 'annuncio.aggiornato', 'annuncio.eliminato' => (new Annuncio)->forceFill(['titolo' => 'Annuncio di esempio', 'tipo' => Annuncio::TIPO_COMUNICAZIONE, 'solo_soci' => false, 'pubblicato_dal' => $anno.'-01-01 09:00:00', 'pubblicato_al' => $anno.'-12-31 23:59:00']),
            'modulo.risposta_ricevuta' => (new RispostaModulo)->forceFill(['modulo_id' => self::ALTRO, 'socio_id' => self::SOCIO]),
            'protocollo.registrato' => $registrazione,
            'protocollo.annullato' => $registrazione->forceFill(['annullata_il' => now()]),
            'verbale.approvato', 'verbale.allegati_cambiati', 'verbale.firmato' => (new Verbale)->forceFill(['anno' => $anno, 'numero' => 3, 'tipo_riunione' => 'Consiglio Direttivo', 'data_riunione' => today(), 'approvato' => true]),
            'registro.archiviato' => (new RegistroArchiviato)->forceFill(['tipo' => RegistroArchiviato::PROTOCOLLO, 'anno' => $anno - 1, 'lotto' => self::ALTRO, 'parte' => 1, 'parti' => 1]),
            'segreteria.richiesta_aperta' => $richiesta,
            'segreteria.messaggio_socio' => (new MessaggioSegreteria)->forceFill(['richiesta_id' => self::ALTRO, 'dalla_segreteria' => false])->setRelation('richiesta', $richiesta),
            'appuntamento.prenotato' => $appuntamento,
            'appuntamento.disdetto' => $appuntamento->forceFill(['disdetto_il' => now()]),
            default => throw new InvalidArgumentException("Nessun esempio per l'evento {$evento}."),
        };

        return $modello->forceFill(['id' => self::ID]);
    }
}
