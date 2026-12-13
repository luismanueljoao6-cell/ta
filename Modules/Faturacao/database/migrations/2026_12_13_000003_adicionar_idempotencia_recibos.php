<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('recibos', 'chave_idempotencia')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->string('chave_idempotencia', 100)->nullable()->after('fatura_id');
            });
        }

        if (! Schema::hasColumn('recibos', 'pedido_idempotencia_hash')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->char('pedido_idempotencia_hash', 64)->nullable()->after('chave_idempotencia');
            });
        }

        if (! Schema::hasIndex('recibos', 'recibos_empresa_id_chave_idempotencia_uq')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->unique(
                    ['empresa_id', 'chave_idempotencia'],
                    'recibos_empresa_id_chave_idempotencia_uq',
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('recibos', 'recibos_empresa_id_chave_idempotencia_uq')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->dropUnique('recibos_empresa_id_chave_idempotencia_uq');
            });
        }

        $colunas = array_values(array_filter(
            ['chave_idempotencia', 'pedido_idempotencia_hash'],
            fn (string $coluna): bool => Schema::hasColumn('recibos', $coluna),
        ));

        if ($colunas !== []) {
            Schema::table('recibos', function (Blueprint $table) use ($colunas): void {
                $table->dropColumn($colunas);
            });
        }
    }
};
