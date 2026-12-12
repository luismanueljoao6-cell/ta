<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_anulacao_na_criacao');
        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_alteracao');
        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_exclusao');

        if ($driver === 'mysql') {
            DB::unprepared("
                CREATE TRIGGER recibos_impedir_anulacao_na_criacao
                BEFORE INSERT ON recibos
                FOR EACH ROW
                BEGIN
                    IF NEW.estado = 'anulado' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recibo nao pode ser criado como anulado sem processo fiscal autorizado';
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER recibos_impedir_alteracao
                BEFORE UPDATE ON recibos
                FOR EACH ROW
                BEGIN
                    IF OLD.estado IN ('emitido', 'anulado') OR NEW.estado = 'anulado' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal emitido ou anulado - nao pode ser alterado';
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER recibos_impedir_exclusao
                BEFORE DELETE ON recibos
                FOR EACH ROW
                BEGIN
                    IF OLD.estado IN ('emitido', 'anulado') THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal emitido ou anulado - nao pode ser apagado';
                    END IF;
                END
            ");

            return;
        }

        DB::unprepared("
            CREATE TRIGGER recibos_impedir_anulacao_na_criacao
            BEFORE INSERT ON recibos
            WHEN NEW.estado = 'anulado'
            BEGIN
                SELECT RAISE(ABORT, 'Recibo nao pode ser criado como anulado sem processo fiscal autorizado');
            END
        ");

        DB::unprepared("
            CREATE TRIGGER recibos_impedir_alteracao
            BEFORE UPDATE ON recibos
            WHEN OLD.estado IN ('emitido', 'anulado') OR NEW.estado = 'anulado'
            BEGIN
                SELECT RAISE(ABORT, 'Documento fiscal emitido ou anulado - nao pode ser alterado');
            END
        ");

        DB::unprepared("
            CREATE TRIGGER recibos_impedir_exclusao
            BEFORE DELETE ON recibos
            WHEN OLD.estado IN ('emitido', 'anulado')
            BEGIN
                SELECT RAISE(ABORT, 'Documento fiscal emitido ou anulado - nao pode ser apagado');
            END
        ");
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            return;
        }

        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_anulacao_na_criacao');
        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_alteracao');
        DB::unprepared('DROP TRIGGER IF EXISTS recibos_impedir_exclusao');

        if ($driver === 'mysql') {
            DB::unprepared("
                CREATE TRIGGER recibos_impedir_alteracao
                BEFORE UPDATE ON recibos
                FOR EACH ROW
                BEGIN
                    IF OLD.estado = 'emitido' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal ja emitido - nao pode ser alterado';
                    END IF;
                END
            ");

            DB::unprepared("
                CREATE TRIGGER recibos_impedir_exclusao
                BEFORE DELETE ON recibos
                FOR EACH ROW
                BEGIN
                    IF OLD.estado = 'emitido' THEN
                        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Documento fiscal ja emitido - nao pode ser apagado';
                    END IF;
                END
            ");

            return;
        }

        DB::unprepared("
            CREATE TRIGGER recibos_impedir_alteracao
            BEFORE UPDATE ON recibos
            WHEN OLD.estado = 'emitido'
            BEGIN
                SELECT RAISE(ABORT, 'Documento fiscal ja emitido - nao pode ser alterado');
            END
        ");

        DB::unprepared("
            CREATE TRIGGER recibos_impedir_exclusao
            BEFORE DELETE ON recibos
            WHEN OLD.estado = 'emitido'
            BEGIN
                SELECT RAISE(ABORT, 'Documento fiscal ja emitido - nao pode ser apagado');
            END
        ");
    }
};
