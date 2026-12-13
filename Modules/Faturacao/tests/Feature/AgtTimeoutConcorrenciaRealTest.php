<?php

namespace Modules\Faturacao\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Models\Empresa;
use Modules\Faturacao\Models\AgtSubmissao;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\ProcessosConcorrentes;
use Tests\TestCase;

/**
 * Corrida real entre a resposta final da AGT e o timeout, em processos PHP
 * independentes e MySQL. O worker inicia a leitura bloqueante da submissão;
 * a resposta final é persistida antes de libertar a linha.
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

        $this->beforeApplicationDestroyed(function (): void {
            DB::table('agt_submissoes')->where('id', $this->submissao->id)->delete();
            $this->empresa->delete();
            @unlink($this->marcador);
        });
    }

    public function test_lock_de_consulta_agt_e_partilhado_por_processos_e_isolado_por_request_id(): void
    {
        if (! in_array(config('cache.default'), ['database', 'redis'], true)) {
            $this->markTestSkipped('Este teste exige um cache partilhado (database ou redis).');
        }

        $requestId = 'lock-'.Str::uuid();
        $chave = 'agt-consultar-'.$this->empresa->id.'-'.hash('sha256', $requestId);
        $lock = Cache::lock($chave, 60);
        $this->assertTrue($lock->get(), 'O processo principal deve adquirir o lock de teste.');

        try {
            $resultados = $this->correrEmParalelo('agt-consulta-lock', [
                ['empresa_id' => $this->empresa->id, 'request_id' => $requestId],
                ['empresa_id' => $this->empresa->id, 'request_id' => $requestId.'-outro'],
                ['empresa_id' => $this->empresa->id + 100000, 'request_id' => $requestId],
            ]);
        } finally {
            $lock->release();
        }

        $this->assertCount(3, $resultados);
        foreach ($resultados as $indice => $resultado) {
            $this->assertTrue($resultado['ok'] ?? false, (string) ($resultado['erro'] ?? "Worker {$indice} falhou."));
        }
        $this->assertFalse($resultados[0]['adquirido'], 'Outro processo não pode adquirir o lock do mesmo pedido.');
        $this->assertTrue($resultados[1]['adquirido'], 'Um requestID diferente deve ter lock independente.');
        $this->assertTrue($resultados[2]['adquirido'], 'A mesma requestID de outra empresa deve ter lock independente.');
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
                'submissao_id' => $this->submissao->id,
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

            $this->fail("O worker não iniciou a leitura bloqueante dentro do prazo. stdout: {$stdout}; stderr: {$stderr}");
        }

        // O worker está bloqueado no SELECT ... FOR UPDATE, sem manter locks
        // sobre índices secundários usados pelo UPDATE condicional do timeout.
        // A resposta final da AGT é persistida antes de libertar a linha.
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
