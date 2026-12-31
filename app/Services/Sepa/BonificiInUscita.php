<?php

namespace App\Services\Sepa;

use App\Models\Associazione;
use App\Models\Bonifico;
use App\Models\Conto;
use App\Models\DistintaBonifici;
use App\Models\FatturaRicevuta;
use App\Models\RimborsoSpese;
use App\Rules\Iban;
use App\Services\Economia\RimborsiSportivi;
use App\Services\Economia\RimborsiVolontari;
use App\Services\Fatture\FattureService;
use App\Support\ScorporoIva;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rimborsi dei volontari e fatture dei fornitori pagati con una distinta di
 * bonifici: scelta, file per la banca, registrazione quando sono partiti.
 *
 * @phpstan-type Voce array{valore: string, documento: RimborsoSpese|FatturaRicevuta, beneficiario: string, iban: string|null, importo: float, causale: string, scadenza: CarbonInterface|null, avvisi: list<string>, nuovo: bool, motivo: string|null}
 */
class BonificiInUscita
{
    public function __construct(private readonly RimborsiVolontari $rimborsi, private readonly FattureService $fatture) {}

    /**
     * Rimborsi approvati e fatture da pagare, non già in una distinta aperta.
     * Con un motivo la voce non si può pagare da qui.
     *
     * @param  bool  $blocca  dentro una transazione, per scriverli in una distinta
     * @param  bool  $coperti  avvisi con gli IBAN mascherati, per chi può solo leggere
     * @return Collection<int, Voce>
     */
    public function daPagare(bool $blocca = false, bool $coperti = false): Collection
    {
        $rimborsi = RimborsoSpese::query()->with(['socio' => fn ($q) => $q->withTrashed()])->where('stato', RimborsoSpese::STATO_APPROVATO)
            ->whereDoesntHave('bonificoInCorso')->when($blocca, fn ($q) => $q->lockForUpdate())->orderBy('deciso_il')->orderBy('id')->get();
        $noti = $this->contiDeiVolontari($rimborsi->pluck('socio_id')->filter()->unique()->values()->all());
        $rimborsi = $rimborsi->map(fn (RimborsoSpese $r): array => [
            'valore' => 'rimborso:'.$r->id,
            'documento' => $r,
            'beneficiario' => $r->intestatario_conto ?? (string) $r->socio?->nome_completo,
            'iban' => $r->iban,
            'importo' => (float) $r->totale,
            'causale' => $r->tipo === RimborsoSpese::TIPO_FORFETTARIO ? 'Rimborso volontario sportivo, '.$r->manifestazione : 'Rimborso spese volontario, '.$r->descrizione,
            'scadenza' => null,
            'avvisi' => self::contoCambiato($r, $noti[$r->socio_id] ?? [], $coperti),
            'nuovo' => $r->iban !== null && ! isset($noti[$r->socio_id]),
            'motivo' => match (true) {
                $r->iban === null => 'manca l\'IBAN',
                $r->socio === null => 'la scheda del volontario non c\'è più',
                default => null,
            },
        ]);
        $fatture = FatturaRicevuta::query()->with('contattoEsterno')->whereNull('pagata_il')->where('tipo', '!=', FatturaRicevuta::TIPO_NOTA_CREDITO)
            ->whereDoesntHave('bonificoInCorso')->when($blocca, fn ($q) => $q->lockForUpdate())->orderByRaw('scadenza is null')->orderBy('scadenza')->orderBy('id')->get()
            ->filter(fn (FatturaRicevuta $f): bool => $f->daPagare() > 0)
            ->map(fn (FatturaRicevuta $f): array => $this->fattura($f, $coperti));

        // Il valore del modulo porta l'impronta di ciò che si è letto: se dopo cambiano conto, importo o avvisi non vale più
        return $rimborsi->toBase()->concat($fatture)->values()
            ->map(fn (array $v): array => ['valore' => $v['valore'].':'.$this->impronta($v)] + $v);
    }

