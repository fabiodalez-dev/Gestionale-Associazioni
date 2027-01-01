<?php

namespace App\Services\Prenotazioni;

use App\Http\Controllers\AllegatiController;
use App\Models\Account;
use App\Models\Evento;
use App\Models\Prenotazione;
use App\Models\Socio;
use App\Support\OraItaliana;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Dati di chi partecipa, uno per posto, e presa visione del regolamento, se
 * l'evento li chiede (#291). Si raccolgono prima di prenotare: chi entra in
 * lista d'attesa può essere confermato senza tornare sul modulo.
 *
 * @phpstan-type Partecipante array{nome: string, cognome: string, codice_fiscale: string|null, data_nascita: string|null, tariffa_id: string|null, emergenza_nome?: string|null, emergenza_telefono?: string|null}
 * @phpstan-type Dati array{partecipanti: list<Partecipante>, telefono: string|null, versione: string|null}
 * @phpstan-type RigaTariffa array{tariffa_id: string|null, nome: string, prezzo: float, quantita: int, extra: bool}
 */
class DatiPartecipanti
{
    private const TELEFONO = 'regex:/^[0-9+().\/ \-]{6,30}$/';

    /**
     * Una voce per posto, con la sua tariffa: nello stesso ordine del modulo.
     *
     * @param  list<RigaTariffa>  $righe
     * @return list<array{tariffa_id: string|null, tariffa: string|null}>
     */
    public function posti(int $posti, array $righe): array
    {
        $elenco = [];
        foreach ($righe as $riga) {
            for ($i = 0; ! $riga['extra'] && $i < $riga['quantita']; $i++) {
                // Con i soli extra il posto è senza tariffa
                $elenco[] = ['tariffa_id' => $riga['tariffa_id'], 'tariffa' => $riga['tariffa_id'] === null ? null : $riga['nome']];
            }
        }

        return $elenco !== [] ? $elenco : array_fill(0, max(0, $posti), ['tariffa_id' => null, 'tariffa' => null]);
    }

    /**
     * Primo posto: il minore tutelato, il socio o chi ha l'account.
     *
     * @return array{nome: string, cognome: string, codice_fiscale: string|null, data_nascita: string|null}
     */
    public function primo(?Account $account, ?Socio $tutelato): array
    {
        $socio = $tutelato ?? $account?->socio;

        return [
            'nome' => (string) ($socio->nome ?? $account?->nome),
            'cognome' => (string) ($socio->cognome ?? $account?->cognome),
            'codice_fiscale' => $socio?->codice_fiscale,
            'data_nascita' => $socio?->data_nascita?->toDateString(),
        ];
    }

    /**
     * Quando prenota la segreteria: il primo posto è del socio, con ciò che
     * c'è nella sua scheda. Gli altri nomi e la presa visione restano da
     * chiedere: nell'elenco dell'evento si vede che mancano.
     *
     * @param  list<RigaTariffa>  $righe
     * @return Dati
     */
    public function dallaScheda(Socio $socio, Evento $evento, int $posti, array $righe): array
    {
        return [
            'partecipanti' => $evento->datiPartecipanti()['raccogli'] ? [$this->primo(null, $socio) + ['tariffa_id' => $this->posti($posti, $righe)[0]['tariffa_id'] ?? null]] : [],
            'telefono' => $socio->telefono,
            'versione' => null,
        ];
    }

