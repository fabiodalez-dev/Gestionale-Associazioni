<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Estratto conto del socio (issue #61): registro a sola aggiunta di
 * addebiti, pagamenti e storni. Importo con segno (positivo = addebito).
 *
 * L'unicità (origine_type, origine_id, tipo, progressivo) rende idempotenti
 * il backfill e gli observer; il progressivo cresce quando una riga viene
 * stornata e registrata di nuovo (es. importo della quota cambiato).
 * storno_di_id è unico: una riga si storna una volta sola.
 *
 * Backfill: per ogni quota esistente con importo > 0 un addebito e, se è
 * pagata, un pagamento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estratto_conto_righe', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('associazione_id');
            $table->uuid('socio_id');
            $table->uuid('sede_id')->nullable();
            $table->string('tipo', 20);
            $table->decimal('importo', 10, 2);
            $table->date('data');
            $table->string('descrizione', 255);
            $table->string('metodo', 50)->nullable();
            $table->string('origine_type')->nullable();
            $table->uuid('origine_id')->nullable();
            $table->unsignedSmallInteger('progressivo')->default(1);
            $table->uuid('storno_di_id')->nullable()->unique();
            $table->uuid('registrato_da')->nullable();
            $table->timestamps();

            $table->unique(['origine_type', 'origine_id', 'tipo', 'progressivo'], 'uq_estratto_conto_origine');
            $table->index(['associazione_id', 'socio_id']);

            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('socio_id')->references('id')->on('soci')->cascadeOnDelete();
        });

        $tipoQuota = 'App\\Models\\Quota';
        $adesso = now();

        DB::table('quote')
            ->leftJoin('soci', 'soci.id', '=', 'quote.socio_id')
            ->where('quote.importo', '>', 0)
            ->select('quote.*', 'soci.sede_id as socio_sede_id')
            ->orderBy('quote.id')
            ->chunk(500, function ($quote) use ($tipoQuota, $adesso): void {
                $righe = [];
                foreach ($quote as $quota) {
                    $base = [
                        'associazione_id' => $quota->associazione_id,
                        'socio_id' => $quota->socio_id,
                        'sede_id' => $quota->socio_sede_id,
                        'metodo' => null,
                        'origine_type' => $tipoQuota,
                        'origine_id' => $quota->id,
                        'progressivo' => 1,
                        'storno_di_id' => null,
                        'registrato_da' => null,
                        'created_at' => $adesso,
                        'updated_at' => $adesso,
                    ];
                    $righe[] = array_merge($base, [
                        'id' => (string) Str::uuid(),
                        'tipo' => 'addebito',
                        'importo' => $quota->importo,
                        'data' => substr((string) ($quota->created_at ?? $adesso), 0, 10),
                        'descrizione' => "Quota {$quota->anno}".($quota->tipo ? " ({$quota->tipo})" : ''),
                    ]);
                    if ($quota->data_pagamento !== null) {
                        $righe[] = array_merge($base, [
                            'id' => (string) Str::uuid(),
                            'tipo' => 'pagamento',
                            'importo' => -1 * (float) $quota->importo,
                            'data' => substr((string) $quota->data_pagamento, 0, 10),
                            'descrizione' => "Pagamento quota {$quota->anno}",
                            'metodo' => $quota->metodo_pagamento,
                        ]);
                    }
                }
                DB::table('estratto_conto_righe')->insertOrIgnore($righe);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('estratto_conto_righe');
    }
};
