<?php

namespace App\Http\Requests\Quote;

use App\Models\Quota;
use App\Models\Socio;
use App\Services\Economia\PrimaNotaService;
use App\Support\PerimetroSedi;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class StoreQuotaRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Autorizzazione gestita dalla QuotaPolicy nel controller
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Rule::exists NON applica i global scope: il vincolo di tenant va espresso qui
        $tenantId = session('associazione_id') ?? $this->user()?->associazione_id;

        return [
            'socio_id' => [
                'required',
                'uuid',
                Rule::exists('soci', 'id')
                    ->where('associazione_id', $tenantId)
                    ->whereNull('deleted_at'),
                // Rule::exists ignora anche lo scope per sede: un utente limitato
                // (PerimetroSedi) non crea quote per soci fuori dalle sue sedi
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (PerimetroSedi::limitato() && ! Socio::query()->whereKey($value)->exists()) {
                        $fail('Il socio selezionato non esiste in questa associazione.');
                    }
                },
                // Una quota già emessa per errore si deve poter ancora correggere
                function (string $attribute, mixed $value, Closure $fail): void {
                    $quota = $this->route('quota');
                    if (($quota instanceof Quota && $quota->socio_id === $value)
                        || ! Socio::query()->withoutGlobalScopes()->whereKey($value)->where('stato', Socio::STATO_NON_AMMESSO)->exists()) {
                        return;
                    }
                    $fail(Str::ucfirst(Quota::MESSAGGIO_NON_AMMESSO));
                },
            ],
            'anno' => ['required', 'integer', 'between:2000,2100'],
            'importo' => ['required', 'numeric', 'gt:0', 'max:99999999.99'],
            'data_scadenza' => ['required', 'date'],
            'tipo' => ['required', 'string', 'max:100'],
            // Vuota = quota associativa, come prima che si potesse scegliere
            'categoria' => ['sometimes', 'required', Rule::in(Quota::CATEGORIE_A_MANO)],
        ];
    }

    /**
     * I dati con la natura fiscale, che dipende dalla categoria: si riscrive
     * solo quando la categoria si sceglie o cambia, così la quota di un corso
     * tiene quella del corso.
     *
     * @return array<string, mixed>
     */
    public function dati(?Quota $quota = null): array
    {
        $dati = $this->validated();
        $categoria = $dati['categoria'] ?? null;
        $tenantId = (string) ($quota->associazione_id ?? session('associazione_id') ?? $this->user()?->associazione_id);

        return is_string($categoria) && $categoria !== $quota?->categoria ? $dati + PrimaNotaService::fiscoQuotaAMano($tenantId, $categoria) : $dati;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'socio_id' => 'socio',
            'anno' => 'anno',
            'importo' => 'importo',
            'data_scadenza' => 'data di scadenza',
            'tipo' => 'tipo',
            'categoria' => 'categoria',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'socio_id.required' => 'Seleziona un socio.',
            'socio_id.exists' => 'Il socio selezionato non esiste in questa associazione.',
        ];
    }
}
