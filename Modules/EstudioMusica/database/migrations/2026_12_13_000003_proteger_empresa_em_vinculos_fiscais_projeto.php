<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\DB;

return new class extends Migration
{
    public function up(): void
    {
        $invalido = DB::table('projeto_musical_fatura as pmf')
            ->join('projetos_musicais as p', 'p.id', '=', 'pmf.projeto_musical_id')
            ->join('faturas as f', 'f.id', '=', 'pmf.fatura_id')
            ->whereColumn('p.empresa_id', '!=', 'f.empresa_id')
            ->exists()
            || DB::table('projeto_musical_recibo as pmr')
                ->join('projetos_musicais as p', 'p.id', '=', 'pmr.projeto_musical_id')
                ->join('recibos as r', 'r.id', '=', 'pmr.recibo_id')
                ->whereColumn('p.empresa_id', '!=', 'r.empresa_id')
                ->exists();

        if ($invalido) {
            throw new RuntimeException('Migração interrompida: existem vínculos fiscais entre empresas diferentes.');
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS projeto_musical_empresa_vinculos_fiscais_update
BEFORE UPDATE OF empresa_id ON projetos_musicais
BEGIN
    SELECT RAISE(ABORT, 'Não é possível mudar a empresa de um projecto com documentos fiscais de outra empresa.')
    WHERE EXISTS (
        SELECT 1 FROM projeto_musical_fatura pmf
        JOIN faturas f ON f.id = pmf.fatura_id
        WHERE pmf.projeto_musical_id = OLD.id AND f.empresa_id != NEW.empresa_id
    ) OR EXISTS (
        SELECT 1 FROM projeto_musical_recibo pmr
        JOIN recibos r ON r.id = pmr.recibo_id
        WHERE pmr.projeto_musical_id = OLD.id AND r.empresa_id != NEW.empresa_id
    );
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS fatura_empresa_vinculo_projeto_update
BEFORE UPDATE OF empresa_id ON faturas
BEGIN
    SELECT RAISE(ABORT, 'Não é possível mudar a empresa de uma factura ligada a um projecto de outra empresa.')
    WHERE EXISTS (
        SELECT 1 FROM projeto_musical_fatura pmf
        JOIN projetos_musicais p ON p.id = pmf.projeto_musical_id
        WHERE pmf.fatura_id = OLD.id AND p.empresa_id != NEW.empresa_id
    );
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS recibo_empresa_vinculo_projeto_update
BEFORE UPDATE OF empresa_id ON recibos
BEGIN
    SELECT RAISE(ABORT, 'Não é possível mudar a empresa de um recibo ligado a um projecto de outra empresa.')
    WHERE EXISTS (
        SELECT 1 FROM projeto_musical_recibo pmr
        JOIN projetos_musicais p ON p.id = pmr.projeto_musical_id
        WHERE pmr.recibo_id = OLD.id AND p.empresa_id != NEW.empresa_id
    );
END
SQL);

            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_empresa_vinculos_fiscais_update');
            DB::unprepared('DROP TRIGGER IF EXISTS fatura_empresa_vinculo_projeto_update');
            DB::unprepared('DROP TRIGGER IF EXISTS recibo_empresa_vinculo_projeto_update');

            DB::unprepared(<<<'SQL'
CREATE TRIGGER projeto_musical_empresa_vinculos_fiscais_update
BEFORE UPDATE ON projetos_musicais
FOR EACH ROW
BEGIN
    IF OLD.empresa_id <> NEW.empresa_id AND (
        EXISTS (
            SELECT 1 FROM projeto_musical_fatura pmf
            JOIN faturas f ON f.id = pmf.fatura_id
            WHERE pmf.projeto_musical_id = OLD.id AND f.empresa_id <> NEW.empresa_id
        ) OR EXISTS (
            SELECT 1 FROM projeto_musical_recibo pmr
            JOIN recibos r ON r.id = pmr.recibo_id
            WHERE pmr.projeto_musical_id = OLD.id AND r.empresa_id <> NEW.empresa_id
        )
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Não é possível mudar a empresa de um projecto com documentos fiscais de outra empresa.';
    END IF;
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER fatura_empresa_vinculo_projeto_update
BEFORE UPDATE ON faturas
FOR EACH ROW
BEGIN
    IF OLD.empresa_id <> NEW.empresa_id AND EXISTS (
        SELECT 1 FROM projeto_musical_fatura pmf
        JOIN projetos_musicais p ON p.id = pmf.projeto_musical_id
        WHERE pmf.fatura_id = OLD.id AND p.empresa_id <> NEW.empresa_id
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Não é possível mudar a empresa de uma factura ligada a um projecto de outra empresa.';
    END IF;
END
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER recibo_empresa_vinculo_projeto_update
BEFORE UPDATE ON recibos
FOR EACH ROW
BEGIN
    IF OLD.empresa_id <> NEW.empresa_id AND EXISTS (
        SELECT 1 FROM projeto_musical_recibo pmr
        JOIN projetos_musicais p ON p.id = pmr.projeto_musical_id
        WHERE pmr.recibo_id = OLD.id AND p.empresa_id <> NEW.empresa_id
    ) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Não é possível mudar a empresa de um recibo ligado a um projecto de outra empresa.';
    END IF;
END
SQL);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS projeto_musical_empresa_vinculos_fiscais_update');
        DB::unprepared('DROP TRIGGER IF EXISTS fatura_empresa_vinculo_projeto_update');
        DB::unprepared('DROP TRIGGER IF EXISTS recibo_empresa_vinculo_projeto_update');
    }
};
