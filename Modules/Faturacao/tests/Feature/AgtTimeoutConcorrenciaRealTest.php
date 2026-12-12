<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\AgtSubmissao;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ProcessosConcorrentes;
use Tests\TestCase;

/**
 * Corrida real entre a resposta final da AGT e o timeout, em processos PHP
 * independentes e MySQL. A transacção do processo de teste mantém a linha
 * bloqueada até a consulta de timeout estar prestes a executar o UPDATE.
 */
#[Group('concorrencia-real')]
class AgtTimeoutConcorrenciaRealTest extends TestCase
{
    use ProcessosConcorrentes;

    protected Empresa $empresa;

    protected AgtSubmissao $submissao;

    protected string $marcador;

    protected function setUp(): void
    {
        $this->exigirOptInConcorrenciaReal();
        parent::setUp();
        $this->exigirMysqlDeTestes();

        $this->marcador = sys_get_temp_dir().'/agt-timeout-lock-'.uniqid();

        $this->empresa = Empresa::create([
            'nome_comercial' => 'AGT concorrência '.uniqid(),
            'nif' => (string) random_int(500000000, 599999999),
        ]);

        $this->submissao = AgtSubmissao::create([
            'empresa_id' => $this->empresa->id,
            'documento_type' => 'Modules\\Faturacao\\Models\\Fatura',
            'documento_id' => random_int(100000, 999999),
            'documento_no' => 'FT-CONC-'.uniqid(),
            'estado' => AgtSubmissao::ENVIADO,
            'submission_uuid' => (string) Str::uuid(),
            'request_id' => '202500000010689',
            'enviado_em' => now()->subHours(25),
        ]);
    }

    protected function tearDown(): void
    {
        @unlink($this->marcador);

        if (isset($this->submissao)) {
            DB::table('agt_submissoes')->where('id', $this->submissao->id)->delete();
        }

        if (isset($this->empresa)) {
            $this->empresa->delete();
        }

        parent::tearDown();
    }

    public function test_resposta_final_concorrente_nao_e_rebaixada_pelo_timeout(): void
    {
        $conexao = DB::connection();
        $conexao->beginTransaction();

        $conexao->table('agt_submissoes')
            ->where('id', $this->submissao->id)
            ->lockForUpdate()
            ->first();

        $comando = [
            PHP_BINARY,
            base_path('tests/Support/concorrencia_worker.php'),
            'agt-timeout-bloqueado',
            '0',
            json_encode([
                'empresa_id' => $this->empresa->id,
                'marcador' => $this->marcador,
            ], JSON_THROW_ON_ERROR),
        ];

        $processo = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());

        $this->assertIsResource($processo, 'Não foi possível iniciar o processo concorrente.');

        $prazo = microtime(true) + 15;
        while (! file_exists($this->marcador) && microtime(true) < $prazo) {
            usleep(10000);
        }

        if (! file_exists($this->marcador)) {
            proc_terminate($processo);
            $conexao->rollBack();
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($processo);

            $this->fail("O worker não chegou ao UPDATE dentro do prazo. stdout: {$stdout}; stderr: {$stderr}");
        }

        // O worker já tentou o UPDATE e está bloqueado pelo lock desta transacção.
        // A resposta final da AGT ganha a corrida antes de libertarmos a linha.
        DB::table('agt_submissoes')
            ->where('id', $this->submissao->id)
            ->update([
                'estado' => AgtSubmissao::VALIDO,
                'validado_em' => now(),
                'erros' => null,
                'updated_at' => now(),
            ]);

        $conexao->commit();

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $codigo = proc_close($processo);

        $linhas = array_values(array_filter(array_map('trim', explode("\n", $stdout)), 'strlen'));
        $resultado = $linhas === [] ? null : json_decode((string) end($linhas), true);

        $this->assertSame(0, $codigo, "Worker terminou com erro. stderr: {$stderr}");
        $this->assertIsArray($resultado, "Resposta inválida do worker. stdout: {$stdout}; stderr: {$stderr}");
        $this->assertTrue($resultado['ok'] ?? false, (string) ($resultado['erro'] ?? $stderr));
        $this->assertSame(0, $resultado['afetadas']);

        $atual = $this->submissao->fresh();
        $this->assertSame(AgtSubmissao::VALIDO, $atual->estado);
        $this->assertNotNull($atual->validado_em);
        $this->assertNull($atual->erros);
    }
}
