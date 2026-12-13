<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        // Cada coluna é verificada individualmente para permitir recuperar
        // instalações em que uma alteração anterior ficou parcialmente aplicada.
        $colunas = [
            'estado_agt' => fn (Blueprint $table) => $table->string('estado_agt', 1)->nullable()->after('agt_criada_em'),
            'metodo_faturacao_agt' => fn (Blueprint $table) => $table->string('metodo_faturacao_agt', 4)->nullable()->after('estado_agt'),
            'agt_data_criacao' => fn (Blueprint $table) => $table->date('agt_data_criacao')->nullable()->after('metodo_faturacao_agt'),
            'agt_primeiro_documento_aprovado' => fn (Blueprint $table) => $table->string('agt_primeiro_documento_aprovado', 100)->nullable()->after('agt_data_criacao'),
            'agt_ultimo_documento_aprovado' => fn (Blueprint $table) => $table->string('agt_ultimo_documento_aprovado', 100)->nullable()->after('agt_primeiro_documento_aprovado'),
            'agt_primeiro_documento_criado' => fn (Blueprint $table) => $table->string('agt_primeiro_documento_criado', 100)->nullable()->after('agt_ultimo_documento_aprovado'),
            'agt_ultimo_documento_criado' => fn (Blueprint $table) => $table->string('agt_ultimo_documento_criado', 100)->nullable()->after('agt_primeiro_documento_criado'),
            'agt_sincronizada_em' => fn (Blueprint $table) => $table->timestamp('agt_sincronizada_em', 6)->nullable()->after('agt_ultimo_documento_criado'),
        ];

        foreach ($colunas as $nome => $adicionar) {
            if (! Schema::hasColumn('series', $nome)) {
                Schema::table('series', $adicionar);
            }
        }

        if (! Schema::hasIndex('series', 'series_agt_estado_metodo_idx')) {
            Schema::table('series', function (Blueprint $table): void {
                $table->index(['empresa_id', 'estado_agt', 'metodo_faturacao_agt'], 'series_agt_estado_metodo_idx');
            });
        }

        $this->garantirTabelaHistorico();
    }

    private function garantirTabelaHistorico(): void
    {
        $tabela = 'agt_series_reconciliacoes';

        if (! Schema::hasTable($tabela)) {
            $this->criarTabelaHistorico();

            return;
        }

        $colunasObrigatorias = [
            'id',
            'empresa_id',
            'serie_id',
            'estado_agt',
            'metodo_faturacao_agt',
            'resposta_hash',
            'dados_resposta',
            'consultado_em',
            'created_at',
            'updated_at',
        ];

        $emFalta = array_values(array_diff($colunasObrigatorias, Schema::getColumnListing($tabela)));

        if ($emFalta !== []) {
            $temRegistos = DB::table($tabela)->exists();

            if ($temRegistos) {
                throw new RuntimeException(
                    'A tabela agt_series_reconciliacoes contém histórico, mas faltam colunas essenciais: '
                    .implode(', ', $emFalta)
                    .'. O histórico foi preservado; corrija a estrutura manualmente antes de repetir a migração.'
                );
            }

            // Só é permitido recriar a tabela quando está comprovadamente vazia.
            Schema::drop($tabela);
            $this->criarTabelaHistorico();

            return;
        }

        if (! Schema::hasIndex($tabela, 'agt_series_reconciliacoes_consulta_idx')) {
            Schema::table($tabela, function (Blueprint $table): void {
                $table->index(
                    ['empresa_id', 'serie_id', 'consultado_em'],
                    'agt_series_reconciliacoes_consulta_idx',
                );
            });
        }

        if (! Schema::hasIndex($tabela, 'agt_series_reconciliacoes_snapshot_uq')) {
            $duplicados = DB::table($tabela)
                ->select('serie_id', 'resposta_hash')
                ->groupBy('serie_id', 'resposta_hash')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicados) {
                throw new RuntimeException(
                    'Não é possível criar o índice único do histórico AGT: existem snapshots duplicados '
                    .'por serie_id e resposta_hash. Nenhum registo foi eliminado.'
                );
            }

            Schema::table($tabela, function (Blueprint $table): void {
                $table->unique(
                    ['serie_id', 'resposta_hash'],
                    'agt_series_reconciliacoes_snapshot_uq',
                );
            });
        }
    }

    private function criarTabelaHistorico(): void
    {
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

    public function down(): void
    {
        Schema::dropIfExists('agt_series_reconciliacoes');

        $colunas = [
            'estado_agt',
            'metodo_faturacao_agt',
            'agt_data_criacao',
            'agt_primeiro_documento_aprovado',
            'agt_ultimo_documento_aprovado',
            'agt_primeiro_documento_criado',
            'agt_ultimo_documento_criado',
            'agt_sincronizada_em',
        ];

        if (Schema::hasIndex('series', 'series_agt_estado_metodo_idx')) {
            Schema::table('series', function (Blueprint $table): void {
                $table->dropIndex('series_agt_estado_metodo_idx');
            });
        }

        $existentes = array_values(array_filter(
            $colunas,
            fn (string $coluna): bool => Schema::hasColumn('series', $coluna),
        ));

        if ($existentes !== []) {
            Schema::table('series', function (Blueprint $table) use ($existentes): void {
                $table->dropColumn($existentes);
            });
        }
    }
};
