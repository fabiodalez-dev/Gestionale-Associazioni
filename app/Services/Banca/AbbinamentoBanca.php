<?php

namespace App\Services\Banca;

use App\Models\FatturaEmessa;
use App\Models\FatturaRicevuta;
use App\Models\Movimento;
use App\Models\Quota;
use App\Models\RigaBanca;
use App\Models\Utente;
use App\Services\Economia\PrimaNotaService;
use App\Services\Fatture\FattureService;
use App\Services\Pagamenti\PaymentService;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Abbina le righe dell'estratto conto a ciò che il gestionale conosce già:
 * movimenti di prima nota, quote da incassare, fatture emesse e ricevute.
 * Abbinare una quota o una fattura ne registra anche il pagamento.
 *
 * @phpstan-type Proposta array{valore: string, etichetta: string, sicura: bool}
 */
class AbbinamentoBanca
{
    /** Giorni di scarto fra la data in banca e quella del movimento. */
    private const GIORNI = 10;

    public function __construct(
        private readonly PaymentService $pagamenti,
        private readonly FattureService $fatture,
        private readonly PrimaNotaService $primaNota,
    ) {}

    /**
     * Salva le righe nuove. Due righe uguali nello stesso file sono due
     * movimenti diversi, la stessa riga in un file importato dopo no.
     *
     * @param  list<array{data: string, importo: float, descrizione: string}>  $righe
     * @return array{nuove: int, doppie: int}
     */
    public function importa(array $righe, string $nomeFile): array
    {
        $viste = [];
        $nuove = 0;
        foreach ($righe as $riga) {
            $base = $riga['data'].'|'.number_format($riga['importo'], 2, '.', '').'|'.Str::lower($riga['descrizione']);
            $viste[$base] = ($viste[$base] ?? 0) + 1;
            $salvata = RigaBanca::query()->firstOrCreate(['impronta' => hash('sha256', $base.'|'.$viste[$base])], $riga + ['nome_file' => mb_substr($nomeFile, 0, 255)]);
            $nuove += $salvata->wasRecentlyCreated ? 1 : 0;
        }

        return ['nuove' => $nuove, 'doppie' => count($righe) - $nuove];
    }

    /**
     * Proposte per riga, le più probabili per prime.
     *
     * @param  Collection<int, RigaBanca>  $righe
     * @return array<string, list<Proposta>>
     */
    public function proposte(Collection $righe): array
    {
        $importi = $righe->map(fn (RigaBanca $r) => number_format(abs((float) $r->importo), 2, '.', ''))->unique()->values()->all();
        if ($importi === []) {
            return [];
        }

        $movimenti = Movimento::query()->whereIn('importo', $importi)
            ->whereBetween('data', [$righe->min('data')->copy()->subDays(self::GIORNI), $righe->max('data')->copy()->addDays(self::GIORNI)->endOfDay()])
            ->whereNotIn('id', RigaBanca::query()->whereNotNull('movimento_id')->select('movimento_id'))
            ->get();
        $quote = Gate::allows('viewAny', Quota::class)
            ? Quota::query()->with('socio')->whereNull('data_pagamento')->whereIn('importo', $importi)->orderBy('data_scadenza')->limit(500)->get()
            : collect();
        // L'importo da incassare cambia con la scissione dei pagamenti: si confronta dopo
        $emesse = FatturaEmessa::query()->where('stato', FatturaEmessa::STATO_EMESSA)->whereNull('incassata_il')->limit(500)->get();
        $ricevute = FatturaRicevuta::query()->whereNull('pagata_il')->whereIn('totale', $importi)->get();

        $proposte = [];
        foreach ($righe as $riga) {
            $importo = abs((float) $riga->importo);
            $entrata = (float) $riga->importo > 0;
            $testo = ' '.Str::lower(Str::ascii($riga->descrizione)).' ';
            $contiene = fn (?string $cerca) => filled($cerca) && str_contains($testo, Str::lower(Str::ascii((string) $cerca)));
            $uguale = fn (float $altro) => abs($importo - $altro) < 0.005;
            $voci = [];

            foreach ($movimenti as $m) {
                $giorni = (int) abs($m->data->diffInDays($riga->data));
                if ($uguale((float) $m->importo) && ($m->tipo === Movimento::TIPO_ENTRATA) === $entrata && $giorni <= self::GIORNI) {
                    $voci[] = ['valore' => 'movimento:'.$m->id, 'etichetta' => 'Movimento del '.$m->data->format('d/m/Y').': '.Str::limit((string) $m->descrizione, 70), 'sicura' => $giorni <= 3, 'peso' => $giorni];
                }
            }
            foreach ($entrata ? $quote : [] as $q) {
                $trovato = $contiene($q->socio?->cognome) && $contiene($q->socio?->nome) || $contiene($q->socio?->codice_fiscale);
                if ($uguale((float) $q->importo) && ($trovato || $contiene($q->socio?->cognome))) {
                    $voci[] = ['valore' => 'quota:'.$q->id, 'etichetta' => 'Quota '.$q->anno.' di '.$q->socio?->nome_completo, 'sicura' => $trovato, 'peso' => $trovato ? 0 : 5];
                }
            }
            foreach ($emesse as $f) {
                if ($uguale($f->daIncassare()) && ($f->tipo === FatturaEmessa::TIPO_FATTURA) === $entrata) {
                    $trovato = $contiene($f->cliente['nome'] ?? null) || $contiene($f->numeroCompleto());
                    $voci[] = ['valore' => 'emessa:'.$f->id, 'etichetta' => ucfirst($f->etichetta()).' a '.($f->cliente['nome'] ?? ''), 'sicura' => $trovato, 'peso' => $trovato ? 0 : 6];
                }
            }
            foreach ($ricevute as $f) {
                if ($uguale((float) $f->totale) && $f->isNotaCredito() === $entrata) {
                    $trovato = $contiene($f->fornitore) || $contiene($f->numero) && strlen($f->numero) > 2;
                    $voci[] = ['valore' => 'ricevuta:'.$f->id, 'etichetta' => 'Fattura '.$f->numero.' di '.$f->fornitore, 'sicura' => $trovato, 'peso' => $trovato ? 0 : 6];
                }
            }

            usort($voci, fn (array $a, array $b) => $a['peso'] <=> $b['peso']);
            // Sicura solo se è l'unica: con due candidate decide una persona
            $sicure = count(array_filter($voci, fn (array $v) => $v['sicura']));
            $proposte[$riga->id] = array_map(fn (array $v) => ['valore' => $v['valore'], 'etichetta' => $v['etichetta'], 'sicura' => $v['sicura'] && $sicure === 1], array_slice($voci, 0, 8));
        }

        return $proposte;
    }

