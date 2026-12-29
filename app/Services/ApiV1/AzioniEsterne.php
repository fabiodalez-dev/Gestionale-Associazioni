<?php

namespace App\Services\ApiV1;

use App\Models\AzioneEsterna;
use App\Models\AzioneEsternaChiamata;
use App\Models\Evento;
use App\Models\Progetto;
use App\Models\Utente;
use App\Support\PerimetroSedi;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Azioni esterne: manda la richiesta firmata al programma scelto
 * dall'amministratore e verifica il gettone che la accompagna.
 */
class AzioniEsterne
{
    private const MINUTI_GETTONE = 10;

    /**
     * Pulsanti accesi che l'utente può usare in quel punto del pannello. Per
     * un evento, una domanda o un progetto il permesso si controlla lì, voce
     * per voce: qui si legge l'elenco una volta sola.
     *
     * @return Collection<int, AzioneEsterna>
     */
    public function disponibili(string $posizione): Collection
    {
        // Super admin senza un'associazione scelta: vedrebbe i pulsanti di tutte
        if (AzioneEsterna::currentAssociazioneId() === null) {
            return new Collection;
        }

        return AzioneEsterna::query()->where('attivo', true)->orderBy('nome')->get()
            ->filter(fn (AzioneEsterna $a) => in_array($posizione, $a->posizioni, true) && (isset(AzioneEsterna::RISORSE[$posizione]) || Gate::allows('avvia', $a)))
            ->values();
    }

    /**
     * @param  list<string>  $soci  identificativi già controllati: associazione e sedi di chi preme
     * @return array{chiamata: AzioneEsternaChiamata, messaggio: string|null, link: string|null, avviso: string|null}
     */
    public function avvia(AzioneEsterna $azione, Utente $utente, string $origine, array $soci, ?Model $risorsa = null): array
    {
        $gettone = Str::random(64);
        // Salvata prima dell'invio: il programma può verificare il gettone mentre risponde
        $chiamata = AzioneEsternaChiamata::create([
            'associazione_id' => $azione->associazione_id,
            'azione_id' => $azione->id,
            'utente_id' => $utente->id,
            'azione_nome' => $azione->nome,
            'origine' => $origine,
            'numero_soci' => count($soci),
            'gettone_hash' => hash('sha256', $gettone),
            'gettone_scade_il' => now()->addMinutes(self::MINUTI_GETTONE),
        ]);

        $corpo = json_encode([
            'evento' => 'azione.avviata',
            'chiamata_id' => $chiamata->id,
            'creato_il' => now()->toIso8601String(),
            'associazione_id' => $azione->associazione_id,
            'azione' => ['id' => $azione->id, 'nome' => $azione->nome],
            'operatore' => ['id' => $utente->id, 'nome' => $utente->nome_completo, 'sedi' => PerimetroSedi::sediDi($utente)],
            'origine' => $origine,
            'soci' => $soci,
            'risorsa' => $risorsa === null ? null : $this->risorsa($origine, $risorsa),
            'gettone' => $gettone,
            'gettone_scade_il' => $chiamata->gettone_scade_il->toIso8601String(),
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        [$risposta, $errore] = $azione->associazione?->attiva
            ? InvioFirmato::manda($azione->url, $azione->segreto, $chiamata->id, 'azione.avviata', $corpo)
            : [null, 'Associazione disattivata.'];

        // Se non è riuscita il gettone scade subito: chi ripete non fa fare il lavoro due volte
        if ($errore !== null && ! $this->annullaGettone($chiamata)) {
            $errore .= ' Il programma ha però accettato la richiesta: controlla lì prima di ripetere.';
        }
        $chiamata->update(['stato' => $errore === null ? 'riuscita' : 'fallita', 'codice_http' => $risposta?->status(), 'errore' => $errore]);

        return ['chiamata' => $chiamata] + ($errore === null && $risposta !== null ? $this->leggi($risposta) : ['messaggio' => null, 'link' => null, 'avviso' => null]);
    }

    /**
     * Consuma il gettone. Vale una volta, per la sua azione e la sua associazione.
     *
     * @return AzioneEsternaChiamata|string la chiamata, o il codice dell'errore
     */
    public function verifica(string $gettone, string $azioneId, ?string $associazioneId): AzioneEsternaChiamata|string
    {
        $chiamata = AzioneEsternaChiamata::allTenants()
            ->where('gettone_hash', hash('sha256', $gettone))
            ->where('azione_id', $azioneId)
            ->when($associazioneId !== null, fn ($q) => $q->where('associazione_id', $associazioneId))
            ->whereHas('azione', fn ($q) => $q->withoutGlobalScopes()->where('attivo', true))
            ->whereHas('associazione', fn ($q) => $q->where('attiva', true))
            ->first();
        if ($chiamata === null) {
            return 'gettone_non_valido';
        }

        // Una sola istruzione: di due verifiche insieme ne passa una
        $consumato = AzioneEsternaChiamata::allTenants()->whereKey($chiamata->id)
            ->whereNull('gettone_usato_il')->where('gettone_scade_il', '>', now())
            ->update(['gettone_usato_il' => now()]);
        if ($consumato === 1) {
            return $chiamata;
        }

        return $chiamata->refresh()->gettone_usato_il !== null ? 'gettone_usato' : 'gettone_scaduto';
    }

    /**
     * Il nome di chi si iscrive è un dato personale: si legge dall'API, con il
     * permesso giusto. Quello di un progetto dall'API non c'è.
     *
     * @return array<string, string>
     */
    private function risorsa(string $tipo, Model $risorsa): array
    {
        return ['tipo' => $tipo, 'id' => (string) $risorsa->getKey()] + match (true) {
            $risorsa instanceof Evento => ['nome' => $risorsa->titolo],
            $risorsa instanceof Progetto => ['nome' => $risorsa->nome],
            default => [],
        };
    }

    /** Falso se il programma lo ha già usato. */
    private function annullaGettone(AzioneEsternaChiamata $chiamata): bool
    {
        return AzioneEsternaChiamata::allTenants()->whereKey($chiamata->id)
            ->whereNull('gettone_usato_il')->update(['gettone_scade_il' => now()]) === 1;
    }

    /**
     * Messaggio e indirizzo da aprire, se il programma li manda. Ogni altra
     * risposta 2xx vale come «fatto».
     *
     * @return array{messaggio: string|null, link: string|null, avviso: string|null}
     */
    private function leggi(Response $risposta): array
    {
        $dati = $risposta->json();
        $messaggio = is_array($dati) ? ($dati['messaggio'] ?? null) : null;
        $link = is_array($dati) ? ($dati['apri'] ?? null) : null;
        $valido = is_string($link) && strlen($link) <= 2000 && Str::isUrl($link, ['https']) && parse_url($link, PHP_URL_USER) === null;

        return [
            'messaggio' => is_string($messaggio) && trim($messaggio) !== '' ? Str::limit(trim($messaggio), 500) : null,
            'link' => $valido ? $link : null,
            'avviso' => $link !== null && ! $valido ? 'Il programma ha mandato un indirizzo da aprire non valido: non lo mostriamo.' : null,
        ];
    }
}
