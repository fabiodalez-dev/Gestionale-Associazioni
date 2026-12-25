<?php

namespace App\Services\Struttura;

use App\Models\Associazione;
use App\Models\DelegaRiunione;
use App\Models\Elezione;
use App\Models\Quota;
use App\Models\Riunione;
use App\Models\RiunionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Models\VotazioneRiunione;
use App\Services\Tessere\AnnoSociale;
use App\Support\EsitoLettura;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Assemblea dei soci (issue #6): elenco degli aventi diritto, quorum
 * costitutivo per prima e seconda convocazione ed esito delle votazioni
 * calcolato dalla maggioranza richiesta dal punto dell'OdG.
 *
 * L'elenco è uno snapshot: viene salvato come partecipanti della riunione,
 * così un socio che paga la quota dopo il calcolo non cambia i numeri finché
 * la segreteria non aggiorna l'elenco.
 *
 * Le deleghe valide (issue #7: delegato presente, delegante assente) contano
 * come presenze sia per il quorum sia come voti esprimibili.
 */
class AssembleaService
{
    /**
     * Calcola (o aggiorna) l'elenco degli aventi diritto: soci Attivi e,
     * se richiesto, con la quota dell'anno della riunione pagata. I minorenni
     * alla data della riunione partecipano senza voto se la riunione lo
     * prevede. All'aggiornamento entrano i nuovi aventi diritto ed escono
     * quelli che non lo sono più, purché la presenza non sia già registrata.
     *
     * @return array{aggiunti: int, rimossi: int, totale: int}
     */
    public function generaAventiDiritto(Riunione $riunione): array
    {
        $dataRiferimento = $riunione->data_ora;
        // Quota dell'anno sociale della riunione: la stagione sportiva per
        // le ASD con tesseramento a stagione (issue #83)
        $annoQuota = AnnoSociale::per(Associazione::query()->find($riunione->associazione_id))->corrente($dataRiferimento);

        // Tutti i soci dell'associazione, anche fuori dal perimetro di sede
        // dell'operatore: l'assemblea è dell'intera associazione
        $soci = Socio::query()
            ->withoutGlobalScope('sede')
            ->where('associazione_id', $riunione->associazione_id)
            ->where('stato', Socio::STATO_ATTIVO)
            // I soli tesserati sportivi non hanno diritti associativi (issue #83)
            ->sociEffettivi($riunione->associazione_id)
            ->when($riunione->requisito_quota_pagata, fn ($q) => $q->whereHas(
                'quote',
                // Solo la quota sociale: un corso pagato non rende "in regola"
                fn ($quote) => $quote->withoutGlobalScopes()
                    ->where('categoria', Quota::CATEGORIA_ASSOCIATIVA)
                    ->where('anno', $annoQuota)
                    ->whereNotNull('data_pagamento')
            ))
            ->get(['id', 'data_nascita'])
            ->mapWithKeys(fn (Socio $socio) => [
                $socio->id => ! ($riunione->escludi_minorenni_voto && $socio->isMinorenne($dataRiferimento)),
            ]);

        return DB::transaction(function () use ($riunione, $soci): array {
            $esistenti = RiunionePartecipante::query()
                ->where('riunione_id', $riunione->id)
                ->whereNotNull('socio_id')
                ->get(['id', 'socio_id', 'stato', 'avente_diritto_voto']);

            $daRimuovere = $esistenti
                ->reject(fn (RiunionePartecipante $p) => $soci->has($p->socio_id))
                ->filter(fn (RiunionePartecipante $p) => $p->stato === RiunionePartecipante::STATO_INVITATO)
                ->pluck('id');

            if ($daRimuovere->isNotEmpty()) {
                $sociRimossi = $esistenti->whereIn('id', $daRimuovere)->pluck('socio_id');

                // Chi esce dall'elenco perde le deleghe date e ricevute
                DelegaRiunione::query()
                    ->where('riunione_id', $riunione->id)
                    ->where(fn ($q) => $q->whereIn('delegante_socio_id', $sociRimossi)
                        ->orWhereIn('delegato_socio_id', $sociRimossi))
                    ->delete();

                RiunionePartecipante::query()->whereKey($daRimuovere)->delete();
            }

            // Chi è rimasto in elenco (presenza già confermata) ma nel
            // frattempo è passato a solo tesserato sportivo conserva la
            // presenza, non il voto né le deleghe (issue #83)
            $sociTesserati = Socio::query()
                ->withoutGlobalScopes()
                ->whereIn('id', $esistenti->whereNotIn('id', $daRimuovere)->pluck('socio_id'))
                ->where('qualifica', Socio::QUALIFICA_TESSERATO)
                ->get(['id', 'associazione_id', 'qualifica'])
                ->reject(fn (Socio $socio) => $socio->isSocioEffettivo())
                ->pluck('id');

            if ($sociTesserati->isNotEmpty()) {
                DelegaRiunione::query()
                    ->where('riunione_id', $riunione->id)
                    ->where(fn ($q) => $q->whereIn('delegante_socio_id', $sociTesserati)
                        ->orWhereIn('delegato_socio_id', $sociTesserati))
                    ->delete();

                RiunionePartecipante::query()
                    ->where('riunione_id', $riunione->id)
                    ->whereIn('socio_id', $sociTesserati)
                    ->update(['avente_diritto_voto' => false]);
            }

            // Il diritto di voto segue l'età alla data della riunione anche
            // per chi era già in elenco
            foreach ($esistenti as $partecipante) {
                $voto = $soci->get($partecipante->socio_id);

                if ($voto !== null && $voto !== $partecipante->avente_diritto_voto) {
                    $partecipante->update(['avente_diritto_voto' => $voto]);
                }
            }

            $giaPresenti = $esistenti->pluck('socio_id')->flip();
            $ora = now();
            $nuovi = $soci
                ->reject(fn (bool $voto, string $socioId) => $giaPresenti->has($socioId))
                ->map(fn (bool $voto, string $socioId) => [
                    'id' => (string) Str::uuid(),
                    'associazione_id' => $riunione->associazione_id,
                    'riunione_id' => $riunione->id,
                    'socio_id' => $socioId,
                    'carica_ruolo' => null,
                    'avente_diritto_voto' => $voto,
                    'stato' => RiunionePartecipante::STATO_INVITATO,
                    'created_at' => $ora,
                    'updated_at' => $ora,
                ])
                ->values();

            foreach ($nuovi->chunk(500) as $blocco) {
                RiunionePartecipante::query()->insert($blocco->all());
            }

            $riunione->forceFill(['aventi_diritto_at' => $ora])->save();

            return [
                'aggiunti' => $nuovi->count(),
                'rimossi' => $daRimuovere->count(),
                'totale' => RiunionePartecipante::query()->where('riunione_id', $riunione->id)->count(),
            ];
        });
    }

    /**
     * Stato del quorum costitutivo: aventi diritto al voto, presenti con
     * diritto di voto (di persona più deleghe valide) e, per ogni
     * convocazione, regola, minimo e raggiungimento.
     *
     * @return array{
     *     aventi_diritto: int,
     *     presenti: int,
     *     presenti_in_persona: int,
     *     deleghe: int,
     *     presenti_totali: int,
     *     prima: array{regola: string, etichetta: string, minimo: int, raggiunto: bool, mancano: int},
     *     seconda: array{regola: string, etichetta: string, minimo: int, raggiunto: bool, mancano: int, iniziata: bool}|null,
     *     costituita_in: 'prima'|'seconda'|null
     * }
     */
    public function quorum(Riunione $riunione): array
    {
        $conteggi = RiunionePartecipante::query()
            ->where('riunione_id', $riunione->id)
            ->selectRaw('SUM(CASE WHEN avente_diritto_voto = 1 THEN 1 ELSE 0 END) AS aventi')
            ->selectRaw('SUM(CASE WHEN avente_diritto_voto = 1 AND stato = ? THEN 1 ELSE 0 END) AS presenti', [RiunionePartecipante::STATO_CONFERMATO])
            ->selectRaw('SUM(CASE WHEN stato = ? THEN 1 ELSE 0 END) AS presenti_totali', [RiunionePartecipante::STATO_CONFERMATO])
            ->first();

        $aventi = (int) ($conteggi->aventi ?? 0);
        $inPersona = (int) ($conteggi->presenti ?? 0);
        $deleghe = DelegheService::queryValide($riunione)->count();
        $presenti = $inPersona + $deleghe;

        $prima = $this->statoConvocazione((string) $riunione->regolaQuorum(), $aventi, $presenti);
        $seconda = $riunione->seconda_convocazione_at !== null
            ? $this->statoConvocazione((string) $riunione->regolaQuorum(seconda: true), $aventi, $presenti)
                // Il quorum ridotto vale solo dall'ora della seconda convocazione:
                // prima di allora una prima convocazione andata deserta non
                // costituisce l'assemblea
                + ['iniziata' => OraItaliana::adesso()->greaterThanOrEqualTo($riunione->seconda_convocazione_at)]
            : null;

        return [
            'aventi_diritto' => $aventi,
            'presenti' => $presenti,
            'presenti_in_persona' => $inPersona,
            'deleghe' => $deleghe,
            'presenti_totali' => (int) ($conteggi->presenti_totali ?? 0),
            'prima' => $prima,
            'seconda' => $seconda,
            'costituita_in' => match (true) {
                $prima['raggiunto'] => 'prima',
                $seconda !== null && $seconda['iniziata'] && $seconda['raggiunto'] => 'seconda',
                default => null,
            },
        ];
    }

    /**
     * Votazioni concluse nella riunione: voto per punto chiuso o registrato a
     * mano (risultato fissato) oppure elezione già scrutinata o proclamata.
     * Un voto online ancora aperto non conta.
     */
    public function haVotazioniChiuse(Riunione $riunione): bool
    {
        $votazioni = VotazioneRiunione::query()
            ->where('riunione_id', $riunione->id)
            ->where(fn ($q) => $q->whereNull('aperta_at')->orWhereNotNull('chiusa_at'))
            ->exists();

        return $votazioni || Elezione::query()
            ->where('riunione_id', $riunione->id)
            ->whereIn('stato', [Elezione::STATO_SCRUTINIO, Elezione::STATO_PROCLAMATA])
            ->exists();
    }

    /**
     * Perché le presenze della riunione non si possono più modificare (null
     * se si possono): riunione annullata, assemblea già svolta (l'elenco è
     * chiuso) o votazioni concluse, i cui numeri dipendono dai presenti.
     * Nelle riunioni del direttivo svolte le presenze si registrano ancora,
     * finché non ci sono votazioni: è il flusso "segna svolta, poi presenze e
     * voti" già in uso.
     */
    public function motivoPresenzeBloccate(Riunione $riunione): ?string
    {
        return match (true) {
            $riunione->stato === Riunione::STATO_ANNULLATA => 'La riunione è annullata: le presenze non si modificano.',
            $this->haVotazioniChiuse($riunione) => 'Ci sono votazioni già concluse in questa riunione: le presenze non si modificano più, perché i risultati dipendono dai presenti.',
            $riunione->isAssemblea() && $riunione->isSvolta() => 'L\'assemblea risulta già svolta: le presenze non si modificano. Se serve una correzione, riporta prima la riunione a "pianificata".',
            default => null,
        };
    }

    /**
     * Registra la presenza dell'avente diritto identificato dal codice letto
     * (QR della tessera, numero tessera o numero socio). Le presenze bloccate
     * (motivoPresenzeBloccate) vanno controllate prima dal chiamante.
     */
    public function registraPresenza(Riunione $riunione, string $codice): EsitoLettura
    {
        $codice = trim($codice);
        $partecipante = $this->partecipanteDaCodice($riunione, $codice);

        if ($partecipante === null) {
            return new EsitoLettura(EsitoLettura::NON_TROVATO, "Nessun avente diritto corrisponde al codice \"{$codice}\".");
        }

        $nome = $partecipante->nomeCompleto();

        if ($partecipante->isPresente()) {
            return new EsitoLettura(EsitoLettura::GIA_REGISTRATO, "{$nome} risulta già presente.");
        }

        $partecipante->update([
            'stato' => RiunionePartecipante::STATO_CONFERMATO,
            'presente_at' => now(),
        ]);

        return new EsitoLettura(EsitoLettura::REGISTRATO, "Presenza registrata: {$nome}.");
    }

    /**
     * Partecipante dell'assemblea dal codice letto: QR della tessera (URL di
     * verifica o id), numero tessera dell'anno più recente o numero socio.
     */
    public function partecipanteDaCodice(Riunione $riunione, string $codice): ?RiunionePartecipante
    {
        $socioId = $this->socioIdDaCodice($codice);

        if ($socioId === null) {
            return null;
        }

        return $this->partecipantePerSocio($riunione, $socioId);
    }

    /**
     * Partecipante (avente diritto) dell'assemblea per il socio indicato.
     */
    public function partecipantePerSocio(Riunione $riunione, string $socioId): ?RiunionePartecipante
    {
        return RiunionePartecipante::query()
            ->with(['socio' => fn ($q) => $q->withoutGlobalScope('sede')->withTrashed()])
            ->where('riunione_id', $riunione->id)
            ->where('socio_id', $socioId)
            ->first();
    }

    /**
     * Socio dell'associazione corrente identificato da QR della tessera,
     * numero tessera o numero socio.
     */
    public function socioIdDaCodice(string $codice): ?string
    {
        $codice = trim($codice);

        if ($codice === '') {
            return null;
        }

        $socioId = null;

        if (preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $codice, $uuid) === 1) {
            $socioId = Tessera::withoutGlobalScope('sede')
                ->whereKey(strtolower($uuid[0]))
                ->value('socio_id');
        }

        // Il QR di un socio cestinato o cessato non vale: si prova come numero
        if ($socioId !== null && ! $this->socioUtilizzabile($socioId)) {
            $socioId = null;
        }

        $socioId ??= Tessera::withoutGlobalScope('sede')
            ->where('numero_tessera', $codice)
            ->whereIn('socio_id', $this->sociUtilizzabili())
            ->orderByDesc('anno_validita')
            ->value('socio_id');

        return $socioId ?? $this->sociUtilizzabili()
            ->where('numero_socio', $codice)
            ->value('id');
    }

    /**
     * Soci che un codice può identificare: non cestinati (SoftDeletes) e non
     * cessati (radiati, deceduti, trasferiti).
     *
     * @return Builder<Socio>
     */
    private function sociUtilizzabili(): Builder
    {
        return Socio::query()
            ->withoutGlobalScope('sede')
            ->whereNotIn('stato', Socio::STATI_CESSATI)
            ->select('id');
    }

    private function socioUtilizzabile(string $socioId): bool
    {
        return $this->sociUtilizzabili()->whereKey($socioId)->exists();
    }

    /**
     * Presenti minimi richiesti dalla regola su un totale di aventi diritto.
     */
    public function minimoPresenti(string $regola, int $aventiDiritto): int
    {
        return match ($regola) {
            'un_terzo' => (int) ceil($aventiDiritto / 3),
            'maggioranza_assoluta' => intdiv($aventiDiritto, 2) + 1,
            'due_terzi' => (int) ceil($aventiDiritto * 2 / 3),
            'tre_quarti' => (int) ceil($aventiDiritto * 3 / 4),
            default => 1,
        };
    }

    /**
     * Esito di una votazione secondo la maggioranza richiesta, sui presenti
     * con diritto di voto:
     * - semplice: favorevoli più dei contrari;
     * - assoluta: favorevoli più della metà dei presenti;
     * - due terzi: favorevoli almeno i due terzi dei presenti.
     */
    public function esito(string $maggioranza, int $favorevoli, int $contrari, int $presenti): string
    {
        $approvato = match ($maggioranza) {
            'assoluta' => $favorevoli * 2 > $presenti,
            'due_terzi' => $presenti > 0 && $favorevoli * 3 >= $presenti * 2,
            default => $favorevoli > $contrari,
        };

        return $approvato ? VotazioneRiunione::ESITO_APPROVATO : VotazioneRiunione::ESITO_RESPINTO;
    }

    /**
     * @return array{regola: string, etichetta: string, minimo: int, raggiunto: bool, mancano: int}
     */
    private function statoConvocazione(string $regola, int $aventi, int $presenti): array
    {
        $minimo = $this->minimoPresenti($regola, $aventi);

        return [
            'regola' => $regola,
            'etichetta' => Riunione::QUORUM[$regola] ?? $regola,
            'minimo' => $minimo,
            'raggiunto' => $aventi > 0 && $presenti >= $minimo,
            'mancano' => max(0, $minimo - $presenti),
        ];
    }
}
