<?php

use App\Support\ProxyAttendibili;

/*
|--------------------------------------------------------------------------
| Reverse proxy attendibili
|--------------------------------------------------------------------------
|
| Dietro Nginx, Caddy, Traefik o un tunnel, PHP vede l'IP del proxy al posto
| di quello del visitatore e crede che la richiesta sia in HTTP. Qui si
| elencano gli indirizzi o le reti (CIDR) dei proxy di cui fidarsi, dal solo
| file .env: TRUSTED_PROXIES=127.0.0.1,172.18.0.0/16
|
| Vuoto = nessuno. «*» e le reti troppo ampie si scartano: l'elenco delle voci
| scartate compare in Impostazioni di sistema. La chiave «proxies» la legge il
| middleware TrustProxies di Laravel.
|
*/

$proxy = ProxyAttendibili::leggi(env('TRUSTED_PROXIES'));

return [
    'proxies' => $proxy['ammessi'] ?: null,
    'scartati' => $proxy['scartati'],
];
