<?php

namespace App\Http\Requests\ApiV1;

use App\Http\Requests\ApiV1\Concerns\CorpoJson;
use App\Models\CampoPersonalizzato;
use App\Models\Socio;
use App\Rules\SedeNelPerimetro;
use App\Services\ApiV1\ApiClientContext;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Moduli\RegoleCampo;
use App\Services\Soci\CodiceFiscaleDecoder;
use App\Support\OraItaliana;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Propaganistas\LaravelPhone\Rules\Phone;

/**
 * PUT /api/v1/soci/{id} — validazione con parità legacy.
 *
 * Codici errore: empty_body (body assente), invalid_json (JSON malformato),
 * invalid_stato (stato fuori whitelist), invalid_field (valore fuori schema:
 * tipo, lunghezza o campo obbligatorio nullo). L'autorizzazione (permesso soci:write)
 * è gestita dal middleware AuthenticateApiV1.
 */
class UpdateSocioApiRequest extends FormRequest
{
    use CorpoJson;

    /** Stati ammessi dall'API legacy. */
    public const STATI = ['Attivo', 'Sospeso', 'Radiato', 'Deceduto', 'Trasferito'];

    /** Campi aggiornabili fin dalla prima versione dell'API: un testo vuoto resta vuoto. */
    private const CAMPI_PRIMI = [
        'nome', 'cognome', 'email', 'telefono', 'indirizzo',
        'citta', 'provincia', 'cap', 'stato', 'note',
    ];

    /** Aggiunti con la #325: un testo vuoto svuota il campo. */
    private const CAMPI_NUOVI = [
        'data_nascita', 'sesso', 'luogo_nascita', 'provincia_nascita', 'codice_fiscale',
        'tipo_socio_id', 'categoria_socio_id', 'sede_id',
        'tutore_nome', 'tutore_telefono', 'tutore_email', 'tutore_codice_fiscale',
        'volontario_attivo', 'email_opt_out',
    ];

    private const MAIUSCOLI = ['sesso', 'provincia_nascita', 'codice_fiscale', 'tutore_codice_fiscale'];

    private const TUTORE = ['tutore_nome', 'tutore_telefono', 'tutore_email'];

    private Socio|false|null $socio = null;

    /** Il socio da modificare, se la credenziale lo vede. */
    public function socio(): ?Socio
    {
        if ($this->socio === null) {
            $client = $this->attributes->get('api_client');
            // La documentazione in /docs/api legge le regole senza una credenziale
            if (! $client instanceof ApiClientContext) {
                return null;
            }
            $this->socio = Socio::allTenants()->whereKey((string) $this->route('id'))
                ->when(! $client->isGlobale(), fn (Builder $q) => $q->where('associazione_id', $client->associazioneId))
                ->first() ?? false;
        }

        return $this->socio ?: null;
    }

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        $dati = $this->corpoJson($this);
        foreach (self::MAIUSCOLI as $campo) {
            if (is_string($dati[$campo] ?? null)) {
                $dati[$campo] = strtoupper(trim($dati[$campo]));
            }
        }

