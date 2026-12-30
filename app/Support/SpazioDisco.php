<?php

namespace App\Support;

/** Spazio libero sul disco, o null dove l'hosting non lo dice. */
class SpazioDisco
{
    public function libero(string $cartella): ?float
    {
        // Alcuni hosting la disattivano: chiamarla sarebbe un errore, non un avviso
        $byte = function_exists('disk_free_space') ? @disk_free_space($cartella) : false;

        return $byte === false ? null : $byte;
    }
}
