<?php

namespace App\Services\RegistroAttivita;

use Illuminate\Database\Eloquent\Model;

/** Un tipo di elemento del registro modifiche: chi può leggerlo e come si presenta. */
final readonly class TipoAttivita
{
    /**
     * @param  class-string<Model>  $classe  soggetto delle righe
     * @param  string|list<string>  $permesso  servono tutti: classe (la policy viewAny), "abilità@classe" oppure "modulo.azione"
     * @param  list<string>  $nome  colonne che compongono il nome, lette dalla scheda o, se non c'è più, dai valori registrati
     * @param  string|null  $di  relazione con l'elemento a cui appartiene (il socio di una quota): ne porta il nome e il collegamento
     * @param  string|null  $rotta  pagina dell'elemento
     * @param  string  $apre  abilità chiesta da quella pagina
     * @param  bool  $riservato  si mostrano solo data, operatore e tipo di attività
     * @param  array{0: string, 1: class-string<Model>}|null  $sede  colonna e modello che danno la sede, dove il modello non ce l'ha da sé né da un socio, una quota, un evento…
     * @param  list<string>  $nascosti  campi il cui valore non si mostra
     * @param  bool|null  $letture  true: solo le consultazioni riservate (log «accessi»), false: tutto il resto
     * @param  bool  $tutteLeSedi  la sua pagina è chiusa a chi è limitato a delle sedi (dove non lo dice già la policy)
     */
    public function __construct(
        public string $classe,
        public string|array $permesso,
        public array $nome = [],
        public ?string $di = null,
        public ?string $rotta = null,
        public string $apre = 'view',
        public bool $riservato = false,
        public ?array $sede = null,
        public array $nascosti = [],
        public ?bool $letture = null,
        public bool $tutteLeSedi = false,
    ) {}
}
