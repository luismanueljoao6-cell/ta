<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use RuntimeException;

return new class extends Migration
{
    public function up(): void
    {
        // A FK composta só pode apontar para uma chave candidata explícita.
        Schema::table('users', function (Blueprint $table) {
            $table->unique(['empresa_id', 'id'], 'users_empresa_id_id_unique');
        });

        // Não corrigir silenciosamente dados antigos: uma concessão inconsistente
        // exige revisão antes de activar a restrição no ambiente.
        $destinatarioInvalido = DB::table('concessoes_permissoes as c')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('users as u')
                    ->whereColumn('u.id', 'c.utilizador_id')
                    ->whereColumn('u.empresa_id', 'c.empresa_id');
            })
            ->exists();

        $concedenteInvalido = DB::table('concessoes_permissoes as c')
            ->whereNotNull('c.concedida_por_id')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('users as u')
                    ->whereColumn('u.id', 'c.concedida_por_id')
                    ->whereColumn('u.empresa_id', 'c.empresa_id');
            })
            ->exists();

        $revogadorInvalido = DB::table('concessoes_permissoes as c')
            ->whereNotNull('c.revogada_por_id')
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('users as u')
                    ->whereColumn('u.id', 'c.revogada_por_id')
                    ->whereColumn('u.empresa_id', 'c.empresa_id');
            })
            ->exists();

        if ($destinatarioInvalido || $concedenteInvalido || $revogadorInvalido) {
            throw new RuntimeException(
                'Existem concessões com utilizadores de outra empresa. Corrija os registos após auditoria antes de repetir esta migração.'
            );
        }

        Schema::table('concessoes_permissoes', function (Blueprint $table) {
            $table->dropForeign('concessoes_permissoes_utilizador_id_foreign');
            $table->dropForeign('concessoes_permissoes_concedida_por_id_foreign');
            $table->dropForeign('concessoes_permissoes_revogada_por_id_foreign');

            $table->foreign(['empresa_id', 'utilizador_id'], 'concessoes_destinatario_empresa_fk')
                ->references(['empresa_id', 'id'])
                ->on('users')
                ->cascadeOnDelete();

            // O autor da concessão é um registo de auditoria: não permitir
            // apagar a conta enquanto existirem concessões atribuídas por ela.
            $table->foreign(['empresa_id', 'concedida_por_id'], 'concessoes_concedente_empresa_fk')
                ->references(['empresa_id', 'id'])
                ->on('users')
                ->restrictOnDelete();

            $table->foreign(['empresa_id', 'revogada_por_id'], 'concessoes_revogador_empresa_fk')
                ->references(['empresa_id', 'id'])
                ->on('users')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('concessoes_permissoes', function (Blueprint $table) {
            $table->dropForeign('concessoes_destinatario_empresa_fk');
            $table->dropForeign('concessoes_concedente_empresa_fk');
            $table->dropForeign('concessoes_revogador_empresa_fk');

            $table->foreign('utilizador_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('concedida_por_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('revogada_por_id')->references('id')->on('users')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_empresa_id_id_unique');
        });
    }
};
