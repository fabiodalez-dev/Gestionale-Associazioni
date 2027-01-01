<?php

namespace App\Services\Asd;

use App\Models\Associazione;
use App\Models\FirmaModulo;
use App\Models\Quota;
use App\Models\Ricevuta;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Settings\AsdFiscoSettings;
use App\Support\OraItaliana;
use App\Support\ScorporoIva;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Dati fiscali dell'istantanea di una ricevuta di quota (modalità ASD/SSD,
 * issue #83, fase 6): natura, scorporo dell'IVA, nota per la detrazione,
 * piede e chi ha pagato. Calcolati all'emissione e salvati sulla ricevuta:
 * cambiare le impostazioni dopo non tocca le ricevute già emesse.
 *
 * Con la modalità spenta tutti i campi restano vuoti e la ricevuta si
 * stampa come prima. I testi sono quelli scritti dall'associazione: qui si
 * decide solo quando stamparli.
 *
 * Se il testo della nota per la detrazione usa un codice fiscale che manca,
 * la nota non si stampa con il dato vuoto: resta in attesa sulla ricevuta
 * (detrazione_in_attesa), già composta con le impostazioni dell'emissione,
 * e si completa al primo PDF con il codice fiscale presente.
 */
class NotaFiscaleRicevuta
{
    /**
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $pagante  indicato da chi registra il pagamento
     * @param  ?Associazione  $associazione  già caricata da chi emette, con le impostazioni lette prima
     *                                       (la stessa modalità usata per scegliere la serie)
     * @return array{natura: string|null, aliquota_iva: float|null, imponibile: float|null, imposta: float|null, nota_fiscale: string|null, detrazione_in_attesa: string|null, piede: string|null, pagante_nome: string|null, pagante_codice_fiscale: string|null}
     */
    public function perQuota(Quota $quota, ?Socio $socio, ?array $pagante = null, ?Associazione $associazione = null): array
    {
        $vuoti = [
            'natura' => null, 'aliquota_iva' => null, 'imponibile' => null, 'imposta' => null,
            'nota_fiscale' => null, 'detrazione_in_attesa' => null, 'piede' => null, 'pagante_nome' => null, 'pagante_codice_fiscale' => null,
        ];

        $associazione ??= Associazione::query()->find($quota->associazione_id);
        if ($associazione === null || ! $associazione->asd()->attiva) {
            return $vuoti;
        }

        $fisco = $associazione->asdFisco();
        $natura = $quota->natura ?? AsdFiscoSettings::NATURA_ISTITUZIONALE;
        $importo = round((float) $quota->importo, 2);
        $dataPagamento = $quota->data_pagamento ?? OraItaliana::giorno();

        [$nomePagante, $cfPagante] = $this->pagante($socio, $pagante, $dataPagamento);

        $dati = [
            'natura' => $natura,
            'piede' => $fisco->ricevuta_piede,
            'pagante_nome' => $nomePagante,
            'pagante_codice_fiscale' => $cfPagante,
        ] + $vuoti;

        $note = [];

        if ($natura === AsdFiscoSettings::NATURA_COMMERCIALE && $associazione->ivaApplicabile()) {
            $aliquota = $quota->aliquota_iva !== null ? (float) $quota->aliquota_iva : $fisco->aliquota_iva_default;
            $scorporo = self::scorporo($importo, $aliquota);
            $dati['aliquota_iva'] = $aliquota;
            $dati['imponibile'] = $scorporo['imponibile'];
            $dati['imposta'] = $scorporo['imposta'];
        }

        if ($natura === AsdFiscoSettings::NATURA_COMMERCIALE && $fisco->nota_commerciale !== '') {
            $note[] = $fisco->nota_commerciale;
        }

        if ($socio !== null && $this->detraibile($fisco, $quota, $socio, $dataPagamento)) {
            $nota = $this->notaDetrazione($fisco, $quota, $socio, $nomePagante, $cfPagante, $importo, $dataPagamento);
            if (self::codiciMancanti($nota) === []) {
                $note[] = $nota;
            } else {
                $dati['detrazione_in_attesa'] = $nota;
            }
        }

        $dati['nota_fiscale'] = $note !== [] ? implode("\n\n", $note) : null;

        return $dati;
    }

    /**
     * Scorporo dell'IVA da un prezzo comprensivo: imponibile arrotondato al
     * centesimo, imposta per differenza così la somma torna sempre al totale.
     * Stesso calcolo in centesimi dei movimenti di prima nota (ScorporoIva).
     *
     * @return array{imponibile: float, imposta: float}
     */
    public static function scorporo(float $totale, float $aliquota): array
    {
        return ScorporoIva::euro($totale, $aliquota);
    }

