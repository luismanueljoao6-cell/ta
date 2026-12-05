<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ProducaoVerificarCommand extends Command
{
    protected $signature = 'core:producao-verificar {--estrito : Trata avisos como falhas}';

    protected $description = 'Verifica configurações essenciais antes da entrada em produção (só leitura)';

    /** @var list<array{0:string,1:string}> */
    private array $resultados = [];

    public function handle(): int
    {
        $this->resultados = [];
        $this->verificarAplicacao();
        $this->verificarBaseDeDados();
        $this->verificarInfraestrutura();
        $this->verificarCore();

        $erros = 0;
        $avisos = 0;

        foreach ($this->resultados as [$nivel, $texto]) {
            $this->line("[{$nivel}] {$texto}");
            $erros += $nivel === 'ERRO' ? 1 : 0;
            $avisos += $nivel === 'AVISO' ? 1 : 0;
        }

        $this->newLine();
        $this->line("Erros: {$erros}. Avisos: {$avisos}.");

        if ($erros > 0 || ($avisos > 0 && $this->option('estrito'))) {
            $this->line('Ambiente NÃO pronto para produção.');

            return self::FAILURE;
        }

        $this->line('Configuração aprovada; concluir também a checklist operacional.');

        return self::SUCCESS;
    }

    private function verificarAplicacao(): void
    {
        $ambiente = (string) app()->environment();
        $this->exigir($ambiente === 'production', 'APP_ENV é production.', "APP_ENV é «{$ambiente}»; esperado «production».");
        $this->exigir(! (bool) config('app.debug'), 'APP_DEBUG desligado.', 'APP_DEBUG está ligado.');

        $chave = (string) config('app.key');
        $cifra = (string) config('app.cipher');
        $chaveBinaria = str_starts_with($chave, 'base64:')
            ? base64_decode(substr($chave, 7), true)
            : $chave;
        $chaveValida = is_string($chaveBinaria)
            && $chaveBinaria !== ''
            && Encrypter::supported($chaveBinaria, $cifra);
        $this->exigir($chaveValida, 'APP_KEY válida para a cifra configurada.', 'APP_KEY ausente, malformada ou incompatível com APP_CIPHER.');

        $url = (string) config('app.url');
        $this->exigir(
            preg_match('/^https:\/\//i', $url) === 1,
            'APP_URL usa HTTPS.',
            'APP_URL tem de usar HTTPS.',
        );

        $this->verificarNiveisDeLog();
    }

    private function verificarBaseDeDados(): void
    {
        $padrao = (string) config('database.default');
        $driver = (string) config("database.connections.{$padrao}.driver");
        $this->exigir(
            in_array($driver, ['mysql', 'mariadb'], true),
            "Driver de base de dados: {$driver}.",
            "Driver de base de dados «{$driver}» não suportado para produção; usar MySQL/MariaDB.",
        );

        try {
            DB::connection()->getPdo();
            $this->ok('Ligação à base de dados estabelecida.');
        } catch (Throwable) {
            $this->erro('Sem ligação à base de dados.');

            return;
        }

        try {
            $migrador = app('migrator');
            $repositorio = $migrador->getRepository();
            if (! $repositorio->repositoryExists()) {
                $this->erro('Tabela de migrações inexistente.');
            } else {
                $ficheiros = $migrador->getMigrationFiles(
                    array_values(array_unique(array_merge($migrador->paths(), [database_path('migrations')]))),
                );
                $pendentes = count(array_diff(array_keys($ficheiros), $repositorio->getRan()));
                $this->exigir($pendentes === 0, 'Sem migrações pendentes.', "{$pendentes} migrações pendentes.");
            }

            $driverFalhados = config('queue.failed.driver');
            if ($driverFalhados === 'database' || $driverFalhados === 'database-uuids') {
                $tabela = (string) config('queue.failed.table', 'failed_jobs');
                $ligacao = config('queue.failed.database');
                $schema = $ligacao ? Schema::connection($ligacao) : Schema::connection();
                if (! $schema->hasTable($tabela)) {
                    $this->erro("Tabela de jobs falhados «{$tabela}» inexistente.");
                } else {
                    $consulta = $ligacao ? DB::connection($ligacao) : DB::connection();
                    $total = $consulta->table($tabela)->count();
                    $this->recomendar($total === 0, 'Sem jobs falhados.', "{$total} jobs falhados por tratar.");
                }
            }
        } catch (Throwable) {
            $this->erro('Não foi possível verificar migrações ou jobs falhados.');
        }
    }

    private function verificarInfraestrutura(): void
    {
        $fila = (string) config('queue.default');
        $conexoes = (array) config('queue.connections', []);
        $validos = $this->filaPersistente($fila, $conexoes);
        $this->exigir($validos, "Fila persistente: {$fila}.", "QUEUE_CONNECTION «{$fila}» não garante processamento persistente em workers.");

        $falhados = config('queue.failed.driver');
        $this->recomendar(
            in_array($falhados, ['database', 'database-uuids', 'dynamodb'], true),
            'Armazenamento persistente de jobs falhados configurado.',
            'QUEUE_FAILED_DRIVER não usa um driver persistente suportado.',
        );

        $cache = (string) config('cache.default');
        if (in_array($cache, ['array', 'null'], true)) {
            $this->erro("CACHE_STORE é «{$cache}»: não fornece locks partilhados.");
        } elseif ($cache === 'file') {
            $this->aviso('CACHE_STORE é file; não coordena locks entre servidores.');
        } else {
            $this->ok("Cache configurado: {$cache}.");
        }

        $mail = (string) config('mail.default');
        $this->exigir(! in_array($mail, ['log', 'array'], true), "E-mail: {$mail}.", "MAIL_MAILER é «{$mail}» e não entrega mensagens.");

        $sessao = (string) config('session.driver');
        $this->recomendar($sessao === 'database', 'Sessões em database.', "SESSION_DRIVER é «{$sessao}»; recomendado database.");
        $this->exigir(config('session.secure') === true, 'Cookie de sessão marcado Secure.', 'SESSION_SECURE_COOKIE tem de ser true.');
        $this->recomendar(config('session.encrypt') === true, 'Sessões cifradas.', 'SESSION_ENCRYPT não está explicitamente ativo.');
    }

    /** @param array<string,array<string,mixed>> $conexoes */
    private function filaPersistente(string $nome, array $conexoes, array $visitadas = []): bool
    {
        if (isset($visitadas[$nome]) || ! isset($conexoes[$nome]) || ! is_array($conexoes[$nome])) {
            return false;
        }

        $visitadas[$nome] = true;
        $configuracao = $conexoes[$nome];
        $driver = $configuracao['driver'] ?? null;

        if (in_array($driver, ['database', 'redis', 'beanstalkd', 'sqs'], true)) {
            return true;
        }

        if ($driver !== 'failover') {
            return false;
        }

        $destinos = $configuracao['connections'] ?? null;
        if (! is_array($destinos) || $destinos === []) {
            return false;
        }

        foreach ($destinos as $destino) {
            if (! is_string($destino) || ! $this->filaPersistente($destino, $conexoes, $visitadas)) {
                return false;
            }
        }

        return true;
    }

    private function verificarNiveisDeLog(): void
    {
        $padrao = (string) config('logging.default');
        $stack = config("logging.channels.{$padrao}");
        $canais = $padrao === 'stack'
            ? (array) ($stack['channels'] ?? [])
            : [$padrao];

        if ($canais === []) {
            $this->erro('Stack de logs sem canais configurados.');

            return;
        }

        foreach (array_unique($canais) as $canal) {
            $nivel = config("logging.channels.{$canal}.level");
            if (! is_string($nivel) || trim($nivel) === '') {
                $this->erro("Nível de log ausente ou desconhecido no canal «{$canal}».");

                continue;
            }

            $nivel = strtolower($nivel);
            $this->exigir(
                $nivel !== 'debug',
                "Nível de log do canal «{$canal}»: {$nivel}.",
                "Canal de log «{$canal}» usa debug; definir nível menos verboso.",
            );
        }
    }

    private function verificarCore(): void
    {
        $escritas = (string) config('core.tenant.escritas_sem_contexto');
        if ($escritas === 'bloquear') {
            $this->ok('Escritas sem contexto de empresa: bloquear.');
        } elseif ($escritas === 'avisar') {
            $this->aviso('Escritas sem contexto de empresa: avisar.');
        } else {
            $this->erro("Escritas sem contexto de empresa: «{$escritas}».");
        }

        $this->exigir((bool) config('core.seguranca.cabecalhos'), 'Cabeçalhos de segurança ligados.', 'Cabeçalhos de segurança desligados.');
        $csp = (string) config('core.seguranca.csp_modo');
        $this->recomendar($csp === 'enforce', 'CSP em enforce.', "CSP em modo «{$csp}».");
        $this->recomendar((bool) config('core.auth.exigir_email_verificado'), 'Verificação de e-mail exigida.', 'Verificação de e-mail desligada.');
        $minimo = (int) config('core.auth.password_min', 8);
        $this->recomendar($minimo >= 12, "Palavra-passe: mínimo de {$minimo} caracteres.", "Palavra-passe com mínimo de {$minimo}; recomendado 12.");
    }

    private function ok(string $texto): void
    {
        $this->resultados[] = ['OK', $texto];
    }

    private function aviso(string $texto): void
    {
        $this->resultados[] = ['AVISO', $texto];
    }

    private function erro(string $texto): void
    {
        $this->resultados[] = ['ERRO', $texto];
    }

    private function exigir(bool $condicao, string $ok, string $erro): void
    {
        $condicao ? $this->ok($ok) : $this->erro($erro);
    }

    private function recomendar(bool $condicao, string $ok, string $aviso): void
    {
        $condicao ? $this->ok($ok) : $this->aviso($aviso);
    }
}
