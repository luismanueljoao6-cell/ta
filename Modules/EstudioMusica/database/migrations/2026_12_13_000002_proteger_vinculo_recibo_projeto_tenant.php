<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $invalido = DB::table('projeto_musical_recibo as pmr')
            ->join('projetos_musicais as p', 'p.id', '=', 'pmr.projeto_musical_id')
            ->join('recibos as r', 'r.id', '=', 'pmr.recibo_id')
            ->whereColumn('p.empresa_id', '!=', 'r.empresa_id')
            ->exists();

        if ($invalido) {
            throw new RuntimeException(
                'Migração interrompida: existem projectos musicais associados a recibos de outra empresa. Corrige os vínculos antes de aplicar a protecção.'
            );
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS projeto_musical_recibo_mesma_empresa_insert
BEFORE INSERT ON projeto_musical_recibo
BEGIN
    SELECT RAISE(ABORT, 'O projecto musical e o recibo têm de pertencer à mesma empresa.')
    WHERE NOT EXISTS (
        SELECT 1
        FROM projetos_musicais p
        JOIN recibos r ON r.id = NEW.recibo_id
        WHERE p.id = NEW.projeto_musical_id
          AND p.empresa_id = r.empresa_id
    );
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS projeto_musical_recibo_mesma_empresa_update
BEFORE UPDATE ON projeto_musical_recibo
BEGIN
    SELECT RAISE(ABORT, 'O projecto musical e o recibo têm de pertencer à mesma empresa.')
    WHERE NOT EXISTS (
        SELECT 1
        FROM projetos_musicais p
        JOIN recibos r ON r.id = NEW.recibo_id
        WHERE p.id = NEW.projeto_musical_id
          AND p.empresa_id = r.empresa_id
    );
END
SQL);

            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            // A migração pode ter falhado depois de criar apenas um trigger.
            // Recriar os dois, removendo apenas os triggers que esta migração possui,
            // torna a repetição segura após uma execução parcial do DDL MySQL.
            DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_recibo_mesma_empresa_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_recibo_mesma_empresa_update');

            DB::unprepared(<<<'SQL'
CREATE TRIGGER projeto_musical_recibo_mesma_empresa_insert
BEFORE INSERT ON projeto_musical_recibo
FOR EACH ROW
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM projetos_musicais p
        JOIN recibos r ON r.id = NEW.recibo_id
        WHERE p.id = NEW.projeto_musical_id
          AND p.empresa_id = r.empresa_id
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'O projecto musical e o recibo têm de pertencer à mesma empresa.';
    END IF;
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER projeto_musical_recibo_mesma_empresa_update
BEFORE UPDATE ON projeto_musical_recibo
FOR EACH ROW
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM projetos_musicais p
        JOIN recibos r ON r.id = NEW.recibo_id
        WHERE p.id = NEW.projeto_musical_id
          AND p.empresa_id = r.empresa_id
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'O projecto musical e o recibo têm de pertencer à mesma empresa.';
    END IF;
END
SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_recibo_mesma_empresa_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_recibo_mesma_empresa_update');
    }
};