    /**
     * La nota si stampa con la funzione attiva e un testo, per le categorie
     * scelte, fuori dai metodi esclusi e per soci nella fascia d'età (data di
     * nascita nota).
     *
     * L'età è quella dell'anno d'imposta: anno del pagamento meno anno di
     * nascita (circolare dell'Agenzia delle Entrate 34/E del 4 aprile 2008,
     * basta avere l'età per una parte dell'anno). Chi compie 5 anni a
     * dicembre e paga a settembre è dentro; chi compie 19 anni nell'anno ne
     * ha avuti 18 per una parte, quindi il limite massimo vale fino a +1.
     */
    public function detraibile(AsdFiscoSettings $fisco, Quota $quota, ?Socio $socio, CarbonInterface $dataPagamento): bool
    {
        if (! $fisco->detrazione_attiva || $fisco->detrazione_testo === '' || $socio?->data_nascita === null) {
            return false;
        }

        if (! in_array($quota->categoria, $fisco->detrazione_categorie, true)) {
            return false;
        }

        $metodo = (string) $quota->metodo_pagamento;
        if ($metodo === AsdFiscoSettings::METODO_CONTANTI || in_array($metodo, $fisco->detrazione_metodi_esclusi, true)) {
            return false;
        }

        $eta = $dataPagamento->year - $socio->data_nascita->year;

        return $eta >= $fisco->detrazione_eta_min && $eta <= $fisco->detrazione_eta_max + 1;
    }

    /**
     * Completa la nota per la detrazione rimasta in attesa di un codice
     * fiscale, se ora c'è: dalla scheda del socio, dal pagamento o dal tutore
     * indicato come pagante. Il testo resta quello composto all'emissione; la
     * nota entra nella nota fiscale e i codici fiscali vuoti dell'istantanea
     * si riempiono. Una nota completata non cambia più.
     *
     * La nota resta in attesa se la modalità o la detrazione sono spente,
     * oppure se la ricevuta riporta un pagamento in contanti.
     *
     * Il completamento resta nel registro attività della ricevuta (chi,
     * quando, cosa è stato aggiunto): le copie già inviate o scaricate non
     * hanno la nota e vanno mandate di nuovo.
     *
     * @return array<string, string> i dati che mancano ancora, con dove inserirli ([] = niente in attesa)
     */
    public function completaDetrazione(Ricevuta $ricevuta): array
    {
        if (! $ricevuta->exists || blank($ricevuta->detrazione_in_attesa)) {
            return [];
        }

        $associazione = Associazione::query()->withoutGlobalScopes()->find($ricevuta->associazione_id);
        if ($associazione === null || ! $associazione->asd()->attiva || ! $associazione->asdFisco()->detrazione_attiva) {
            return [];
        }

        return DB::transaction(function () use ($ricevuta): array {
            // Riga bloccata: due PDF insieme non aggiungono la nota due volte
            $bloccata = Ricevuta::allTenants()->whereKey($ricevuta->getKey())->lockForUpdate()->first();
            if ($bloccata === null || $bloccata->metodo_pagamento === AsdFiscoSettings::METODO_CONTANTI) {
                return [];
            }
            if (blank($bloccata->detrazione_in_attesa)) {
                // Completata nel frattempo da un'altra richiesta: chi chiama
                // stampa la ricevuta aggiornata, con la nota
                $ricevuta->setRawAttributes($bloccata->getAttributes(), true);

                return [];
            }

            $quota = $bloccata->quota_id !== null ? Quota::allTenants()->find($bloccata->quota_id) : null;
            // Socio a cui è stata emessa la ricevuta, non quello attuale della
            // quota: una quota riassegnata non porta i dati di un altro socio
            $socio = $this->socioDellEmissione($bloccata, $quota);
            $socioCambiato = $socio === null && $quota?->socio_id !== null;
            // Il pagante scritto con il pagamento vale solo se la quota è
            // ancora dello stesso socio
            $quotaDelSocio = $quota !== null && $socio !== null && $quota->socio_id === $socio->id ? $quota : null;

            $cfSocio = self::codiceFiscale($bloccata->intestatario_codice_fiscale) ?? self::codiceFiscale($socio?->codice_fiscale);
            $nomePagante = $bloccata->pagante_nome;
            $cfPagante = $nomePagante === null
                ? $cfSocio
                : (self::codiceFiscale($bloccata->pagante_codice_fiscale) ?? $this->codiceFiscalePagante($nomePagante, $quotaDelSocio, $socio));

            $testo = (string) $bloccata->detrazione_in_attesa;
            $codici = ['{codice_fiscale}' => $cfSocio, '{codice_fiscale_pagante}' => $cfPagante];

            $mancanti = [];
            foreach (self::codiciMancanti($testo) as $segnaposto) {
                if ($codici[$segnaposto] === null) {
                    $mancanti[$segnaposto === '{codice_fiscale_pagante}' && $nomePagante !== null ? 'codice_fiscale_pagante' : 'codice_fiscale'] = match (true) {
                        $segnaposto === '{codice_fiscale_pagante}' && $nomePagante !== null => "il codice fiscale di chi ha pagato ({$nomePagante}): inseriscilo con il link «Inserisci il codice fiscale di chi ha pagato» qui sotto (se è il tutore, anche come «Codice fiscale del tutore» nella scheda del socio)",
                        $socioCambiato => 'il codice fiscale del socio, e la quota è stata spostata a un altro socio dopo l\'emissione: la nota non si completa con i dati di un altro socio. Inserisci il codice fiscale nella scheda del socio a cui è intestata la ricevuta oppure scaricala senza la nota',
                        default => 'il codice fiscale del socio: inseriscilo nel campo «Codice Fiscale» della scheda del socio',
                    };
                }
            }
            if ($mancanti !== []) {
                return $mancanti;
            }

            $nota = strtr($testo, array_map('strval', $codici));
            $bloccata->forceFill([
                'nota_fiscale' => filled($bloccata->nota_fiscale) ? $bloccata->nota_fiscale."\n\n".$nota : $nota,
                'detrazione_in_attesa' => null,
                'intestatario_codice_fiscale' => $bloccata->intestatario_codice_fiscale ?? $cfSocio,
                'pagante_codice_fiscale' => $nomePagante !== null ? ($bloccata->pagante_codice_fiscale ?? $cfPagante) : null,
            ])->save();

            activity()
                ->performedOn($bloccata)
                ->causedBy(auth()->user())
                ->withProperties(['nota_aggiunta' => $nota, 'codici_fiscali' => array_filter($codici)])
                ->event('detrazione_completata')
                ->log("Nota per la detrazione aggiunta alla ricevuta n. {$bloccata->numero_completo}: le copie inviate o scaricate prima non la riportano");

            $ricevuta->setRawAttributes($bloccata->getAttributes(), true);

            return [];
        });
    }

