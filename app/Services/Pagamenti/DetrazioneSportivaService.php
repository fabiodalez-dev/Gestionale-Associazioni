<?php

namespace App\Services\Pagamenti;

use App\Models\Associazione;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Settings\RicevuteSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Dicitura per la detrazione delle spese sportive dei ragazzi da 5 a 18 anni
 * (art. 15, comma 1, lettera i-quinquies del TUIR; issue #113, parte della #83).
 *
 * Il DM 28/03/2007 chiede che la ricevuta riporti denominazione, sede e
 * codice fiscale dell'ente, causale, attività sportiva, importo, dati
 * anagrafici del praticante e codice fiscale di chi paga. Ente, causale e
 * importo sono già sulla ricevuta; questa classe prepara il resto.
 *
 * I dati sono un'istantanea della ricevuta. Se all'emissione manca un codice
 * fiscale la dicitura resta in attesa (detrazione_sport vero, testo null):
 * non si stampa un dato vuoto, la segreteria viene avvisata e al primo PDF
 * con i dati completi la dicitura si salva e da lì non cambia più.
 *
 * Vale solo per le quote: la detrazione riguarda iscrizione annuale e
 * abbonamento, non la prenotazione di un singolo evento.
 */
class DetrazioneSportivaService
{
    public const ETA_MINIMA = 5;

    public const ETA_MASSIMA = 18;

    /**
     * Il ragazzo è nella fascia d'età per l'anno d'imposta del pagamento.
     *
     * Per la circolare dell'Agenzia delle Entrate 34/E del 4 aprile 2008 il
     * requisito è soddisfatto se il ragazzo ha tra 5 e 18 anni anche solo per
     * una parte dell'anno: basta che l'anno del pagamento meno l'anno di
     * nascita sia compreso tra 5 e 18 (chi compie 5 anni a dicembre e chi ne
     * compie 19 a dicembre sono entrambi dentro).
     */
    public static function inFascia(?CarbonInterface $dataNascita, int $annoPagamento): bool
    {
        if ($dataNascita === null) {
            return false;
        }

        $differenza = $annoPagamento - $dataNascita->year;

        return $differenza >= self::ETA_MINIMA && $differenza <= self::ETA_MASSIMA;
    }

    /**
     * Campi dell'istantanea per una ricevuta che si sta emettendo, [] se la
     * dicitura non si applica (impostazione spenta, socio assente, senza
     * data di nascita o fuori dalla fascia d'età).
     *
     * @return array<string, mixed>
     */
    public function istantanea(Quota $quota, ?Socio $socio): array
    {
        if ($socio === null) {
            return [];
        }

        $associazione = Associazione::query()->find($quota->associazione_id);
        if ($associazione === null) {
            return [];
        }

        $impostazioni = $associazione->impostazioni(RicevuteSettings::class);
        $dataPagamento = $quota->data_pagamento ?? Carbon::now();

        if (! $impostazioni->detrazione_sport || ! self::inFascia($socio->data_nascita, $dataPagamento->year)) {
            return [];
        }

        // Il ragazzo minorenne non paga da sé: chi paga è il genitore o tutore
        // indicato nella scheda. Chi ha già 18 anni paga di persona.
        $minorenne = $socio->isMinorenne($dataPagamento);
        $praticante = trim($socio->nome.' '.$socio->cognome);

        $campi = [
            'detrazione_sport' => true,
            'praticante_nome' => $praticante,
            'praticante_data_nascita' => $socio->data_nascita?->toDateString(),
            'praticante_codice_fiscale' => self::codiceFiscale($socio->codice_fiscale),
            'pagante_nome' => $minorenne ? self::pulito($socio->tutore_nome) : $praticante,
            'pagante_codice_fiscale' => self::codiceFiscale($minorenne ? $socio->tutore_codice_fiscale : $socio->codice_fiscale),
            'attivita_sportiva' => $this->attivita($associazione, $socio, $dataPagamento, $impostazioni),
            'detrazione_testo' => null,
        ];

        if (self::mancantiDa($campi, $minorenne) === []) {
            $campi['detrazione_testo'] = strtr($impostazioni->detrazione_sport_testo, [
                '{praticante}' => $campi['praticante_nome'],
                '{data_nascita}' => $socio->data_nascita?->format('d/m/Y') ?? '',
                '{codice_fiscale_praticante}' => (string) $campi['praticante_codice_fiscale'],
                '{pagante}' => (string) $campi['pagante_nome'],
                '{codice_fiscale_pagante}' => (string) $campi['pagante_codice_fiscale'],
                '{attivita}' => $campi['attivita_sportiva'],
                '{anno}' => (string) $dataPagamento->year,
                '{importo}' => number_format((float) $quota->importo, 2, ',', '.'),
            ]);
        }

        return $campi;
    }

    /**
     * Completa la dicitura di una ricevuta rimasta in attesa di dati, con i
     * dati correnti di socio e quota. Una dicitura già salvata non cambia.
     */
    public function completa(Ricevuta $ricevuta): void
    {
        if (! $ricevuta->exists || ! $ricevuta->detrazioneInAttesa()) {
            return;
        }

        [$quota, $socio] = $this->quotaESocio($ricevuta);
        if ($quota === null) {
            return;
        }

        $campi = $this->istantanea($quota, $socio);
        if (($campi['detrazione_testo'] ?? null) !== null) {
            $ricevuta->forceFill($campi)->save();
        }
    }

    /**
     * Dati che mancano oggi per stampare la dicitura su una ricevuta in
     * attesa, [] se non manca nulla o se la dicitura non si applica più.
     *
     * @return list<string>
     */
    public function mancanti(Ricevuta $ricevuta): array
    {
        if (! $ricevuta->detrazioneInAttesa()) {
            return [];
        }

        [$quota, $socio] = $this->quotaESocio($ricevuta);
        if ($quota === null || $socio === null) {
            return [];
        }

        $campi = $this->istantanea($quota, $socio);

        return $campi === [] ? [] : self::mancantiDa($campi, $socio->isMinorenne($quota->data_pagamento ?? Carbon::now()));
    }

    /**
     * Ricevute del socio con la dicitura ancora in attesa di dati, con
     * l'elenco di ciò che manca (avviso nella scheda del socio).
     *
     * @return Collection<int, array{ricevuta: Ricevuta, mancanti: non-empty-list<string>}>
     */
    public function inAttesaPerSocio(Socio $socio): Collection
    {
        return Ricevuta::allTenants()
            ->where('associazione_id', $socio->associazione_id)
            ->where('detrazione_sport', true)
            ->whereNull('detrazione_testo')
            ->whereIn('quota_id', Quota::allTenants()->where('socio_id', $socio->id)->select('id'))
            ->orderBy('anno')->orderBy('numero')
            ->get()
            ->map(fn (Ricevuta $ricevuta) => ['ricevuta' => $ricevuta, 'mancanti' => $this->mancanti($ricevuta)])
            ->filter(fn (array $riga) => $riga['mancanti'] !== [])
            ->values();
    }

    /**
     * @param  array<string, mixed>  $campi
     * @return list<string>
     */
    private static function mancantiDa(array $campi, bool $minorenne): array
    {
        $mancanti = [];
        if ($campi['praticante_codice_fiscale'] === null) {
            $mancanti[] = 'il codice fiscale del socio';
        }
        if ($campi['pagante_nome'] === null) {
            $mancanti[] = 'il nome del genitore o tutore che paga';
        }
        if ($campi['pagante_codice_fiscale'] === null) {
            $mancanti[] = $minorenne ? 'il codice fiscale del genitore o tutore che paga' : 'il codice fiscale di chi paga';
        }

        return $mancanti;
    }

    /**
     * Disciplina dei tesseramenti sportivi del socio nella stagione del
     * pagamento; senza, l'attività indicata nelle impostazioni.
     */
    private function attivita(Associazione $associazione, Socio $socio, CarbonInterface $dataPagamento, RicevuteSettings $impostazioni): string
    {
        $stagione = TesseramentoSportivo::stagioneCorrente($dataPagamento, $associazione->tesseramento()->mese_inizio_stagione);

        $discipline = TesseramentoSportivo::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('stagione', $stagione)
            ->orderBy('disciplina')
            ->pluck('disciplina')
            ->map(fn ($disciplina) => trim((string) $disciplina))
            ->filter()
            ->unique()
            ->implode(', ');

        return $discipline !== '' ? $discipline : $impostazioni->detrazione_sport_attivita;
    }

    /**
     * @return array{0: Quota|null, 1: Socio|null}
     */
    private function quotaESocio(Ricevuta $ricevuta): array
    {
        $quota = $ricevuta->quota_id !== null ? Quota::allTenants()->find($ricevuta->quota_id) : null;
        $socio = $quota !== null ? Socio::allTenants()->withTrashed()->find($quota->socio_id) : null;

        return [$quota, $socio];
    }

    private static function pulito(?string $valore): ?string
    {
        $valore = trim((string) $valore);

        return $valore !== '' ? $valore : null;
    }

    private static function codiceFiscale(?string $valore): ?string
    {
        $valore = self::pulito($valore);

        return $valore !== null ? mb_strtoupper($valore) : null;
    }
}
