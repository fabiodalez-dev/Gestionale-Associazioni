<?php

namespace App\Services\Iscrizioni;

use App\Models\Associazione;
use App\Models\CampoPersonalizzato;
use App\Models\Documento;
use App\Models\Sede;
use App\Models\TipoSocio;
use App\Services\Asd\AllegatiIscrizione;
use App\Services\Moduli\DocumentiModulo;
use App\Services\Moduli\RegistroConsensi;
use App\Services\Moduli\RegoleCampo;
use App\Settings\AsdSettings;

/**
 * Il modulo di iscrizione visto dall'API (#325): gli stessi campi, regole e
 * consensi della pagina web, senza ciò che un JSON non può portare (firma,
 * certificato medico) e senza i familiari.
 */
class IscrizioneApi
{
    /** Campi della richiesta che non fanno parte del modulo. */
    public const OPZIONI = ['associazione_id', 'conferma_email', 'ip_richiedente', 'referral_codice', 'versione'];

    private const CAMPI_FAMILIARI = ['familiari', 'privacy_familiari'];

    public function __construct(
        private readonly FormIscrizioneService $form,
        private readonly AllegatiIscrizione $allegati,
        private readonly RegistroConsensi $consensi,
        private readonly DocumentiModulo $documenti,
    ) {}

    /**
     * Che cosa chiede il modulo adesso, per costruire una domanda.
     *
     * @return array<string, mixed>
     */
    public function schema(Associazione $associazione): array
    {
        $schema = $this->form->schema($associazione);
        $documento = fn (?Documento $d): ?array => $d === null ? null : ['id' => $d->id, 'nome' => $d->nome_file, 'url' => $this->documenti->link($associazione, $d)];
        $istantanea = $this->documenti->istantanea($associazione);

        return [
            'iscrizioni_aperte' => (bool) $associazione->iscrizioni()->iscrizioni_socio_aperte,
            'modalita' => $associazione->isIscrizioneDiretta() ? 'diretta' : 'preiscrizione',
            // Senza, la domanda si può fare solo dalla pagina web
            'da_api' => ! $this->soloDallaPagina($associazione) && ! $this->documenti->statutoNonApribile($associazione),
            'versione' => $this->versione($associazione),
            'modulo_web' => route('pubblico.iscriviti', ['associazione' => $associazione->slug]),
            'campi_standard' => collect([
                ...array_map(fn (string $c): array => ['campo' => $c, 'visibile' => true, 'obbligatorio' => true], ['nome', 'cognome', 'email', 'privacy']),
                ...$schema['campi_standard'],
            ])->where('visibile', true)->map(fn (array $riga): array => [
                'campo' => $riga['campo'],
                'nome' => FormIscrizioneService::LABELS[$riga['campo']] ?? ucfirst($riga['campo']),
                'obbligatorio' => $riga['obbligatorio'],
            ])->values()->all(),
            // Obbligatori se dalla data di nascita chi si iscrive è minorenne
            'campi_tutore' => $this->form->raccoglieDataNascita($schema) ? array_filter([
                'tutore_nome', 'tutore_telefono', 'tutore_email',
                $this->form->codiceFiscaleTutore($associazione) === AsdSettings::MODULO_NO ? null : 'tutore_codice_fiscale',
            ]) : [],
            'campi_personalizzati' => $schema['campi_personalizzati']->map(fn (CampoPersonalizzato $campo): array => [
                'id' => $campo->id,
                'nome' => $campo->nome_campo,
                'tipo' => $campo->tipo_campo,
                'opzioni' => $campo->tipo_campo === 'select' ? RegoleCampo::opzioni($campo->opzioni) : [],
                'obbligatorio' => $campo->obbligatorio && $campo->tipo_campo !== 'checkbox',
            ])->values()->all(),
            'consensi' => $this->consensi->elenco($associazione),
            // Quella da mostrare accanto a «privacy»: il PDF scelto o, senza, la pagina del gestionale
            'informativa_url' => $this->documenti->linkInformativa($associazione),
            'documenti' => [
                'statuto' => ($d = $documento($this->documenti->statuto($associazione))) === null ? null : $d + ['sha256' => $istantanea['statuto']['impronta'] ?? null],
                'informativa' => ($d = $documento($this->documenti->informativa($associazione))) === null ? null : $d + ['sha256' => $istantanea['informativa']['impronta'] ?? null],
            ],
            // Solo per sapere quali esistono: li assegna la segreteria
            'tipi_socio' => TipoSocio::allTenants()->where('associazione_id', $associazione->id)->orderBy('nome')->get(['id', 'nome'])->map->only(['id', 'nome'])->all(),
            'sedi' => Sede::allTenants()->where('associazione_id', $associazione->id)->orderBy('nome')->get(['id', 'nome'])->map->only(['id', 'nome'])->all(),
        ];
    }

