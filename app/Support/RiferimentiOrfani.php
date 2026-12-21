<?php

namespace App\Support;

use App\Models\Associazione;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Riferimenti a entità eliminate (issue #63): configurazioni che puntano a un
 * gruppo, una sede, una categoria, un tipo socio, un nucleo o un campo
 * personalizzato che non esiste più. Il dato non si perde in silenzio: le
 * pagine lo mostrano e il check di salute lo conta.
 *
 * Tipi rilevati:
 * - preset_soci: preset salvati della lista soci (gruppo_id, sede_id,
 *   categoria_ids, nucleo);
 * - gruppi_dinamici: filtri_json con tipo_socio_id, categoria_socio_id, sede_id;
 * - operatori_senza_sedi: utenti con limitato_sedi senza nessuna sede
 *   assegnata (non vedono nessun socio);
 * - campi_preiscrizione: id in campi_personalizzati_preiscrizione inesistenti.
 *
 * Le query leggono le tabelle direttamente (niente scope di tenant): il
 * filtro sull'associazione è esplicito.
 */
class RiferimentiOrfani
{
    public const TIPI = [
        'preset_soci' => 'Preset dei soci',
        'gruppi_dinamici' => 'Gruppi dinamici',
        'operatori_senza_sedi' => 'Operatori senza sedi',
        'campi_preiscrizione' => 'Campi della preiscrizione',
    ];

    /**
     * @return array{
     *     preset_soci: list<array{id: string, nome: string, campi: array<string, list<string>>}>,
     *     gruppi_dinamici: list<array{id: string, nome: string, campi: array<string, list<string>>}>,
     *     operatori_senza_sedi: list<array{id: string, nome: string}>,
     *     campi_preiscrizione: list<string>
     * }
     */
    public function perAssociazione(string $associazioneId): array
    {
        return [
            'preset_soci' => $this->presetSoci($associazioneId),
            'gruppi_dinamici' => $this->gruppiDinamici($associazioneId),
            'operatori_senza_sedi' => $this->operatoriSenzaSedi($associazioneId),
            'campi_preiscrizione' => $this->campiPreiscrizione($associazioneId),
        ];
    }

    /**
     * Conteggi per tipo più il totale, di un'associazione o di tutte.
     *
     * @return array<string, int>
     */
    public function conta(?string $associazioneId = null): array
    {
        $ids = $associazioneId !== null
            ? [$associazioneId]
            : DB::table('associazioni')->pluck('id')->all();

        $conteggi = array_fill_keys(array_keys(self::TIPI), 0);

        foreach ($ids as $id) {
            foreach ($this->perAssociazione((string) $id) as $tipo => $voci) {
                $conteggi[$tipo] += count($voci);
            }
        }

        $conteggi['totale'] = array_sum($conteggi);

        return $conteggi;
    }

    /**
     * Valori di un preset dei soci che non esistono più, per campo.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, list<string>>
     */
    public function mancantiNelPreset(string $associazioneId, array $params): array
    {
        $mancanti = [];

        $gruppo = $params['gruppo_id'] ?? null;
        if (is_string($gruppo) && $gruppo !== '' && $gruppo !== 'all') {
            $mancanti['gruppo_id'] = $this->inesistenti('gruppi_dinamici', $associazioneId, [$gruppo]);
        }

        $sede = $params['sede_id'] ?? null;
        if (is_string($sede) && $sede !== '' && $sede !== 'all') {
            $mancanti['sede_id'] = $this->inesistenti('sedi', $associazioneId, [$sede]);
        }

        $categorie = array_values(array_filter((array) ($params['categoria_ids'] ?? []), fn ($v) => is_string($v) && $v !== ''));
        if ($categorie !== []) {
            $mancanti['categoria_ids'] = $this->inesistenti('categorie_socio', $associazioneId, $categorie);
        }

        $nucleo = $params['nucleo'] ?? null;
        if (is_string($nucleo) && ! in_array($nucleo, ['', 'all', 'con', 'senza'], true)) {
            $mancanti['nucleo'] = $this->inesistenti('nuclei', $associazioneId, [$nucleo]);
        }

        // Modalità ASD/SSD (issue #83): affiliazione sportiva eliminata
        $affiliazione = $params['affiliazione'] ?? null;
        if (is_string($affiliazione) && Str::isUuid($affiliazione)) {
            $mancanti['affiliazione'] = $this->inesistenti('affiliazioni_sportive', $associazioneId, [$affiliazione]);
        }

        return array_filter($mancanti);
    }

    /**
     * Valori dei filtri di un gruppo dinamico che non esistono più, per campo.
     *
     * @param  array<string, mixed>  $filtri
     * @return array<string, list<string>>
     */
    public function mancantiNelGruppo(string $associazioneId, array $filtri): array
    {
        $mancanti = [];
        $tabelle = ['tipo_socio_id' => 'tipi_socio', 'categoria_socio_id' => 'categorie_socio', 'sede_id' => 'sedi'];

        foreach ($tabelle as $campo => $tabella) {
            $valore = $filtri[$campo] ?? null;
            if (is_string($valore) && $valore !== '') {
                $mancanti[$campo] = $this->inesistenti($tabella, $associazioneId, [$valore]);
            }
        }

        return array_filter($mancanti);
    }

    /** @return list<array{id: string, nome: string, campi: array<string, list<string>>}> */
    private function presetSoci(string $associazioneId): array
    {
        $orfani = [];

        foreach (DB::table('saved_filters')->where('associazione_id', $associazioneId)->where('scope', 'soci')->get(['id', 'name', 'params_json']) as $preset) {
            $params = json_decode((string) $preset->params_json, true);
            $campi = is_array($params) ? $this->mancantiNelPreset($associazioneId, $params) : [];

            if ($campi !== []) {
                $orfani[] = ['id' => (string) $preset->id, 'nome' => (string) $preset->name, 'campi' => $campi];
            }
        }

        return $orfani;
    }

    /** @return list<array{id: string, nome: string, campi: array<string, list<string>>}> */
    private function gruppiDinamici(string $associazioneId): array
    {
        $orfani = [];

        foreach (DB::table('gruppi_dinamici')->where('associazione_id', $associazioneId)->get(['id', 'nome_gruppo', 'filtri_json']) as $gruppo) {
            $filtri = json_decode((string) $gruppo->filtri_json, true);
            $campi = is_array($filtri) ? $this->mancantiNelGruppo($associazioneId, $filtri) : [];

            if ($campi !== []) {
                $orfani[] = ['id' => (string) $gruppo->id, 'nome' => (string) $gruppo->nome_gruppo, 'campi' => $campi];
            }
        }

        return $orfani;
    }

    /** @return list<array{id: string, nome: string}> */
    private function operatoriSenzaSedi(string $associazioneId): array
    {
        return DB::table('utenti')
            ->where('associazione_id', $associazioneId)
            ->where('limitato_sedi', true)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('utente_sedi')->whereColumn('utente_sedi.utente_id', 'utenti.id'))
            ->orderBy('nome')
            ->get(['id', 'nome'])
            ->map(fn ($u) => ['id' => (string) $u->id, 'nome' => (string) $u->nome])
            ->all();
    }

    /** @return list<string> */
    public function campiPreiscrizione(string $associazioneId): array
    {
        $associazione = Associazione::query()->withoutGlobalScopes()->find($associazioneId);
        $scelti = $associazione?->moduli()->campi_personalizzati_preiscrizione;

        if (! is_array($scelti) || $scelti === []) {
            return [];
        }

        return $this->inesistenti('campi_personalizzati', $associazioneId, array_map('strval', $scelti));
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> gli id che non esistono nella tabella dell'associazione
     */
    private function inesistenti(string $tabella, string $associazioneId, array $ids): array
    {
        $esistenti = DB::table($tabella)
            ->where('associazione_id', $associazioneId)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        return array_values(array_diff($ids, $esistenti));
    }
}
