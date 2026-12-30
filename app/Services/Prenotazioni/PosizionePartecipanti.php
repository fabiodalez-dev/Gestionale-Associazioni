<?php

namespace App\Services\Prenotazioni;

use App\Models\Evento;
use App\Models\PrenotazionePartecipante;
use App\Models\Socio;
use App\Models\Tessera;
use App\Services\Tessere\AnnoSociale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Chi, tra i partecipanti a un evento, è un socio con la tessera valida fino
 * all'ultimo giorno (#382): serve a sapere chi assicurare a giornata. Nel
 * dubbio dice «Da verificare»: scambiare un esterno per un socio lo
 * lascerebbe scoperto.
 */
class PosizionePartecipanti
{
    public const VALIDA = 'Socio, tessera valida';

    public const SENZA_TESSERA = 'Socio senza tessera valida';

    public const ESTERNO = 'Esterno';

    public const DA_VERIFICARE = 'Da verificare';

    /**
     * @param  Collection<int, Socio>  $soci  quelli che potrebbero essere i nominativi, di tutte le sedi
     * @param  Collection<string, int>  $coperti  id dei soci con la tessera valida
     */
    private function __construct(private readonly Collection $soci, private readonly Collection $coperti) {}

    /** @param  Collection<int, PrenotazionePartecipante>  $nominativi */
    public static function per(Evento $evento, Collection $nominativi): self
    {
        $cerca = fn (string $campo): array => $nominativi->pluck($campo)->filter()->unique()->values()->all();
        $soci = $nominativi->isEmpty() ? new Collection : Socio::query()->withoutGlobalScope('sede')->where('associazione_id', $evento->associazione_id)
            ->where(fn (Builder $q) => $q->whereIn('codice_fiscale', $cerca('codice_fiscale'))->orWhereIn('cognome', $cerca('cognome'))
                ->orWhereIn(DB::raw('date(data_nascita)'), $nominativi->map(fn (PrenotazionePartecipante $p): ?string => $p->data_nascita?->toDateString())->filter()->unique()->values()->all()))
            ->get(['id', 'nome', 'cognome', 'codice_fiscale', 'data_nascita', 'stato'])->toBase();

        return new self($soci, self::coperti($evento)->flip());
    }

    /**
     * I soci con la tessera valida dal primo all'ultimo giorno. La tessera del
     * prossimo anno (sociale, se l'associazione ne ha uno), già emessa, non copre
     * un'uscita di quest'anno; se l'uscita è a cavallo servono tutte e due.
     *
     * @return Collection<int, string>
     */
    private static function coperti(Evento $evento): Collection
    {
        $fine = $evento->data_fine ?? $evento->data_evento;
        $anno = AnnoSociale::per($evento->associazione);
        [$primo, $ultimo] = [$anno->corrente($evento->data_evento), $anno->corrente($fine)];
        $valide = fn (int $finoAllAnno, string $giorno): Collection => Tessera::allTenants()->where('associazione_id', $evento->associazione_id)->where('stato', Tessera::STATO_ATTIVA)
            ->whereDate('data_scadenza', '>=', $giorno)->where('anno_validita', '<=', $finoAllAnno)->toBase()->pluck('socio_id');
        $coperti = $valide($primo, $fine->toDateString());

        return $ultimo === $primo ? $coperti
            : $coperti->merge($valide($primo, $anno->fine($primo)->toDateString())->intersect($valide($ultimo, $fine->toDateString())))->unique()->values();
    }

    /** Il nome senza accenti, spazi, apostrofi e trattini: «D'Amico» e «D Amico» sono la stessa persona. */
    public static function nome(?string ...$parti): string
    {
        return Str::slug(implode('', $parti), '');
    }

    public function delSocio(Socio $socio): string
    {
        return match (true) {
            $socio->isFuori() => self::ESTERNO,
            $socio->isAttivo() && $this->coperti->has($socio->id) => self::VALIDA,
            default => self::SENZA_TESSERA,
        };
    }

    /** Il codice fiscale, oppure nome, cognome e data di nascita da tutte e due le parti. */
    public function delNominativo(PrenotazionePartecipante $p): string
    {
        $codice = $this->codice($p->codice_fiscale);
        $socio = $codice === null ? null : $this->soci->first(fn (Socio $s): bool => $this->codice($s->codice_fiscale) === $codice);
        if ($socio !== null) {
            return $this->delSocio($socio);
        }
        if ($codice === null && $p->data_nascita === null) {
            return self::DA_VERIFICARE;
        }
        $omonimi = $this->soci->filter(fn (Socio $s): bool => self::nome($s->cognome, $s->nome) === self::nome($p->cognome, $p->nome));
        $stessi = $omonimi->filter(fn (Socio $s): bool => $s->data_nascita !== null && $p->data_nascita !== null && $s->data_nascita->isSameDay($p->data_nascita));
        $primo = $stessi->first();
        if ($primo !== null && $stessi->count() === 1 && ($codice === null || $this->codice($primo->codice_fiscale) === null)) {
            return $this->delSocio($primo);
        }
        // Stessa persona con un altro codice fiscale, due uguali, o una data che manca: decide chi legge
        $incerti = $omonimi->filter(fn (Socio $s): bool => ($s->data_nascita === null || $p->data_nascita === null) && ($codice === null || $this->codice($s->codice_fiscale) === null));

        return $stessi->isEmpty() && $incerti->isEmpty() ? self::ESTERNO : self::DA_VERIFICARE;
    }

    /**
     * @param  array<int, string|null>  $posizioni
     * @return array<string, int> nell'ordine in cui si leggono, zeri compresi
     */
    public static function conta(array $posizioni): array
    {
        $numeri = array_count_values(array_filter($posizioni));

        return array_map(fn (string $p): int => $numeri[$p] ?? 0, [
            'Soci con tessera valida' => self::VALIDA, 'Soci senza tessera valida' => self::SENZA_TESSERA, 'Esterni' => self::ESTERNO, 'Da verificare' => self::DA_VERIFICARE,
        ]);
    }

    private function codice(?string $codice): ?string
    {
        return blank($codice) ? null : strtoupper(trim((string) $codice));
    }
}
