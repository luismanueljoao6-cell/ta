<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fatura_linhas', function (Blueprint $table): void {
            $table->date('tax_point_date')->nullable();
        });

        Schema::table('notas_credito_debito_linhas', function (Blueprint $table): void {
            $table->foreignId('produto_id')->nullable()->constrained('produtos')->nullOnDelete();
            $table->date('tax_point_date')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notas_credito_debito_linhas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('produto_id');
            $table->dropColumn('tax_point_date');
        });

        Schema::table('fatura_linhas', function (Blueprint $table): void {
            $table->dropColumn('tax_point_date');
        });
    }
};
