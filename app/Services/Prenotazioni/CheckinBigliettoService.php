<?php

namespace App\Services\Prenotazioni;

use App\Models\Prenotazione;
use App\Services\EventiVita\PresenzeSociService;
use App\Support\EsitoLettura;
use Illuminate\Support\Facades\DB;

/**
 * Check-in di un biglietto (prenotazione), estratto da
 * CheckinBigliettoController per l'importazione da file (issue #66).
 *
 * - confermata con posti da far entrare → registra tutti i posti rimanenti
 *   (posti_entrati = posti), checkin_at al primo ingresso, origine
 *   "biglietto" e checkin_utente_id;
 * - già usato per tutti i posti → "già registrato" con l'orario;
 * - stati non validi, evento diverso o annullato → non valido con il motivo;
 * - biglietto inesistente (anche di un'altra associazione) → non trovato.
 *
 * Il corpo dell'esito è la risposta JSON dello scanner.
 */
class CheckinBigliettoService
{
    public function __construct(private readonly PresenzeSociService $presenze) {}

    /**
     * @param  array{qr_token?: ?string, codice?: ?string}  $identificativo
     */
    public function registra(array $identificativo, ?string $eventoId, ?string $utenteId): EsitoLettura
    {
        $query = Prenotazione::query()->with([
            'evento' => fn ($q) => $q->withoutGlobalScope('associazione'),
            'account' => fn ($q) => $q->withoutGlobalScope('associazione'),
        ]);

        if (! empty($identificativo['qr_token'])) {
            $query->where('qr_token', strtolower((string) $identificativo['qr_token']));
        } else {
            $query->where('codice', strtoupper(trim((string) ($identificativo['codice'] ?? ''))));
        }

        /** @var Prenotazione|null $prenotazione */
        $prenotazione = $query->first();

        if ($prenotazione === null) {
            return new EsitoLettura(EsitoLettura::NON_TROVATO, 'Biglietto non trovato.', [
                'success' => false,
                'error' => 'Biglietto non trovato.',
                'code' => 'biglietto_not_found',
            ], 404);
        }

        // Scanner con evento selezionato: il biglietto deve essere di quell'evento
        if (! empty($eventoId) && $prenotazione->evento_id !== $eventoId) {
            return $this->nonValido(
                $prenotazione,
                'Il biglietto appartiene a un altro evento'
                    .($prenotazione->evento !== null ? ': '.$prenotazione->evento->titolo : '').'.',
                'evento_mismatch',
            );
        }

        // Evento eliminato (nel cestino): nessun ingresso per una data annullata
        if ($prenotazione->evento === null) {
            return $this->nonValido($prenotazione, 'Evento annullato: il biglietto non è più valido.', 'evento_annullato');
        }

        if ($prenotazione->stato !== Prenotazione::STATO_CONFERMATA) {
            return $this->statoNonValido($prenotazione);
        }

        if ($prenotazione->isEntrataCompleta()) {
            return $this->giaUtilizzato($prenotazione);
        }

        $adesso = now();

        // Check-in e registrazione del socio collegato all'account tra i
        // partecipanti confermati nella stessa transazione: se la seconda
        // fallisce il biglietto non risulta usato e la scansione si ripete.
        // La riga è riletta con lock (stesso ordine del check-in con la
        // tessera: prenotazione, poi partecipante): con due scansioni
        // simultanee dello stesso QR una sola registra l'ingresso, e i posti
        // da far entrare sono quelli rimasti dopo un eventuale check-in
        // concorrente con la tessera del socio
        $postiRegistrati = DB::transaction(function () use ($prenotazione, $adesso, $utenteId): int {
            /** @var Prenotazione|null $bloccata */
            $bloccata = Prenotazione::query()
                ->withoutGlobalScope('associazione')
                ->whereKey($prenotazione->id)
                ->lockForUpdate()
                ->first();

            if ($bloccata === null || $bloccata->stato !== Prenotazione::STATO_CONFERMATA) {
                return 0;
            }

            $daEntrare = $bloccata->postiDaEntrare();

            if ($daEntrare === 0) {
                return 0;
            }

            // La scansione fa entrare tutti i posti rimanenti; su un ingresso
            // già iniziato (socio entrato con la tessera) checkin_at resta il
            // primo ingresso. L'origine diventa "biglietto": il check-in non
            // si annulla più con la partecipazione del socio
            $bloccata->forceFill([
                'checkin_at' => $bloccata->checkin_at ?? $adesso,
                'posti_entrati' => (int) $bloccata->posti,
                'checkin_origine' => Prenotazione::CHECKIN_ORIGINE_BIGLIETTO,
                'checkin_utente_id' => $utenteId,
            ])->save();

            $this->presenze->registraSociDellePrenotazioni($prenotazione->evento, [$prenotazione->id]);

            return $daEntrare;
        });

        // Dati aggiornati (anche dopo una corsa persa)
        $prenotazione->refresh();

        if ($postiRegistrati === 0) {
            return $prenotazione->stato !== Prenotazione::STATO_CONFERMATA
                ? $this->statoNonValido($prenotazione)
                : $this->giaUtilizzato($prenotazione);
        }

        $posti = (int) $prenotazione->posti;
        $giaEntrati = $posti - $postiRegistrati;
        $messaggio = $giaEntrati > 0
            ? 'Check-in registrato: '.$this->posti($postiRegistrati).' da far entrare, '.$this->posti($giaEntrati).' già '.($giaEntrati === 1 ? 'entrato' : 'entrati').'.'
            : 'Check-in registrato.';

        return new EsitoLettura(EsitoLettura::REGISTRATO, $messaggio, [
            'success' => true,
            'already_checked_in' => false,
            'message' => $messaggio,
            'checkin_at' => $prenotazione->checkin_at?->toIso8601String(),
            'posti_registrati' => $postiRegistrati,
            'biglietto' => $this->biglietto($prenotazione),
        ]);
    }

