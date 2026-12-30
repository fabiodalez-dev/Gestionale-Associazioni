<?php

namespace App\Services\Economia;

use App\Models\Associazione;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Rules\Iban;
use App\Settings\RimborsiVolontariSettings;
use App\Support\Media\CaricaAllegato;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Rimborsi delle spese dei volontari (art. 17 D.Lgs. 117/2017): il volontario
 * chiede con i giustificativi o con autocertificazione nei limiti di legge,
 * l'associazione approva e paga.
 */
class RimborsiVolontari
{
    public function __construct(private readonly PrimaNotaService $primaNota, private readonly DistintaRimborso $distinta) {}

    /**
     * Il modulo firmato c'è quando registra la segreteria: la dichiarazione la
     * fa il volontario, su carta.
     *
     * @param  list<array{data: string, descrizione: string, importo?: mixed, autocertificata?: mixed, km?: mixed, veicolo?: mixed}>  $voci
     * @param  list<UploadedFile>  $file
     * @param  array{iban?: string|null, intestatario_conto?: string|null}  $conto
     */
    public function richiedi(Socio $socio, string $descrizione, array $voci, array $file, ?UploadedFile $modulo = null, ?string $utenteId = null, array $conto = []): RimborsoSpese
    {
        $righe = array_map(fn (array $v) => [
            'data' => $v['data'],
            'descrizione' => $v['descrizione'],
            ...(isset($v['km']) ? $this->chilometri($socio, $v) : ['importo' => round((float) $v['importo'], 2)]),
            'autocertificata' => (bool) ($v['autocertificata'] ?? false),
        ], $voci);
        if (in_array(0.0, array_column($righe, 'importo'), true)) {
            throw ValidationException::withMessages(['voci' => 'Con questi chilometri il rimborso è di zero euro: controlla il numero.']);
        }
        if ($file === [] && in_array(false, array_column($righe, 'autocertificata'), true)) {
            throw ValidationException::withMessages(['file' => 'Allega i giustificativi delle spese non autocertificate.']);
        }

        return DB::transaction(function () use ($socio, $descrizione, $righe, $file, $modulo, $utenteId, $conto): RimborsoSpese {
            // Due richieste insieme non superano il limite
            Socio::query()->whereKey($socio->id)->lockForUpdate()->first();
            $this->controllaLimiti($socio, $righe);

            $rimborso = RimborsoSpese::create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'descrizione' => $descrizione,
                'voci' => $righe,
                'totale' => array_sum(array_column($righe, 'importo')),
                'su_carta' => $modulo !== null,
            ] + $conto);
            if ($modulo !== null) {
                CaricaAllegato::su($rimborso, $modulo, $utenteId, [RimborsoSpese::MODULO_FIRMATO => '1']);
            }
            foreach ($file as $allegato) {
                CaricaAllegato::su($rimborso, $allegato, $utenteId);
            }

            return $rimborso;
        });
    }

    /**
     * L'importo lo calcola il server; tariffa e delibera restano nella riga,
     * così cambiarle dopo non tocca le richieste già fatte. Il conto da solo
     * non prova il viaggio: senza un documento la riga è un'autocertificazione
     * come le altre, con gli stessi limiti.
     *
     * @param  array{km?: mixed, veicolo?: mixed}  $voce
     * @return array{importo: float, km: float, tariffa_km: float, veicolo: string|null, delibera: string}
     */
    private function chilometri(Socio $socio, array $voce): array
    {
        $scelte = Associazione::query()->findOrFail($socio->associazione_id)->impostazioni(RimborsiVolontariSettings::class);
        if (! $scelte->chilometriAttivi()) {
            throw ValidationException::withMessages(['viaggi' => 'I rimborsi a chilometri non sono attivi: servono la delibera e la tariffa.']);
        }
        $km = round((float) ($voce['km'] ?? 0), 1);
        // Con gli interi (decimi di km, decimillesimi di euro): in virgola mobile 25,5 × 0,35 perde un centesimo
        $centesimi = intdiv((int) round($km * 10) * (int) round((float) $scelte->tariffa_km * 10000) + 500, 1000);

        return [
            'importo' => round($centesimi / 100, 2),
            'km' => $km,
            'tariffa_km' => (float) $scelte->tariffa_km,
            'veicolo' => filled($voce['veicolo'] ?? null) ? (string) $voce['veicolo'] : null,
            'delibera' => $scelte->delibera_km,
        ];
    }

    /**
     * Conto su cui fare il bonifico.
     *
     * @param  array{iban: string|null, intestatario_conto: string|null}  $conto
     * @param  bool  $volontario  lo scrive chi ha chiesto il rimborso, dalla sua area
     */
    public function scriviConto(RimborsoSpese $rimborso, array $conto, bool $volontario = false): void
    {
        DB::transaction(function () use ($rimborso, $conto, $volontario): void {
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if (! ($volontario ? $bloccato->ibanDalVolontario() : $bloccato->daPagare())) {
                throw ValidationException::withMessages(['iban' => $volontario && $bloccato->daPagare()
                    ? 'Il rimborso è già approvato: per cambiare il conto scrivi alla segreteria.'
                    : 'La richiesta è già chiusa: il conto non si cambia più.']);
            }
            $bloccato->fermaSeInDistinta('iban');
            $prima = $bloccato->iban;
            $bloccato->update($conto);
            if ($prima === $bloccato->iban && ! $bloccato->wasChanged('intestatario_conto')) {
                return;
            }
            // Il conto intero non va nel registro; che è cambiato, e chi l'ha cambiato, sì
            $corto = fn (?string $iban): ?string => $iban === null ? null : Iban::mascherato($iban);
            activity()->performedOn($bloccato)->causedBy($volontario ? $bloccato->socio : auth()->user())->event('conto')
                ->withProperties(['da' => $corto($prima), 'a' => $corto($bloccato->iban)])
                ->log('Conto per il bonifico cambiato');
        });
    }

    /** Approva o rifiuta, finché il rimborso non è pagato o già rifiutato. */
    public function decidi(RimborsoSpese $rimborso, string $stato, ?string $motivazione, string $utenteId): void
    {
        DB::transaction(function () use ($rimborso, $stato, $motivazione, $utenteId): void {
            // Riletto con il blocco: un pagamento nel frattempo non va sovrascritto
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if (! $bloccato->daPagare()) {
                throw ValidationException::withMessages(['stato' => 'La richiesta è già chiusa o pagata.']);
            }
            $bloccato->fermaSeInDistinta('stato');
            $bloccato->update(['stato' => $stato, 'motivazione' => $motivazione, 'deciso_da' => $utenteId, 'deciso_il' => now()]);
        });
    }

    /**
     * Segna il rimborso pagato e crea l'uscita in prima nota.
     *
     * @param  bool  $conBonifico  lo dice la banca o la distinta dei bonifici, non chi registra a mano
     */
    public function paga(RimborsoSpese $rimborso, string $data, string $metodo, ?string $utenteId, bool $conBonifico = false): void
    {
        DB::transaction(function () use ($rimborso, $data, $metodo, $utenteId, $conBonifico): void {
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if ($bloccato->stato !== RimborsoSpese::STATO_APPROVATO) {
                throw ValidationException::withMessages(['data' => 'Si pagano solo i rimborsi approvati e non ancora pagati.']);
            }
            // Anche se il socio è nel cestino o di un'altra sede
            $socio = $bloccato->socio()->withoutGlobalScopes()->first();
            // Il rapporto retribuito può essere nato dopo la richiesta
            if ($bloccato->tipo === RimborsoSpese::TIPO_FORFETTARIO && $socio !== null) {
                RimborsiSportivi::rifiutaRetribuiti($socio);
            }
            $conto = $bloccato->pagamentoDi($data, $conBonifico, 'data');
            $bloccato->update(['stato' => RimborsoSpese::STATO_PAGATO, 'pagato_il' => $data]);
            $this->primaNota->registraDocumento($bloccato, [
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => (float) $bloccato->totale,
                'data' => $data,
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_RIMBORSI_VOLONTARI, Movimento::TIPO_USCITA)?->id,
                'descrizione' => ($bloccato->tipo === RimborsoSpese::TIPO_FORFETTARIO ? 'Rimborso volontario sportivo — ' : 'Rimborso spese — ').$socio?->nome_completo.', '.$bloccato->descrizione,
                'metodo' => $metodo,
                'conto_id' => $conto,
                'registrato_da' => $utenteId,
            ]);
        });
        // A pagamento confermato (l'estratto conto lo registra dentro la propria
        // transazione): se il PDF non riesce si rifà quando lo si scarica
        DB::afterCommit(fn () => rescue(fn () => $this->distinta->salva($rimborso->refresh())));
    }

    public function annullaPagamento(RimborsoSpese $rimborso): void
    {
        DB::transaction(function () use ($rimborso): void {
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if ($bloccato->stato !== RimborsoSpese::STATO_PAGATO) {
                return;
            }
            $bloccato->update(['stato' => RimborsoSpese::STATO_APPROVATO, 'pagato_il' => null]);
            $this->primaNota->annullaDocumento($bloccato);
            $bloccato->annullaBonifico();
            $bloccato->clearMediaCollection(RimborsoSpese::COLLEZIONE_DISTINTA);
        });
    }

    /**
     * Limiti dell'autocertificazione, contando le altre richieste non rifiutate.
     *
     * @param  list<array{data: string, importo: float, autocertificata: bool}>  $righe
     */
    private function controllaLimiti(Socio $socio, array $righe): void
    {
        $altre = RimborsoSpese::query()->where('socio_id', $socio->id)->where('stato', '!=', RimborsoSpese::STATO_RIFIUTATO)->pluck('voci')->flatten(1);
        $giorni = $mesi = [];
        foreach ([...$altre, ...$righe] as $riga) {
            if (empty($riga['autocertificata'])) {
                continue;
            }
            $centesimi = (int) round((float) $riga['importo'] * 100);
            $giorni[$riga['data']] = ($giorni[$riga['data']] ?? 0) + $centesimi;
            $mese = substr($riga['data'], 0, 7);
            $mesi[$mese] = ($mesi[$mese] ?? 0) + $centesimi;
        }
        // Solo i giorni e i mesi toccati da questa richiesta
        foreach (array_filter($righe, fn (array $r) => $r['autocertificata']) as $riga) {
            if ($giorni[$riga['data']] > RimborsoSpese::LIMITE_GIORNO * 100 || $mesi[substr($riga['data'], 0, 7)] > RimborsoSpese::LIMITE_MESE * 100) {
                throw ValidationException::withMessages(['voci' => 'Con autocertificazione si rimborsano al massimo '.RimborsoSpese::LIMITE_GIORNO.' € al giorno e '.RimborsoSpese::LIMITE_MESE.' € al mese: per il resto servono i giustificativi.']);
            }
        }
    }
}