    /** @return Dati */
    public function valida(Request $request, Evento $evento): array
    {
        $chiede = $evento->datiPartecipanti();
        $ingresso = $request->only(['partecipanti', 'telefono', 'presa_visione', 'versione']);
        foreach (is_array($ingresso['partecipanti'] ?? null) ? $ingresso['partecipanti'] : [] as $i => $p) {
            if (is_array($p) && is_string($p['codice_fiscale'] ?? null)) {
                $ingresso['partecipanti'][$i]['codice_fiscale'] = strtoupper((string) preg_replace('/\s+/', '', $p['codice_fiscale']));
            }
        }
        $dati = Validator::make($ingresso, ($chiede['raccogli'] ? [
            'partecipanti' => ['required', 'array', 'list', 'max:255'],
            'partecipanti.*.nome' => ['required', 'string', 'max:100'],
            'partecipanti.*.cognome' => ['required', 'string', 'max:100'],
            'partecipanti.*.tariffa_id' => ['nullable', 'uuid'],
        ] : []) + ($chiede['codice_fiscale'] ? ['partecipanti.*.codice_fiscale' => ['required', 'string', 'max:16', 'codice_fiscale']] : [])
            + ($chiede['data_nascita'] ? ['partecipanti.*.data_nascita' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString(), 'after:1900-01-01']] : [])
            // Chi non ha nessuno da indicare deve poter prenotare: tutti e due o nessuno
            + ($chiede['contatto_emergenza'] ? [
                'partecipanti.*.emergenza_nome' => ['nullable', 'required_with:partecipanti.*.emergenza_telefono', 'string', 'max:100'],
                'partecipanti.*.emergenza_telefono' => ['nullable', 'required_with:partecipanti.*.emergenza_nome', 'string', self::TELEFONO],
            ] : [])
            + ($chiede['telefono'] ? ['telefono' => ['required', 'string', 'max:30', self::TELEFONO]] : [])
            + ($chiede['presa_visione'] !== '' ? ['presa_visione' => ['accepted'], 'versione' => ['required', 'string', 'size:64']] : []),
            ['presa_visione.accepted' => __('Per prenotare conferma di aver letto le condizioni.')], [
                'partecipanti.*.nome' => __('nome'),
                'partecipanti.*.cognome' => __('cognome'),
                'partecipanti.*.codice_fiscale' => __('codice fiscale'),
                'partecipanti.*.data_nascita' => __('data di nascita'),
                'partecipanti.*.emergenza_nome' => __('contatto di emergenza'),
                'partecipanti.*.emergenza_telefono' => __('telefono del contatto di emergenza'),
                'telefono' => __('telefono'),
            ])->validate();

