<?php

namespace App\Services\Economia;

use App\Contracts\HaScadenze;
use App\Models\Abilitazione;
use App\Models\Bando;
use App\Models\Carica;
use App\Models\ContributoCinquePerMille;
use App\Models\ControlloAttrezzatura;
use App\Models\Convenzione;
use App\Models\DocumentoSafeguarding;
use App\Models\DocumentoSocio;
use App\Models\ElencoTrasparenza;
use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\ManifestazioneSorte;
use App\Models\MovimentoRicorrente;
use App\Models\PagamentoPrenotazione;
use App\Models\PolizzaVolontari;
use App\Models\PraticaRegistro;
use App\Models\Quota;
use App\Models\RaccoltaFondi;
use App\Models\RegistrazioneProtocollo;
use App\Models\RichiestaConsultazione;
use App\Models\RichiestaInteressato;
use App\Models\RichiestaIscrizione;
use App\Models\RimborsoSpese;
use App\Models\Scadenza;
use App\Models\Sinistro;
use App\Models\Utente;
use App\Models\ViolazioneDati;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Scadenze di tutti i moduli tra due giorni, per lo scadenzario e per il
 * riepilogo settimanale. Ogni sezione c'è solo se la persona ha il permesso
 * del modulo; tenant e sede li applicano gli scope dei modelli.
 */
class Scadenzario
{
    public const TIPI = ['quota', 'documento', 'carica', 'scadenza'];

    /**
     * Moduli con scadenze proprie: li vede chi può vedere il modello.
     *
     * @var array<string, array{0: array{0: string, 1: string, 2: string}, 1: list<class-string<HaScadenze>>}>
     */
    public const FONTI = [
        'fattura' => [['receipt', 'primary', 'Fattura'], [FatturaEmessa::class, FatturaRicevuta::class]],
        'cinque-per-mille' => [['piggy-bank', 'info', 'Cinque per mille'], [ContributoCinquePerMille::class]],
        'raccolta' => [['basket', 'secondary', 'Raccolta fondi'], [RaccoltaFondi::class]],
        'volontari' => [['person-raised-hand', 'primary', 'Volontari'], [PolizzaVolontari::class]],
        'pratica' => [['building', 'warning', 'Pratica'], [PraticaRegistro::class]],
        'safeguarding' => [['shield-check', 'info', 'Safeguarding'], [DocumentoSafeguarding::class]],
        'privacy' => [['shield-lock', 'danger', 'Privacy'], [ViolazioneDati::class, RichiestaInteressato::class]],
        'bando' => [['award', 'success', 'Bando'], [Bando::class]],
        'iscrizione' => [['person-plus', 'warning', 'Iscrizione'], [RichiestaIscrizione::class]],
        'trasparenza' => [['journal-check', 'info', 'Trasparenza'], [ElencoTrasparenza::class]],
        'rimborsi-sportivi' => [['trophy', 'warning', 'Volontari sportivi'], [RimborsoSpese::class]],
        'saldo' => [['calendar2-check', 'primary', 'Saldo evento'], [PagamentoPrenotazione::class]],
        'abilitazione' => [['patch-check', 'info', 'Abilitazione'], [Abilitazione::class]],
        'infortunio' => [['bandaid', 'danger', 'Infortunio'], [Sinistro::class]],
        'lotteria' => [['ticket-perforated', 'warning', 'Lotteria o pesca'], [ManifestazioneSorte::class]],
        'convenzione' => [['percent', 'primary', 'Convenzione'], [Convenzione::class]],
        'ricorrente' => [['arrow-repeat', 'secondary', 'Movimento ricorrente'], [MovimentoRicorrente::class]],
        'consultazione' => [['journal-bookmark', 'info', 'Consultazione libri'], [RichiestaConsultazione::class]],
        'protocollo' => [['envelope-paper', 'warning', 'Protocollo'], [RegistrazioneProtocollo::class]],
        'attrezzatura' => [['tools', 'secondary', 'Mezzi e attrezzature'], [ControlloAttrezzatura::class]],
    ];

    /**
     * @return Collection<int, array<string, mixed>> in ordine di data
     */
    public function voci(Utente $utente, Carbon $dal, Carbon $al, ?string $tipo = null): Collection
    {
        $voci = collect();

        if ($this->includi('quota', $tipo, $utente, 'quote.view')) {
            $voci = $voci->merge($this->quote($dal, $al));
        }

        if ($this->includi('documento', $tipo, $utente, 'documenti.view')) {
            $voci = $voci->merge($this->documenti($dal, $al));
        }

        if ($this->includi('carica', $tipo, $utente, 'soci.view')) {
            $voci = $voci->merge($this->cariche($dal, $al));
        }

        if ($this->includi('scadenza', $tipo, $utente, 'scadenze.view')) {
            $voci = $voci->merge($this->scadenzeCustom($dal, $al));
        }

        return $voci->merge($this->deiModuli($utente, $dal, $al, $tipo))->sortBy('data')->values();
    }

