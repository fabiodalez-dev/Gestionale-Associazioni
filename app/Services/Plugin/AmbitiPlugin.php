<?php

namespace App\Services\Plugin;

use App\Models\AmbitoPlugin;
use App\Models\Associazione;
use App\Models\TagAssociazione;
use App\Models\Utente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * In quali associazioni vale un plugin: tutte, oppure quelle di alcuni tag più
 * alcune scelte una per una. Si legge ogni volta dal database, così chi entra
 * in un tag o ne esce cambia subito, anche nei processi che restano aperti.
 */
class AmbitiPlugin
{
    /** Null: vale in tutte. */
    public function limite(string $plugin): ?AmbitoPlugin
    {
        try {
            return AmbitoPlugin::query()->find($plugin);
        } catch (QueryException $e) {
            // Aggiornamento a metà: senza la tabella nessuno ha ancora potuto limitare un plugin
            if (! Schema::hasTable('ambiti_plugin')) {
                return null;
            }
            throw $e;
        }
    }

    public function valeIn(string $plugin, string $associazioneId): bool
    {
        $limite = $this->limite($plugin);

        return $limite === null
            || in_array($associazioneId, $limite->associazioni, true)
            || ($limite->tag !== [] && DB::table('associazione_tag')->where('associazione_id', $associazioneId)->whereIn('tag_associazione_id', $limite->tag)->exists());
    }

    /**
     * Dove sta lavorando chi guarda. Il super admin senza un'associazione aperta
     * è fuori da tutte e non è limitato; chiunque altro, senza associazione, resta fuori.
     */
    public function valePer(string $plugin, Utente $utente): bool
    {
        $associazione = $utente->isSuperAdmin() ? (session('associazione_id') ?? $utente->associazione_id) : $utente->associazione_id;

        return is_string($associazione) ? $this->valeIn($plugin, $associazione) : $utente->isSuperAdmin();
    }

    /** @return Builder<Associazione> */
    public function associazioni(string $plugin): Builder
    {
        $limite = $this->limite($plugin);
        $query = Associazione::query()->orderBy('nome');

        return $limite === null ? $query : $query->where(fn (Builder $q) => $q
            ->whereIn('id', $limite->associazioni)
            ->orWhereHas('tagAssociazione', fn (Builder $t) => $t->whereIn('tag_associazioni.id', $limite->tag)));
    }

    /**
     * @param  list<string>  $tag
     * @param  list<string>  $associazioni
     */
    public function limita(string $plugin, array $tag, array $associazioni): void
    {
        AmbitoPlugin::query()->updateOrCreate(['plugin' => $plugin], ['tag' => array_values(array_unique($tag)), 'associazioni' => array_values(array_unique($associazioni))]);
    }

    public function apriATutte(string $plugin): void
    {
        AmbitoPlugin::query()->whereKey($plugin)->delete();
    }

    /** @return list<string> nomi dei plugin che valgono per questo tag */
    public function conTag(TagAssociazione $tag): array
    {
        return AmbitoPlugin::query()->orderBy('plugin')->get()->filter(fn (AmbitoPlugin $a): bool => in_array($tag->id, $a->tag, true))->pluck('plugin')->values()->all();
    }

    /** Il plugin a cui appartiene una rotta o un permesso «plugin.<nome>.<…>»; null se è del gestionale. */
    public static function pluginDi(string $nome): ?string
    {
        return preg_match('/^plugin\.([a-z0-9-]+)\./', $nome, $trovato) === 1 ? $trovato[1] : null;
    }
}
