<?php

namespace App\Support;

use App\Models\Account;
use App\Models\Associazione;
use App\Models\Socio;
use App\Models\Tutela;
use Illuminate\Http\Request;

/**
 * Il socio di cui parla la pagina, da qualunque porta si entri: area soci,
 * account del sito collegato al socio, account di chi ne ha la tutela. Le
 * stesse pagine servono tutte e tre (routes/modules/pagine-dei-soci.php).
 */
final class SocioInPagina
{
    private function __construct(
        public readonly Socio $socio,
        public readonly ?Account $account,
        public readonly ?Tutela $tutela,
    ) {}

    /** Chi è cessato, in attesa o solo tesserato riceve 404: queste pagine sono dei soci. */
    public static function da(Request $request): self
    {
        if ($request->routeIs('area-soci.*')) {
            $socio = $request->user('socio');
            $account = $tutela = null;
        } else {
            /** @var Account $account */
            $account = $request->user('account');
            $tutela = $request->attributes->get(Tutela::class);
            $socio = $tutela instanceof Tutela
                ? $tutela->socio
                : Socio::query()->withoutGlobalScope('sede')->where('associazione_id', $account->associazione_id)->find($account->socio_id);
        }
        abort_unless($socio instanceof Socio && $socio->partecipaAllaVitaSociale(), 404);

        return new self($socio, $account, $tutela);
    }

    public function associazione(): Associazione
    {
        return $this->socio->associazione ?? abort(404);
    }

    /** Chi sta usando la pagina, con il minorenne per cui agisce. */
    public function nome(): string
    {
        return $this->tutela !== null && $this->account !== null
            ? $this->account->nome_completo.' (per '.$this->socio->nome_completo.')'
            : $this->socio->nome_completo;
    }

    /**
     * Una cosa scritta per questo socio l'ha scritta chi guarda? Il socio si
     * ritrova sia dall'area soci sia dal suo account; ogni tutore vede solo le sue.
     */
    public function scrittaDaMe(?string $accountId, bool $daTutore): bool
    {
        if ($this->tutela !== null || $daTutore) {
            return $this->tutela !== null && $daTutore && $accountId === $this->account?->id;
        }

        return $accountId === null || $accountId === $this->accountDelSocio();
    }

    private function accountDelSocio(): ?string
    {
        return $this->account->id ?? once(fn (): ?string => Account::query()->withoutGlobalScope('associazione')
            ->where('associazione_id', $this->socio->associazione_id)->where('socio_id', $this->socio->id)->value('id'));
    }

    /** Per un minorenne conferma solo chi ne ha la tutela. */
    public function puoConfermare(): bool
    {
        return $this->tutela !== null || ! $this->socio->isMinorenne();
    }

    /** Da dove si è entrati, per i registri. */
    public function porta(): string
    {
        return match (true) {
            $this->tutela !== null => 'tutore',
            $this->account !== null => 'account',
            default => 'area_soci',
        };
    }

    /** La stessa pagina nella stessa area. */
    public function rotta(string $nome, mixed $parametro = null): string
    {
        [$prefisso, $parametri] = match (true) {
            $this->tutela !== null => ['pubblico.account.tutele.', [$this->associazione()->slug, $this->tutela]],
            $this->account !== null => ['pubblico.account.', [$this->associazione()->slug]],
            default => ['area-soci.', []],
        };

        return route($prefisso.$nome, $parametro === null ? $parametri : [...$parametri, $parametro]);
    }

    /**
     * Dati che le viste membri/* si aspettano.
     *
     * @return array<string, mixed>
     */
    public function vista(): array
    {
        return ['pagina' => $this, 'socio' => $this->socio, 'associazione' => $this->associazione(), 'account' => $this->account, 'tutela' => $this->tutela];
    }
}
