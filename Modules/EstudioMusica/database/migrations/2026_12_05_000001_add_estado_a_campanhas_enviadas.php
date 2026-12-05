<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campanhas_enviadas', function (Blueprint $table): void {
            // Registos anteriores não provam aceitação pelo fornecedor.
            $table->string('estado', 32)->default('legado');
            $table->timestamp('concluida_em')->nullable();
        });

        Schema::create('campanhas_enviadas_canais', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('campanha_enviada_id')
                ->constrained('campanhas_enviadas')
                ->cascadeOnDelete();
            $table->string('canal', 64);
            $table->string('estado', 32)->default('pendente');
            $table->foreignId('notification_outbox_id')->nullable()
                ->unique('campanhas_enviadas_canais_outbox_unique')
                ->constrained('notification_outbox')
                ->nullOnDelete();
            $table->text('erro')->nullable();
            $table->timestamp('concluida_em')->nullable();
            $table->timestamps();

            $table->unique(['campanha_enviada_id', 'canal'], 'campanhas_enviadas_canais_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campanhas_enviadas_canais');

        Schema::table('campanhas_enviadas', function (Blueprint $table): void {
            $table->dropColumn(['estado', 'concluida_em']);
        });
    }
};
