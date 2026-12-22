<?php

namespace App\Services\Economia;

use App\Http\Controllers\AllegatiController;
use App\Models\Movimento;
use App\Models\RimborsoSpese;
use App\Models\Socio;
use App\Support\Media\NomeFileSicuro;
use App\Support\Media\RiduciImmagine;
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
    public function __construct(private readonly PrimaNotaService $primaNota) {}

    /**
     * @param  list<array{data: string, descrizione: string, importo: mixed, autocertificata?: mixed}>  $voci
     * @param  list<UploadedFile>  $file
     */
    public function richiedi(Socio $socio, string $descrizione, array $voci, array $file): RimborsoSpese
    {
        $righe = array_map(fn (array $v) => [
            'data' => $v['data'],
            'descrizione' => $v['descrizione'],
            'importo' => round((float) $v['importo'], 2),
            'autocertificata' => (bool) ($v['autocertificata'] ?? false),
        ], $voci);
        if ($file === [] && in_array(false, array_column($righe, 'autocertificata'), true)) {
            throw ValidationException::withMessages(['file' => 'Allega i giustificativi delle spese non autocertificate.']);
        }

        return DB::transaction(function () use ($socio, $descrizione, $righe, $file): RimborsoSpese {
            // Due richieste insieme non superano il limite
            Socio::query()->whereKey($socio->id)->lockForUpdate()->first();
            $this->controllaLimiti($socio, $righe);

            $rimborso = RimborsoSpese::create([
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'descrizione' => $descrizione,
                'voci' => $righe,
                'totale' => array_sum(array_column($righe, 'importo')),
            ]);
            foreach ($file as $allegato) {
                RiduciImmagine::applica($allegato);
                $rimborso->addMedia($allegato)
                    ->usingName(pathinfo($allegato->getClientOriginalName(), PATHINFO_FILENAME))
                    ->usingFileName(NomeFileSicuro::per($allegato, '', explode(',', AllegatiController::ESTENSIONI)))
                    ->withCustomProperties(['nome_originale' => mb_substr((string) preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '-', $allegato->getClientOriginalName()), 0, 200)])
                    ->toMediaCollection(RimborsoSpese::COLLEZIONE_ALLEGATI);
            }

            return $rimborso;
        });
    }

    /** Approva o rifiuta, finché il rimborso non è pagato o già rifiutato. */
    public function decidi(RimborsoSpese $rimborso, string $stato, ?string $motivazione, string $utenteId): void
    {
        DB::transaction(function () use ($rimborso, $stato, $motivazione, $utenteId): void {
            // Riletto con il blocco: un pagamento nel frattempo non va sovrascritto
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if (! in_array($bloccato->stato, [RimborsoSpese::STATO_RICHIESTO, RimborsoSpese::STATO_APPROVATO], true)) {
                throw ValidationException::withMessages(['stato' => 'La richiesta è già chiusa o pagata.']);
            }
            $bloccato->update(['stato' => $stato, 'motivazione' => $motivazione, 'deciso_da' => $utenteId, 'deciso_il' => now()]);
        });
    }

    /**
     * Segna il rimborso pagato e crea l'uscita in prima nota.
     */
    public function paga(RimborsoSpese $rimborso, string $data, string $metodo, ?string $utenteId): void
    {
        DB::transaction(function () use ($rimborso, $data, $metodo, $utenteId): void {
            $bloccato = RimborsoSpese::query()->lockForUpdate()->findOrFail($rimborso->id);
            if ($bloccato->stato !== RimborsoSpese::STATO_APPROVATO) {
                throw ValidationException::withMessages(['data' => 'Si pagano solo i rimborsi approvati e non ancora pagati.']);
            }
            $bloccato->update(['stato' => RimborsoSpese::STATO_PAGATO, 'pagato_il' => $data]);
            $this->primaNota->registraDocumento($bloccato, [
                'associazione_id' => $bloccato->associazione_id,
                'tipo' => Movimento::TIPO_USCITA,
                'importo' => (float) $bloccato->totale,
                'data' => $data,
                'categoria_id' => $this->primaNota->categoria($bloccato->associazione_id, PrimaNotaService::CATEGORIA_RIMBORSI_VOLONTARI, Movimento::TIPO_USCITA)?->id,
                'descrizione' => 'Rimborso spese — '.$bloccato->socio?->nome_completo.', '.$bloccato->descrizione,
                'metodo' => $metodo,
                'registrato_da' => $utenteId,
            ]);
        });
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
