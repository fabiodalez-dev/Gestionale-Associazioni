<?php

namespace App\Services\VolontariTurni;

use App\Models\Evento;
use App\Models\ScambioTurno;
use App\Models\Socio;
use App\Models\Turno;
use App\Models\TurnoAssegnazione;
use App\Models\Utente;
use App\Notifications\VolontariTurni\CandidaturaTurnoNotification;
use App\Notifications\VolontariTurni\RinunciaTurnoNotification;
use App\Support\PerimetroSedi;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Auto-candidatura, conferma e rinuncia ai turni (f.4 del piano
 * "Organizzazione 3"). Centralizza le regole condivise tra area soci,
 * area account e admin: posti disponibili, auto_conferma, riapertura
 * dello slot e notifiche brandizzate agli amministratori del tenant.
 */
class CandidaturaService
{
    public function __construct(
        private readonly PostiTurnoService $posti = new PostiTurnoService,
        private readonly RegistroVolontari $registro = new RegistroVolontari,
    ) {}

    /**
     * Il socio si candida a un turno aperto e compatibile.
     * Con turno.auto_conferma → confermato subito; altrimenti proposto
     * e l'admin viene avvisato. Resta proposto anche chi non è nel registro
     * dei volontari, se il turno lo chiede. Riusa una eventuale assegnazione
     * precedentemente rinunciata (unique turno+socio).
     *
     * @throws ValidationException se il turno è chiuso o senza posti
     */
    public function candidati(Turno $turno, Socio $socio): TurnoAssegnazione
    {
        $scoperto = $this->registro->daVerificarePrima($turno, $socio->id);
        $stato = $turno->auto_conferma && ! $scoperto
            ? TurnoAssegnazione::STATO_CONFERMATO
            : TurnoAssegnazione::STATO_PROPOSTO;

        // Tutto il check-then-act (turno aperto, già candidato, posti
        // disponibili, create/update) è serializzato sul mutex per-turno:
        // due soci che si auto-candidano in parallelo all'ultimo posto non
        // sovra-riempiono più il turno (vedi PostiTurnoService).
        $assegnazione = $this->posti->occupa($turno, $socio->id, $stato, richiediApertura: true);

        if ($assegnazione->stato === TurnoAssegnazione::STATO_PROPOSTO) {
            $this->avvisaAdmin($assegnazione, new CandidaturaTurnoNotification($assegnazione, $scoperto));
        }

        return $assegnazione;
    }

    /**
     * Il socio (o l'admin per suo conto) rinuncia a un turno: lo stato
     * passa a "rinunciato" con motivo, lo slot torna disponibile e
     * l'admin viene avvisato.
     */
    public function rinuncia(TurnoAssegnazione $assegnazione, ?string $motivo = null): TurnoAssegnazione
    {
        $assegnazione->update([
            'stato' => TurnoAssegnazione::STATO_RINUNCIATO,
            'motivo_rinuncia' => $motivo !== null ? mb_substr($motivo, 0, 500) : null,
            'ore_effettive' => null,
        ]);
        $turno = Turno::query()->withoutGlobalScopes()->find($assegnazione->turno_id);
        $pronto = app(SostituzioniTurno::class)->ferma($assegnazione, 'Chi cercava un sostituto per il turno «'.$turno?->titolo.'» non lo fa più: se vuoi farlo tu, guarda i turni aperti nella tua area.');

        $this->avvisaAdmin($assegnazione, new RinunciaTurnoNotification($assegnazione, $pronto));

        return $assegnazione;
    }

    /**
     * Notifica allo staff attivo del tenant con email valida che gestisce le
     * candidature: amministratori (admin_associazione + super_admin del
     * tenant) e chi può confermare il turno (permesso volontari.update, es.
     * operatore o responsabile di sede). Le cariche in sola lettura (es.
     * volontario) non vengono avvisate. Gli avvisi contengono nomi: chi segue
     * solo alcune sedi riceve quelli su turni e soci che può aprire.
     */
    public function avvisaAdmin(TurnoAssegnazione $assegnazione, object $notification, ?ScambioTurno $scambio = null): void
    {
        $turno = Turno::query()->withoutGlobalScopes()->find($assegnazione->turno_id);
        $eventi = array_filter([$turno?->evento_id, $scambio?->inCambio?->turno->evento_id]);
        $sedi = Evento::query()->withoutGlobalScopes()->whereIn('id', $eventi)->whereNotNull('sede_id')->pluck('sede_id')
            // Un socio senza sede non lo vede chi è limitato a una sede: stringa vuota, mai fra le sue
            ->merge(Socio::query()->withoutGlobalScopes()->whereIn('id', array_filter([$assegnazione->socio_id, $scambio?->sostituto_id]))->pluck('sede_id')->map(fn (?string $id): string => (string) $id))
            ->all();

        $admins = Utente::query()
            ->where('associazione_id', $assegnazione->associazione_id)
            ->conAccesso()
            ->whereNotNull('email')
            ->get()
            ->filter(fn (Utente $u) => filled($u->email)
                && (in_array($u->ruolo, [Utente::RUOLO_ADMIN_ASSOCIAZIONE, Utente::RUOLO_SUPER_ADMIN], true)
                    || ($turno !== null && $u->can('update', $turno)))
                && array_diff($sedi, PerimetroSedi::sediDi($u) ?? $sedi) === []);

        if ($admins->isNotEmpty()) {
            Notification::send($admins, $notification);
        }
    }
}
