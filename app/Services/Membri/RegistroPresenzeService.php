<?php

namespace App\Services\Membri;

use App\Models\PresenzaSede;
use App\Models\Sede;
use App\Models\Socio;
use App\Models\Utente;
use App\Support\OraItaliana;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registro delle presenze in sede (issue #49): registra gli ingressi dal
 * kiosk e calcola il riepilogo.
 *
 * Un secondo passaggio della stessa persona nella stessa sede entro
 * PresenzaSede::FINESTRA_DUPLICATI_MINUTI non aggiunge una riga: per i soci
 * conta il socio, per gli ospiti il nome normalizzato (minuscole, spazi
 * compattati). Il controllo e l'inserimento stanno sotto un lock per persona,
 * così due letture quasi contemporanee della stessa tessera non creano due righe.
 */
class RegistroPresenzeService
{
    /**
     * @return array{presenza: PresenzaSede, duplicata: bool}
     */
    public function registraSocio(Socio $socio, ?Sede $sede, string $metodo, ?Utente $operatore = null, ?callable $nellaTransazione = null): array
    {
        return $this->registra(
            'socio:'.$socio->id,
            $sede,
            fn () => $this->recentiNellaSede($socio->associazione_id, $sede)
                ->where('socio_id', $socio->id)
                ->first(),
            fn () => [
                'associazione_id' => $socio->associazione_id,
                'socio_id' => $socio->id,
                'metodo' => $metodo,
            ],
            $operatore,
            $nellaTransazione,
        );
    }

    /**
     * @return array{presenza: PresenzaSede, duplicata: bool}
     */
    public function registraOspite(string $associazioneId, string $nome, ?string $motivo, ?Sede $sede, ?Utente $operatore = null): array
    {
        $normalizzato = self::normalizzaNome($nome);

        return $this->registra(
            'ospite:'.$normalizzato,
            $sede,
            fn () => $this->recentiNellaSede($associazioneId, $sede)
                ->where('metodo', PresenzaSede::METODO_OSPITE)
                ->get()
                ->first(fn (PresenzaSede $p) => self::normalizzaNome((string) $p->nome_ospite) === $normalizzato),
            fn () => [
                'associazione_id' => $associazioneId,
                'metodo' => PresenzaSede::METODO_OSPITE,
                'nome_ospite' => trim((string) preg_replace('/\s+/u', ' ', $nome)),
                'motivo' => filled($motivo) ? trim((string) $motivo) : null,
            ],
            $operatore,
        );
    }

    public static function normalizzaNome(string $nome): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $nome)));
    }

    /**
     * Ingressi registrati oggi (nella sede, se indicata).
     */
    public function oggi(?Sede $sede): int
    {
        return PresenzaSede::query()
            ->when($sede !== null, fn ($q) => $q->where('sede_id', $sede?->id))
            ->where('entrata_at', '>=', OraItaliana::mezzanotte())
            ->count();
    }

    /**
     * Riepilogo del periodo: totali, soci/ospiti, per giorno, per fascia
     * oraria e soci più presenti. I raggruppamenti si fanno in PHP, così la
     * stessa logica vale su SQLite e su MySQL.
     *
     * @return array{
     *     oggi: int,
     *     totale: int,
     *     soci: int,
     *     ospiti: int,
     *     per_giorno: array<string, int>,
     *     per_fascia: array<int, int>,
     *     top_soci: list<array{socio_id: string, nome: string, presenze: int}>
     * }
     */
    public function riepilogo(?Sede $sede, Carbon $da, Carbon $a, int $quantiTop = 10): array
    {
        $righe = PresenzaSede::query()
            ->when($sede !== null, fn ($q) => $q->where('sede_id', $sede?->id))
            ->whereBetween('entrata_at', [$da->copy()->startOfDay(), $a->copy()->endOfDay()])
            ->get(['id', 'socio_id', 'metodo', 'entrata_at']);

        $perGiorno = [];
        for ($giorno = $da->copy()->startOfDay(); $giorno->lte($a); $giorno->addDay()) {
            $perGiorno[$giorno->toDateString()] = 0;
        }
        $perFascia = array_fill(0, 24, 0);
        $perSocio = [];
        $ospiti = 0;

        foreach ($righe as $riga) {
            $quando = $riga->entrata_at;
            $chiave = $quando->toDateString();
            $perGiorno[$chiave] = ($perGiorno[$chiave] ?? 0) + 1;
            $perFascia[(int) $quando->format('G')]++;

            if ($riga->isOspite()) {
                $ospiti++;
            } elseif ($riga->socio_id !== null) {
                $perSocio[$riga->socio_id] = ($perSocio[$riga->socio_id] ?? 0) + 1;
            }
        }

        arsort($perSocio);
        $topIds = array_slice(array_keys($perSocio), 0, $quantiTop);
        $nomi = Socio::query()->whereIn('id', $topIds)->get(['id', 'nome', 'cognome'])->keyBy('id');

        $top = [];
        foreach ($topIds as $socioId) {
            $top[] = [
                'socio_id' => (string) $socioId,
                'nome' => $nomi->has($socioId) ? $nomi[$socioId]->nome_completo : 'Socio non più visibile',
                'presenze' => $perSocio[$socioId],
            ];
        }

        return [
            'oggi' => $this->oggi($sede),
            'totale' => $righe->count(),
            'soci' => $righe->count() - $ospiti,
            'ospiti' => $ospiti,
            'per_giorno' => $perGiorno,
            'per_fascia' => $perFascia,
            'top_soci' => $top,
        ];
    }

    /**
     * $nellaTransazione (es. lo scalo dal carnet) gira sulla presenza nella
     * stessa transazione e sotto lo stesso lock: se fallisce, la presenza
     * non resta registrata senza. Gira anche su una presenza duplicata, per
     * operazioni idempotenti.
     *
     * @param  callable(): ?PresenzaSede  $cercaRecente
     * @param  callable(): array<string, mixed>  $attributi
     * @param  (callable(PresenzaSede): void)|null  $nellaTransazione
     * @return array{presenza: PresenzaSede, duplicata: bool}
     */
    private function registra(string $persona, ?Sede $sede, callable $cercaRecente, callable $attributi, ?Utente $operatore, ?callable $nellaTransazione = null): array
    {
        $lock = Cache::lock('presenze-sede:'.sha1(($sede !== null ? $sede->id : '-').'|'.$persona), 10);

        return $lock->block(5, function () use ($cercaRecente, $attributi, $sede, $operatore, $nellaTransazione): array {
            return DB::transaction(function () use ($cercaRecente, $attributi, $sede, $operatore, $nellaTransazione): array {
                $recente = $cercaRecente();
                if ($recente !== null) {
                    if ($nellaTransazione !== null) {
                        $nellaTransazione($recente);
                    }

                    return ['presenza' => $recente, 'duplicata' => true];
                }

                $presenza = PresenzaSede::create([
                    ...$attributi(),
                    'sede_id' => $sede?->id,
                    'entrata_at' => now(),
                    'registrata_da' => $operatore?->id,
                ]);

                if ($nellaTransazione !== null) {
                    $nellaTransazione($presenza);
                }

                return ['presenza' => $presenza, 'duplicata' => false];
            });
        });
    }

    /**
     * Presenze della sede (o senza sede) nella finestra dei duplicati.
     *
     * @return Builder<PresenzaSede>
     */
    private function recentiNellaSede(string $associazioneId, ?Sede $sede)
    {
        return PresenzaSede::withoutGlobalScopes()
            ->where('associazione_id', $associazioneId)
            ->where(fn ($q) => $sede !== null ? $q->where('sede_id', $sede->id) : $q->whereNull('sede_id'))
            ->where('entrata_at', '>=', now()->subMinutes(PresenzaSede::FINESTRA_DUPLICATI_MINUTI))
            ->orderByDesc('entrata_at');
    }
}
