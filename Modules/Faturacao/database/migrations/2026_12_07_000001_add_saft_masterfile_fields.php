<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            // Dados estruturados exigidos pelo SAF-T AO. Permanecem nullable:
            // registos antigos não podem receber valores fiscais inventados.
            $table->string('saft_account_id', 30)->nullable();
            $table->string('morada_detalhe', 200)->nullable();
            $table->string('morada_cidade', 50)->nullable();
            $table->string('morada_codigo_postal', 20)->nullable();
            $table->string('morada_provincia', 50)->nullable();
            $table->boolean('saft_self_billing_indicator')->nullable();
        });

        Schema::table('produtos', function (Blueprint $table) {
            // ProductType e ProductNumberCode são obrigatórios no XSD.
            // Sem classificação confirmada, a exportação deve falhar fechada.
            $table->string('saft_product_type', 1)->nullable();
            $table->string('saft_product_number_code')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropColumn(['saft_product_type', 'saft_product_number_code']);
        });

        Schema::table('clientes', function (Blueprint $table) {
            $table->dropColumn([
                'saft_account_id',
                'morada_detalhe',
                'morada_cidade',
                'morada_codigo_postal',
                'morada_provincia',
                'saft_self_billing_indicator',
            ]);
        });
    }
};
