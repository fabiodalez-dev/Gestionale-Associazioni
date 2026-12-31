<?php

namespace App\Services\Moduli;

use App\Models\AttivitaAdmin;
use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use App\Models\Socio;
use App\Services\Asd\AllegatiIscrizione;
use App\Support\Coordinate;
use App\Support\Media\CaricaAllegato;
use App\Support\Media\RiduciImmagine;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/** Riceve le risposte ai moduli online, dal sito e dall'area soci. */
class RaccoltaRisposte
{
    public function __construct(private readonly AllegatiIscrizione $firma) {}

    public function invia(ModuloOnline $modulo, ?Socio $socio, Request $request): RispostaModulo
    {
        $dati = $request->validate($this->regole($modulo), [
            'consenso.accepted' => __('Per inviare il modulo devi accettare l\'informativa.'),
            'firma_png.required_without' => __('Firma il modulo nel riquadro, oppure scrivi il tuo nome e spunta "Firmo scrivendo il mio nome".'),
        ], $this->nomi($modulo));

        if ($modulo->senza_socio) {
            // Il nome che il file aveva nel telefono o nel computer può dire di chi è
            foreach ($dati['risposte'] ?? [] as $campo => $valore) {
                if ($valore instanceof UploadedFile) {
                    $dati['risposte'][$campo] = new UploadedFile($valore->getRealPath(), 'allegato.'.$valore->guessExtension(), $valore->getMimeType(), test: true);
                }
            }
        }

        return DB::transaction(function () use ($modulo, $socio, $dati): RispostaModulo {
            // Il limite e «una risposta sola» valgono anche con due invii insieme
            $modulo = ModuloOnline::query()->withoutGlobalScopes()->whereKey($modulo->id)->lockForUpdate()->firstOrFail();
            if (($motivo = $modulo->chiusoPerche($socio)) !== null) {
                throw ValidationException::withMessages(['modulo' => $motivo]);
            }
            if (! hash_equals($modulo->condizioni(), (string) $dati['condizioni'])) {
                throw ValidationException::withMessages(['condizioni' => __('L\'informativa è cambiata mentre compilavi: rileggila e invia di nuovo.')]);
            }
            $risposta = RispostaModulo::query()->withoutGlobalScopes()->create([
                'associazione_id' => $modulo->associazione_id, 'modulo_id' => $modulo->id, 'socio_id' => $modulo->senza_socio ? null : $socio?->id,
                'informativa' => $modulo->informativa, 'dati' => $this->valori($modulo, $dati),
                'elimina_il' => now()->addDays($modulo->giorni_conservazione),
            ]);
            try {
                $this->salvaFile($modulo, $risposta, $dati);
            } catch (Throwable $errore) {
                // I file non tornano indietro con la transazione
                $risposta->load('media')->delete();
                throw $errore;
            }
            if ($modulo->crea_attivita) {
                // Una sola attività aperta per modulo, non una per risposta
                AttivitaAdmin::query()->withoutGlobalScopes()->firstOrCreate(
                    ['associazione_id' => $modulo->associazione_id, 'titolo' => mb_substr('Risposte al modulo «'.$modulo->titolo.'»', 0, 200), 'stato' => AttivitaAdmin::STATO_APERTA],
                    ['descrizione' => 'Sono arrivate nuove risposte.', 'scadenza' => ModuloOnline::adesso()->toDateString()],
                );
            }

            return $risposta;
        });
    }

