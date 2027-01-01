<?php

namespace Tests\Concerns;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Models\Socio;
use App\Support\OraItaliana;

/**
 * Modalità ASD/SSD nei test (issue #83): attivazione con impostazioni e
 * certificati medici senza file su disco.
 */
trait ModalitaAsd
{
    /**
     * @param  array<string, mixed>  $impostazioni
     */
    protected function attivaAsd(Associazione $associazione, array $impostazioni = []): void
    {
        $associazione->asd()->aggiorna(['attiva' => true] + $impostazioni);
    }

    /**
     * @param  array<string, mixed>  $attributi
     */
    protected function certificato(Socio $socio, array $attributi = []): DocumentoSocio
    {
        return DocumentoSocio::withoutGlobalScopes()->create(array_merge([
            'associazione_id' => $socio->associazione_id,
            'socio_id' => $socio->id,
            'nome_file' => 'certificato.pdf',
            'percorso_file' => 'documenti-soci/test/certificato.pdf',
            'tipo_documento' => DocumentoSocio::TIPO_CERTIFICATO_MEDICO,
            'sottotipo' => 'non_agonistico',
            'data_rilascio' => OraItaliana::giorno()->subMonths(2)->toDateString(),
            'data_scadenza' => OraItaliana::giorno()->addMonths(10)->toDateString(),
        ], $attributi));
    }
}
