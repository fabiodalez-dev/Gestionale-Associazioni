<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Contatore della numerazione delle ricevute per (associazione, anno), come
 * tessera_counters per le tessere. Le ricevute delle quote e quelle delle
 * prenotazioni condividono la serie, quindi la chiave è solo associazione e
 * anno. Prima il numero nasceva da MAX(numero) con un lock sull'intervallo
 * di ricevute: con pagamenti concorrenti di soci diversi i gap lock andavano
 * in deadlock e la quota restava senza ricevuta.
 *
 * Backfill: una riga per ogni (associazione, anno) già presente fra le
 * ricevute, con il numero più alto emesso; la prossima ricevuta prosegue la
 * serie senza buchi né doppioni.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ricevuta_counters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->integer('anno');
            $table->unsignedInteger('ultimo_numero')->default(0);
            $table->timestamps();

            $table->unique(['associazione_id', 'anno']);
            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
        });

        $adesso = now();
        DB::table('ricevute')
            ->select('associazione_id', 'anno', DB::raw('MAX(numero) as massimo'))
            ->groupBy('associazione_id', 'anno')
            ->orderBy('associazione_id')
            ->orderBy('anno')
            ->get()
            ->chunk(500)
            ->each(function ($righe) use ($adesso): void {
                DB::table('ricevuta_counters')->insert($righe->map(fn ($riga): array => [
                    'id' => (string) Str::uuid(),
                    'associazione_id' => $riga->associazione_id,
                    'anno' => (int) $riga->anno,
                    'ultimo_numero' => (int) $riga->massimo,
                    'created_at' => $adesso,
                    'updated_at' => $adesso,
                ])->values()->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('ricevuta_counters');
    }
};
