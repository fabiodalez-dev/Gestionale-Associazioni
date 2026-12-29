<?php

namespace App\Http\Requests\Concerns;

/** Coordinate del punto di ritrovo di un evento: tutte e due o nessuna. */
trait CoordinateRitrovo
{
    /** Le mappe copiano «45.464200, 9.190000» in un colpo solo; a mano si scrive anche la virgola. */
    private function preparaCoordinate(): void
    {
        $lat = $this->input('latitudine');
        if (is_string($lat) && preg_match('/^(-?\d{1,2}\.\d+)\s*[,;]\s*(-?\d{1,3}\.\d+)$/', trim($lat), $coppia) === 1 && blank($this->input('longitudine'))) {
            $this->merge(['latitudine' => $coppia[1], 'longitudine' => $coppia[2]]);

            return;
        }
        foreach (['latitudine', 'longitudine'] as $campo) {
            if (is_string($this->input($campo))) {
                $this->merge([$campo => str_replace(',', '.', trim($this->input($campo)))]);
            }
        }
    }

    /** @return array<string, list<string>> */
    private function regoleCoordinate(): array
    {
        return [
            'latitudine' => ['nullable', 'required_with:longitudine', 'decimal:0,15', 'between:-90,90'],
            'longitudine' => ['nullable', 'required_with:latitudine', 'decimal:0,15', 'between:-180,180'],
        ];
    }
}
