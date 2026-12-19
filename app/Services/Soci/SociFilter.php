<?php

namespace App\Services\Soci;

use App\Models\Associazione;
use App\Models\GruppoDinamico;
use App\Models\Socio;
use App\Models\TesseramentoSportivo;
use App\Settings\TesseramentoSettings;
use App\Support\ModalitaSportiva;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Filtri della lista soci (spec soci §1.9):
 * - ricerca full-text via Scout (miglioramento 14) su nome/cognome/email/CF/numero socio;
 * - default tessera_stato=attive (saltato per gli stati pending);
 * - gruppo dinamico esclusivo (ignora tutti gli altri filtri, whitelist colonne);
 * - filtri sull'ultima tessera (relazione ultimaTessera);
 * - tipo di adesione e tesseramento sportivo (#100): tipo di ente, ente e
 *   stagione valgono insieme sullo stesso tesseramento. Senza la modalità
 *   ASD/SSD (#116) questi filtri sono ignorati.
 */
class SociFilter
{
    /** @var list<string> colonne ammesse nei filtri dei gruppi dinamici */
    public const GRUPPO_WHITELIST = [
        'nome', 'cognome', 'email', 'stato',
        'tipo_socio_id', 'categoria_socio_id', 'sede_id',
        'citta', 'provincia', 'tipo_adesione',
    ];

    public const DEFAULTS = [
        'search' => '',
        'status' => 'all',
        'sede_id' => 'all',
        'categoria_ids' => [],
        'has_tessera' => 'all',
        'tessera_stato' => 'attive',
        'tessera_template' => 'all',
        'tessera_scadenza' => 'all',
        'gruppo_id' => 'all',
        // f.20 (piano "Gestione 2"): 'all' | 'con' | 'senza' | uuid nucleo
        'nucleo' => 'all',
        // #100: 'all' | Socio::TIPI_ADESIONE
        'tipo_adesione' => 'all',
        // #100: 'all' | TesseramentoSportivo::TIPI_ENTE | 'nessuno' (senza tesseramento)
        'ente_tipo' => 'all',
        // #100: nome dell'ente ('' = tutti) e stagione sportiva ('all' = tutte)
        'ente_sportivo' => '',
        'stagione_sportiva' => 'all',
    ];

    /** Filtri dei moduli sportivi, ignorati senza la modalità ASD/SSD (#116). */
    private const FILTRI_SPORTIVI = ['tipo_adesione', 'ente_tipo', 'ente_sportivo', 'stagione_sportiva'];

    private readonly bool $sportiva;

    /** @var array<string, mixed> */
    private array $params;

    public function __construct(array $params, private readonly ?Associazione $associazione = null)
    {
        $this->params = array_merge(self::DEFAULTS, array_filter(
            $params,
            fn ($v) => $v !== null && $v !== ''
        ));

        if (! is_array($this->params['categoria_ids'])) {
            $this->params['categoria_ids'] = [$this->params['categoria_ids']];
        }

        // Preset salvati o link con i filtri sportivi: senza la modalità
        // ASD/SSD tornano ai valori predefiniti
        $this->sportiva = ModalitaSportiva::attiva($associazione);
        if (! $this->sportiva) {
            $this->params = array_merge($this->params, array_intersect_key(self::DEFAULTS, array_flip(self::FILTRI_SPORTIVI)));
        }
    }

    /** Modalità ASD/SSD (#116): l'export include le colonne del tesseramento sportivo. */
    public function sportiva(): bool
    {
        return $this->sportiva;
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        return $this->params;
    }

    public function isGruppoAttivo(): bool
    {
        return $this->params['gruppo_id'] !== 'all' && filled($this->params['gruppo_id']);
    }

    /** @return Builder<Socio> */
    public function build(): Builder
    {
        $query = Socio::query()
            ->with(['tipoSocio', 'categoriaSocio', 'sede', 'tags', 'ultimaTessera', 'associazione', 'nucleo'])
            ->orderBy('cognome')
            ->orderBy('nome');

        // Gruppo dinamico esclusivo: applica SOLO i filtri del gruppo (spec §1.9)
        if ($this->isGruppoAttivo()) {
            $gruppo = GruppoDinamico::query()->find($this->params['gruppo_id']);

            // Gruppo eliminato (preset o link vecchio): nessun socio invece di
            // tutti, come in RecipientSelector (issue #63)
            if ($gruppo === null) {
                return $query->whereRaw('1 = 0');
            }

            $gruppo->applicaFiltri($query);

            return $query;
        }

        $search = trim((string) $this->params['search']);

        if ($search !== '') {
            // Ricerca via Scout (driver database): le chiavi vengono poi
            // ri-filtrate dalla query tenant-scoped (difesa in profondità).
            $ids = Socio::search($search)->keys();
            $query->whereIn('soci.id', $ids->all());
        }

        $status = (string) $this->params['status'];
        $statiPending = [Socio::STATO_IN_ATTESA, Socio::STATO_IN_ATTESA_DI_PAGAMENTO];

        // 'pending' è uno stato virtuale: tutte le pre-iscrizioni in attesa
        // (approvazione O pagamento), usato dal banner della pagina soci
        if ($status === 'pending') {
            $query->whereIn('stato', $statiPending);
        } elseif ($status !== 'all' && in_array($status, Socio::STATI, true)) {
            $query->where('stato', $status);
        }

        if ($this->params['sede_id'] !== 'all' && filled($this->params['sede_id'])) {
            $query->where('sede_id', $this->params['sede_id']);
        }

        $categoriaIds = array_values(array_filter((array) $this->params['categoria_ids']));

        if ($categoriaIds !== []) {
            $query->whereIn('categoria_socio_id', $categoriaIds);
        }

        // Filtro nucleo familiare (f.20 — piano "Gestione 2")
        $nucleo = (string) $this->params['nucleo'];

        if ($nucleo === 'con') {
            $query->whereNotNull('nucleo_id');
        } elseif ($nucleo === 'senza') {
            $query->whereNull('nucleo_id');
        } elseif ($nucleo !== 'all' && $nucleo !== '') {
            $query->where('nucleo_id', $nucleo);
        }

        $tipoAdesione = is_scalar($this->params['tipo_adesione']) ? (string) $this->params['tipo_adesione'] : '';

        if (array_key_exists($tipoAdesione, Socio::TIPI_ADESIONE)) {
            $query->where('tipo_adesione', $tipoAdesione);
        }

        $this->filtraTesseramentoSportivo($query);

        if ($this->params['has_tessera'] === 'yes') {
            $query->whereHas('ultimaTessera');
        } elseif ($this->params['has_tessera'] === 'no') {
            $query->whereDoesntHave('ultimaTessera');
        }

        $oggi = Carbon::today()->toDateString();

        // Filtro stato tessera (default 'attive'), saltato per gli stati pending (spec §1.9)
        if ($status !== 'pending' && ! in_array($status, $statiPending, true)) {
            if ($this->params['tessera_stato'] === 'attive') {
                $query->whereHas('ultimaTessera', function (Builder $t) use ($oggi) {
                    $t->where('stato', 'Attiva')
                        ->where(function (Builder $w) use ($oggi) {
                            $w->whereNull('data_scadenza')->orWhereDate('data_scadenza', '>=', $oggi);
                        });
                });
            } elseif ($this->params['tessera_stato'] === 'scadute') {
                $query->whereHas('ultimaTessera', function (Builder $t) use ($oggi) {
                    $t->where(function (Builder $w) use ($oggi) {
                        $w->where('stato', 'Scaduta')->orWhereDate('data_scadenza', '<', $oggi);
                    });
                });
            }
        }

        if ($this->params['tessera_template'] !== 'all' && filled($this->params['tessera_template'])) {
            $query->whereHas('ultimaTessera', fn (Builder $t) => $t->where('template_tessera', $this->params['tessera_template']));
        }

        $giorniNotifica = $this->associazione?->tesseramento()->giorni_notifica_scadenza ?? TesseramentoSettings::GIORNI_PREAVVISO_DEFAULT;

        if ($this->params['tessera_scadenza'] === 'in_scadenza') {
            $limite = Carbon::today()->addDays($giorniNotifica)->toDateString();
            $query->whereHas('ultimaTessera', function (Builder $t) use ($oggi, $limite) {
                $t->whereNotNull('data_scadenza')->whereBetween('data_scadenza', [$oggi, $limite]);
            });
        } elseif ($this->params['tessera_scadenza'] === 'scadute') {
            $query->whereHas('ultimaTessera', function (Builder $t) use ($oggi) {
                $t->whereNotNull('data_scadenza')->whereDate('data_scadenza', '<', $oggi);
            });
        }

        return $query;
    }

    /**
     * Stagione sportiva filtrata, o null: l'export la usa per limitare le
     * colonne del tesseramento a quella stagione.
     */
    public function stagioneSportiva(): ?string
    {
        $stagione = is_scalar($this->params['stagione_sportiva']) ? trim((string) $this->params['stagione_sportiva']) : '';

        return $stagione === '' || $stagione === 'all' ? null : $stagione;
    }

    /**
     * Tesseramenti da mostrare nell'export: quelli della stagione filtrata,
     * oppure tutti, dalla stagione più recente.
     *
     * @return array<string, \Closure>
     */
    public function relazioneTesseramentiSportivi(): array
    {
        $stagione = $this->stagioneSportiva();

        return ['tesseramentiSportivi' => fn ($q) => $q
            ->when($stagione !== null, fn ($q) => $q->where('stagione', $stagione))
            ->orderByDesc('stagione')
            ->orderBy('ente_nome')
            ->orderBy('disciplina')];
    }

    /**
     * Tipo di ente, ente e stagione sullo stesso tesseramento (#100): "FSN
     * nella stagione 2026/2027" è chi ha una tessera FSN di quella stagione,
     * non chi ha una FSN qualsiasi e un'altra tessera nel 2026/2027.
     *
     * @param  Builder<Socio>  $query
     */
    private function filtraTesseramentoSportivo(Builder $query): void
    {
        $enteTipo = is_scalar($this->params['ente_tipo']) ? (string) $this->params['ente_tipo'] : '';

        if ($enteTipo === 'nessuno') {
            $query->whereDoesntHave('tesseramentiSportivi');

            return;
        }

        $tipoValido = array_key_exists($enteTipo, TesseramentoSportivo::TIPI_ENTE);
        $ente = is_scalar($this->params['ente_sportivo']) ? trim((string) $this->params['ente_sportivo']) : '';
        $stagione = $this->stagioneSportiva();

        if (! $tipoValido && $ente === '' && $stagione === null) {
            return;
        }

        $query->whereHas('tesseramentiSportivi', function (Builder $t) use ($tipoValido, $enteTipo, $ente, $stagione): void {
            $t->when($tipoValido, fn (Builder $w) => $w->where('ente_tipo', $enteTipo))
                ->when($ente !== '', fn (Builder $w) => $w->where('ente_nome', $ente))
                ->when($stagione !== null, fn (Builder $w) => $w->where('stagione', $stagione));
        });
    }
}
