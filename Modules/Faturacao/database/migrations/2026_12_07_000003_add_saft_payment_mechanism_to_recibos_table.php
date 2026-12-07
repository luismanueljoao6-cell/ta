<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('recibos', 'saft_payment_mechanism')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->string('saft_payment_mechanism', 2)->nullable()->after('meio_pagamento');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('recibos', 'saft_payment_mechanism')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->dropColumn('saft_payment_mechanism');
            });
        }
    }
};
