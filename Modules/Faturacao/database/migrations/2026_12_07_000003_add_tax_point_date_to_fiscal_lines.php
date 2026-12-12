<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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

        // SQLite reconstrói a tabela durante ALTER TABLE e elimina os triggers.
        // Repor a protecção depois de acrescentar as colunas fiscais.
        $this->recriarTriggersImutabilidadeNotasSqlite();
    }

    private function recriarTriggersImutabilidadeNotasSqlite(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            return;
        }

        $tabela = 'notas_credito_debito_linhas';
        $mensagem = 'Documento fiscal ja emitido - as linhas nao podem ser alteradas';

        foreach (['insercao', 'alteracao', 'exclusao'] as $operacao) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$tabela}_impedir_{$operacao}");
        }

        DB::unprepared("CREATE TRIGGER {$tabela}_impedir_insercao BEFORE INSERT ON {$tabela} BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida'; END");
        DB::unprepared("CREATE TRIGGER {$tabela}_impedir_alteracao BEFORE UPDATE ON {$tabela} BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida' OR (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida'; END");
        DB::unprepared("CREATE TRIGGER {$tabela}_impedir_exclusao BEFORE DELETE ON {$tabela} BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida'; END");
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

        // O SQLite reconstrói as tabelas durante o rollback e também remove os triggers.
        $this->recriarTriggersImutabilidadeNotasSqlite();
    }
};
