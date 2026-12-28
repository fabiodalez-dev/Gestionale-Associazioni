<?php

namespace App\Services\Accesso;

/** I servizi con cui un operatore può entrare al posto della password. */
class AccessiEsterni
{
    /** @var list<AccessoEsterno> */
    private readonly array $tutti;

    public function __construct(AccessoGoogle $google, AccessoOidc $oidc)
    {
        $this->tutti = [$google, $oidc];
    }

    /** @return list<AccessoEsterno> */
    public function tutti(): array
    {
        return $this->tutti;
    }

    /**
     * @api usato dalla vista auth/login
     *
     * @return list<AccessoEsterno>
     */
    public function attivi(): array
    {
        return array_values(array_filter($this->tutti, fn (AccessoEsterno $a): bool => $a->attivo()));
    }
}
