<?php

namespace App\Http\Requests\Soci;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Rules\SedeNelPerimetro;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Services\Soci\RequiredFieldsConfig;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Propaganistas\LaravelPhone\Rules\Phone;

/**
 * Regole comuni di creazione/modifica socio (spec soci §1.3/§1.4/§8):
 * - whitelist stato;
 * - CF normalizzato UPPERCASE (vuoto → NULL), checksum reale (miglioramento 9)
 *   e unicità per associazione;
 * - telefono validato con laravel-phone (miglioramento 10);
 * - FK tipo/categoria/sede vincolate al tenant corrente;
 * - campi obbligatori configurabili (saltati per gli stati pending);
 * - campi personalizzati validati server-side per tipo (fix lacuna legacy);
 * - tag_ids validati come appartenenti al tenant (fix lacuna legacy).
 */
abstract class SocioRequest extends FormRequest
{
    /** @var Collection<int, CampoPersonalizzato>|null */
    private ?Collection $campiPersonalizzati = null;

    public function authorize(): bool
    {
        return true; // autorizzazione via SocioPolicy nel controller
    }

    protected function prepareForValidation(): void
    {
        $cf = strtoupper(trim((string) $this->input('codice_fiscale', '')));

        $this->merge([
            'codice_fiscale' => $cf === '' ? null : $cf,
            'stato' => filled($this->input('stato')) ? $this->input('stato') : Socio::STATO_ATTIVO,
            'provincia' => strtoupper(trim((string) $this->input('provincia', ''))) ?: null,
            'privacy_consenso' => $this->boolean('privacy_consenso'),
            'sesso' => strtoupper(trim((string) $this->input('sesso', ''))) ?: null,
            'provincia_nascita' => strtoupper(trim((string) $this->input('provincia_nascita', ''))) ?: null,
            'codice_catastale_nascita' => strtoupper(trim((string) $this->input('codice_catastale_nascita', ''))) ?: null,
        ]);

        // Solo se il form lo contiene: un form senza il campo non lo azzera
        if ($this->has('tutore_codice_fiscale')) {
            $this->merge(['tutore_codice_fiscale' => strtoupper(trim((string) $this->input('tutore_codice_fiscale'))) ?: null]);
        }

        $this->compilaDalCodiceFiscale();
    }

