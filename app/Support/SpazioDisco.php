<?php

namespace App\Support;

/** Spazio libero sul disco, o null dove l'hosting non lo dice. */
class SpazioDisco
{
    public function libero(string $cartella): ?float
    {
        $byte = @disk_free_space($cartella);

        return $byte === false ? null : $byte;
    }
}
