<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Documento verificabile pubblicamente con un codice breve (#77): ricevuta
 * di una quota, attestato annuale di volontariato o di partecipazione, verbale firmato.
 *
 * Il codice (12 caratteri Crockford base32, stampato come XXXX-XXXX-XXXX
 * insieme al QR) è la capability della verifica: si può digitare a mano e
 * non dipende da numero o anno del documento. L'origine (ricevuta o socio)
 * è polimorfica senza chiave esterna e il contenuto verificabile è
 * un'istantanea: dopo la cancellazione dell'origine il record resta e la
 * verifica risponde "annullato". Lo stesso vale per l'eliminazione
 * dell'associazione: associazione_id diventa NULL e il documento risulta
 * annullato.
 *
 * @property string $id
 * @property string|null $associazione_id
 * @property string $codice
 * @property string $tipo
 * @property string $origine_type
 * @property string $origine_id
 * @property string|null $nominativo_abbreviato
 * @property string|null $riferimento
 * @property Carbon|null $data_documento
 * @property string|null $importo
 * @property string|null $ore
 * @property string|null $impronta
 * @property Carbon|null $annullato_at
 * @property string|null $chiave_valida
 */
class DocumentoVerificabile extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    public const TIPO_RICEVUTA = 'ricevuta';

    public const TIPO_RICEVUTA_DONAZIONE = 'ricevuta_donazione';

    public const TIPO_ATTESTATO_VOLONTARIATO = 'attestato_volontariato';

    public const TIPO_ATTESTATO_PARTECIPAZIONE = 'attestato_partecipazione';

    public const TIPO_VERBALE = 'verbale';

    /** Copie archiviate dei registri (#384): tipo del registro => tipo del documento. */
    public const REGISTRI = [
        RegistroArchiviato::PROTOCOLLO => 'registro_protocollo',
        RegistroArchiviato::LIBRO_SOCI => 'registro_libro_soci',
        RegistroArchiviato::VOLONTARI => 'registro_volontari',
    ];

    public const STATO_VALIDO = 'valido';

    public const STATO_ANNULLATO = 'annullato';

    public const STATO_NON_TROVATO = 'non_trovato';

    protected $table = 'documenti_verificabili';

    protected $fillable = [
        'associazione_id',
        'codice',
        'tipo',
        'origine_type',
        'origine_id',
        'nominativo_abbreviato',
        'riferimento',
        'data_documento',
        'importo',
        'ore',
        'impronta',
        'annullato_at',
        'chiave_valida',
    ];

    protected function casts(): array
    {
        return [
            'data_documento' => 'date',
            'importo' => 'decimal:2',
            'ore' => 'decimal:2',
            'annullato_at' => 'datetime',
        ];
    }

    /**
     * Annullato in modo esplicito oppure rimasto senza associazione
     * (eliminata: la FK è SET NULL).
     */
    public function isAnnullato(): bool
    {
        return $this->annullato_at !== null || $this->associazione_id === null;
    }

    public function stato(): string
    {
        return $this->isAnnullato() ? self::STATO_ANNULLATO : self::STATO_VALIDO;
    }

    /**
     * Codice nella forma stampata, es. "7K2M-Q9XA-4T0B".
     */
    public function getCodiceFormattatoAttribute(): string
    {
        return implode('-', str_split($this->codice, 4));
    }

    /**
     * Etichetta del tipo per la pagina di verifica.
     */
    public function getTipoEtichettaAttribute(): string
    {
        return match ($this->tipo) {
            self::TIPO_RICEVUTA => 'Ricevuta di pagamento quota',
            self::TIPO_RICEVUTA_DONAZIONE => 'Ricevuta di donazione',
            self::TIPO_ATTESTATO_VOLONTARIATO => 'Attestato di volontariato',
            self::TIPO_ATTESTATO_PARTECIPAZIONE => 'Attestato di partecipazione',
            self::TIPO_VERBALE => 'Verbale firmato con codice',
            default => RegistroArchiviato::TIPI[array_search($this->tipo, self::REGISTRI, true)] ?? 'Documento',
        };
    }
}
