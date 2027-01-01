<?php

namespace App\Data\ApiV1;

use App\Models\Quota;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;

/**
 * Quota nelle risposte API v1 (miglioramento 15: DTO laravel-data).
 *
 * I dati del socio (nome/cognome/numero) compaiono solo nella lista paginata
 * /quote; in /quote/{socio_id} il socio è già nel payload esterno.
 *
 * `categoria` distingue la quota associativa dalle quote di corsi, carnet e
 * centri estivi (modalità ASD/SSD, issue #83).
 */
class QuotaData extends Data
{
    public function __construct(
        public string $id,
        public ?int $anno,
        public ?string $importo,
        public ?string $data_scadenza,
        public ?string $data_pagamento,
        public ?string $stato,
        public string $stato_calcolato,
        public ?string $tipo,
        public string $categoria,
        public ?string $note,
        public ?string $codice_pagamento,
        public bool $ricevuta_emessa,
        public ?string $link_pagamento_scade_il,
        public string|Optional|null $nome,
        public string|Optional|null $cognome,
        public string|Optional|null $numero_socio,
        public string|Optional|null $associazione_id,
        public string|Optional|null $associazione_nome,
    ) {}

    public static function fromQuota(Quota $quota, bool $conSocio = false, bool $globale = false): self
    {
        return new self(
            id: $quota->id,
            anno: $quota->anno,
            importo: $quota->importo,
            data_scadenza: $quota->data_scadenza->format('Y-m-d'),
            data_pagamento: $quota->data_pagamento?->format('Y-m-d'),
            // Dalla data di pagamento: la colonna può essere rimasta indietro
            stato: $quota->isPagata() ? Quota::STATO_PAGATA : Quota::STATO_DA_PAGARE,
            // Distingue anche Scaduta e In Scadenza, come i filtri; `stato` resta com'è per chi lo usa già
            stato_calcolato: $quota->statoCalcolato(),
            tipo: $quota->tipo,
            categoria: (string) ($quota->categoria ?? Quota::CATEGORIA_ASSOCIATIVA),
            note: $quota->note,
            // Le quote nate prima della 0.8.0 lo ricevono nel dettaglio: qui può mancare
            codice_pagamento: $quota->codice_pagamento,
            ricevuta_emessa: (bool) $quota->getAttribute('ricevuta_exists'),
            // Solo se c'è e fino a quando vale: il link si chiede con il permesso sui pagamenti
            link_pagamento_scade_il: $quota->hasValidPaymentToken() ? $quota->payment_token_expires?->toIso8601String() : null,
            nome: $conSocio ? $quota->socio?->nome : Optional::create(),
            cognome: $conSocio ? $quota->socio?->cognome : Optional::create(),
            numero_socio: $conSocio ? $quota->socio?->numero_socio : Optional::create(),
            associazione_id: $globale ? $quota->associazione_id : Optional::create(),
            associazione_nome: $globale ? $quota->associazione?->nome : Optional::create(),
        );
    }
}
