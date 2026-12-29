<?php

use App\Services\ApiV1\ConversionePermessiApi;
use Illuminate\Database\Migrations\Migration;

/** Permessi dell'API per singola risorsa (#335): stessi accessi di prima, con i nomi nuovi. */
return new class extends Migration
{
    public function up(): void
    {
        (new ConversionePermessiApi)->esegui();
    }

    public function down(): void
    {
        // I nomi vecchi non si ricavano da quelli nuovi
    }
};
