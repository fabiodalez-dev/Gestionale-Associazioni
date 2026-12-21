<?php

use App\Support\ExcelValueBinderSicuro;

/*
| Sovrascrive solo le chiavi indicate di maatwebsite/excel (le altre restano
| quelle del pacchetto: il merge è al primo livello, quindi ogni blocco qui è
| completo):
| - value_binder: niente formule eseguibili negli export;
| - cache: driver "batch" per le celle, così un export XLSX grande tiene in
|   memoria solo un blocco di celle alla volta invece dell'intero foglio
|   (#57); il limite si regola con EXCEL_CACHE_BATCH_MEMORY.
*/
return [
    'value_binder' => [
        'default' => ExcelValueBinderSicuro::class,
    ],

    'cache' => [
        'driver' => env('EXCEL_CACHE_DRIVER', 'batch'),
        'batch' => [
            'memory_limit' => env('EXCEL_CACHE_BATCH_MEMORY', 60000),
        ],
        'illuminate' => [
            'store' => env('EXCEL_CACHE_STORAGE'),
        ],
        'default_ttl' => 10800,
    ],
];
