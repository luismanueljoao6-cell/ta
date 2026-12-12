<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notas_credito_debito', function (Blueprint $table) {
            $table->string('tipo_correcao', 20)->nullable()
                ->comment('Intenção fiscal explícita: anulacao ou rectificacao; null preserva documentos legados.');
        });

        Schema::table('notas_credito_debito_linhas', function (Blueprint $table) {
            $table->foreignId('fatura_linha_id')->nullable()
                ->after('nota_credito_debito_id')
                ->constrained('fatura_linhas')
                ->restrictOnDelete();
            $table->string('tipo_ajuste', 20)->nullable()
                ->comment('quantidade ou valor; null apenas em linhas legadas e notas de débito.');
            $table->unique(
                ['nota_credito_debito_id', 'fatura_linha_id'],
                'nc_linhas_nota_origem_unique'
            );
        });

        $this->recriarTriggersDeImutabilidade();
    }

    public function down(): void
    {
        Schema::table('notas_credito_debito_linhas', function (Blueprint $table) {
            $table->dropUnique('nc_linhas_nota_origem_unique');
            $table->dropConstrainedForeignId('fatura_linha_id');
            $table->dropColumn('tipo_ajuste');
        });

        Schema::table('notas_credito_debito', function (Blueprint $table) {
            $table->dropColumn('tipo_correcao');
        });

        $this->recriarTriggersDeImutabilidade();
    }

    /** Alterar a tabela SQLite remove triggers existentes; recriá-los em todos os drivers. */
    protected function recriarTriggersDeImutabilidade(): void
    {
        $driver = DB::connection()->getDriverName();

        // A alteração estrutural da tabela principal pode remover os seus triggers
        // no SQLite. Recriar também a proteção do cabeçalho, não apenas a das linhas.
        foreach (['alteracao', 'exclusao'] as $operacao) {
            DB::unprepared("DROP TRIGGER IF EXISTS notas_credito_debito_impedir_{$operacao}");
        }

        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER notas_credito_debito_impedir_alteracao BEFORE UPDATE ON notas_credito_debito FOR EACH ROW BEGIN IF OLD.estado = 'emitida' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal ja emitido - nao pode ser alterado'; END IF; END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_impedir_exclusao BEFORE DELETE ON notas_credito_debito FOR EACH ROW BEGIN IF OLD.estado = 'emitida' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal ja emitido - nao pode ser apagado'; END IF; END");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER notas_credito_debito_impedir_alteracao BEFORE UPDATE ON notas_credito_debito WHEN OLD.estado = 'emitida' BEGIN SELECT RAISE(ABORT, 'Documento fiscal ja emitido - nao pode ser alterado'); END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_impedir_exclusao BEFORE DELETE ON notas_credito_debito WHEN OLD.estado = 'emitida' BEGIN SELECT RAISE(ABORT, 'Documento fiscal ja emitido - nao pode ser apagado'); END");
        }

        foreach (['insercao', 'alteracao', 'exclusao'] as $operacao) {
            DB::unprepared("DROP TRIGGER IF EXISTS notas_credito_debito_linhas_impedir_{$operacao}");
        }

        $mensagem = 'Documento fiscal ja emitido - as linhas nao podem ser alteradas';

        if ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_insercao BEFORE INSERT ON notas_credito_debito_linhas FOR EACH ROW BEGIN IF (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensagem}'; END IF; END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_alteracao BEFORE UPDATE ON notas_credito_debito_linhas FOR EACH ROW BEGIN IF (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida' OR (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensagem}'; END IF; END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_exclusao BEFORE DELETE ON notas_credito_debito_linhas FOR EACH ROW BEGIN IF (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '{$mensagem}'; END IF; END");
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_insercao BEFORE INSERT ON notas_credito_debito_linhas BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida'; END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_alteracao BEFORE UPDATE ON notas_credito_debito_linhas BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida' OR (SELECT estado FROM notas_credito_debito WHERE id = NEW.nota_credito_debito_id) = 'emitida'; END");
            DB::unprepared("CREATE TRIGGER notas_credito_debito_linhas_impedir_exclusao BEFORE DELETE ON notas_credito_debito_linhas BEGIN SELECT RAISE(ABORT, '{$mensagem}') WHERE (SELECT estado FROM notas_credito_debito WHERE id = OLD.nota_credito_debito_id) = 'emitida'; END");
        }
    }
};
