<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Plugin installati (docs/PLUGIN.md)
    |--------------------------------------------------------------------------
    | Ogni plugin è una cartella dentro «percorso», caricata da chi ha accesso
    | ai file del server. Nasce spento: lo accende il super admin.
    */

    // PLUGIN_ATTIVI=false nel .env li spegne tutti insieme, se il pannello non parte.
    'attivi' => env('PLUGIN_ATTIVI', true),

    'percorso' => env('PLUGIN_PERCORSO') ?: base_path('plugins'),

    // Quali sono accesi. Un file e non una tabella: si legge prima del
    // database e si può correggere a mano.
    'stato' => env('PLUGIN_STATO') ?: storage_path('app/plugin.json'),

    // Secondi concessi alla prova di avvio nel processo separato.
    'attesa_prova' => 60,
];
