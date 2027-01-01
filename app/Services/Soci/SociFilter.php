<?php

namespace App\Services\Soci;

use App\Models\Associazione;
use App\Models\CategoriaSocio;
use App\Models\GruppoDinamico;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Rinnovi\TessereInScadenza;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Filtri della lista soci (spec soci §1.9):
 * - ricerca full-text via Scout (miglioramento 14) su nome/cognome/email/CF/numero socio;
 * - stato della tessera: senza una scelta esplicita vale «Tutte» (#372);
 * - gruppo dinamico esclusivo (ignora tutti gli altri filtri, whitelist colonne);
 * - filtri sull'ultima tessera (relazione ultimaTessera);
 * - modalità ASD/SSD (issue #83): qualifica, affiliazione e stagione del
 *   tesseramento sportivo, solo con la modalità accesa. Affiliazione e
 *   stagione valgono sullo stesso tesseramento;
 * - ordinamento (#207): solo le colonne di ColonneElencoSoci::ORDINABILI.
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
        'tessera_stato' => 'all',
        'tessera_template' => 'all',
        'tessera_scadenza' => 'all',
        'gruppo_id' => 'all',
        // f.20 (piano "Gestione 2"): 'all' | 'con' | 'senza' | uuid nucleo
        'nucleo' => 'all',
        // Modalità ASD/SSD (issue #83): 'all' | 'socio' | 'tesserato' | 'socio_tesserato'
        'qualifica' => 'all',
        // Modalità ASD/SSD: 'all' | 'nessuna' (senza tesseramento sportivo) | uuid affiliazione
        'affiliazione' => 'all',
        // Modalità ASD/SSD: 'all' | anno di inizio della stagione del tesseramento sportivo
        'stagione_sportiva' => 'all',
        // Ordinamento (#207): colonna di ColonneElencoSoci::ORDINABILI, con «-» davanti se decrescente
        'ordina' => 'nome',
    ];

    /** Nomi dei filtri per il registro modifiche; l'ordine delle righe non è un filtro. */
    private const NOMI = [
        'search' => 'ricerca', 'status' => 'stato', 'sede_id' => 'sede', 'categoria_ids' => 'categoria',
        'has_tessera' => 'tessera', 'tessera_stato' => 'stato della tessera', 'tessera_template' => 'modello di tessera',
        'tessera_scadenza' => 'scadenza della tessera', 'gruppo_id' => 'gruppo', 'nucleo' => 'nucleo familiare',
        'qualifica' => 'qualifica', 'affiliazione' => 'affiliazione', 'stagione_sportiva' => 'stagione sportiva',
    ];

    /**
     * Filtri che le schede per stato riportano a «tutti»: il numero sulla scheda
     * conta le persone in quello stato, con o senza tessera, e un gruppo
     * dinamico non guarda lo stato (#372).
     */
    public const AZZERATI_DALLE_SCHEDE = ['tessera_stato', 'tessera_scadenza', 'tessera_template', 'has_tessera', 'gruppo_id'];

    /** Filtri che esistono solo con la modalità ASD accesa. */
    private const FILTRI_ASD = ['qualifica', 'affiliazione', 'stagione_sportiva'];

    /** @var array<string, mixed> */
    private array $params;

    public function __construct(array $params, private readonly ?Associazione $associazione = null)
    {
        // Solo i filtri: pagina e preset dell'indirizzo finirebbero nei link
        // delle schede, e il preset riaperto coprirebbe la scheda scelta
        $this->params = array_merge(self::DEFAULTS, array_filter(
            array_intersect_key($params, self::DEFAULTS),
            fn ($v) => $v !== null && $v !== ''
        ));

        if (! is_array($this->params['categoria_ids'])) {
            $this->params['categoria_ids'] = [$this->params['categoria_ids']];
        }

        // Un array dove serve un valore singolo (?status[]=x da un link
        // manomesso) vale come filtro assente, non un errore 500
        foreach (self::DEFAULTS as $chiave => $default) {
            if ($chiave !== 'categoria_ids' && ! is_scalar($this->params[$chiave])) {
                $this->params[$chiave] = $default;
            }
        }

        $this->params['ordina'] = ColonneElencoSoci::ordineValido($this->params['ordina']) ?? self::DEFAULTS['ordina'];

        // Con la modalità ASD spenta, o senza associazione (vista globale del
        // super admin), i selettori ASD non ci sono: un filtro arrivato da un
        // preset o da un vecchio link non deve nascondere soci senza modo di
        // toglierlo (issue #83)
        if (! $this->asdAttiva()) {
            foreach (self::FILTRI_ASD as $chiave) {
                $this->params[$chiave] = self::DEFAULTS[$chiave];
            }
        }
    }

    public function associazione(): ?Associazione
    {
        return $this->associazione;
    }

    /** Modalità ASD accesa per l'associazione del filtro: colonne ASD nell'export. */
    public function asdAttiva(): bool
    {
        return $this->associazione?->asd()->attiva ?? false;
    }

    /** Stagione sportiva filtrata (anno di inizio), o null per tutte. */
    public function stagioneSportiva(): ?int
    {
        $stagione = (string) $this->params['stagione_sportiva'];

        return ctype_digit($stagione) && (int) $stagione >= 2000 && (int) $stagione <= 2100
            ? (int) $stagione
            : null;
    }

    /**
     * Tesseramenti sportivi da precaricare per l'export (una query per
     * blocco di soci): quelli della stagione e dell'affiliazione filtrate,
     * oppure tutti, dalla stagione più recente.
     *
     * @return array<string, \Closure>
     */
    public function relazioneTesseramentiSportivi(): array
    {
        $stagione = $this->stagioneSportiva();
        $affiliazione = (string) $this->params['affiliazione'];
        $perAffiliazione = Str::isUuid($affiliazione);

        // Stessa regola del filtro dell'elenco: le celle mostrano solo i
        // tesseramenti della stagione e dell'affiliazione filtrate
        return ['tesseramentiSportivi' => fn ($q) => $q
            ->when($stagione !== null, fn ($q) => $q->where('stagione', $stagione))
            ->when($perAffiliazione, fn ($q) => $q->where('affiliazione_id', $affiliazione))
            ->orderByDesc('stagione')
            ->orderBy('ente_nome')
            ->orderBy('id')];
    }

    /** @return array<string, mixed> */
    public function params(): array
    {
        return $this->params;
    }

    /** @return array<string, mixed> i filtri in uso con lo stato della scheda scelta */
    public function perScheda(string $stato): array
    {
        return array_merge($this->params, array_fill_keys(self::AZZERATI_DALLE_SCHEDE, 'all'), ['status' => $stato]);
    }

    /** @return array<string, true> nomi dei filtri usati, senza i valori: nella ricerca ci sono dei nomi */
    public function usati(): array
    {
        $usati = array_filter(self::NOMI, fn (string $chiave): bool => $this->params[$chiave] !== self::DEFAULTS[$chiave], ARRAY_FILTER_USE_KEY);

        return array_fill_keys(array_values($usati), true);
    }

    public function isGruppoAttivo(): bool
    {
        return $this->params['gruppo_id'] !== 'all' && filled($this->params['gruppo_id']);
    }

    /** @return Builder<Socio> */
    public function build(): Builder
    {
        $query = Socio::query()
            ->with(['tipoSocio', 'categoriaSocio', 'sede', 'tags', 'ultimaTessera', 'associazione', 'nucleo']);
        $this->ordina($query);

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
        } else {
            // Chi non è stato ammesso non è un socio: si vede solo scegliendo il suo stato
            $query->ammessi();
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

        $this->filtraTesseramentoSportivo($query);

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

        $oggi = OraItaliana::oggi()->toDateString();

        // Filtro stato tessera, saltato per gli stati pending (spec §1.9)
        // e per chi non è stato ammesso: una tessera non l'ha mai avuta
        if ($status !== 'pending' && ! in_array($status, [...$statiPending, Socio::STATO_NON_AMMESSO], true)) {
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

        if ($this->params['tessera_scadenza'] === 'in_scadenza') {
            // Lo stesso criterio della campanella e della dashboard (#336)
            $query->whereHas('tessere', fn (Builder $t) => TessereInScadenza::filtra($t, TessereInScadenza::giorni($this->associazione)));
        } elseif ($this->params['tessera_scadenza'] === 'scadute') {
            $query->whereHas('ultimaTessera', function (Builder $t) use ($oggi) {
                $t->whereNotNull('data_scadenza')->whereDate('data_scadenza', '<', $oggi);
            });
        }

        return $query;
    }

    /**
     * Ordinamento scelto. Chi non ha il dato va in fondo in entrambi i versi e
     * ogni ordine si chiude con cognome, nome e id: senza una chiave unica la
     * paginazione potrebbe ripetere o saltare un socio.
     *
     * @param  Builder<Socio>  $query
     */
    public function ordina(Builder $query): void
    {
        $ordina = (string) $this->params['ordina'];
        $verso = str_starts_with($ordina, '-') ? 'desc' : 'asc';
        $colonna = ltrim($ordina, '-');

        switch ($colonna) {
            case 'nome':
                $query->orderBy('soci.cognome', $verso)->orderBy('soci.nome', $verso)->orderBy('soci.id', $verso);

                return;

            case 'numero_socio':
                $query->orderByRaw(self::soloCifre('soci.numero_socio').' desc')
                    ->orderByRaw(self::comeNumero('soci.numero_socio').' '.$verso)
                    ->orderBy('soci.numero_socio', $verso);
                break;

            case 'tessera':
                // La stessa tessera della relazione ultimaTessera. Senza tessera il
                // primo valore è NULL, che in ordine decrescente sta in fondo
                $ultima = fn (string $valore) => Tessera::query()->selectRaw($valore)
                    ->whereColumn('tessere.socio_id', 'soci.id')
                    ->orderByDesc('tessere.data_emissione')->orderByDesc('tessere.id')->limit(1);
                $query->orderByDesc($ultima(self::soloCifre('tessere.numero_tessera')))
                    ->orderBy($ultima(self::comeNumero('tessere.numero_tessera')), $verso)
                    ->orderBy($ultima('tessere.numero_tessera'), $verso);
                break;

            case 'categoria':
                $query->orderByRaw('case when soci.categoria_socio_id is null then 1 else 0 end')
                    ->orderBy(CategoriaSocio::query()->select('categorie_socio.nome')
                        ->whereColumn('categorie_socio.id', 'soci.categoria_socio_id')->limit(1), $verso);
                break;

            case 'data_nascita':
            case 'data_iscrizione':
                // Una data non si confronta con il testo vuoto: MySQL dà errore
                $query->orderByRaw("case when soci.{$colonna} is null then 1 else 0 end")
                    ->orderBy('soci.'.$colonna, $verso);
                break;

            default:
                $query->orderByRaw("case when coalesce(soci.{$colonna}, '') = '' then 1 else 0 end")
                    ->orderBy('soci.'.$colonna, $verso);
        }

        $query->orderBy('soci.cognome')->orderBy('soci.nome')->orderBy('soci.id');
    }

    /**
     * SQL: 1 se il testo è fatto solo di cifre, altrimenti 0. Si tolgono le
     * cifre e si guarda se resta qualcosa: REGEXP non c'è su sqlite.
     */
    private static function soloCifre(string $colonna): string
    {
        $resto = $colonna;

        foreach (range(0, 9) as $cifra) {
            $resto = "replace({$resto}, '{$cifra}', '')";
        }

        return "case when length({$colonna}) > 0 and length({$resto}) = 0 then 1 else 0 end";
    }

    /** SQL: il valore numerico di un testo di sole cifre, altrimenti NULL. */
    private static function comeNumero(string $colonna): string
    {
        return 'case when '.self::soloCifre($colonna)." = 1 then cast({$colonna} as decimal(50, 0)) else null end";
    }

    /**
     * Affiliazione e stagione sullo stesso tesseramento sportivo: "UISP nella
     * stagione 2026" è chi ha una tessera UISP di quella stagione, non chi ha
     * una UISP qualsiasi e un'altra tessera nel 2026. "nessuna" sono i soci
     * senza tesseramento sportivo (nella stagione, se indicata).
     *
     * @param  Builder<Socio>  $query
     */
    private function filtraTesseramentoSportivo(Builder $query): void
    {
        $affiliazione = (string) $this->params['affiliazione'];
        $stagione = $this->stagioneSportiva();
        $perStagione = fn (Builder $t) => $t->when($stagione !== null, fn (Builder $w) => $w->where('stagione', $stagione));

        if ($affiliazione === 'nessuna') {
            $query->whereDoesntHave('tesseramentiSportivi', $perStagione);

            return;
        }

        $affiliazioneValida = Str::isUuid($affiliazione);

        if (! $affiliazioneValida && $stagione === null) {
            return;
        }

        $query->whereHas('tesseramentiSportivi', fn (Builder $t) => $perStagione($t)
            ->when($affiliazioneValida, fn (Builder $w) => $w->where('affiliazione_id', $affiliazione)));
    }
}
