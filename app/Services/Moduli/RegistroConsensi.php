<?php

namespace App\Services\Moduli;

use App\Models\Associazione;
use App\Models\Consenso;
use App\Models\Socio;
use App\Settings\ModuliSettings;
use Illuminate\Validation\Rule;

/**
 * Consensi dei moduli pubblici: regole di validazione dai consensi
 * configurati dall'associazione e registrazione con il testo esatto mostrato.
 */
class RegistroConsensi
{
    public const TESTO_PRIVACY = 'Ho letto l\'informativa sul trattamento dei dati personali.';

    /** Con il trattino basso non può coincidere con la chiave di un consenso scritto dall'associazione. */
    public const CHIAVE_STATUTO = 'documento_statuto';

    /** Id dei documenti mostrati nel modulo, per accorgersi se nel frattempo sono cambiati. */
    public const CAMPO_DOCUMENTI = 'documenti_mostrati';

    public function __construct(private readonly DocumentiModulo $documenti) {}

    /**
     * Le caselle del modulo: lo statuto, se va accettato, e i consensi
     * scritti dall'associazione.
     *
     * @return list<array{chiave: string, testo: string, obbligatorio: bool, link_url: ?string}>
     */
    public function elenco(Associazione $associazione): array
    {
        $consensi = $associazione->impostazioni(ModuliSettings::class)->elencoConsensi();
        $statuto = $this->documenti->statutoDaAccettare($associazione);

        return $statuto === null ? $consensi : [[
            'chiave' => self::CHIAVE_STATUTO,
            'testo' => $this->documenti->testoStatuto(),
            'obbligatorio' => true,
            'link_url' => $this->documenti->link($associazione, $statuto),
        ], ...$consensi];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function regole(Associazione $associazione): array
    {
        $regole = ['consensi' => ['nullable', 'array'], self::CAMPO_DOCUMENTI => ['nullable', 'array']];

        foreach ($this->elenco($associazione) as $consenso) {
            $regole['consensi.'.$consenso['chiave']] = $consenso['obbligatorio'] ? ['accepted'] : ['nullable', 'boolean'];
        }

        foreach (array_filter(['statuto' => $this->documenti->statutoDaAccettare($associazione), 'informativa' => $this->documenti->informativa($associazione)]) as $nome => $documento) {
            $regole[self::CAMPO_DOCUMENTI.'.'.$nome] = ['nullable', Rule::in([$documento->id])];
        }

        return $regole;
    }

    /**
     * @return array<string, string>
     */
    public function messaggi(Associazione $associazione): array
    {
        $messaggi = [];
        foreach (['statuto', 'informativa'] as $nome) {
            $messaggi[self::CAMPO_DOCUMENTI.'.'.$nome.'.in'] = __('Un documento è cambiato mentre compilavi: rileggilo e invia di nuovo.');
        }
        foreach ($this->elenco($associazione) as $consenso) {
            $messaggi['consensi.'.$consenso['chiave'].'.accepted'] = __('Per proseguire è necessario accettare: :testo', ['testo' => $consenso['testo']]);
        }

        return $messaggi;
    }

    /**
     * Registra privacy e consensi aggiuntivi (anche quelli non dati).
     *
     * @param  array<string, mixed>  $risposte  chiave => valore inviato
     * @param  ?array<string, mixed>  $documenti  DocumentiModulo::istantanea() dell'invio (null = adesso)
     */
    public function registra(Associazione $associazione, Socio $socio, array $risposte, string $origine, ?string $ip, ?array $documenti = null): void
    {
        $documenti ??= $this->documenti->istantanea($associazione);
        $base = ['associazione_id' => $associazione->id, 'socio_id' => $socio->id, 'origine' => $origine, 'ip' => $ip];

        $this->registraInformativa($associazione, $socio, $origine, $ip, $documenti['informativa'] ?? null);

        $this->registraStatuto($associazione, $socio, $risposte, $origine, $ip, $documenti['statuto'] ?? null);

        foreach ($associazione->impostazioni(ModuliSettings::class)->elencoConsensi() as $consenso) {
            Consenso::query()->withoutGlobalScopes()->create($base + [
                'chiave' => $consenso['chiave'],
                'testo' => $consenso['testo'],
                'accettato' => filter_var($risposte[$consenso['chiave']] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    /**
     * Lo Statuto accettato: da chi compila per sé e, come genitore o tutore,
     * per i familiari minorenni.
     *
     * @param  array<string, mixed>  $risposte
     * @param  ?array{nome: string, impronta: ?string, testo: string}  $documento
     */
    public function registraStatuto(Associazione $associazione, Socio $socio, array $risposte, string $origine, ?string $ip, ?array $documento): void
    {
        if ($documento === null) {
            return;
        }
        Consenso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id,
            'socio_id' => $socio->id,
            'origine' => $origine,
            'ip' => $ip,
            'chiave' => self::CHIAVE_STATUTO,
            'testo' => $documento['testo'],
            'accettato' => filter_var($risposte[self::CHIAVE_STATUTO] ?? false, FILTER_VALIDATE_BOOLEAN),
            ...$this->documento($documento),
        ]);
    }

    /**
     * Solo l'informativa sulla privacy, letta per il socio: per i
     * familiari minorenni la legge chi compila il modulo, come genitore o
     * tutore (i consensi facoltativi restano di chi li ha dati).
     *
     * @param  ?array{nome: string, impronta: ?string}  $documento  il PDF mostrato al posto della pagina
     */
    public function registraInformativa(Associazione $associazione, Socio $socio, string $origine, ?string $ip, ?array $documento = null): void
    {
        Consenso::query()->withoutGlobalScopes()->create([
            'associazione_id' => $associazione->id,
            'socio_id' => $socio->id,
            'origine' => $origine,
            'ip' => $ip,
            'chiave' => Consenso::CHIAVE_PRIVACY,
            'testo' => self::TESTO_PRIVACY,
            'accettato' => true,
            ...$this->documento($documento),
        ]);
    }

    /**
     * @param  ?array{nome: string, impronta: ?string}  $documento
     * @return array{documento_nome: ?string, documento_impronta: ?string}
     */
    private function documento(?array $documento): array
    {
        return ['documento_nome' => $documento['nome'] ?? null, 'documento_impronta' => $documento['impronta'] ?? null];
    }
}