    /**
     * Issue #59: data, sesso e luogo di nascita ricavati dal codice fiscale,
     * solo nei campi lasciati vuoti; se quelli scritti a mano, nome e cognome
     * compresi, non coincidono il salvataggio prosegue con un avviso.
     */
    private function compilaDalCodiceFiscale(): void
    {
        $decoder = app(CodiceFiscaleDecoder::class);
        $dati = $this->only(array_merge(['codice_fiscale'], CodiceFiscaleDecoder::CAMPI));

        // Il codice catastale di nascita non si scrive a mano (campo nascosto):
        // con un codice fiscale valido si ricava sempre da quello, così se il
        // codice fiscale viene corretto non resta quello del codice vecchio
        if ($decoder->decodifica(is_string($dati['codice_fiscale'] ?? null) ? $dati['codice_fiscale'] : null) !== null) {
            $dati['codice_catastale_nascita'] = null;
        }

        $avvisi = $decoder->incoerenze($dati + $this->only(['nome', 'cognome']));
        $compilati = $decoder->compila($dati);

        $this->merge(array_intersect_key($compilati, array_flip(CodiceFiscaleDecoder::CAMPI)));

        if ($avvisi !== [] && $this->hasSession()) {
            $this->session()->flash('warning', 'Controlla i dati anagrafici: '.implode(' ', $avvisi));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $associazioneId = $this->associazioneId();
        $socioId = $this->socioInModifica()?->id;

        $rules = [
            'nome' => ['required', 'string', 'max:100'],
            'cognome' => ['required', 'string', 'max:100'],
            'email' => [
                // Facoltativa, salvo per chi la usa per entrare nell'area soci
                filled($this->socioInModifica()?->password_hash) ? 'required' : 'nullable', 'email', 'max:255',
                Rule::unique('soci', 'email')
                    ->where('associazione_id', $associazioneId)
                    ->ignore($socioId),
            ],
            'data_nascita' => ['nullable', 'date', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'sesso' => ['nullable', Rule::in(['M', 'F'])],
            'luogo_nascita' => ['nullable', 'string', 'max:100'],
            'provincia_nascita' => ['nullable', 'string', 'size:2', 'alpha'],
            'codice_catastale_nascita' => ['nullable', 'string', 'regex:/^[A-Z][0-9]{3}$/'],
            'data_iscrizione' => ['required', 'date'],
            'stato' => ['required', Rule::in(Socio::statiPer($this->socioInModifica()))],
            // Qualifica (modalità ASD/SSD, issue #83): con la modalità spenta il
            // campo non c'è e la qualifica salvata resta com'è
            'qualifica' => [Rule::excludeIf(! $this->modalitaAsdAttiva($associazioneId)), 'sometimes', 'required', Rule::in(array_keys(Socio::QUALIFICHE))],
            'codice_fiscale' => [
                'nullable', 'string', 'max:16', 'codice_fiscale',
                Rule::unique('soci', 'codice_fiscale')
                    ->where('associazione_id', $associazioneId)
                    ->ignore($socioId),
            ],
            'telefono' => ['nullable', 'string', 'max:20', (new Phone)->country(['IT'])->lenient()],
            'indirizzo' => ['nullable', 'string', 'max:255'],
            'citta' => ['nullable', 'string', 'max:100'],
            'provincia' => ['nullable', 'string', 'size:2'],
            'cap' => ['nullable', 'string', 'max:5'],
            'note' => ['nullable', 'string'],
            'privacy_consenso' => ['boolean'],
            'tipo_socio_id' => [
                'nullable',
                Rule::exists('tipi_socio', 'id')->where('associazione_id', $associazioneId),
            ],
            'categoria_socio_id' => [
                'nullable',
                Rule::exists('categorie_socio', 'id')->where('associazione_id', $associazioneId),
            ],
            'sede_id' => SedeNelPerimetro::regole($associazioneId),
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => [
                Rule::exists('tags', 'id')->where('associazione_id', $associazioneId),
            ],
            'genera_tessera' => ['nullable', 'boolean'],
        ];

        // f.22 (piano "Gestione 2"): tutore obbligatorio per i soci minorenni
        // (validazione dinamica sulla data di nascita inviata; saltata per
        // gli stati pending, come gli altri campi obbligatori configurabili)
        $tutoreObbligatorio = $this->isMinorenneInInput() && ! $this->isStatoPending();

        $rules['tutore_nome'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'string', 'max:150'];
        $rules['tutore_telefono'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'string', 'max:30', (new Phone)->country(['IT'])->lenient()];
        $rules['tutore_email'] = [$tutoreObbligatorio ? 'required' : 'nullable', 'email', 'max:255'];
        // Codice fiscale del tutore (issue #83, fase 6): facoltativo, va sulle ricevute come dato di chi paga
        $rules['tutore_codice_fiscale'] = ['nullable', 'string', 'max:16', 'codice_fiscale'];

        if (! $this->isStatoPending()) {
            $rules = $this->applicaCampiObbligatoriConfigurabili($rules);
        }

        return array_merge($rules, $this->regoleCampiPersonalizzati());
    }

    /**
     * Il socio è minorenne in base alla data di nascita inviata? (f.22)
     */
    public function isMinorenneInInput(): bool
    {
        $dataNascita = $this->input('data_nascita');

        if (blank($dataNascita) || ! is_string($dataNascita)) {
            return false;
        }

        try {
            return Carbon::parse($dataNascita)->diffInYears(OraItaliana::oggi()) < 18;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributi = array_merge(RequiredFieldsConfig::LABELS, [
            'nome' => 'Nome',
            'cognome' => 'Cognome',
            'email' => 'Email',
            'data_iscrizione' => 'Data di Iscrizione',
            'numero_socio' => 'Numero Socio',
            'stato' => 'Stato',
            'qualifica' => 'Qualifica',
            'codice_catastale_nascita' => 'Codice catastale di nascita',
            'tutore_nome' => 'Nome del tutore',
            'tutore_telefono' => 'Telefono del tutore',
            'tutore_email' => 'Email del tutore',
            'tutore_codice_fiscale' => 'Codice fiscale del tutore',
        ]);

        // Nei messaggi di errore il campo personalizzato si chiama col suo nome,
        // non "custom field.<uuid>"
        foreach ($this->campiPersonalizzatiDelTenant() as $campo) {
            $attributi['custom_field.'.$campo->id] = $campo->nome_campo;
        }

        return $attributi;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codice_fiscale.unique' => 'Esiste già un socio con lo stesso Codice Fiscale in questa associazione.',
            'codice_fiscale.codice_fiscale' => 'Il Codice Fiscale non è valido.',
            'tutore_nome.required' => 'Il socio è minorenne: indica il nome del tutore.',
            'tutore_telefono.required' => 'Il socio è minorenne: indica il telefono del tutore.',
            'tutore_email.required' => 'Il socio è minorenne: indica l\'email del tutore.',
        ];
    }

    /** Dati anagrafici pronti per il persist (escluse relazioni). */
    public function datiSocio(): array
    {
        return $this->safe()->except(['tag_ids', 'custom_field', 'genera_tessera', 'numero_socio'])
            + (filled($this->validated('numero_socio') ?? null) ? ['numero_socio' => $this->validated('numero_socio')] : []);
    }

    /** @return list<string> */
    public function tagIds(): array
    {
        return array_values((array) ($this->validated('tag_ids') ?? []));
    }

    /** @return array<string, mixed> campo_id => valore */
    public function campiPersonalizzati(): array
    {
        return (array) $this->input('custom_field', []);
    }

    public function isStatoPending(): bool
    {
        return in_array($this->input('stato'), [
            Socio::STATO_IN_ATTESA,
            Socio::STATO_IN_ATTESA_DI_PAGAMENTO,
        ], true);
    }

    protected function socioInModifica(): ?Socio
    {
        $socio = $this->route('socio');

        return $socio instanceof Socio ? $socio : null;
    }

    private function modalitaAsdAttiva(?string $associazioneId): bool
    {
        return $associazioneId !== null
            && (Associazione::query()->find($associazioneId)?->asd()->attiva ?? false);
    }

    protected function associazioneId(): ?string
    {
        return $this->socioInModifica()->associazione_id ?? Socio::currentAssociazioneId();
    }

    /**
     * Aggiunge 'required' ai campi marcati obbligatori nella config del tenant (spec §8).
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function applicaCampiObbligatoriConfigurabili(array $rules): array
    {
        $associazione = Associazione::find($this->associazioneId());
        $config = app(RequiredFieldsConfig::class)->per($associazione, RequiredFieldsConfig::CONTESTO_BACKEND);

        foreach ($config as $campo => $obbligatorio) {
            if (! $obbligatorio || ! isset($rules[$campo])) {
                continue;
            }

            if ($campo === 'privacy_consenso') {
                $rules[$campo] = ['accepted'];

                continue;
            }

            $rules[$campo] = array_values(array_merge(
                ['required'],
                array_filter($rules[$campo], fn ($r) => $r !== 'nullable')
            ));
        }

        return $rules;
    }

    /**
     * Validazione server-side dei campi personalizzati per tipo_campo (spec §5).
     *
     * @return array<string, mixed>
     */
    private function regoleCampiPersonalizzati(): array
    {
        $rules = ['custom_field' => ['nullable', 'array']];
        $pending = $this->isStatoPending();
        $valoriAttuali = $this->valoriAttualiCampiPersonalizzati();

        foreach ($this->campiPersonalizzatiDelTenant() as $campo) {
            $key = "custom_field.{$campo->id}";

            $tipo = match ($campo->tipo_campo) {
                'email' => ['email'],
                'number' => ['numeric'],
                'date' => ['date'],
                'url' => ['url'],
                'select' => [Rule::in($this->opzioniAmmesse($campo, $valoriAttuali[$campo->id] ?? null))],
                'checkbox' => ['in:0,1,on,true'],
                default => ['string', 'max:1000'],
            };

            $rules[$key] = $campo->obbligatorio && ! $pending
                ? array_merge(['required'], $tipo)
                : array_merge(['nullable'], $tipo);
        }

        return $rules;
    }

    /**
     * Opzioni accettate per una select: quelle configurate più il valore già
     * salvato per il socio in modifica, se non è più tra le opzioni (opzione
     * rinominata o rimossa dopo il salvataggio): così il form di modifica non
     * rifiuta né perde un dato inserito legittimamente.
     *
     * @return list<string>
     */
    private function opzioniAmmesse(CampoPersonalizzato $campo, ?string $valoreAttuale): array
    {
        $opzioni = array_values(array_filter(array_map('trim', explode("\n", (string) $campo->opzioni))));

        if (filled($valoreAttuale) && ! in_array($valoreAttuale, $opzioni, true)) {
            $opzioni[] = $valoreAttuale;
        }

        return $opzioni;
    }

    /**
     * @return array<string, string|null> campo_id => valore salvato per il socio in modifica
     */
    private function valoriAttualiCampiPersonalizzati(): array
    {
        $socio = $this->socioInModifica();

        if ($socio === null) {
            return [];
        }

        return $socio->valoriCampiPersonalizzati()->pluck('valore', 'campo_id')->all();
    }

    /**
     * @return Collection<int, CampoPersonalizzato>
     */
    private function campiPersonalizzatiDelTenant(): Collection
    {
        return $this->campiPersonalizzati ??= CampoPersonalizzato::allTenants()
            ->where('associazione_id', $this->associazioneId())
            ->get();
    }
}
