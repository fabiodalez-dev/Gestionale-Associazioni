<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Elezioni (issue #9), seconda parte:
 * - ballottaggio: con la regola di parità "ballottaggio" la parità
 *   sull'ultimo posto non si decide allo scrutinio ma con un secondo turno
 *   di voto tra i soli candidati a pari preferenze. Le schede online e il
 *   registro di chi ha votato portano il turno (il vincolo contro il doppio
 *   voto diventa per turno), l'elezione il turno corrente, i posti messi in
 *   ballottaggio e le schede cartacee del secondo turno; le candidature il
 *   segno "in ballottaggio" e le preferenze del secondo turno;
 * - liste: una candidatura può indicare la lista di appartenenza;
 * - avvisi ai soci: data dell'email di apertura delle candidature e di
 *   quella con il risultato, per non inviarle due volte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('elezioni', function (Blueprint $table): void {
            $table->unsignedTinyInteger('turno')->default(1)->after('stato');
            // Posti assegnati dal ballottaggio (null = nessun ballottaggio)
            $table->unsignedTinyInteger('posti_ballottaggio')->nullable()->after('turno');
            $table->unsignedSmallInteger('ballottaggio_schede_valide_sala')->default(0)->after('schede_nulle_sala');
            $table->unsignedSmallInteger('ballottaggio_schede_bianche_sala')->default(0)->after('ballottaggio_schede_valide_sala');
            $table->unsignedSmallInteger('ballottaggio_schede_nulle_sala')->default(0)->after('ballottaggio_schede_bianche_sala');
            $table->dateTime('candidature_avvisate_at')->nullable()->after('cariche_confermate_at');
            $table->dateTime('risultato_avvisato_at')->nullable()->after('candidature_avvisate_at');
        });

        // Le elezioni già proclamate non mandano il risultato a posteriori:
        // il comando giornaliero ritenta solo gli avvisi rimasti in sospeso
        DB::table('elezioni')->where('stato', 'proclamata')->update(['risultato_avvisato_at' => DB::raw('proclamata_at')]);

        Schema::table('candidature', function (Blueprint $table): void {
            $table->string('lista', 100)->nullable()->after('presentazione');
            $table->boolean('in_ballottaggio')->default(false)->after('eletta');
            $table->unsignedSmallInteger('preferenze_sala_ballottaggio')->default(0)->after('in_ballottaggio');
            $table->unsignedSmallInteger('preferenze_ballottaggio')->nullable()->after('preferenze_sala_ballottaggio');
        });

        Schema::table('schede_elezione', function (Blueprint $table): void {
            $table->unsignedTinyInteger('turno')->default(1)->after('elezione_id');
        });

        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->unsignedTinyInteger('turno')->default(1)->after('elezione_id');
        });

        // Prima il nuovo indice e poi la rimozione del vecchio: su MySQL la
        // foreign key di elezione_id deve restare coperta da un indice
        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->unique(['elezione_id', 'turno', 'rappresentato_socio_id'], 'uq_votanti_elezione_turno_rappresentato');
        });

        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->dropUnique('uq_votanti_elezione_rappresentato');
        });
    }

    public function down(): void
    {
        // Senza il turno il registro dei votanti e le schede dei ballottaggi
        // non sono rappresentabili (lo stesso socio votante in due turni
        // violerebbe il vecchio vincolo di unicità): si tiene il primo turno
        DB::table('votanti_elezione')->where('turno', '>', 1)->delete();
        DB::table('schede_elezione')->where('turno', '>', 1)->delete();

        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->unique(['elezione_id', 'rappresentato_socio_id'], 'uq_votanti_elezione_rappresentato');
        });

        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->dropUnique('uq_votanti_elezione_turno_rappresentato');
        });

        Schema::table('votanti_elezione', function (Blueprint $table): void {
            $table->dropColumn('turno');
        });

        Schema::table('schede_elezione', function (Blueprint $table): void {
            $table->dropColumn('turno');
        });

        Schema::table('candidature', function (Blueprint $table): void {
            $table->dropColumn(['lista', 'in_ballottaggio', 'preferenze_sala_ballottaggio', 'preferenze_ballottaggio']);
        });

        Schema::table('elezioni', function (Blueprint $table): void {
            $table->dropColumn([
                'turno',
                'posti_ballottaggio',
                'ballottaggio_schede_valide_sala',
                'ballottaggio_schede_bianche_sala',
                'ballottaggio_schede_nulle_sala',
                'candidature_avvisate_at',
                'risultato_avvisato_at',
            ]);
        });
    }
};
