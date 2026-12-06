<?php

namespace App\Http\Requests\Tessere;

use App\Services\Tessere\FormatoStampaTessera;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PDF della singola tessera: ?formato= (a4, cr80, a4-10; issue #47).
 * L'autorizzazione sulla tessera resta nel controller (policy view).
 */
class PdfTesseraRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'formato' => ['nullable', Rule::enum(FormatoStampaTessera::class)],
        ];
    }

    public function formato(): FormatoStampaTessera
    {
        return FormatoStampaTessera::daValore($this->validated('formato'));
    }
}