        return $dati;
    }

    /**
     * Le colonne del socio da scrivere: quelle non previste si ignorano,
     * quelle che mancano restano com'erano.
     *
     * @return array<string, mixed>
     */
    public function anagrafica(): array
    {
        $corpo = $this->validationData();
        $dati = [];
        foreach (self::CAMPI_PRIMI as $campo) {
            if (array_key_exists($campo, $corpo)) {
                $dati[$campo] = is_string($corpo[$campo]) ? (string) $this->pulisci([$corpo[$campo]])[0] : $corpo[$campo];
            }
        }

        $dati += $this->pulisci(array_intersect_key($corpo, array_flip(self::CAMPI_NUOVI)));

        // Dati di nascita mancanti dal codice fiscale, come nella scheda
        $socio = $this->socio();
        if ($socio !== null && filled($dati['codice_fiscale'] ?? null)) {
            $campi = array_flip(CodiceFiscaleDecoder::CAMPI);
            $nascita = ['codice_catastale_nascita' => null] + array_intersect_key($dati, $campi) + $socio->only(CodiceFiscaleDecoder::CAMPI);
            $dati = array_filter(array_intersect_key(app(CodiceFiscaleDecoder::class)->compila($nascita, $dati['codice_fiscale']), $campi), filled(...)) + $dati;
        }

        return $dati;
    }

    /** @return list<string>|null null se i tag non sono nella richiesta e restano quelli che ci sono */
    public function tag(): ?array
    {
        return is_array($tag = $this->validationData()['tag_ids'] ?? null) ? array_values(array_unique($tag)) : null;
    }

    /** @return array<string, mixed> id del campo personalizzato => valore, solo quelli inviati */
    public function campiPersonalizzati(): array
    {
        $valori = $this->validationData()['custom_field'] ?? [];

        // Una casella a false si toglie, come un testo vuoto
        return array_map(fn (mixed $v): mixed => is_bool($v) ? ($v ? '1' : null) : $v, $this->pulisci($valori));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Lunghezze e obbligatorietà allineate allo schema della tabella soci:
        // un valore fuori schema è un errore del client (400), non un 500 dal
        // database (MySQL strict: "Data too long" / NOT NULL) né un dato
        // troncato o non valido salvato in silenzio.
        $associazioneId = $this->socio()?->associazione_id;

        return $this->regolePersonalizzate($associazioneId) + [
            'stato' => ['sometimes', 'string', Rule::in(self::STATI)],
            'nome' => ['sometimes', 'required', 'string', 'max:100'],
            'cognome' => ['sometimes', 'required', 'string', 'max:100'],
            // Si può togliere solo a chi non entra nell'area soci: lo controlla il controller
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:20'],
            'indirizzo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'citta' => ['sometimes', 'nullable', 'string', 'max:100'],
            'provincia' => ['sometimes', 'nullable', 'string', 'max:2'],
            'cap' => ['sometimes', 'nullable', 'string', 'max:5'],
            // TEXT: 65535 BYTE, non caratteri (max: conta i caratteri multibyte uno)
            'note' => ['sometimes', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 65535) {
                    $fail('Il campo note supera la dimensione massima di 65535 byte.');
                }
            }],
            // Una data scritta come numero sfuggirebbe al controllo sui minorenni
            'data_nascita' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d', 'before_or_equal:'.OraItaliana::oggi()->toDateString()],
            'sesso' => ['sometimes', 'nullable', Rule::in(['M', 'F'])],
            'luogo_nascita' => ['sometimes', 'nullable', 'string', 'max:100'],
            'provincia_nascita' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'codice_fiscale' => ['bail', 'sometimes', 'nullable', 'string', 'max:16', 'codice_fiscale'],
            'tipo_socio_id' => ['sometimes', 'nullable', 'string', Rule::exists('tipi_socio', 'id')->where('associazione_id', $associazioneId)],
            'categoria_socio_id' => ['sometimes', 'nullable', 'string', Rule::exists('categorie_socio', 'id')->where('associazione_id', $associazioneId)],
            'sede_id' => ['sometimes', ...SedeNelPerimetro::regole($associazioneId)],
            'tutore_nome' => ['sometimes', 'nullable', 'string', 'max:150'],
            'tutore_telefono' => ['sometimes', 'nullable', 'string', 'max:30', (new Phone)->country(['IT'])->lenient()],
            'tutore_email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'tutore_codice_fiscale' => ['bail', 'sometimes', 'nullable', 'string', 'max:16', 'codice_fiscale'],
            'volontario_attivo' => ['sometimes', 'required', 'boolean'],
            // Solo verso true: riattivare le email spetta al socio
            'email_opt_out' => ['sometimes', 'boolean', 'accepted'],
            'tag_ids' => ['sometimes', 'array', 'list'],
            'tag_ids.*' => ['string', Rule::exists('tags', 'id')->where('associazione_id', $associazioneId)],
        ];
    }

    /**
     * Campi personalizzati dell'associazione, ognuno con il suo tipo.
     *
     * @return array<string, mixed>
     */
    private function regolePersonalizzate(?string $associazioneId): array
    {
        $regole = [];
        $attuali = $this->socio()?->valoriCampiPersonalizzati()->pluck('valore', 'campo_id')->all() ?? [];
        foreach (CampoPersonalizzato::allTenants()->where('associazione_id', $associazioneId)->get() as $campo) {
            // Un'opzione tolta dall'elenco resta valida per chi l'aveva, come nella scheda
            $opzioni = [...RegoleCampo::opzioni($campo->opzioni), ...array_filter([$attuali[$campo->id] ?? null])];
            $regole['custom_field.'.$campo->id] = ['sometimes', ...($campo->tipo_campo === 'checkbox'
                ? ['nullable', 'boolean']
                : [$campo->obbligatorio ? 'required' : 'nullable', ...RegoleCampo::perTipo($campo->tipo_campo, $opzioni)])];
        }
        $noti = array_map(fn (string $r): string => substr($r, 13), array_keys($regole));

        return ['custom_field' => ['sometimes', 'array', function (string $attribute, mixed $value, Closure $fail) use ($noti): void {
            $ignoti = array_diff(array_map(strval(...), array_keys((array) $value)), $noti);
            if ($ignoti !== []) {
                $fail('campi personalizzati inesistenti: '.implode(', ', $ignoti).'.');
            }
        }]] + $regole;
    }

    /**
     * Un minorenne non resta senza tutore: si controlla solo se la richiesta
     * tocca la data di nascita o il tutore o rende attivo chi non lo era,
     * come nella scheda.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $socio = $this->socio();
            if ($socio === null || $validator->errors()->isNotEmpty()) {
                return;
            }
            $dati = $this->anagrafica();
            $dopo = (clone $socio)->fill($dati);
            $inAttesa = fn (Socio $s): bool => in_array($s->stato, [Socio::STATO_IN_ATTESA, Socio::STATO_IN_ATTESA_DI_PAGAMENTO], true);
            // Attivo si diventa anche da «Non ammesso» o rientrando dopo una cessazione
            $entra = $inAttesa($socio) || ($dopo->stato === Socio::STATO_ATTIVO && $socio->stato !== Socio::STATO_ATTIVO);
            if (! $entra && array_intersect_key($dati, array_flip(['data_nascita', 'codice_fiscale', ...self::TUTORE])) === []) {
                return;
            }
            if ($inAttesa($dopo) || ! app(FormIscrizioneService::class)->isMinorenne($dopo->data_nascita?->toDateString())) {
                return;
            }
            foreach (self::TUTORE as $campo) {
                if (blank($dopo->getAttribute($campo))) {
                    $validator->errors()->add($campo, 'il socio è minorenne, serve il tutore.');
                }
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['email_opt_out.accepted' => 'si può solo attivare: per ricevere di nuovo le email decide il socio.'];
    }

    /**
     * Errori di validazione nel formato dell'API v1 (codice invalid_stato o
     * invalid_field) invece del redirect web.
     */
    protected function failedValidation(Validator $validator): void
    {
        $errori = $validator->errors();

        if ($errori->has('stato')) {
            throw new HttpResponseException(
                $this->errore('invalid_stato', 'Valore di stato non valido. Ammessi: '.implode(', ', self::STATI).'.')
            );
        }

        $campo = (string) array_key_first($errori->messages());

        throw new HttpResponseException(
            $this->errore('invalid_field', "Valore non valido per il campo '{$campo}': ".$errori->first($campo), ['campi' => $errori->messages()])
        );
    }
}