    /** @return array<string, list<mixed>> */
    private function regole(ModuloOnline $modulo): array
    {
        $regole = ['consenso' => ['accepted'], 'condizioni' => ['required', 'string'], 'risposte' => ['array']];
        foreach ($modulo->campi as $campo) {
            $obbligatorio = $campo['obbligatorio'] ? 'required' : 'nullable';
            if ($campo['tipo'] === 'firma') {
                $regole += [
                    'firma_png' => ['bail', ...($campo['obbligatorio'] ? ['required_without:firma_digitata'] : []), 'nullable', 'string', 'max:'.AllegatiIscrizione::FIRMA_LUNGHEZZA_MASSIMA,
                        function (string $attributo, mixed $valore, Closure $fallisci): void {
                            if (! is_string($valore) || $this->firma->ricodificaFirma($valore) === null) {
                                $fallisci(__('La firma è vuota o non è valida: cancellala e firma di nuovo nel riquadro.'));
                            }
                        }],
                    'firma_digitata' => ['nullable', 'in:1'],
                    'firma_nome' => ['required_with:firma_png,firma_digitata', 'nullable', 'string', 'max:150'],
                ];

                continue;
            }
            $regole['risposte.'.$campo['id']] = match ($campo['tipo']) {
                'file' => [$obbligatorio, 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp', function (string $attributo, mixed $valore, Closure $fallisci) use ($modulo): void {
                    if ($valore instanceof UploadedFile && RiduciImmagine::oltreIlLimite($valore)) {
                        $fallisci(__('La foto è troppo grande: scattala con una risoluzione più bassa o caricala in PDF.'));
                    } elseif ($modulo->senza_socio && $valore instanceof UploadedFile && $valore->guessExtension() !== 'pdf' && ! RiduciImmagine::ripulisci($valore)) {
                        // Chi segnala senza nome non deve farsi riconoscere dalla foto
                        $fallisci(__('Non riusciamo a togliere dalla foto il luogo e gli altri dati nascosti: prova con un\'altra foto.'));
                    }
                }],
                'checkbox' => [$campo['obbligatorio'] ? 'accepted' : 'nullable', ...RegoleCampo::perTipo('checkbox')],
                default => [$obbligatorio, ...RegoleCampo::perTipo($campo['tipo'], $campo['opzioni'])],
            };
        }

        return $regole;
    }

    /** @return array<string, string> */
    private function nomi(ModuloOnline $modulo): array
    {
        return ['firma_nome' => __('nome di chi firma')] + collect($modulo->campi)->mapWithKeys(fn (array $campo): array => ['risposte.'.$campo['id'] => $campo['etichetta']])->all();
    }

    /**
     * @param  array<string, mixed>  $dati
     * @return array<string, array{etichetta: string, tipo: string, valore: mixed}>
     */
    private function valori(ModuloOnline $modulo, array $dati): array
    {
        $valori = [];
        foreach ($modulo->campi as $campo) {
            $valore = $dati['risposte'][$campo['id']] ?? null;
            $valori[$campo['id']] = ['etichetta' => $campo['etichetta'], 'tipo' => $campo['tipo'], 'valore' => match ($campo['tipo']) {
                'checkbox' => filter_var($valore, FILTER_VALIDATE_BOOLEAN),
                'file' => $valore instanceof UploadedFile ? CaricaAllegato::etichetta($valore->getClientOriginalName()) : null,
                'firma' => $this->firmato($dati) ? $dati['firma_nome'] : null,
                'coordinate' => is_string($valore) ? Coordinate::leggi($valore) : null,
                default => $valore,
            }];
        }

        return $valori;
    }

    /** @param  array<string, mixed>  $dati */
    private function salvaFile(ModuloOnline $modulo, RispostaModulo $risposta, array $dati): void
    {
        foreach ($modulo->campi as $campo) {
            $file = $dati['risposte'][$campo['id']] ?? null;
            if ($campo['tipo'] === 'file' && $file instanceof UploadedFile) {
                CaricaAllegato::su($risposta, $file, extra: ['campo' => $campo['id']]);
            } elseif ($campo['tipo'] === 'firma' && $this->firmato($dati)) {
                $png = filled($dati['firma_png'] ?? null) ? $this->firma->ricodificaFirma($dati['firma_png']) : $this->firma->firmaDigitata($dati['firma_nome']);
                $risposta->addMediaFromString((string) $png)->usingName('firma')->usingFileName(bin2hex(random_bytes(16)).'.png')
                    ->withCustomProperties(['campo' => $campo['id'], 'nome_originale' => 'firma.png'])->toMediaCollection(RispostaModulo::COLLEZIONE_ALLEGATI);
            }
        }
    }

    /** @param  array<string, mixed>  $dati */
    private function firmato(array $dati): bool
    {
        return filled($dati['firma_png'] ?? null) || filled($dati['firma_digitata'] ?? null);
    }
}
