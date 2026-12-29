<?php

namespace App\Services\ApiV1;

/** La chiave API o il token personale con cui è arrivata la richiesta. */
final readonly class CredenzialeApi
{
    public const CHIAVE = 'chiave';

    public const TOKEN = 'token';

    public function __construct(
        public string $tipo,
        public string $id,
        public string $nome,
    ) {}

    /** Per i registri: «chiave API «Sito»» o «token «Portatile»». */
    public function etichetta(): string
    {
        return ($this->tipo === self::CHIAVE ? 'chiave API' : 'token').' «'.$this->nome.'»';
    }
}