    /** @param  string  $valore  "movimento:{id}", "quota:{id}", "emessa:{id}" o "ricevuta:{id}" */
    public function abbina(RigaBanca $riga, string $valore, Utente $utente): void
    {
        [$tipo, $id] = array_pad(explode(':', $valore, 2), 2, '');
        $data = $riga->data->toDateString();
        $importo = abs((float) $riga->importo);
        $entrata = (float) $riga->importo > 0;

        $this->registra($riga, function () use ($tipo, $id, $data, $importo, $entrata, $utente): ?string {
            if ($tipo === 'movimento') {
                $movimento = Movimento::query()->findOrFail($id);
                $this->pretendi(($movimento->tipo === Movimento::TIPO_ENTRATA) === $entrata && abs((float) $movimento->importo - $importo) < 0.005, 'Il movimento ha un altro importo.');
                $this->pretendi(RigaBanca::query()->where('movimento_id', $id)->doesntExist(), 'Il movimento è già abbinato a un\'altra riga.');

                return $movimento->id;
            }
            if ($tipo === 'quota') {
                $quota = Quota::query()->findOrFail($id);
                Gate::forUser($utente)->authorize('registraPagamento', $quota);
                $this->pretendi($entrata && abs((float) $quota->importo - $importo) < 0.005, 'La quota ha un altro importo.');
                $this->pagamenti->registerOfflinePayment($quota, 'bonifico', $data, $utente);

                return $quota->movimento()->value('id');
            }
            $fattura = $tipo === 'emessa' ? FatturaEmessa::query()->findOrFail($id) : FatturaRicevuta::query()->findOrFail($id);
            Gate::forUser($utente)->authorize('update', $fattura);
            if ($fattura instanceof FatturaEmessa) {
                $this->pretendi(($fattura->tipo === FatturaEmessa::TIPO_FATTURA) === $entrata && abs($fattura->daIncassare() - $importo) < 0.005, 'La fattura ha un altro importo.');
                $this->fatture->incassa($fattura, $data, 'bonifico', $utente->id);
            } else {
                $this->pretendi($fattura->isNotaCredito() === $entrata && abs((float) $fattura->totale - $importo) < 0.005, 'La fattura ha un altro importo.');
                $this->fatture->paga($fattura, $data, 'bonifico', $fattura->categoria_id, $utente->id);
            }

            return Movimento::query()->where('origine_type', $fattura->getMorphClass())->where('origine_id', $fattura->id)->value('id');
        });
    }

    /** Movimento nuovo di prima nota dalla riga (spese del conto, bonifici senza quota…). */
    public function creaMovimento(RigaBanca $riga, ?string $categoriaId, string $descrizione, Utente $utente): void
    {
        $this->registra($riga, fn () => Movimento::create([
            'associazione_id' => $riga->associazione_id,
            'tipo' => (float) $riga->importo > 0 ? Movimento::TIPO_ENTRATA : Movimento::TIPO_USCITA,
            'importo' => abs((float) $riga->importo),
            'data' => $riga->data->toDateString(),
            'categoria_id' => $categoriaId,
            'descrizione' => $descrizione,
            'metodo' => 'bonifico',
            'registrato_da' => $utente->id,
        ])->id);
    }

    public function preparaCategorie(string $associazioneId): void
    {
        $this->primaNota->seedCategorie($associazioneId);
    }

    /**
     * Prende la riga prima di registrare, così due schede aperte non
     * incassano due volte; se la registrazione fallisce la riga torna libera.
     *
     * @param  Closure(): (string|null)  $azione
     */
    private function registra(RigaBanca $riga, Closure $azione): void
    {
        $presa = RigaBanca::query()->whereKey($riga->id)->where('stato', RigaBanca::STATO_NUOVA)->update(['stato' => RigaBanca::STATO_ABBINATA]);
        $this->pretendi($presa === 1, 'Questa riga è già stata trattata.');

        try {
            $riga->refresh()->update(['movimento_id' => $azione()]);
        } catch (\Throwable $e) {
            RigaBanca::query()->whereKey($riga->id)->update(['stato' => RigaBanca::STATO_NUOVA]);

            throw $e;
        }
    }

    private function pretendi(bool $vero, string $altrimenti): void
    {
        if (! $vero) {
            throw ValidationException::withMessages(['riga' => $altrimenti]);
        }
    }
}
