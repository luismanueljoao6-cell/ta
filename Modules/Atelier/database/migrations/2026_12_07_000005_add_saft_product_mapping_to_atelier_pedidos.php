<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('atelier_pedidos', function (Blueprint $table): void {
            $table->foreignId('produto_faturacao_id')->nullable()->after('cliente_id')->constrained('produtos')->nullOnDelete();
            $table->timestamp('servico_concluido_em')->nullable()->after('data_prevista_entrega');
        });

        Schema::table('atelier_pedido_materiais', function (Blueprint $table): void {
            $table->foreignId('produto_faturacao_id')->nullable()->after('pedido_id')->constrained('produtos')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('atelier_pedido_materiais', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_faturacao_id');
        });

        Schema::table('atelier_pedidos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_faturacao_id');
            $table->dropColumn('servico_concluido_em');
        });
    }
};
