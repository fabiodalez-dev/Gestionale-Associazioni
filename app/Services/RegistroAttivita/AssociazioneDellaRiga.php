<?php

namespace App\Services\RegistroAttivita;

use App\Models\Associazione;
use App\Models\Socio;
use App\Models\TagAssociazione;
use App\Models\Utente;
use App\Models\ValoreCampoPersonalizzato;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/** Di quale associazione è una riga del registro: scritta nella riga o, per quelle vecchie, ricavata dall'elemento. */
final class AssociazioneDellaRiga
{
    /** Quella da scrivere in una riga nuova; null per ciò che riguarda tutta l'installazione. */
    public static function di(Activity $riga): ?string
    {
        $soggetto = $riga->subject;
        $aperta = $riga->properties['associazione_id'] ?? null;
        $id = match (true) {
            // Quella aperta può essere stata eliminata da un'altra persona
            $aperta !== null => Associazione::query()->withoutGlobalScopes()->whereKey($aperta)->value('id'),
            // Eliminata: la riga resta all'installazione, le altre se ne vanno con lei
            $soggetto instanceof Associazione => $soggetto->exists ? $soggetto->getKey() : null,
            $soggetto instanceof ValoreCampoPersonalizzato => DB::table('soci')->where('id', $soggetto->getAttribute('socio_id'))->value('associazione_id'),
            $soggetto !== null => $soggetto->getAttributes()['associazione_id'] ?? null,
            default => $riga->causer instanceof Utente ? $riga->causer->associazione_id : null,
        };

        return is_string($id) ? $id : null;
    }

    /**
     * Righe di un tipo di elemento che sono di un'associazione. Per quelle
     * vecchie lo dice l'elemento, anche nel cestino, o i valori registrati se
     * non c'è più: chi ha fatto la modifica non basta, perché un operatore può
     * aver cambiato associazione.
     *
     * @param  Builder<Activity>  $query
     * @param  class-string<Model>  $classe
     */
    public static function filtra(Builder $query, string $classe, string $associazioneId): void
    {
        $query->where('associazione_id', $associazioneId)
            ->orWhere(fn (Builder $vecchie) => $vecchie->whereNull('associazione_id')->where(fn (Builder $q) => $q
                ->whereIn('subject_id', self::elementi($classe, $associazioneId))
                ->orWhere('attribute_changes->attributes->associazione_id', $associazioneId)
                ->orWhere('attribute_changes->old->associazione_id', $associazioneId)));
    }

    /** @param  class-string<Model>  $classe */
    public static function elementi(string $classe, string $associazioneId): Query
    {
        $query = DB::table((new $classe)->getTable())->select('id');

        return match ($classe) {
            Associazione::class => $query->where('id', $associazioneId),
            // Di nessuna: è dell'installazione
            TagAssociazione::class => $query->whereRaw('1 = 0'),
            ValoreCampoPersonalizzato::class => $query->whereIn('socio_id', self::elementi(Socio::class, $associazioneId)),
            default => $query->where('associazione_id', $associazioneId),
        };
    }
}
