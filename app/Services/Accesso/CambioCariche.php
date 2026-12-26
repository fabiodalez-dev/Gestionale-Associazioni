<?php

namespace App\Services\Accesso;

use App\Models\Utente;
use App\Notifications\Struttura\CaricaCambiataNotification;
use App\Settings\SicurezzaStaffSettings;
use App\Support\RuoliAssociazione;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Da chiamare quando nasce un utente dello staff o cambiano i suoi ruoli:
 * riparte da qui il conto del doppio fattore e l'avviso al presidente.
 */
class CambioCariche
{
    private const PRESIDENTE = 'presidente';

    public function __construct(private readonly ObbligoDoppioFattore $obbligo) {}

    /** @return list<string> ruoli da confrontare dopo il cambio */
    public function ruoli(Utente $utente): array
    {
        return $utente->isAdminAssociazione()
            ? [Utente::RUOLO_ADMIN_ASSOCIAZIONE]
            : array_values(array_intersect(array_keys(RuoliAssociazione::RUOLI_STAFF), $utente->getRoleNames()->all()));
    }

    /** Sedi a cui è limitato, in chiaro, per il registro modifiche. */
    public function sedi(Utente $utente): string
    {
        if (! $utente->limitato_sedi) {
            return 'tutte le sedi';
        }

        return $utente->sedi()->withoutGlobalScopes()->orderBy('nome')->pluck('nome')->implode(', ') ?: 'nessuna sede';
    }

    /**
     * Riga del registro modifiche, solo se è cambiato qualcosa.
     *
     * @param  list<string>  $prima
     * @param  string|null  $sediPrima  se in questo punto le sedi possono cambiare
     * @param  string|null  $associazioneId  quella da cui esce chi non ne fa più parte
     */
    public function registra(Utente $utente, array $prima, ?Utente $autore, ?string $sediPrima = null, ?string $associazioneId = null): void
    {
        $dopo = $associazioneId === null ? $this->ruoli($utente) : [];
        $sedi = $sediPrima === null ? null : $this->sedi($utente);
        $vecchi = $nuovi = [];
        if (array_diff($prima, $dopo) !== [] || array_diff($dopo, $prima) !== []) {
            $vecchi['cariche'] = $this->etichette($prima) ?: 'nessuna';
            $nuovi['cariche'] = $this->etichette($dopo) ?: 'nessuna';
        }
        if ($sedi !== $sediPrima) {
            $vecchi['sedi'] = $sediPrima;
            $nuovi['sedi'] = $sedi;
        }
        if ($nuovi !== []) {
            // Senza autore è il sistema: all'accesso il pacchetto metterebbe la persona che entra
            activity()->causedByAnonymous()->causedBy($autore)->performedOn($utente)->event('cariche_cambiate')
                ->withChanges(['old' => $vecchi, 'attributes' => $nuovi])
                ->withProperties(array_filter(['associazione_id' => $associazioneId ?? $utente->associazione_id]))
                ->log('cariche_cambiate');
        }
    }

    /**
     * @param  list<string>  $prima  vuoto se la persona non aveva accesso a questa associazione
     * @param  string|null  $sediPrima  se in questo punto le sedi possono cambiare
     */
    public function fatto(Utente $utente, array $prima, ?Utente $autore, ?string $sediPrima = null): void
    {
        $utente->unsetRelation('associazione');
        $this->obbligo->allinea($utente);
        $this->registra($utente, $prima, $autore, $sediPrima);

        $dopo = $this->ruoli($utente);
        $associazione = $utente->associazione;
        if ($associazione === null || $dopo === $prima || $utente->isSuperAdmin() || ! $associazione->impostazioni(SicurezzaStaffSettings::class)->avvisa_cariche) {
            return;
        }

        // Senza un presidente fra gli utenti l'avviso va agli amministratori
        $staff = Utente::query()->where('associazione_id', $associazione->id)->where('attivo', true)->with('roles')->get();
        $presidenti = $staff->filter(fn (Utente $u): bool => $u->id === $utente->id ? in_array(self::PRESIDENTE, $prima, true) : $u->hasRole(self::PRESIDENTE));
        $destinatari = $presidenti->isNotEmpty() ? $presidenti : $staff->filter(fn (Utente $u): bool => $u->isAdminAssociazione() && $u->id !== $utente->id);

        try {
            Notification::send($destinatari->reject(fn (Utente $u): bool => $u->id === $autore?->id), new CaricaCambiataNotification(
                $associazione,
                $utente->nome_completo,
                $this->etichette($prima),
                $this->etichette($dopo) ?: 'nessuno',
                $autore->nome_completo ?? 'Il sistema',
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @param  list<string>  $ruoli */
    private function etichette(array $ruoli): string
    {
        return implode(', ', array_map(RuoliAssociazione::label(...), $ruoli));
    }
}
