<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAssociazione;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Chi occupa un posto prenotato, anche se non è socio: per l'assicurazione e l'organizzazione dell'uscita. */
class PrenotazionePartecipante extends Model
{
    use BelongsToAssociazione;
    use HasUuids;

    protected $table = 'prenotazione_partecipanti';

    protected $fillable = ['associazione_id', 'prenotazione_id', 'posto', 'nome', 'cognome', 'codice_fiscale', 'data_nascita', 'tariffa'];

    protected function casts(): array
    {
        return ['posto' => 'integer', 'data_nascita' => 'date'];
    }
}
