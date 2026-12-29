<?php

namespace App\Services\Email;

use App\Models\Associazione;
use App\Models\GruppoDinamico;
use App\Models\Socio;
use App\Services\EventiVita\SociLontani;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Selezione destinatari delle comunicazioni massive.
 *
 * Regola di eleggibilità comune (come legacy):
 * - email presente, stato 'Attivo', non opt-out.
 *
 * Tipi di filtro: all | category | section | tag | gruppo | lontani (chi non si vede da N mesi).
 * Gli iscritti a un corso, un evento, una squadra o un turno hanno regole loro:
 * vedi DestinatariIscritti.
 * Il filtro 'gruppo' (incompleto nel legacy: inviava a tutti) applica davvero
 * i filtri_json del gruppo dinamico (chiavi note: stato, citta).
 */
class RecipientSelector
{
    public const TYPES = ['all', 'category', 'section', 'tag', 'gruppo'];

    public function __construct(private readonly DestinatariIscritti $iscritti) {}

    /** @return list<string> anche gli iscritti a un corso, un evento, una squadra o un turno */
    public static function tipi(): array
    {
        return [...self::TYPES, SociLontani::DESTINATARI, ...array_keys(DestinatariIscritti::TIPI)];
    }

    /** Un avviso su qualcosa a cui la persona è iscritta: non dipende dal consenso alle comunicazioni. */
    public static function diServizio(string $tipo): bool
    {
        return isset(DestinatariIscritti::TIPI[$tipo]);
    }

    /**
     * Destinatari scelti in un'altra pagina, se chi è collegato può vederli.
     *
     * @return array{tipo: string, id: string, nome: string, etichetta: string}|null
     */
    public static function prescelti(mixed $tipo, mixed $id): ?array
    {
        return $tipo === SociLontani::DESTINATARI
            ? SociLontani::destinatari($id, Associazione::query()->find(session('associazione_id')))
            : DestinatariIscritti::scelto($tipo, $id);
    }

    /** Vanno riletti al momento dell'invio: possono non esserci più, o non essere visibili. */
    public static function daPrescegliere(string $tipo): bool
    {
        return $tipo === SociLontani::DESTINATARI || self::diServizio($tipo);
    }

    /**
     * @param  list<string>|null  $sedi  solo i soci di queste sedi (invii programmati: il comando non ha un utente collegato)
     * @return Collection<int, Socio>
     */
    public function recipients(string $associazioneId, string $type, ?string $filterId = null, ?array $sedi = null): Collection
    {
        return $this->query($associazioneId, $type, $filterId, $sedi)
            ->get(['soci.id', 'soci.associazione_id', 'email', 'nome', 'cognome', 'numero_socio', 'data_iscrizione', 'email_opt_out_token']);
    }

    /**
     * Una voce per email da scrivere, di qualunque tipo.
     *
     * @param  list<string>|null  $sedi
     * @return list<array{email: string, nome: string, cognome: string, socio: ?Socio}>
     */
    public function destinatari(string $associazioneId, string $type, ?string $filterId = null, ?array $sedi = null): array
    {
        return self::diServizio($type)
            ? $this->iscritti->elenco($associazioneId, $type, $filterId, $sedi)
            : array_values($this->recipients($associazioneId, $type, $filterId, $sedi)
                ->map(fn (Socio $s): array => ['email' => (string) $s->email, 'nome' => $s->nome, 'cognome' => $s->cognome, 'socio' => $s])->all());
    }

    /** @param  list<string>|null  $sedi */
    public function count(string $associazioneId, string $type, ?string $filterId = null, ?array $sedi = null): int
    {
        return self::diServizio($type)
            ? count($this->iscritti->elenco($associazioneId, $type, $filterId, $sedi))
            : $this->query($associazioneId, $type, $filterId, $sedi)->count();
    }

    /**
     * @param  list<string>|null  $sedi
     * @return Builder<Socio>
     */
    public function query(string $associazioneId, string $type, ?string $filterId = null, ?array $sedi = null): Builder
    {
        $query = Socio::forAssociazione($associazioneId)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where('stato', 'Attivo')
            ->emailFunzionante()
            ->when($sedi !== null, fn (Builder $q) => $q->whereIn('sede_id', $sedi))
            ->where(function (Builder $q) {
                $q->where('email_opt_out', false)->orWhereNull('email_opt_out');
            });

        switch ($type) {
            case 'category':
                $query->where('categoria_socio_id', $filterId);
                break;

            case 'section':
                $query->where('sede_id', $filterId);
                break;

            case 'tag':
                $query->whereExists(function ($q) use ($filterId) {
                    $q->selectRaw('1')
                        ->from('socio_tags')
                        ->whereColumn('socio_tags.socio_id', 'soci.id')
                        ->where('socio_tags.tag_id', $filterId);
                });
                break;

            case 'gruppo':
                $this->applyGruppoDinamico($query, $associazioneId, $filterId);
                break;

            case SociLontani::DESTINATARI:
                $mesi = SociLontani::mesi($filterId);
                $mesi === null ? $query->whereRaw('1 = 0') : SociLontani::contattati(SociLontani::filtra($query, $associazioneId, $mesi), $mesi, false);
                break;

            case 'all':
            default:
                break;
        }

        return $query;
    }

    /**
     * Applica i filtri_json del gruppo dinamico (legacy: {stato?, citta?}).
     * Nota: la condizione stato='Attivo' di eleggibilità resta sempre valida
     * (un gruppo con stato diverso da 'Attivo' produce zero destinatari).
     *
     * @param  Builder<Socio>  $query
     */
    private function applyGruppoDinamico(Builder $query, string $associazioneId, ?string $gruppoId): void
    {
        $gruppo = GruppoDinamico::forAssociazione($associazioneId)
            ->whereKey($gruppoId)
            ->first();

        if ($gruppo === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $raw = $gruppo->getAttribute('filtri_json');

        $filtri = [];
        if (is_array($raw)) {
            $filtri = $raw;
        } elseif (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            $filtri = is_array($decoded) ? $decoded : [];
        }

        if (! empty($filtri['stato']) && is_string($filtri['stato'])) {
            $query->where('stato', $filtri['stato']);
        }

        if (! empty($filtri['citta']) && is_string($filtri['citta'])) {
            $query->where('citta', $filtri['citta']);
        }
    }
}
