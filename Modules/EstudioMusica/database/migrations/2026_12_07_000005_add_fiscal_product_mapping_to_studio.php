<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas_estudio', function (Blueprint $table): void {
            $table->foreignId('produto_faturacao_id')->nullable()->after('preco_hora')->constrained('produtos')->nullOnDelete();
        });

        Schema::table('projetos_musicais', function (Blueprint $table): void {
            $table->foreignId('produto_faturacao_id')->nullable()->after('tipo_cobranca')->constrained('produtos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('projetos_musicais', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_faturacao_id');
        });

        Schema::table('salas_estudio', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_faturacao_id');
        });
    }
};
