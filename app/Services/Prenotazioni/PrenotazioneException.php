<?php

namespace App\Services\Prenotazioni;

use RuntimeException;

/**
 * Errore di dominio della macchina a stati prenotazioni.
 *
 * Il messaggio è in italiano e pensato per essere mostrato all'utente
 * (il controller lo riporta come errore di validazione, niente stack trace).
 */
class PrenotazioneException extends RuntimeException
{
    public static function eventoNonPrenotabile(): self
    {
        return new self(__('Le prenotazioni per questo evento non sono aperte.'));
    }

    public static function postiNonValidi(int $max): self
    {
        return new self(__('Puoi prenotare da 1 a :max posti per questo evento.', ['max' => $max]));
    }

    public static function datiPartecipantiMancanti(): self
    {
        return new self(__('Per questo evento servono i dati di chi partecipa: ricarica la pagina e completa il modulo.'));
    }

    public static function documentoMancante(): self
    {
        return new self(__('Il documento da leggere prima di prenotare non si apre: avvisa l\'associazione.'));
    }

    public static function condizioniCambiate(): self
    {
        return new self(__('Le condizioni di questo evento sono cambiate: rileggile e conferma di nuovo.'));
    }

    public static function tariffaMancante(): self
    {
        return new self(__('Scegli almeno un posto fra le tariffe.'));
    }

    public static function tariffaNonValida(): self
    {
        return new self(__('Le tariffe di questo evento sono cambiate: ricarica la pagina e scegli di nuovo.'));
    }

    public static function tariffaPerSoci(string $nome): self
    {
        return new self(__('La tariffa «:nome» è riservata ai soci.', ['nome' => $nome]));
    }

    public static function tariffaEsaurita(string $nome): self
    {
        return new self(__('Per «:nome» non ci sono abbastanza posti.', ['nome' => $nome]));
    }

    public static function troppiExtra(string $nome): self
    {
        return new self(__('Puoi scegliere «:nome» al massimo una volta per posto.', ['nome' => $nome]));
    }

    public static function doppiaPrenotazione(): self
    {
        return new self(__('Hai già una prenotazione attiva per questo evento.'));
    }

    public static function socioGiaPrenotato(): self
    {
        return new self(__('Questo socio ha già una prenotazione attiva per questo evento.'));
    }

    public static function soloSociAttivi(): self
    {
        return new self(__('Questo evento è riservato ai soci attivi.'));
    }

    public static function postiEsauriti(): self
    {
        return new self(__('I posti per questo evento sono esauriti.'));
    }

    public static function riservatoAiSoci(): self
    {
        return new self(__('Questo evento è riservato ai soci: per prenotare il tuo account deve essere collegato a un socio attivo dell\'associazione.'));
    }

    public static function tenantNonCoerente(): self
    {
        return new self(__('La prenotazione non appartiene a questa associazione.'));
    }

    public static function nonAutorizzato(): self
    {
        return new self(__('Non sei autorizzato a operare su questa prenotazione.'));
    }

    public static function nonAnnullabile(string $motivo = ''): self
    {
        return new self(trim(__('Questa prenotazione non può essere annullata.').' '.$motivo));
    }

    public static function eventoGiaAnnullato(): self
    {
        return new self(__('Questo evento è già annullato.'));
    }

    public static function eventoTroppoVecchio(int $giorni): self
    {
        return new self('L\'evento è finito da più di '.$giorni.' giorni: non si può più annullare né rinviare.');
    }

    public static function rinvioConIngressi(): self
    {
        return new self(__('Qualcuno è già entrato con il biglietto: un evento cominciato non si rinvia, si annulla.'));
    }

    public static function rinvioConPresenze(): self
    {
        return new self(__('Ci sono già presenze registrate: una lezione cominciata non si rinvia, si annulla.'));
    }

    public static function rinvioChiuso(): self
    {
        return new self(__('Il tempo per rispondere al rinvio è passato, o la prenotazione non è più attiva.'));
    }

    public static function scadutaSenzaPosti(): self
    {
        return new self(__('La prenotazione è scaduta e i suoi posti sono andati ad altri: aumenta la capienza dell\'evento o annulla qualcuno, poi registra il pagamento.'));
    }

    public static function scadutaERifatta(): self
    {
        return new self(__('La prenotazione è scaduta e la stessa persona ne ha fatta un\'altra: registra il pagamento su quella.'));
    }

    public static function scadutaConUnAltra(): self
    {
        return new self(__('La prenotazione è scaduta e la stessa persona ne ha un\'altra per questo evento che non è da pagare: se deve valere questa, annulla prima l\'altra, poi registra il pagamento.'));
    }

    public static function nonInApprovazione(): self
    {
        return new self(__('La prenotazione non è in attesa di approvazione.'));
    }

    public static function annullamentoOltreTermine(int $ore): self
    {
        return new self(__('Il termine per l\'annullamento è scaduto: era possibile annullare fino a :ore ore prima dell\'evento.', ['ore' => $ore]));
    }
}
