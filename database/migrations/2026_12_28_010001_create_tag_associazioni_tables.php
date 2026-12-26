<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Tag con cui il super admin raggruppa le associazioni dell'installazione. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tag_associazioni', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('nome', 60)->unique();
            $table->timestamps();
        });

        Schema::create('associazione_tag', function (Blueprint $table): void {
            $table->uuid('associazione_id');
            $table->uuid('tag_associazione_id');
            $table->primary(['associazione_id', 'tag_associazione_id']);
            $table->index('tag_associazione_id');
            $table->foreign('associazione_id')->references('id')->on('associazioni')->cascadeOnDelete();
            $table->foreign('tag_associazione_id')->references('id')->on('tag_associazioni')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('associazione_tag');
        Schema::dropIfExists('tag_associazioni');
    }
};
