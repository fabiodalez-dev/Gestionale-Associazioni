<?php

namespace App\Http\Requests\Concerns;

use App\Models\Associazione;
use App\Models\DocumentoSocio;
use App\Support\OraItaliana;
use Illuminate\Validation\Rule;

/**
 * Campi del certificato medico nei form di caricamento dei documenti del
 * socio (modalità ASD/SSD, issue #83): sottotipo e data di rilascio. Con
 * la modalità ASD attiva, per un certificato medico sottotipo e scadenza
 * sono obbligatori (senza scadenza il certificato non conta).
 */
trait RegoleCertificatoMedico
{
    /**
     * @return array<string, mixed>
     */
    protected function regoleCertificato(): array
    {
        $asd = $this->modalitaAsdAttiva();

        return [
            'sottotipo' => [
                $asd ? 'required_if:tipo_documento,'.DocumentoSocio::TIPO_CERTIFICATO_MEDICO : 'nullable',
                'nullable',
                Rule::in(array_keys(DocumentoSocio::SOTTOTIPI_CERTIFICATO)),
            ],
            'data_rilascio' => ['nullable', 'date', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'data_scadenza' => [
                $asd ? 'required_if:tipo_documento,'.DocumentoSocio::TIPO_CERTIFICATO_MEDICO : 'nullable',
                'nullable',
                'date',
                // Solo per i certificati: per gli altri documenti il rilascio
                // (nascosto nel form ma inviato) non conta e non si salva
                Rule::when(
                    $this->input('tipo_documento') === DocumentoSocio::TIPO_CERTIFICATO_MEDICO,
                    ['after_or_equal:data_rilascio'],
                ),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function attributiCertificato(): array
    {
        return [
            'sottotipo' => 'tipo di certificato',
            'data_rilascio' => 'data di rilascio',
            'data_scadenza' => 'scadenza',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function messaggiCertificato(): array
    {
        return [
            'sottotipo.required_if' => 'Indica il tipo di certificato medico (agonistico, non agonistico o esenzione).',
            'data_scadenza.required_if' => 'Indica la scadenza del certificato medico.',
            'data_scadenza.after_or_equal' => 'La scadenza non può essere precedente alla data di rilascio.',
            'data_rilascio.before_or_equal' => 'La data di rilascio non può essere nel futuro.',
        ];
    }

    /**
     * Sottotipo e data di rilascio valgono solo per i certificati medici.
     *
     * @return array{sottotipo: string|null, data_rilascio: string|null}
     */
    public function datiCertificato(): array
    {
        $certificato = $this->validated('tipo_documento') === DocumentoSocio::TIPO_CERTIFICATO_MEDICO;

        return [
            'sottotipo' => $certificato ? $this->validated('sottotipo') : null,
            'data_rilascio' => $certificato ? $this->validated('data_rilascio') : null,
        ];
    }

    private function modalitaAsdAttiva(): bool
    {
        $id = session('associazione_id');

        return filled($id) && (Associazione::query()->find($id)?->asd()->attiva ?? false);
    }
}
