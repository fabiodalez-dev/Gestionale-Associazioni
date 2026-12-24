<?php

namespace App\Services\Economia;

use App\Models\Conto;
use App\Models\Giroconto;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Unico punto che sposta denaro fra due conti. */
class Giroconti
{
    /** @param array{data: string, importo: float|string, descrizione?: string|null} $dati */
    public static function registra(Conto $da, Conto $a, array $dati, ?string $utenteId): Giroconto
    {
        foreach ([$da, $a] as $conto) {
            if ($conto->saldo_dal->toDateString() > $dati['data']) {
                throw ValidationException::withMessages(['data' => "Il conto {$conto->nome} parte dal {$conto->saldo_dal->format('d/m/Y')}."]);
            }
        }

        return DB::transaction(function () use ($da, $a, $dati, $utenteId): Giroconto {
            ChiusuraEsercizio::controllaGiorno($da->associazione_id, $dati['data']);

            return Giroconto::query()->create($dati + ['associazione_id' => $da->associazione_id, 'da_conto_id' => $da->id, 'a_conto_id' => $a->id, 'registrato_da' => $utenteId]);
        });
    }
}
