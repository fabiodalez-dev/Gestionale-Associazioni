<?php

namespace App\Http\Requests\Struttura;

/** Canale Telegram della pagina configurazioni. Token vuoto = resta quello salvato. */
class TelegramRequest extends ConfigurazioniRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'attivo' => ['nullable', 'boolean'],
            'canale' => ['nullable', 'required_if:attivo,1', 'string', 'regex:/^(@[A-Za-z][A-Za-z0-9_]{3,31}|-100[0-9]{5,15})$/D'],
            // Finisce nell'indirizzo della richiesta: solo i caratteri di un token vero
            'bot_token' => ['nullable', 'string', 'regex:/^[0-9]{5,20}:[A-Za-z0-9_-]{30,100}$/D'],
            'rimuovi_token' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'canale.required_if' => 'Scrivi il canale per attivare la pubblicazione.',
            'canale.regex' => 'Scrivi il nome del canale con la chiocciola, per esempio @nomecanale. Per un canale privato serve il numero che inizia con -100.',
            'bot_token.regex' => 'Il token non è valido: copialo per intero da BotFather.',
        ];
    }
}
