<?php

namespace App\Services\CentriEstivi;

use App\Models\CentroEstivo;
use App\Models\IscrizioneCentroEstivo;
use App\Models\PeriodoCentroEstivo;
use App\Models\ServizioCentroEstivo;
use App\Models\Socio;

/**
 * Elenco degli iscritti attivi di un centro estivo, di tutto il centro o di
 * un periodo (#112), per la pagina e per l'export CSV della segreteria.
 *
 * Il contatto è quello del tutore indicato nella scheda del socio; se manca
 * e il socio fa parte di un nucleo, quello del capofamiglia; altrimenti il
 * socio stesso. L'età è quella all'inizio del periodo (o del primo periodo
 * scelto), cioè quella che conta per il centro.
 */
class ElencoIscritti
{
    /**
     * @return list<array{iscrizione: IscrizioneCentroEstivo, socio: Socio, eta: int|null, periodi: string, servizi: string, contatto: string, telefono: string, email: string}>
     */
    public function righe(CentroEstivo $centro, ?PeriodoCentroEstivo $periodo = null): array
    {
        $iscrizioni = $centro->iscrizioni()
            ->where('stato', IscrizioneCentroEstivo::STATO_ATTIVA)
            ->when($periodo !== null, fn ($q) => $q->whereHas('periodi', fn ($p) => $p->whereKey($periodo->id)))
            ->with(['socio' => fn ($q) => $q->withTrashed()->with('nucleo.capofamiglia'), 'periodi', 'servizi', 'quota'])
            ->get();

        $righe = [];
        foreach ($iscrizioni as $iscrizione) {
            $socio = $iscrizione->socio;
            if ($socio === null) {
                continue;
            }
            $inizio = $periodo->data_inizio ?? $iscrizione->periodi->first()?->data_inizio;
            [$contatto, $telefono, $email] = $this->contatto($socio);

            $righe[] = [
                'iscrizione' => $iscrizione,
                'socio' => $socio,
                'eta' => $socio->data_nascita !== null && $inizio !== null ? (int) $socio->data_nascita->diffInYears($inizio) : null,
                'periodi' => $iscrizione->periodi->map(fn (PeriodoCentroEstivo $p) => $p->nome)->join(', '),
                'servizi' => $iscrizione->servizi->map(fn (ServizioCentroEstivo $s) => $s->nome)->join(', '),
                'contatto' => $contatto,
                'telefono' => $telefono,
                'email' => $email,
            ];
        }

        usort($righe, fn (array $a, array $b) => strcmp(
            mb_strtolower($a['socio']->cognome.' '.$a['socio']->nome),
            mb_strtolower($b['socio']->cognome.' '.$b['socio']->nome),
        ));

        return $righe;
    }

    /**
     * Nome, telefono ed email di chi contattare per il socio.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function contatto(Socio $socio): array
    {
        if ($socio->hasTutore()) {
            return [(string) $socio->tutore_nome, (string) $socio->tutore_telefono, (string) $socio->tutore_email];
        }

        $capofamiglia = $socio->nucleo?->capofamiglia;
        if ($capofamiglia !== null && $capofamiglia->id !== $socio->id) {
            return [trim($capofamiglia->nome.' '.$capofamiglia->cognome), (string) $capofamiglia->telefono, (string) $capofamiglia->email];
        }

        return ['', (string) $socio->telefono, (string) $socio->email];
    }
}
