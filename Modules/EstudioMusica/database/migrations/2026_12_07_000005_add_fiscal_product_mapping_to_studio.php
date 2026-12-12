<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('salas_estudio', function (Blueprint $table): void {
            $table->foreignId('produto_faturacao_id')->nullable()->after('preco_hora')->constrained('produtos')->nullOnDelete();
        });

        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite aceita ADD COLUMN com REFERENCES e NULL sem reconstruir a tabela.
            // Evita invalidar temporariamente os triggers do vínculo projeto/fatura,
            // que referenciam projetos_musicais durante a reconstrução do Schema Builder.
            DB::statement('ALTER TABLE projetos_musicais ADD COLUMN produto_faturacao_id INTEGER NULL REFERENCES produtos(id) ON DELETE SET NULL');
        } else {
            Schema::table('projetos_musicais', function (Blueprint $table): void {
                $table->foreignId('produto_faturacao_id')->nullable()->after('tipo_cobranca')->constrained('produtos')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('ALTER TABLE projetos_musicais DROP COLUMN produto_faturacao_id');
        } else {
            Schema::table('projetos_musicais', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('produto_faturacao_id');
            });
        }

        Schema::table('salas_estudio', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_faturacao_id');
        });
    }
};