    /**
     * Impronta dei testi da accettare: chi la rimanda con la domanda è sicuro
     * che si registri ciò che la persona ha letto.
     */
    public function versione(Associazione $associazione): string
    {
        return substr(hash('sha256', json_encode([
            $this->consensi->elenco($associazione), $this->documenti->istantanea($associazione), $this->documenti->linkInformativa($associazione),
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** Firma o certificato obbligatori: un JSON non li può portare. */
    public function soloDallaPagina(Associazione $associazione): bool
    {
        return in_array(AsdSettings::MODULO_OBBLIGATORIA, $this->allegati->modalita($associazione), true);
    }

    /**
     * Le regole della pagina web per chi non ha un account.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, list<mixed>>
     */
    public function regole(Associazione $associazione, array $dati): array
    {
        $nascita = $dati['data_nascita'] ?? null;
        $regole = array_diff_key(
            $this->form->rules($associazione, ospite: true, dataNascita: is_string($nascita) ? $nascita : null),
            $this->allegati->regole($associazione),
        );

        // Nel JSON una data può essere un numero, che «date» accetta ma che
        // sfuggirebbe alle regole sui minorenni
        if (isset($regole['data_nascita'])) {
            array_push($regole['data_nascita'], 'string', 'date_format:Y-m-d');
        }

        return array_filter($regole, fn (string $campo): bool => ! in_array(strtok($campo, '.'), self::CAMPI_FAMILIARI, true), ARRAY_FILTER_USE_KEY) + [
            'conferma_email' => ['sometimes', 'boolean'],
            'ip_richiedente' => ['nullable', 'ip'],
            'referral_codice' => ['nullable', 'string', 'max:50'],
            'versione' => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * I campi che il modulo non chiede si rifiutano invece di perderli in
     * silenzio: per esempio con la data di nascita nascosta non scattano le
     * regole sui minorenni.
     *
     * @param  array<string, mixed>  $dati
     * @param  array<string, list<mixed>>  $regole
     * @return list<string>
     */
    public function nonPrevisti(array $dati, array $regole): array
    {
        $inviati = [];
        foreach ($dati as $campo => $valore) {
            if (in_array($campo, ['consensi', 'custom_field', RegistroConsensi::CAMPO_DOCUMENTI], true) && is_array($valore)) {
                foreach (array_keys($valore) as $chiave) {
                    $inviati[] = $campo.'.'.$chiave;
                }
            } else {
                $inviati[] = (string) $campo;
            }
        }

        return array_values(array_diff($inviati, array_keys($regole), self::OPZIONI));
    }

    /**
     * Le caselle in JSON sono true o false; nel modulo sono «1» o assenti.
     *
     * @param  array<string, mixed>  $dati
     * @return array<string, mixed>
     */
    public function comeDalModulo(array $dati): array
    {
        if (is_array($dati['custom_field'] ?? null)) {
            $dati['custom_field'] = array_map(fn (mixed $v): mixed => is_bool($v) ? ($v ? '1' : null) : $v, $dati['custom_field']);
        }

        return $dati;
    }
}
