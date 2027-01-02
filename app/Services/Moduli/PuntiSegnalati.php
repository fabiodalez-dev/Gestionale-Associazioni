<?php

namespace App\Services\Moduli;

use App\Models\ModuloOnline;
use App\Models\RispostaModulo;
use Illuminate\Support\Collection;

/**
 * I punti delle segnalazioni verificate in GeoJSON (RFC 7946), da aprire in
 * QGIS o uMap. Per ogni punto escono solo i campi scelti da chi gestisce il
 * modulo: mai testi liberi, recapiti, file, socio o codice della risposta.
 */
class PuntiSegnalati
{
    /** Tipi di domanda che si possono scegliere: con una risposta chiusa, non scritta a mano. */
    public const TIPI = ['select', 'number', 'date', 'checkbox'];

    /** @return array<string, string> id => domanda, di quelle che si possono scegliere */
    public function campi(ModuloOnline $modulo): array
    {
        return collect($modulo->campi)->whereIn('tipo', self::TIPI)->pluck('etichetta', 'id')->all();
    }

    /** @return Collection<int, RispostaModulo> */
    public function risposte(ModuloOnline $modulo): Collection
    {
        return $modulo->risposteConservate()->with('protocollo')->whereIn('stato', RispostaModulo::VERIFICATE)->orderBy('created_at')->orderBy('id')->get()
            // Registrazione annullata: la segnalazione aspetta di nuovo, e può non averla verificata nessuno
            ->reject(fn (RispostaModulo $r): bool => $r->stato === RispostaModulo::PROTOCOLLATA && $r->daProtocollare())
            ->filter(fn (RispostaModulo $r): bool => $r->punti() !== [])->values();
    }

    /**
     * @param  list<string>  $scelti  id delle domande
     * @return array{type: string, features: list<array<string, mixed>>}
     */
    public function geojson(ModuloOnline $modulo, array $scelti, bool $conData, ?int $decimali = null): array
    {
        $campi = array_intersect_key($this->campi($modulo), array_flip($scelti));
        $nomi = [];
        foreach ($campi as $id => $etichetta) {
            // Due domande con lo stesso testo, o chiamate «Data», non si coprono
            for ($nome = $etichetta, $n = 2; in_array($nome, $nomi, true) || ($conData && $nome === 'Data di invio'); $n++) {
                $nome = "{$etichetta} ({$n})";
            }
            $nomi[$id] = $nome;
        }
        $punti = [];
        foreach ($this->risposte($modulo) as $risposta) {
            $dati = $conData ? ['Data di invio' => $risposta->created_at?->timezone('Europe/Rome')->toDateString()] : [];
            foreach ($nomi as $id => $nome) {
                $voce = $risposta->dati[$id] ?? null;
                // Una domanda che prima era un testo libero ha ancora risposte scritte a mano
                $valore = $voce !== null && in_array($voce['tipo'], self::TIPI, true) ? $voce['valore'] : null;
                // Un numero come testo, in QGIS, non si ordina; uno troppo grande non sta in un JSON
                if ($voce !== null && $voce['tipo'] === 'number' && is_numeric($valore)) {
                    $valore = is_finite((float) $valore) ? $valore + 0 : null;
                }
                $dati[$nome] = $valore;
            }
            foreach ($risposta->punti() as $punto) {
                [$lat, $lon] = array_map(floatval(...), explode(', ', $punto));
                if ($decimali !== null) {
                    $lon = round($lon, $decimali);
                    $lat = round($lat, $decimali);
                }

                $punti[] = ['type' => 'Feature', 'geometry' => ['type' => 'Point', 'coordinates' => [$lon, $lat]], 'properties' => (object) $dati];
            }
        }

        return ['type' => 'FeatureCollection', 'features' => $punti];
    }
}
