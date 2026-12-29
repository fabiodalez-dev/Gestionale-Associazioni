<?php

namespace App\Http\Requests\ApiV1\Concerns;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** Corpo JSON delle richieste di scrittura dell'API v1, con gli errori nel suo formato. */
trait CorpoJson
{
    /**
     * Si legge il corpo grezzo per distinguere empty_body da invalid_json.
     *
     * @return array<string, mixed>
     */
    protected function corpoJson(Request $richiesta): array
    {
        $grezzo = trim((string) $richiesta->getContent());
        if ($grezzo === '') {
            throw new HttpResponseException($this->errore('empty_body', 'Body JSON mancante.'));
        }
        $dati = json_decode($grezzo, true);
        if (! is_array($dati)) {
            throw new HttpResponseException($this->errore('invalid_json', 'Body JSON non valido.'));
        }
        if ($dati === []) {
            throw new HttpResponseException($this->errore('empty_body', 'Body JSON vuoto.'));
        }

        return $dati;
    }

    /**
     * Senza caratteri di controllo né spazi ai bordi; un testo vuoto vale null,
     * come nei moduli web.
     *
     * @param  array<array-key, mixed>  $dati
     * @return array<array-key, mixed>
     */
    protected function pulisci(array $dati): array
    {
        array_walk_recursive($dati, function (mixed &$valore): void {
            if (is_string($valore)) {
                $pulito = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $valore));
                $valore = $pulito === '' ? null : $pulito;
            }
        });

        return $dati;
    }

    /**
     * Valida o risponde 400 invalid_field, con tutti gli errori in «campi».
     *
     * @param  array<string, mixed>  $dati
     * @param  array<string, mixed>  $regole
     * @param  array<string, string>  $messaggi
     * @param  array<string, string>  $attributi
     * @return array<string, mixed>
     */
    protected function valida(array $dati, array $regole, array $messaggi = [], array $attributi = []): array
    {
        $validatore = Validator::make($dati, $regole, $messaggi, $attributi);
        if ($validatore->fails()) {
            $errori = $validatore->errors();
            $campo = (string) array_key_first($errori->messages());

            throw new HttpResponseException($this->errore('invalid_field', "Valore non valido per il campo '{$campo}': ".$errori->first($campo), ['campi' => $errori->messages()]));
        }

        return $validatore->validated();
    }

    /** @param  array<string, mixed>  $altro */
    protected function errore(string $code, string $message, array $altro = []): JsonResponse
    {
        return response()->json(['success' => false, 'error' => $message, 'code' => $code] + $altro, 400);
    }
}
