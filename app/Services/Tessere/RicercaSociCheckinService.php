<?php

namespace App\Services\Tessere;

use App\Models\Socio;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ricerca dei soci per nome nei check-in (kiosk delle presenze in sede,
 * check-in eventi, appello delle assemblee): per chi ha dimenticato la
 * tessera o ha il QR illeggibile.
 *
 * Parte da Socio::query(), quindi valgono il tenant e il perimetro di sede
 * dell'operatore. Ogni parola deve trovarsi in uno dei campi (cognome, nome,
 * email, telefono, numero socio, numero tessera). Il contatto è mascherato:
 * il kiosk sta in un luogo pubblico e il menu è visibile a chi è in fila.
 *
 * Chi non vede l'anagrafica (addetto al check-in, volontario, #74) non cerca
 * per email o telefono e non riceve né il contatto né lo stato del socio:
 * i chiamanti limitano anche la ricerca ai soci attivi.
 */
class RicercaSociCheckinService
{
    public const MIN_CARATTERI = 3;

    public const MAX_RISULTATI = 10;

    /**
     * @param  (callable(Builder<Socio>): void)|null  $vincolo  restringe i soci (es. solo gli aventi diritto)
     * @param  bool  $vedeAnagrafica  cerca anche in email e telefono e restituisce contatto e stato:
     *                                false per chi non vede l'anagrafica (non deve poter verificare se un
     *                                indirizzo appartiene a un socio né scoprire chi è radiato o sospeso)
     * @return list<array{id: string, nome: string, numero_socio: string|null, contatto?: string, stato?: string}>
     */
    public function cerca(string $testo, ?callable $vincolo = null, bool $vedeAnagrafica = true): array
    {
        $testo = trim((string) preg_replace('/\s+/u', ' ', $testo));
        if (mb_strlen($testo) < self::MIN_CARATTERI) {
            return [];
        }

        $query = Socio::query();
        if ($vincolo !== null) {
            $vincolo($query);
        }

        foreach (explode(' ', $testo) as $parola) {
            $like = '%'.addcslashes($parola, '%_\\').'%';
            $query->where(function (Builder $q) use ($like, $vedeAnagrafica) {
                $q->where('cognome', 'like', $like)
                    ->orWhere('nome', 'like', $like)
                    ->when($vedeAnagrafica, fn (Builder $c) => $c->orWhere('email', 'like', $like)->orWhere('telefono', 'like', $like))
                    ->orWhere('numero_socio', 'like', $like)
                    ->orWhereHas('tessere', fn (Builder $t) => $t->where('numero_tessera', 'like', $like));
            });
        }

        return $query
            ->orderBy('cognome')
            ->orderBy('nome')
            ->limit(self::MAX_RISULTATI)
            ->get(['id', 'nome', 'cognome', 'numero_socio', 'email', 'telefono', 'stato'])
            ->map(fn (Socio $socio) => [
                'id' => (string) $socio->id,
                'nome' => $socio->nome_completo,
                'numero_socio' => $socio->numero_socio,
            ] + ($vedeAnagrafica ? [
                'contatto' => $this->contattoMascherato($socio),
                'stato' => (string) $socio->stato,
            ] : []))
            ->values()
            ->all();
    }

    /** Email "m•••@dominio.it" oppure le ultime 3 cifre del telefono. */
    public function contattoMascherato(Socio $socio): string
    {
        $email = (string) $socio->email;
        if (str_contains($email, '@')) {
            [$locale, $dominio] = explode('@', $email, 2);

            return mb_substr($locale, 0, 1).'•••@'.$dominio;
        }

        $cifre = preg_replace('/\D/', '', (string) $socio->telefono) ?? '';
        if (strlen($cifre) >= 3) {
            return '••• '.substr($cifre, -3);
        }

        return '';
    }
}
