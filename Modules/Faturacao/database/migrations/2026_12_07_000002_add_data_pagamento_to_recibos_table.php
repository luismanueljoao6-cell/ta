<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('recibos', 'data_pagamento')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->date('data_pagamento')->nullable()->after('data_emissao');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('recibos', 'data_pagamento')) {
            Schema::table('recibos', function (Blueprint $table): void {
                $table->dropColumn('data_pagamento');
            });
        }
    }
};
