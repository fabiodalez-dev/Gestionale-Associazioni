<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use App\Settings\AsdFiscoSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ricevuta di pagamento quota (f.21 del piano): una sola ricevuta per
 * quota (unique a DB), numerazione progressiva per tenant e anno
 * (unique associazione+anno+numero), es. "12/2026".
 *
 * Dall'estratto conto del socio (issue #61) anche le prenotazioni pagate
 * degli eventi hanno la loro ricevuta (prenotazione_id, quota_id null), con la
 * stessa numerazione; la causale è nell'istantanea (tipo_quota). Così anche
 * le donazioni (donazione_id, #379).
 */
class Ricevuta extends Model
{
    use BelongsToAssociazione;
    use HasFactory;
    use HasUuids;

    protected $table = 'ricevute';

    protected $fillable = [
        'associazione_id',
        'quota_id',
        'prenotazione_id',
        'pagamento_prenotazione_id',
        'donazione_id',
        // Socio intestatario della ricevuta di una prenotazione all'emissione:
        // le aree riservate la servono solo a lui (issue #61)
        'socio_id',
        'numero',
        // Anno della numerazione: quello solare del pagamento con la
        // stagione sportiva (fase 9), altrimenti l'anno della quota
        'anno',
        // Stagione della quota stampata come anno di riferimento ("2026/27"),
        // solo con la stagione sportiva (fase 9)
        'anno_riferimento',
        'importo',
        'emessa_at',
        // Istantanea all'emissione (issue #20): il PDF non cambia se poi
        // si correggono il socio o la quota
        'intestatario_nome',
        'intestatario_cognome',
        'intestatario_codice_fiscale',
        'numero_socio',
        'tipo_quota',
        'metodo_pagamento',
        'data_pagamento',
        'riferimento_transazione',
        // Dati fiscali dell'istantanea (modalità ASD/SSD, fase 6): vuoti nelle
        // ricevute emesse prima, che si stampano come allora
        'natura',
        'aliquota_iva',
        'imponibile',
        'imposta',
        'nota_fiscale',
        // Nota per la detrazione in attesa di un codice fiscale mancante
        // all'emissione: si completa al primo PDF con i dati presenti
        'detrazione_in_attesa',
        'piede',
        'pagante_nome',
        'pagante_codice_fiscale',
    ];

    /**
     * Cast di numero, importo e date, compresa la data di pagamento
     * dell'istantanea.
     */
    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'anno' => 'integer',
            'importo' => 'decimal:2',
            'aliquota_iva' => 'decimal:2',
            'imponibile' => 'decimal:2',
            'imposta' => 'decimal:2',
            'emessa_at' => 'datetime',
            'data_pagamento' => 'date',
        ];
    }

    /**
     * Numero completo della ricevuta, es. "12/2026".
     */
    public function getNumeroCompletoAttribute(): string
    {
        return $this->numero.'/'.$this->anno;
    }

    /**
     * Vero se la ricevuta ha l'istantanea salvata all'emissione. Basta uno
     * qualsiasi dei campi copiati: se il socio non era disponibile restano
     * comunque quelli della quota. Le ricevute storiche (emesse prima delle
     * colonne) non ne hanno nessuno e il PDF ricade sui dati correnti.
     */
    public function haIstantanea(): bool
    {
        foreach (['intestatario_nome', 'intestatario_cognome', 'tipo_quota', 'metodo_pagamento', 'data_pagamento', 'riferimento_transazione'] as $campo) {
            if ($this->getAttribute($campo) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dati stampati sulla ricevuta: l'istantanea se presente, altrimenti
     * i dati correnti di socio e quota (ricevute storiche).
     *
     * I dati fiscali (modalità ASD/SSD, fase 6) vengono solo dall'istantanea:
     * le ricevute emesse prima o con la modalità spenta non li hanno e
     * stampano il piede di sempre.
     *
     * @return array{intestatario: string|null, codice_fiscale: string|null, numero_socio: string|null, tipo_quota: string|null, metodo_pagamento: string|null, data_pagamento: CarbonInterface|null, riferimento_transazione: string|null, pagante: string|null, pagante_codice_fiscale: string|null, natura: string|null, aliquota_iva: string|null, imponibile: string|null, imposta: string|null, nota_fiscale: string|null, piede: string}
     */
    public function datiStampa(?Quota $quota, ?Socio $socio): array
    {
        return $this->datiPagamento($quota, $socio) + [
            'pagante' => $this->pagante_nome,
            'pagante_codice_fiscale' => $this->pagante_codice_fiscale,
            'natura' => $this->natura,
            'aliquota_iva' => $this->aliquota_iva,
            'imponibile' => $this->imponibile,
            'imposta' => $this->imposta,
            'nota_fiscale' => $this->nota_fiscale,
            'piede' => $this->piede ?? AsdFiscoSettings::PIEDE_PREDEFINITO,
        ];
    }

    /**
     * @return array{intestatario: string|null, codice_fiscale: string|null, numero_socio: string|null, tipo_quota: string|null, metodo_pagamento: string|null, data_pagamento: CarbonInterface|null, riferimento_transazione: string|null}
     */
    private function datiPagamento(?Quota $quota, ?Socio $socio): array
    {
        if ($this->haIstantanea()) {
            // Senza intestatario salvato (socio non disponibile all'emissione)
            // l'unico nome stampabile resta quello del socio corrente
            $conIntestatario = $this->intestatario_nome !== null || $this->intestatario_cognome !== null;

            return [
                'intestatario' => $conIntestatario
                    ? trim($this->intestatario_nome.' '.$this->intestatario_cognome)
                    : ($socio !== null ? trim($socio->nome.' '.$socio->cognome) : null),
                'codice_fiscale' => $conIntestatario ? $this->intestatario_codice_fiscale : $socio?->codice_fiscale,
                'numero_socio' => $conIntestatario
                    ? $this->numero_socio
                    : ($socio?->numero_socio !== null ? (string) $socio->numero_socio : null),
                'tipo_quota' => $this->tipo_quota,
                'metodo_pagamento' => $this->metodo_pagamento,
                'data_pagamento' => $this->data_pagamento,
                'riferimento_transazione' => $this->riferimento_transazione,
            ];
        }

        return [
            'intestatario' => $socio !== null ? trim($socio->nome.' '.$socio->cognome) : null,
            'codice_fiscale' => $socio?->codice_fiscale,
            'numero_socio' => $socio?->numero_socio !== null ? (string) $socio->numero_socio : null,
            'tipo_quota' => $quota?->tipo,
            'metodo_pagamento' => $quota?->metodo_pagamento,
            'data_pagamento' => $quota?->data_pagamento,
            'riferimento_transazione' => $quota?->gateway_transaction_id,
        ];
    }

    /**
     * @return BelongsTo<Quota, $this>
     */
    public function quota(): BelongsTo
    {
        return $this->belongsTo(Quota::class, 'quota_id');
    }

    /**
     * @return BelongsTo<Prenotazione, $this>
     */
    public function prenotazione(): BelongsTo
    {
        return $this->belongsTo(Prenotazione::class, 'prenotazione_id');
    }

    /**
     * @return BelongsTo<Donazione, $this>
     */
    public function donazione(): BelongsTo
    {
        return $this->belongsTo(Donazione::class, 'donazione_id');
    }

    public function isPerPrenotazione(): bool
    {
        return $this->prenotazione_id !== null || $this->pagamento_prenotazione_id !== null;
    }
}
