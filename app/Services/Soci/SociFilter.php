<?php

namespace App\Services\Soci;

use App\Models\Associazione;
use App\Models\GruppoDinamico;
use App\Models\Socio;
use App\Settings\TesseramentoSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Filtri della lista soci (spec soci §1.9):
 * - ricerca full-text via Scout (miglioramento 14) su nome/cognome/email/CF/numero socio;
 * - default tessera_stato=attive (saltato per gli stati pending);
 * - gruppo dinamico esclusivo (ignora tutti gli altri filtri, whitelist colonne);
 * - filtri sull'ultima tessera (relazione ultimaTessera).
 */
class SociFilter
{
    /** @var list<string> colonne ammesse nei filtri dei gruppi dinamici */
    public const GRUPPO_WHITELIST = [
        'nome', 'cognome', 'email', 'stato',
        'tipo_socio_id', 'categoria_socio_id', 'sede_id',
        'citta', 'provincia',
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
        // Modalità ASD/SSD (issue #83): 'all' | 'socio' | 'tesserato' | 'socio_tesserato'
        'qualifica' => 'all',
    ];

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

        // Con la modalità ASD spenta il selettore qualifica non c'è: un
        // filtro arrivato da un preset o da un vecchio link non deve
        // nascondere soci senza modo di toglierlo (issue #83)
        if ($this->associazione !== null && ! $this->associazione->asd()->attiva) {
            $this->params['qualifica'] = 'all';
        }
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

        $qualifica = (string) $this->params['qualifica'];

        if (array_key_exists($qualifica, Socio::QUALIFICHE)) {
            $query->where('qualifica', $qualifica);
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
}
