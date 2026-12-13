<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('series', function (Blueprint $table): void {
            if (! Schema::hasColumn('series', 'estado_agt')) {
                $table->string('estado_agt', 1)->nullable()->after('agt_criada_em');
                $table->string('metodo_faturacao_agt', 4)->nullable()->after('estado_agt');
                $table->date('agt_data_criacao')->nullable()->after('metodo_faturacao_agt');
                $table->string('agt_primeiro_documento_aprovado', 100)->nullable()->after('agt_data_criacao');
                $table->string('agt_ultimo_documento_aprovado', 100)->nullable()->after('agt_primeiro_documento_aprovado');
                $table->string('agt_primeiro_documento_criado', 100)->nullable()->after('agt_ultimo_documento_aprovado');
                $table->string('agt_ultimo_documento_criado', 100)->nullable()->after('agt_primeiro_documento_criado');
                $table->timestamp('agt_sincronizada_em', 6)->nullable()->after('agt_ultimo_documento_criado');
                $table->index(['empresa_id', 'estado_agt', 'metodo_faturacao_agt'], 'series_agt_estado_metodo_idx');
            }
        });

        if (! Schema::hasTable('agt_series_reconciliacoes')) {
            Schema::create('agt_series_reconciliacoes', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
                $table->foreignId('serie_id')->constrained('series')->cascadeOnDelete();
                $table->string('estado_agt', 1);
                $table->string('metodo_faturacao_agt', 4);
                $table->char('resposta_hash', 64);
                $table->json('dados_resposta');
                $table->timestamp('consultado_em', 6);
                $table->timestamps();
                $table->index(['empresa_id', 'serie_id', 'consultado_em'], 'agt_series_reconciliacoes_consulta_idx');
                $table->unique(['serie_id', 'resposta_hash'], 'agt_series_reconciliacoes_snapshot_uq');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('agt_series_reconciliacoes');

        if (Schema::hasColumn('series', 'estado_agt')) {
            Schema::table('series', function (Blueprint $table): void {
                $table->dropIndex('series_agt_estado_metodo_idx');
                $table->dropColumn([
                    'estado_agt',
                    'metodo_faturacao_agt',
                    'agt_data_criacao',
                    'agt_primeiro_documento_aprovado',
                    'agt_ultimo_documento_aprovado',
                    'agt_primeiro_documento_criado',
                    'agt_ultimo_documento_criado',
                    'agt_sincronizada_em',
                ]);
            });
        }
    }
};
