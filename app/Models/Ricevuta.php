<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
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
 * stessa numerazione; la causale è nell'istantanea (tipo_quota).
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
        // Socio intestatario della ricevuta di una prenotazione all'emissione:
        // le aree riservate la servono solo a lui (issue #61)
        'socio_id',
        'numero',
        'anno',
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
        // Dicitura per la detrazione delle spese sportive dei ragazzi da 5 a
        // 18 anni (issue #113): istantanea di praticante, chi paga e attività
        'detrazione_sport',
        'praticante_nome',
        'praticante_data_nascita',
        'praticante_codice_fiscale',
        'pagante_nome',
        'pagante_codice_fiscale',
        'attivita_sportiva',
        'detrazione_testo',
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
            'emessa_at' => 'datetime',
            'data_pagamento' => 'date',
            'detrazione_sport' => 'boolean',
            'praticante_data_nascita' => 'date',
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
     * La dicitura per la detrazione sportiva si applica ma non è ancora
     * stampabile: all'emissione mancava un codice fiscale (issue #113).
     */
    public function detrazioneInAttesa(): bool
    {
        return $this->detrazione_sport === true && blank($this->detrazione_testo);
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
     * @return array{intestatario: string|null, codice_fiscale: string|null, numero_socio: string|null, tipo_quota: string|null, metodo_pagamento: string|null, data_pagamento: CarbonInterface|null, riferimento_transazione: string|null}
     */
    public function datiStampa(?Quota $quota, ?Socio $socio): array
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

    public function isPerPrenotazione(): bool
    {
        return $this->prenotazione_id !== null;
    }
}
