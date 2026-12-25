<?php

namespace App\Settings;

use App\Models\Utente;
use App\Support\RuoliAssociazione;

/** Sicurezza degli accessi dello staff (pagina «Ruoli e permessi»). Tutto spento in partenza. */
class SicurezzaStaffSettings extends ImpostazioniAssociazione
{
    /** Ruoli e cariche che devono usare il doppio fattore; vuoto = nessun obbligo. */
    public array $doppio_fattore_ruoli;

    /** Se vero il presidente riceve un'email per ogni nuovo amministratore o carica cambiata. */
    public bool $avvisa_cariche;

    public static function group(): string
    {
        return 'sicurezza_staff';
    }

    public static function colonne(): array
    {
        return [];
    }

    /** @return array<string, string> ruolo => etichetta */
    public static function ruoliPossibili(): array
    {
        return [Utente::RUOLO_ADMIN_ASSOCIAZIONE => 'Amministratore'] + array_map(fn (array $r): string => $r['label'], RuoliAssociazione::RUOLI_STAFF);
    }

    protected static function normalizza(array $valori): array
    {
        return [
            'doppio_fattore_ruoli' => array_values(array_intersect(array_keys(self::ruoliPossibili()), (array) ($valori['doppio_fattore_ruoli'] ?? []))),
            'avvisa_cariche' => filter_var($valori['avvisa_cariche'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
