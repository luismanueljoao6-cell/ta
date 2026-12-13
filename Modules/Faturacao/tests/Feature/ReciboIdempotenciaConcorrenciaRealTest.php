<?php

namespace Modules\\Faturacao\\Tests\\Feature;

use Illuminate\\Support\\Facades\\DB;
use Modules\\Core\\Models\\Empresa;
use Modules\\Faturacao\\Models\\Cliente;
use PHPUnit\\Framework\\Attributes\\Group;
use Tests\\Support\\ProcessosConcorrentes;
use Tests\\TestCase;

/**
 * Prova a idempotência de recibos sem factura em dois processos PHP reais.
 * Neste fluxo não existe lock de factura: a unicidade por empresa/chave é a
 * última barreira contra duas emissões para o mesmo pedido.
 */
#[Group('concorrencia-real')]
class ReciboIdempotenciaConcorrenciaRealTest extends TestCase
{
    use ProcessosConcorrentes;

    protected Empresa $empresa;

    protected Cliente $cliente;

    protected string $chavePath;

    protected function setUp(): void
    {
        $this->exigirOptInConcorrenciaReal();
        parent::setUp();
        $this->exigirMysqlDeTestes();

        $this->empresa = Empresa::create([
            'nome_comercial' => 'Recibos concorrentes '.uniqid(),
            'nif' => (string) random_int(500000000, 599999999),
        ]);
        $this->cliente = Cliente::create([
            'empresa_id' => $this->empresa->id,
            'nome' => 'Cliente concorrente',
            'nif' => null,
        ]);

        $chave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $chave || ! openssl_pkey_export($chave, $pem)) {
            $this->fail('Não foi possível gerar a chave RSA temporária do teste.');
        }

        $this->chavePath = sys_get_temp_dir().'/recibo-concorrencia-'.uniqid().'.pem';
        file_put_contents($this->chavePath, $pem);

        $this->beforeApplicationDestroyed(function (): void {
            DB::table('recibos')->where('empresa_id', $this->empresa->id)->delete();
            DB::table('series')->where('empresa_id', $this->empresa->id)->delete();
            DB::table('clientes')->where('empresa_id', $this->empresa->id)->delete();
            $this->empresa->delete();
            @unlink($this->chavePath);
        });
    }

    public function test_dois_processos_com_a_mesma_chave_emitem_um_unico_recibo_sem_fatura(): void
    {
        $argumentos = [
            'empresa_id' => $this->empresa->id,
            'cliente_id' => $this->cliente->id,
            'valor' => '75.00',
            'meio_pagamento' => 'multicaixa',
            'saft_payment_mechanism' => 'CC',
            'chave_idempotencia' => 'concorrencia-recibo-'.uniqid(),
            'chave_path' => $this->chavePath,
        ];

        $resultados = $this->correrEmParalelo('emitir-recibo-idempotente', [$argumentos, $argumentos]);

        $this->assertCount(2, $resultados);
        foreach ($resultados as $indice => $resultado) {
            $this->assertTrue($resultado['ok'] ?? false, (string) ($resultado['erro'] ?? "Worker {$indice} falhou."));
        }

        $this->assertSame(
            $resultados[0]['recibo_id'],
            $resultados[1]['recibo_id'],
            'Os dois processos têm de receber o mesmo recibo persistido.',
        );

        $this->assertSame(1, DB::table('recibos')
            ->where('empresa_id', $this->empresa->id)
            ->where('chave_idempotencia', $argumentos['chave_idempotencia'])
            ->count());
    }
}