    /**
     * Solo i moduli di FONTI: li usa anche il calendario personale, che ha già
     * le sue voci per quote, cariche e scadenze. I documenti dei soci restano
     * solo nello scadenzario.
     *
     * @return list<array<string, mixed>>
     */
    public function deiModuli(Utente $utente, Carbon $dal, Carbon $al, ?string $tipo = null): array
    {
        $voci = [];
        foreach (self::FONTI as $chiave => [, $classi]) {
            if ($tipo !== null && $tipo !== $chiave) {
                continue;
            }
            foreach ($classi as $classe) {
                if ($utente->can('viewAny', $classe)) {
                    array_push($voci, ...array_map(fn (array $voce) => ['tipo' => $chiave] + $voce, $classe::scadenze($dal, $al)));
                }
            }
        }

        return $voci;
    }

    private function includi(string $sezione, ?string $tipoFiltro, Utente $utente, string $permesso): bool
    {
        if ($tipoFiltro !== null && $tipoFiltro !== $sezione) {
            return false;
        }

        return $utente->isSuperAdmin() || $utente->can($permesso);
    }

    /**
     * Quote non pagate con scadenza nel range.
     *
     * @return list<array<string, mixed>>
     */
    private function quote(Carbon $dal, Carbon $al): array
    {
        return Quota::query()
            ->with('socio')
            ->whereNull('data_pagamento')
            ->whereDate('data_scadenza', '>=', $dal->toDateString())
            ->whereDate('data_scadenza', '<=', $al->toDateString())
            ->orderBy('data_scadenza')
            ->get()
            ->map(fn (Quota $quota) => [
                'tipo' => 'quota',
                'titolo' => 'Quota '.$quota->annoScritto().' — '.($quota->socio !== null ? trim($quota->socio->cognome.' '.$quota->socio->nome) : 'socio eliminato'),
                'dettaglio' => '€ '.number_format((float) $quota->importo, 2, ',', '.'),
                'data' => $quota->data_scadenza,
                'url' => route('quote.index', ['year' => $quota->anno]),
            ])
            ->all();
    }

    /**
     * Documenti socio con scadenza nel range.
     *
     * @return list<array<string, mixed>>
     */
    private function documenti(Carbon $dal, Carbon $al): array
    {
        return DocumentoSocio::query()
            ->with('socio')
            ->whereNotNull('data_scadenza')
            ->whereDate('data_scadenza', '>=', $dal->toDateString())
            ->whereDate('data_scadenza', '<=', $al->toDateString())
            ->orderBy('data_scadenza')
            ->get()
            ->map(fn (DocumentoSocio $documento) => [
                'tipo' => 'documento',
                'titolo' => ($documento->tipo_documento ?: 'Documento').' — '.($documento->socio !== null ? trim($documento->socio->cognome.' '.$documento->socio->nome) : 'socio eliminato'),
                'dettaglio' => $documento->nome_file ?? '',
                'data' => $documento->data_scadenza,
                'url' => $documento->socio !== null ? route('soci.show', $documento->socio_id) : null,
            ])
            ->all();
    }

    /**
     * Mandati delle cariche sociali in scadenza nel range.
     *
     * @return list<array<string, mixed>>
     */
    private function cariche(Carbon $dal, Carbon $al): array
    {
        return Carica::query()
            ->with('socio')
            ->whereNotNull('fine')
            ->whereDate('fine', '>=', $dal->toDateString())
            ->whereDate('fine', '<=', $al->toDateString())
            ->orderBy('fine')
            ->get()
            ->map(fn (Carica $carica) => [
                'tipo' => 'carica',
                'titolo' => $carica->ruolo.' — '.($carica->socio !== null ? trim($carica->socio->cognome.' '.$carica->socio->nome) : 'socio eliminato'),
                'dettaglio' => 'Fine mandato',
                'data' => $carica->fine,
                'url' => route('organi-sociali.index'),
            ])
            ->all();
    }

    /**
     * Scadenze custom attive nel range.
     *
     * @return list<array<string, mixed>>
     */
    private function scadenzeCustom(Carbon $dal, Carbon $al): array
    {
        return Scadenza::query()
            ->where('stato', Scadenza::STATO_ATTIVA)
            ->whereDate('data_scadenza', '>=', $dal->toDateString())
            ->whereDate('data_scadenza', '<=', $al->toDateString())
            ->orderBy('data_scadenza')
            ->get()
            ->map(fn (Scadenza $scadenza) => [
                'tipo' => 'scadenza',
                'titolo' => $scadenza->titolo,
                'dettaglio' => (string) ($scadenza->tipo_scadenza ?? ''),
                'data' => $scadenza->data_scadenza,
                'url' => route('scadenze.index'),
            ])
            ->all();
    }
}
