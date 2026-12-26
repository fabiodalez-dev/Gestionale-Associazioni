<?php

namespace App\Services\RegistroAttivita;

use App\Models\Utente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Attività che non cambiano una scheda: esportazioni e invii. La riga sta sotto
 * il tipo di elemento a cui si riferisce, così la legge chi può leggere quello;
 * con il solo nome della classe non riguarda un elemento preciso.
 */
final class Annota
{
    /**
     * Si registrano i nomi dei filtri, mai i valori: tra quelli ci sono i nomi cercati.
     *
     * @param  Model|class-string<Model>  $su
     * @param  Builder<covariant Model>|int|null  $righe
     * @param  array<string, mixed>  $filtri  nome del filtro => valore usato, vuoto se non usato
     */
    public static function esportazione(Model|string $su, string $elenco, Builder|int|null $righe = null, array $filtri = []): void
    {
        $righe = $righe instanceof Builder ? (clone $righe)->toBase()->getCountForPagination() : $righe;
        activity()->causedBy(auth()->user())->performedOn(self::elemento($su))->event('esportato')
            ->withProperties(self::dove() + array_filter(['righe' => $righe, 'filtri' => array_keys(array_filter($filtri))], fn (mixed $v): bool => $v !== null && $v !== []))
            ->log($elenco);
    }

    /**
     * Una riga per invio, non per destinatario.
     *
     * @param  Model|class-string<Model>  $su
     * @param  Utente|null  $autore  di un invio che parte da solo, senza nessuno collegato
     */
    public static function invio(Model|string $su, string $oggetto, int $destinatari, ?Utente $autore = null): void
    {
        if ($destinatari > 0) {
            activity()->causedBy(auth()->user() ?? $autore)->performedOn(self::elemento($su))->event('inviato')->withProperties(self::dove())
                // Tra i valori, e non nella descrizione: chi viene anonimizzato perde anche questi
                ->withChanges(['attributes' => ['oggetto' => Str::limit($oggetto, 200), 'destinatari' => $destinatari]])
                ->log('inviato');
        }
    }

    /** @param  Model|class-string<Model>  $su */
    private static function elemento(Model|string $su): Model
    {
        return is_string($su) ? new $su : $su;
    }

    /** @return array<string, string> l'associazione aperta: un super admin non ne ha una sua */
    private static function dove(): array
    {
        return array_filter(['associazione_id' => session('associazione_id')], is_string(...));
    }
}
