<?php

namespace App\Http\Requests\FrontendPubblico;

use App\Models\Account;
use App\Models\Associazione;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\Iscrizioni\FormIscrizioneService;
use App\Services\Moduli\RegistroConsensi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Validator;

/**
 * Iscrizione socio dal form pubblico /a/{slug}/iscriviti (guard 'account').
 *
 * Le regole sono DINAMICHE: arrivano da FormIscrizioneService::rules()
 * in base allo schema configurato dal tenant (campi standard visibili/
 * obbligatori + campi personalizzati con i loro tipi reali).
 * Honeypot (spatie) e throttle 5/m sono middleware di rotta.
 */
class IscrizioneSocioRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Aperto anche agli ospiti: l'anti-abuso è su honeypot + throttle
        return true;
    }

    /**
     * Modalità ASD/SSD (fase 8): i riquadri dei familiari lasciati vuoti non
     * contano (il modulo li mostra tutti, chiusi).
     */
    protected function prepareForValidation(): void
    {
        $familiari = $this->input('familiari');
        if (! is_array($familiari)) {
            return;
        }

        $file = $this->file('familiari');
        $compilati = [];
        foreach ($familiari as $indice => $familiare) {
            $haFile = is_array($file) && ($file[$indice]['certificato_file'] ?? null) instanceof UploadedFile;
            $haTesto = is_array($familiare) && collect($familiare)->contains(fn ($v) => is_string($v) && trim($v) !== '');
            if ($haTesto || $haFile) {
                $compilati[$indice] = is_array($familiare) ? $familiare : [];
            }
        }

        $this->merge(['familiari' => $compilati]);
        if (is_array($file)) {
            $this->files->set('familiari', array_intersect_key($file, $compilati));
        }
    }

    /**
     * Un familiare ha un'email sua, non quella di chi compila; per i
     * minorenni informativa e codice fiscale del tutore (erroriFamiliari).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            // Familiari spenti (o modalità ASD spenta): il campo si ignora
            $associazione = $this->associazioneCorrente();
            if ($associazione === null || app(FormIscrizioneService::class)->familiariAmmessi($associazione) < 1) {
                return;
            }
            foreach (app(FormIscrizioneService::class)->erroriFamiliari($associazione, $this->all()) as $campo => $messaggio) {
                $validator->errors()->add($campo, $messaggio);
            }

            $account = $this->user('account');
            $propria = $account instanceof Account ? $account->email : $this->input('email');
            if (! is_string($propria) || trim($propria) === '') {
                return;
            }
            foreach ((array) $this->input('familiari', []) as $indice => $familiare) {
                $email = is_array($familiare) ? ($familiare['email'] ?? null) : null;
                if (is_string($email) && mb_strtolower(trim($email)) === mb_strtolower(trim($propria))) {
                    $validator->errors()->add("familiari.{$indice}.email", __('Ogni familiare ha bisogno di un\'email sua, diversa dalla tua.'));
                }
            }
        });
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(FormIscrizioneService $form): array
    {
        $associazione = $this->associazioneCorrente();

        $dataNascita = $this->input('data_nascita');

        return $associazione !== null
            ? $form->rules(
                $associazione,
                ospite: $this->user('account') === null,
                // f.22: tutore obbligatorio se l'età dichiarata è < 18
                dataNascita: is_string($dataNascita) ? $dataNascita : null,
            )
            : [];
    }

    /**
     * Messaggi dei consensi aggiuntivi obbligatori e, in modalità ASD/SSD,
     * di firma e certificato medico.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        $associazione = $this->associazioneCorrente();

        return $associazione !== null
            ? app(RegistroConsensi::class)->messaggi($associazione) + app(AllegatiIscrizione::class)->messaggi()
            : [];
    }

    /**
     * Nomi leggibili nei messaggi di errore: label italiane per i campi
     * standard, nome configurato per i campi personalizzati.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributi = [];

        foreach (FormIscrizioneService::LABELS as $campo => $label) {
            $attributi[$campo] = app()->isLocale('it') ? mb_strtolower($label) : (string) __($label);
        }

        $attributi += app(AllegatiIscrizione::class)->attributi();

        // Familiari (fase 8)
        $attributi += [
            'familiari' => __('familiari'),
            'familiari.*.nome' => __('nome del familiare'),
            'familiari.*.cognome' => __('cognome del familiare'),
            'familiari.*.email' => __('email del familiare'),
            'familiari.*.data_nascita' => __('data di nascita del familiare'),
            'familiari.*.codice_fiscale' => __('codice fiscale del familiare'),
            'familiari.*.certificato_file' => __('certificato medico del familiare'),
            'familiari.*.certificato_sottotipo' => __('tipo di certificato del familiare'),
            'familiari.*.certificato_scadenza' => __('scadenza del certificato del familiare'),
            'privacy_familiari' => __('informativa per i familiari minorenni'),
        ];

        $associazione = $this->associazioneCorrente();

        if ($associazione !== null) {
            $schema = app(FormIscrizioneService::class)->schema($associazione);

            foreach ($schema['campi_personalizzati'] as $campo) {
                $attributi['custom_field.'.$campo->id] = $campo->nome_campo;
            }
        }

        return $attributi;
    }

    /**
     * Tenant corrente dal parametro di rotta {associazione:slug}.
     */
    public function associazioneCorrente(): ?Associazione
    {
        $associazione = $this->route('associazione');

        return $associazione instanceof Associazione ? $associazione : null;
    }
}
