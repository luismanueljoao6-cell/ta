<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Modules\Core\Contracts\AuditLoggerInterface;
use Modules\Core\Contracts\AuthorizationInterface;
use Modules\Core\Contracts\FeatureAccessInterface;
use Modules\Core\Contracts\ModuleRegistryInterface;
use Modules\Core\Contracts\NotificationDispatcherInterface;
use Modules\Core\Contracts\TenantContextInterface;
use Modules\Core\Contracts\TenantProvisionerInterface;
use Modules\Core\Exceptions\TenantNaoEncontradoException;
use Modules\Core\Notifications\NotificationDispatcher;
use Modules\Core\Repositories\Contracts\EmpresaRepositoryInterface;
use Modules\Core\Services\AuditLogger;
use Modules\Core\Services\Authorization;
use Modules\Core\Services\FeatureAccess;
use Modules\Core\Services\ModuleRegistry;
use Modules\Core\Services\TenantContext;
use Modules\Core\Services\TenantManager;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\Core\Support\Servico;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ContratosPublicosTest extends TestCase
{
    public function test_contratos_resolvem_para_as_implementacoes_do_core(): void
    {
        $this->assertInstanceOf(AuditLogger::class, $this->app->make(AuditLoggerInterface::class));
        $this->assertInstanceOf(ModuleRegistry::class, $this->app->make(ModuleRegistryInterface::class));
        $this->assertInstanceOf(Authorization::class, $this->app->make(AuthorizationInterface::class));
        $this->assertInstanceOf(TenantContext::class, $this->app->make(TenantContextInterface::class));
        $this->assertInstanceOf(FeatureAccess::class, $this->app->make(FeatureAccessInterface::class));
        $this->assertInstanceOf(NotificationDispatcher::class, $this->app->make(NotificationDispatcherInterface::class));
        $this->assertSame(
            $this->app->make(TenantProvisionerRegistry::class),
            $this->app->make(TenantProvisionerInterface::class),
        );
    }

    public function test_catalogo_de_modulos_identifica_o_core_sem_expor_operacoes_de_escrita(): void
    {
        $catalogo = $this->app->make(ModuleRegistryInterface::class);
        $core = $catalogo->find('Core');

        $this->assertNotNull($core);
        $this->assertSame('Core', $core['name']);
        $this->assertTrue($core['enabled']);
        $this->assertContains('Core', array_column($catalogo->all(), 'name'));
        $this->assertFalse($catalogo->isEnabled('ModuloInexistente'));
    }

    public function test_contrato_de_autorizacao_delega_no_gate_do_laravel(): void
    {
        $gate = \Mockery::mock(GateContract::class);
        $gate->shouldReceive('allows')
            ->once()
            ->with('core.contrato.autorizado', [])
            ->andReturn(true);
        $gate->shouldReceive('allows')
            ->once()
            ->with('core.contrato.negado', [])
            ->andReturn(false);
        $gate->shouldReceive('authorize')
            ->once()
            ->with('core.contrato.autorizado', [])
            ->andReturn(Response::allow());

        $autorizacao = new Authorization($gate);

        $this->assertTrue($autorizacao->allows('core.contrato.autorizado'));
        $this->assertFalse($autorizacao->allows('core.contrato.negado'));
        $this->assertTrue($autorizacao->authorize('core.contrato.autorizado')->allowed());
    }

    public function test_contexto_sem_empresa_falha_em_seguranca(): void
    {
        $contexto = $this->app->make(TenantContextInterface::class);

        $this->assertNull($contexto->id());
        $this->assertFalse($contexto->hasTenant());

        $this->expectException(TenantNaoEncontradoException::class);
        $contexto->requireTenant();
    }

    public function test_id_empresa_explicito_nao_permite_consulta_sem_tenant(): void
    {
        $repositorio = \Mockery::mock(EmpresaRepositoryInterface::class);
        $repositorio->shouldNotReceive('encontrarPorId');
        $this->app->instance(EmpresaRepositoryInterface::class, $repositorio);

        $acesso = $this->app->make(FeatureAccessInterface::class);

        $this->assertFalse($acesso->servicoAtivo(Servico::Faturacao, 7));
    }

    public function test_provisionador_executa_no_tenant_proprio_e_restaura_contexto_anterior(): void
    {
        $tenant = $this->app->make(TenantManager::class);
        $registrar = $this->app->make(PermissionRegistrar::class);
        $observado = null;

        $tenant->comEmpresa(10, function () use ($tenant, $registrar, &$observado): void {
            $registrar->setPermissionsTeamId(10);

            $registry = new TenantProvisionerRegistry;
            $registry->register('teste', function (int $empresaId) use ($tenant, $registrar, &$observado): void {
                $observado = [
                    'empresa_id' => $empresaId,
                    'tenant_id' => $tenant->id(),
                    'bypass' => $tenant->emBypass(),
                    'team_id' => $registrar->getPermissionsTeamId(),
                ];
            });

            $registry->provision(20, ['teste']);

            $this->assertSame(10, $tenant->id());
            $this->assertSame(10, $registrar->getPermissionsTeamId());
            $this->assertFalse($tenant->emBypass());
        });

        $this->assertSame([
            'empresa_id' => 20,
            'tenant_id' => 20,
            'bypass' => false,
            'team_id' => 20,
        ], $observado);
        $this->assertNull($tenant->id());
        $this->assertNull($registrar->getPermissionsTeamId());
    }

    public function test_contexto_acompanha_o_tenant_ativo_e_a_limpeza(): void
    {
        $contexto = $this->app->make(TenantContextInterface::class);
        $tenant = $this->app->make(TenantManager::class);

        $tenant->set(7);
        $this->assertTrue($contexto->hasTenant());
        $this->assertSame(7, $contexto->requireTenant());

        $tenant->clear();
        $this->assertFalse($contexto->hasTenant());
    }

    public function test_servico_nao_e_concedido_sem_empresa_nem_a_outra_empresa(): void
    {
        $acesso = $this->app->make(FeatureAccessInterface::class);

        $this->assertFalse($acesso->servicoAtivo(Servico::Faturacao));

        $this->app->make(TenantManager::class)->set(7);
        $this->assertFalse($acesso->servicoAtivo(Servico::Faturacao, 8));
    }

    public function test_contrato_de_tenant_cobre_empresa_e_sem_tenant_e_repoe_o_contexto(): void
    {
        $contexto = $this->app->make(TenantContextInterface::class);
        $this->assertNull($contexto->id());
        $this->assertFalse($contexto->emBypass());

        $resultado = $contexto->comEmpresa(7, function () use ($contexto): string {
            $this->assertSame(7, $contexto->id());
            $this->assertFalse($contexto->emBypass());
            $this->assertSame(7, $this->app->make(TenantManager::class)->id());

            $contexto->semTenant(function () use ($contexto): void {
                $this->assertNull($contexto->id());
                $this->assertTrue($contexto->emBypass());
            });

            $this->assertSame(7, $contexto->id());
            $this->assertFalse($contexto->emBypass());
            return 'feito';
        });

        $this->assertSame('feito', $resultado);
        $this->assertNull($contexto->id());
        $this->assertFalse($contexto->emBypass());
    }

    public function test_contrato_de_tenant_repoe_o_contexto_quando_o_callback_falha(): void
    {
        $contexto = $this->app->make(TenantContextInterface::class);

        try {
            $contexto->comEmpresa(7, fn () => throw new RuntimeException('falha no callback'));
            $this->fail('A exceção devia propagar-se.');
        } catch (RuntimeException) {
            // esperado
        }

        try {
            $contexto->semTenant(fn () => throw new RuntimeException('falha no callback'));
            $this->fail('A exceção devia propagar-se.');
        } catch (RuntimeException) {
            // esperado
        }

        $this->assertNull($contexto->id());
        $this->assertFalse($contexto->emBypass());
    }

}