    /**
     * Conti su cui ogni volontario è già stato rimborsato con una distinta. Un
     * pagamento registrato a mano non dice su quale conto sono andati i soldi.
     *
     * @param  list<string>  $soci
     * @return array<string, non-empty-list<string>>
     */
    private function contiDeiVolontari(array $soci): array
    {
        $diChi = RimborsoSpese::query()->whereIn('socio_id', $soci)->pluck('socio_id', 'id');
        $conti = [];
        $bonifici = Bonifico::query()->where('documento_type', (new RimborsoSpese)->getMorphClass())->where('esito', Bonifico::ESITO_ESEGUITO)->whereNotNull('iban')
            ->whereIn('documento_id', RimborsoSpese::query()->whereIn('socio_id', $soci)->select('id'))->get();
        foreach ($bonifici as $bonifico) {
            $conti[$diChi[$bonifico->documento_id]][] = (string) $bonifico->iban;
        }

        return array_map(fn (array $suoi): array => array_values(array_unique($suoi)), $conti);
    }

    /**
     * @param  list<string>  $noti
     * @return list<string>
     */
    private static function contoCambiato(RimborsoSpese $rimborso, array $noti, bool $coperti): array
    {
        if ($rimborso->iban === null || $noti === [] || in_array($rimborso->iban, $noti, true)) {
            return [];
        }
        $mostra = fn (string $iban): string => $coperti ? Iban::mascherato($iban) : $iban;

        return ['L\'IBAN ('.$mostra($rimborso->iban).') è diverso da quello dei rimborsi già pagati a questa persona ('.implode(', ', array_map($mostra, $noti)).'): prima di pagare chiedile conferma a voce, non per email.'];
    }

    /** @param  Voce  $voce */
    private function impronta(array $voce): string
    {
        return substr(hash_hmac('sha256', (string) json_encode([$voce['valore'], $voce['beneficiario'], $voce['iban'], ScorporoIva::inCentesimi($voce['importo']), $voce['avvisi'], $voce['nuovo']]), (string) config('app.key')), 0, 32);
    }

    /** @return Voce */
    private function fattura(FatturaRicevuta $f, bool $coperti): array
    {
        $iban = $f->contoDaPagare();
        $noti = $f->ibanNoti();

        return [
            'valore' => 'fattura:'.$f->id,
            'documento' => $f,
            'beneficiario' => $f->fornitore,
            'iban' => $iban,
            'importo' => $f->daPagare(),
            'causale' => 'Fattura '.$f->numero.' del '.$f->data->format('d/m/Y'),
            'scadenza' => $f->scadenza,
            'avvisi' => $f->avvisiPagamento($coperti, $noti),
            'nuovo' => $f->ibanMaiUsato($noti),
            'motivo' => match (true) {
                $f->modalita_pagamento !== null && $f->modalita_pagamento !== FatturaRicevuta::BONIFICO => 'si paga con '.$f->nomeModalita(),
                $f->pagamento_diverso => 'è a rate o ha un importo diverso dal totale',
                $iban === null => 'manca l\'IBAN',
                default => null,
            },
        ];
    }

