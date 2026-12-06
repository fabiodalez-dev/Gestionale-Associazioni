<?php

namespace App\Http\Requests;

use App\Support\LettureDaFile;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * File di letture da un lettore di codici (issue #66): .txt o .csv, un
 * codice per riga (nei .csv la prima colonna), entro dimensione e numero
 * di righe massimi (LettureDaFile::MAX_KB, LettureDaFile::MAX_RIGHE).
 *
 * L'autorizzazione resta al controller (policy sul modello di destinazione).
 */
class CaricaLettureFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:txt,csv', 'extensions:txt,csv', 'max:'.LettureDaFile::MAX_KB],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $file = $this->file('file');
                if ($validator->errors()->has('file') || ! $file instanceof UploadedFile) {
                    return;
                }

                $righe = count(LettureDaFile::codici($file));
                if ($righe === 0) {
                    $validator->errors()->add('file', 'Il file non contiene codici.');
                } elseif ($righe > LettureDaFile::MAX_RIGHE) {
                    $validator->errors()->add('file', 'Il file contiene '.$righe.' codici: il massimo è '.LettureDaFile::MAX_RIGHE.'.');
                }
            },
        ];
    }

    /**
     * Codici del file validato, con il numero di riga.
     *
     * @return array<int, string>
     */
    public function codici(): array
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? LettureDaFile::codici($file) : [];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['file' => 'file delle letture'];
    }
}