    /**
     * Vero se la nota della ricevuta aspetta il codice fiscale di un pagante
     * indicato per nome (non il socio stesso): si inserisce con
     * PaganteRicevutaController.
     */
    public function attendeCodiceFiscalePagante(Ricevuta $ricevuta): bool
    {
        return $ricevuta->metodo_pagamento !== AsdFiscoSettings::METODO_CONTANTI
            && filled($ricevuta->detrazione_in_attesa)
            && $ricevuta->pagante_nome !== null
            && self::codiceFiscale($ricevuta->pagante_codice_fiscale) === null
            && str_contains((string) $ricevuta->detrazione_in_attesa, '{codice_fiscale_pagante}');
    }

    /**
     * Socio a cui è stata emessa la ricevuta: quello salvato all'emissione;
     * per le ricevute emesse prima, il socio attuale della quota solo se
     * corrisponde all'istantanea (nome, cognome, numero e codice fiscale
     * presenti). Null se la quota è passata a un altro socio.
     */
    public function socioDellEmissione(Ricevuta $ricevuta, ?Quota $quota): ?Socio
    {
        if ($ricevuta->socio_id !== null) {
            return Socio::allTenants()->withTrashed()->find($ricevuta->socio_id);
        }

        $socio = $quota !== null ? Socio::allTenants()->withTrashed()->find($quota->socio_id) : null;
        if ($socio === null || ! $ricevuta->haIstantanea()) {
            return $socio;
        }

        $uguali = fn (?string $a, ?string $b): bool => $a === null || $b === null || self::nomeConfrontabile($a) === self::nomeConfrontabile($b);

        return $uguali($ricevuta->intestatario_nome, (string) $socio->nome)
            && $uguali($ricevuta->intestatario_cognome, (string) $socio->cognome)
            && $uguali($ricevuta->numero_socio, filled($socio->numero_socio) ? (string) $socio->numero_socio : null)
            && $uguali($ricevuta->intestatario_codice_fiscale, $socio->codice_fiscale)
            ? $socio : null;
    }

    /**
     * Testo della nota per la detrazione con i dati del pagamento. I codici
     * fiscali che mancano restano come segnaposto (nota in attesa).
     */
    private function notaDetrazione(AsdFiscoSettings $fisco, Quota $quota, Socio $socio, ?string $nomePagante, ?string $cfPagante, float $importo, CarbonInterface $dataPagamento): string
    {
        $intestatario = trim($socio->nome.' '.$socio->cognome);
        $cfSocio = self::codiceFiscale($socio->codice_fiscale);
        $testo = $fisco->detrazione_testo;

        $valori = [
            '{intestatario}' => $intestatario,
            '{data_nascita}' => (string) $socio->data_nascita?->format('d/m/Y'),
            '{pagante}' => $nomePagante ?? $intestatario,
            '{importo}' => '€ '.number_format($importo, 2, ',', '.'),
            '{data_pagamento}' => $dataPagamento->format('d/m/Y'),
            '{anno}' => (string) $dataPagamento->year,
        ];
        if (str_contains($testo, '{attivita}')) {
            $valori['{attivita}'] = $this->attivita($fisco, $quota, $socio, $dataPagamento);
        }

        // Il pagante è il socio stesso se non ne è indicato un altro
        $codici = array_filter(
            ['{codice_fiscale}' => $cfSocio, '{codice_fiscale_pagante}' => $nomePagante === null ? $cfSocio : self::codiceFiscale($cfPagante)],
            fn (?string $cf): bool => $cf !== null,
        );

        return strtr($testo, $valori + $codici);
    }

