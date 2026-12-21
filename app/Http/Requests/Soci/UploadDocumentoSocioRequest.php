<?php

namespace App\Http\Requests\Soci;

use App\Http\Requests\Concerns\RegoleCertificatoMedico;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Upload documento dal dettaglio socio (spec soci §10.2, tab Documenti).
 * Certificato medico: sottotipo, rilascio e scadenza (RegoleCertificatoMedico).
 */
class UploadDocumentoSocioRequest extends FormRequest
{
    use RegoleCertificatoMedico;

    public function authorize(): bool
    {
        return true; // autorizzazione via SocioPolicy nel controller
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => [
                'required', 'file', 'max:10240',
                'mimes:pdf,jpg,jpeg,png,gif,webp,doc,docx,xls,xlsx,odt,ods,txt,csv',
            ],
            'descrizione' => ['nullable', 'string', 'max:1000'],
            // Tipo documento (f.23): string libera, suggerimenti in DocumentoSocio::TIPI_DOCUMENTO
            'tipo_documento' => ['nullable', 'string', 'max:100'],
        ] + $this->regoleCertificato();
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return $this->attributiCertificato();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->messaggiCertificato();
    }
}
