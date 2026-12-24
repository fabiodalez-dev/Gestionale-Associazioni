<?php

namespace App\Services\Beneficiari;

use App\Models\Intervento;
use Illuminate\Support\Collection;

/** Numeri sui servizi dati, senza persone: per bandi, progetti e bilancio sociale. */
class ServiziErogati
{
    /** Sotto questo numero di beneficiari una riga può far riconoscere qualcuno. */
    public const SOGLIA = 3;

    /**
     * Con $minimo restano fuori, anche dai totali, i servizi dati a meno beneficiari.
     *
     * @return array{servizi: list<array{nome: string, unita: string, interventi: int, quantita: float, beneficiari: int, persone: int}>, beneficiari: int, persone: int, interventi: int}
     */
    public function riepilogo(string $dal, string $al, ?string $progettoId = null, int $minimo = 1): array
    {
        $righe = Intervento::query()->toBase()
            ->join('beneficiari', 'beneficiari.id', '=', 'interventi.beneficiario_id')
            ->join('tipi_servizio', 'tipi_servizio.id', '=', 'interventi.tipo_servizio_id')
            ->whereDate('interventi.data', '>=', $dal)->whereDate('interventi.data', '<=', $al)
            ->when($progettoId !== null, fn ($q) => $q->where('interventi.progetto_id', $progettoId))
            ->groupBy('interventi.tipo_servizio_id', 'tipi_servizio.nome', 'tipi_servizio.unita', 'interventi.beneficiario_id', 'beneficiari.componenti')
            ->orderBy('tipi_servizio.nome')
            ->selectRaw('interventi.tipo_servizio_id as tipo, tipi_servizio.nome, tipi_servizio.unita, interventi.beneficiario_id as beneficiario, beneficiari.componenti, count(*) as interventi, sum(interventi.quantita) as quantita')
            ->get();
        $righe = $righe->groupBy('tipo')->filter(fn (Collection $del): bool => $del->count() >= $minimo)->flatten(1);

        return [
            'servizi' => $righe->groupBy('tipo')->map(fn (Collection $del): array => [
                'nome' => (string) $del->first()->nome,
                'unita' => (string) $del->first()->unita,
                'interventi' => (int) $del->sum('interventi'),
                'quantita' => round((float) $del->sum('quantita'), 2),
                'beneficiari' => $del->count(),
                'persone' => (int) $del->sum('componenti'),
            ])->values()->all(),
            'beneficiari' => $righe->unique('beneficiario')->count(),
            'persone' => (int) $righe->unique('beneficiario')->sum('componenti'),
            'interventi' => (int) $righe->sum('interventi'),
        ];
    }
}