    /**
     * Discipline dei tesseramenti sportivi del socio nella stagione della
     * quota; senza, l'attività indicata nelle impostazioni.
     */
    private function attivita(AsdFiscoSettings $fisco, Quota $quota, Socio $socio, CarbonInterface $dataPagamento): string
    {
        $stagione = (int) $quota->anno > 0 ? (int) $quota->anno : $dataPagamento->year;

        $discipline = TesseramentoSportivo::query()->withoutGlobalScopes()
            ->where('associazione_id', $socio->associazione_id)
            ->where('socio_id', $socio->id)
            ->where('stagione', $stagione)
            ->orderBy('disciplina')
            ->pluck('disciplina')
            ->map(fn ($disciplina): string => trim((string) $disciplina))
            ->filter(fn (string $disciplina): bool => $disciplina !== '')
            ->unique()
            ->implode(', ');

        return $discipline !== '' ? $discipline : $fisco->detrazione_attivita;
    }

    /**
     * Segnaposto dei codici fiscali ancora nel testo (dati mancanti).
     *
     * @return list<string>
     */
    private static function codiciMancanti(string $testo): array
    {
        return array_values(array_filter(
            AsdFiscoSettings::SEGNAPOSTO_CODICI_FISCALI,
            fn (string $segnaposto): bool => str_contains($testo, $segnaposto),
        ));
    }

    /**
     * Codice fiscale attuale del pagante indicato sulla ricevuta (scritto
     * all'incasso, tutore della scheda o firmatario del modulo): quello
     * registrato con il pagamento, altrimenti quello del tutore della scheda.
     * I nomi si confrontano senza maiuscole e spazi in più.
     */
    private function codiceFiscalePagante(string $nome, ?Quota $quota, ?Socio $socio): ?string
    {
        $nome = self::nomeConfrontabile($nome);

        if ($quota !== null && self::nomeConfrontabile($quota->pagante_nome) === $nome) {
            $cf = self::codiceFiscale($quota->pagante_codice_fiscale);
            if ($cf !== null) {
                return $cf;
            }
        }

        if ($socio !== null && self::nomeConfrontabile($socio->tutore_nome) === $nome) {
            return self::codiceFiscale($socio->tutore_codice_fiscale);
        }

        return null;
    }

    private static function nomeConfrontabile(?string $nome): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $nome)));
    }

    private static function codiceFiscale(?string $valore): ?string
    {
        $valore = strtoupper(trim((string) $valore));

        return $valore !== '' ? $valore : null;
    }

    /**
     * Chi ha pagato: quello indicato all'incasso; altrimenti, per un socio
     * minorenne alla data del pagamento, il tutore della scheda o chi ha
     * firmato il modulo come tutore. Null = il socio stesso.
     *
     * @param  array{nome?: string|null, codice_fiscale?: string|null}|null  $indicato
     * @return array{0: string|null, 1: string|null}
     */
    private function pagante(?Socio $socio, ?array $indicato, CarbonInterface $dataPagamento): array
    {
        $nome = trim((string) ($indicato['nome'] ?? ''));
        if ($nome !== '') {
            $cf = strtoupper(trim((string) ($indicato['codice_fiscale'] ?? '')));

            return [mb_substr($nome, 0, 200), $cf !== '' ? mb_substr($cf, 0, 16) : null];
        }

        if ($socio === null || ! $socio->isMinorenne($dataPagamento)) {
            return [null, null];
        }

        if ($socio->hasTutore()) {
            return [mb_substr((string) $socio->tutore_nome, 0, 200), filled($socio->tutore_codice_fiscale) ? (string) $socio->tutore_codice_fiscale : null];
        }

        $firmatario = FirmaModulo::query()->withoutGlobalScopes()
            ->where('socio_id', $socio->id)
            ->where('in_qualita_di', FirmaModulo::IN_QUALITA_TUTORE)
            ->latest('firmata_at')
            ->value('firmatario_nome');

        return [filled($firmatario) ? mb_substr((string) $firmatario, 0, 200) : null, null];
    }
}