    /** @param  list<string>  $scelti  valori delle voci */
    public function crea(Associazione $associazione, Conto $conto, CarbonInterface $data, array $scelti): DistintaBonifici
    {
        $iban = Iban::pulito($conto->iban);
        if ($iban === null || ! Iban::valido($iban)) {
            throw ValidationException::withMessages(['conto_id' => 'Il conto da cui partono i bonifici non ha un IBAN valido: scrivilo in Conti e casse.']);
        }

        return DB::transaction(function () use ($associazione, $conto, $iban, $data, $scelti): DistintaBonifici {
            // Blocco sull'associazione: due distinte insieme non prendono lo stesso documento
            Associazione::query()->whereKey($associazione->id)->lockForUpdate()->first();
            $voci = $this->daPagare(blocca: true)->filter(fn (array $v): bool => $v['motivo'] === null && in_array($v['valore'], $scelti, true));
            if ($voci->count() !== count(array_unique($scelti))) {
                throw ValidationException::withMessages(['voci' => 'Qualcosa è cambiato mentre sceglievi: controlla di nuovo conti e importi, e scegli un\'altra volta.']);
            }
            foreach ($voci as $voce) {
                // Lo stesso controllo del pagamento: dopo, il bonifico sarebbe già partito
                $documento = $voce['documento'];
                if ($documento instanceof RimborsoSpese && $documento->tipo === RimborsoSpese::TIPO_FORFETTARIO && $documento->socio !== null) {
                    RimborsiSportivi::rifiutaRetribuiti($documento->socio);
                }
            }

            $distinta = DistintaBonifici::create([
                'associazione_id' => $associazione->id,
                'conto_id' => $conto->id,
                'iban' => $iban,
                'esecuzione_il' => $data->toDateString(),
                'messaggio' => 'GA'.now()->format('YmdHis').strtoupper(bin2hex(random_bytes(3))),
                'totale' => $voci->sum(fn (array $v) => ScorporoIva::inCentesimi($v['importo'])) / 100,
            ]);
            foreach ($voci as $voce) {
                $distinta->bonifici()->create([
                    'associazione_id' => $associazione->id,
                    'documento_type' => $voce['documento']->getMorphClass(),
                    'documento_id' => $voce['documento']->id,
                    'beneficiario' => $voce['beneficiario'],
                    'iban' => $voce['iban'],
                    'importo' => $voce['importo'],
                    'causale' => mb_substr($voce['causale'], 0, 140),
                ]);
            }

            return $distinta;
        });
    }

    /**
     * Segna partiti i bonifici in corso, tranne quelli respinti: rimborsi e
     * fatture risultano pagati, con l'uscita in prima nota. Quello che non si
     * riesce a registrare resta in corso, e si riprende da lì.
     *
     * @param  list<string>  $respinti  id dei bonifici non andati a buon fine
     * @return list<string> avvisi da mostrare
     */
    public function esegui(DistintaBonifici $distinta, string $data, array $respinti, ?string $utenteId): array
    {
        $avvisi = [];
        foreach ($distinta->bonifici()->where('esito', Bonifico::ESITO_IN_CORSO)->orderBy('id')->get() as $bonifico) {
            try {
                $avviso = DB::transaction(fn (): ?string => $this->registra($bonifico, $data, in_array($bonifico->id, $respinti, true), $utenteId));
            } catch (ValidationException $e) {
                $avviso = $bonifico->causale.': '.$e->validator->errors()->first();
            }
            if ($avviso !== null) {
                $avvisi[] = $avviso;
            }
        }
        $distinta->refresh()->chiudiSeFinita($data);

        return $avvisi;
    }

    private function registra(Bonifico $bonifico, string $data, bool $respinto, ?string $utenteId): ?string
    {
        // Prima il documento, come fa il suo pagamento: due registrazioni insieme si mettono in fila
        $documento = $bonifico->documento()->lockForUpdate()->first();
        // Riletto e bloccato: un doppio clic non paga due volte
        $bloccato = Bonifico::query()->whereKey($bonifico->id)->where('esito', Bonifico::ESITO_IN_CORSO)->lockForUpdate()->first();
        if ($bloccato === null) {
            return null;
        }
        if ($respinto) {
            $bloccato->update(['esito' => Bonifico::ESITO_RESPINTO]);

            return null;
        }
        if ($documento instanceof RimborsoSpese) {
            $this->rimborsi->paga($documento, $data, 'bonifico', $utenteId, conBonifico: true);
        } elseif ($documento instanceof FatturaRicevuta) {
            $this->fatture->paga($documento, $data, 'bonifico', $documento->categoria_id, $utenteId, conBonifico: true);
        } else {
            $bloccato->update(['esito' => Bonifico::ESITO_ESEGUITO]);

            return $bloccato->causale.': il documento non c\'è più, registra l\'uscita a mano in prima nota.';
        }

        return null;
    }
}
