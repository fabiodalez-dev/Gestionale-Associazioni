<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Tempi di conservazione scelti dall'associazione e registro delle richieste degli interessati. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regole_conservazione', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->string('categoria', 30);
            $table->unsignedSmallInteger('mesi');
            $table->timestamps();
            $table->unique(['associazione_id', 'categoria']);
        });

        Schema::create('richieste_interessati', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('associazione_id')->constrained('associazioni')->cascadeOnDelete();
            $table->foreignUuid('socio_id')->nullable()->constrained('soci')->nullOnDelete();
            $table->string('tipo', 20);
            $table->string('richiedente', 200);
            $table->string('contatto')->nullable();
            $table->text('dettagli')->nullable();
            $table->date('ricevuta_il');
            $table->date('prorogata_il')->nullable();
            $table->string('proroga_motivo', 1000)->nullable();
            $table->date('chiusa_il')->nullable();
            $table->string('esito', 20)->nullable();
            $table->text('risposta')->nullable();
            $table->date('limitazione_finita_il')->nullable();
            $table->timestamps();
        });

        Schema::table('soci', function (Blueprint $table): void {
            $table->dateTime('dati_ridotti_il')->nullable();
            $table->boolean('cessazione_da_registrare')->default(false);
        });

        $this->segnaRientrati();
    }

    /** Una tessera emessa dopo l'ultima cessazione vuol dire che il socio era rientrato: la data in registro è vecchia. */
    public function segnaRientrati(): void
    {
        DB::table('cessazioni')->select('socio_id')->selectRaw('MAX(data) as ultima')->groupBy('socio_id')->orderBy('socio_id')
            ->chunk(500, function ($uscite): void {
                foreach ($uscite as $uscita) {
                    if (DB::table('tessere')->where('socio_id', $uscita->socio_id)->where('data_emissione', '>', $uscita->ultima)->exists()) {
                        DB::table('soci')->where('id', $uscita->socio_id)->whereIn('stato', ['Radiato', 'Deceduto', 'Trasferito'])->update(['cessazione_da_registrare' => true]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('soci', function (Blueprint $table): void {
            $table->dropColumn(['dati_ridotti_il', 'cessazione_da_registrare']);
        });
        Schema::dropIfExists('richieste_interessati');
        Schema::dropIfExists('regole_conservazione');
    }
};