        return [
            'partecipanti' => array_map(fn (array $p): array => [
                'nome' => $p['nome'],
                'cognome' => $p['cognome'],
                'codice_fiscale' => $p['codice_fiscale'] ?? null,
                'data_nascita' => $p['data_nascita'] ?? null,
                'tariffa_id' => $p['tariffa_id'] ?? null,
                'emergenza_nome' => $p['emergenza_nome'] ?? null,
                'emergenza_telefono' => $p['emergenza_telefono'] ?? null,
            ], array_values($dati['partecipanti'] ?? [])),
            'telefono' => $dati['telefono'] ?? null,
            'versione' => $dati['versione'] ?? null,
        ];
    }

    /**
     * Impronta di ciò che si legge prima di prenotare: se nel frattempo cambia
     * il testo o il PDF, la conferma data non vale più.
     *
     * @throws PrenotazioneException se il PDF non si apre: non si conferma ciò che non si può leggere
     */
    public function versione(Evento $evento): string
    {
        if ($this->documentoPerso($evento)) {
            throw PrenotazioneException::documentoMancante();
        }

        return hash('sha256', $evento->datiPartecipanti()['presa_visione'].'|'.$this->improntaPdf($evento->regolamento()));
    }

    /**
     * Controlla e salva con la prenotazione, dentro il mutex dell'evento: vale
     * da qualunque pagina si prenoti.
     *
     * @param  list<RigaTariffa>  $righe
     * @param  Dati|null  $dati
     */
    public function controlla(Evento $evento, int $posti, array $righe, ?array $dati): void
    {
        if (! $evento->chiedeDati()) {
            return;
        }
        $chiede = $evento->datiPartecipanti();
        $partecipanti = $dati['partecipanti'] ?? [];
        $tariffe = fn (array $voci): array => collect($voci)->map(fn (array $v) => (string) $v['tariffa_id'])->sort()->values()->all();
        $mancano = $chiede['raccogli'] && ($tariffe($partecipanti) !== $tariffe($this->posti($posti, $righe))
            || collect($partecipanti)->contains(fn (array $p) => ($chiede['codice_fiscale'] && blank($p['codice_fiscale'])) || ($chiede['data_nascita'] && blank($p['data_nascita']))));
        if ($dati === null || $mancano || ($chiede['telefono'] && blank($dati['telefono']))) {
            throw PrenotazioneException::datiPartecipantiMancanti();
        }
        if ($chiede['presa_visione'] !== '' && $dati['versione'] !== $this->versione($evento)) {
            throw PrenotazioneException::condizioniCambiate();
        }
    }

    /**
     * @param  list<RigaTariffa>  $righe
     * @param  Dati|null  $dati
     */
    public function salva(Prenotazione $prenotazione, Evento $evento, array $righe, ?array $dati): void
    {
        if ($dati === null || ! $evento->chiedeDati()) {
            return;
        }
        $chiede = $evento->datiPartecipanti();
        $regolamento = $evento->regolamento();
        $prenotazione->forceFill([
            'telefono' => $chiede['telefono'] ? $dati['telefono'] : null,
            'presa_visione' => $chiede['presa_visione'] === '' || $dati['versione'] === null ? null : [
                'il' => now()->toIso8601String(),
                'testo' => $chiede['presa_visione'],
                'documento' => $regolamento === null ? null : AllegatiController::nomeAllegato($regolamento),
                'impronta' => $regolamento === null ? null : $this->improntaPdf($regolamento),
            ],
        ])->save();
        $nomi = array_column($righe, 'nome', 'tariffa_id');
        foreach ($chiede['raccogli'] ? $dati['partecipanti'] : [] as $i => $p) {
            $prenotazione->partecipanti()->create([
                'associazione_id' => $prenotazione->associazione_id,
                'posto' => $i + 1,
                'nome' => $p['nome'],
                'cognome' => $p['cognome'],
                // Solo ciò che l'evento chiede, anche se il modulo mandasse altro
                'codice_fiscale' => $chiede['codice_fiscale'] ? $p['codice_fiscale'] : null,
                'data_nascita' => $chiede['data_nascita'] ? $p['data_nascita'] : null,
                'emergenza_nome' => $chiede['contatto_emergenza'] ? ($p['emergenza_nome'] ?? null) : null,
                'emergenza_telefono' => $chiede['contatto_emergenza'] ? ($p['emergenza_telefono'] ?? null) : null,
                'tariffa' => $p['tariffa_id'] === null ? null : ($nomi[$p['tariffa_id']] ?? null),
            ]);
        }
    }

    private function improntaPdf(?Media $documento): string
    {
        if ($documento === null) {
            return '';
        }
        $flusso = $this->apri($documento);
        if ($flusso === null) {
            throw PrenotazioneException::documentoMancante();
        }
        $contesto = hash_init('sha256');
        hash_update_stream($contesto, $flusso);
        fclose($flusso);

        return hash_final($contesto);
    }

    /** L'evento chiede di leggere un PDF che non c'è più, per esempio dopo un ripristino. */
    public function documentoPerso(Evento $evento): bool
    {
        $regolamento = $evento->regolamento();

        return $regolamento === null ? $evento->datiPartecipanti()['documento_id'] !== null : ! $this->siApre($regolamento);
    }

    private function siApre(Media $documento): bool
    {
        $flusso = $this->apri($documento);
        if ($flusso !== null) {
            fclose($flusso);
        }

        return $flusso !== null;
    }

    /** Lo stesso PDF, anche se caricato o copiato a parte. */
    public function uguali(Media $uno, Media $altro): bool
    {
        return $uno->size === $altro->size && $this->siApre($uno) && $this->siApre($altro) && $this->improntaPdf($uno) === $this->improntaPdf($altro);
    }

    /** @return resource|null */
    private function apri(Media $documento)
    {
        $flusso = rescue(fn () => Storage::disk($documento->disk)->readStream($documento->getPathRelativeToRoot()), report: false);

        return is_resource($flusso) ? $flusso : null;
    }
}