    /**
     * Tutti i posti del biglietto risultano già entrati: warning con
     * l'orario del primo ingresso, non errore.
     */
    private function giaUtilizzato(Prenotazione $prenotazione): EsitoLettura
    {
        $checkin = $prenotazione->checkin_at;
        $messaggio = 'Biglietto già utilizzato alle '.$checkin?->format('H:i').' del '.$checkin?->format('d/m/Y').'.';

        return new EsitoLettura(EsitoLettura::GIA_REGISTRATO, $messaggio, [
            'success' => true,
            'already_checked_in' => true,
            'message' => $messaggio,
            'checkin_at' => $checkin?->toIso8601String(),
            'posti_registrati' => 0,
            'biglietto' => $this->biglietto($prenotazione),
        ]);
    }

    private function statoNonValido(Prenotazione $prenotazione): EsitoLettura
    {
        $messaggio = $this->motivoStato($prenotazione->stato);

        return new EsitoLettura(EsitoLettura::NON_VALIDO, $messaggio, [
            'success' => false,
            'error' => $messaggio,
            'code' => 'stato_non_valido',
            'stato' => $prenotazione->stato,
            'biglietto' => $this->biglietto($prenotazione),
        ], 409);
    }

    private function nonValido(Prenotazione $prenotazione, string $messaggio, string $codice): EsitoLettura
    {
        return new EsitoLettura(EsitoLettura::NON_VALIDO, $messaggio, [
            'success' => false,
            'error' => $messaggio,
            'code' => $codice,
            'biglietto' => $this->biglietto($prenotazione),
        ], 409);
    }

    /**
     * Etichetta "1 posto" / "N posti" per i messaggi dello scanner.
     */
    private function posti(int $posti): string
    {
        return $posti === 1 ? '1 posto' : $posti.' posti';
    }

    private function motivoStato(string $stato): string
    {
        return match ($stato) {
            Prenotazione::STATO_IN_ATTESA_PAGAMENTO => 'Pagamento non ancora completato: il biglietto non è valido.',
            Prenotazione::STATO_LISTA_ATTESA => 'Prenotazione in lista d\'attesa: non è un biglietto valido.',
            Prenotazione::STATO_ANNULLATA => 'Prenotazione annullata.',
            Prenotazione::STATO_SCADUTA => 'Prenotazione scaduta: pagamento non effettuato nei termini.',
            default => 'Biglietto non valido.',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function biglietto(Prenotazione $prenotazione): array
    {
        return [
            'codice' => $prenotazione->codice,
            'posti' => (int) $prenotazione->posti,
            'posti_entrati' => (int) $prenotazione->posti_entrati,
            'posti_da_entrare' => $prenotazione->postiDaEntrare(),
            'stato' => $prenotazione->stato,
            'evento_titolo' => $prenotazione->evento?->titolo,
            'account_nome' => $prenotazione->account?->nome,
            'account_cognome' => $prenotazione->account?->cognome,
        ];
    }
}
