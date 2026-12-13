<?php

namespace Modules\Faturacao\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Services\MenuRegistry;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\Faturacao\Console\AuditarSnapshotsFiscaisCommand;
use Modules\Faturacao\Console\CorrigirDocumentoAgtCommand;
use Modules\Faturacao\Console\ListarSeriesAgtCommand;
use Modules\Faturacao\Console\ReenviarAgtCommand;
use Modules\Faturacao\Console\SincronizarAgtCommand;
use Modules\Faturacao\Console\SolicitarSerieAgtCommand;
use Modules\Faturacao\Console\ValidarSafTCommand;
use Modules\Faturacao\Console\VerificarCadeiaFiscalCommand;
use Modules\Faturacao\Console\VerificarChavesCommand;
use Modules\Faturacao\Contracts\FaturacaoGateway;
use Modules\Faturacao\Services\FaturacaoGatewayService;
use Modules\Faturacao\Support\PapeisFaturacao;
use Spatie\Permission\Models\Role;

class FaturacaoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/config.php', 'faturacao');

        // Ponto único e estável de integração para Atelier, Estúdio e módulos futuros.
        $this->app->bind(FaturacaoGateway::class, FaturacaoGatewayService::class);
    }

    public function boot(): void
    {
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'faturacao');
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->registarCatalogoCapacidades();

        $this->app->register(RouteServiceProvider::class);

        Role::created(fn (Role $papel) => PapeisFaturacao::atribuirAcessoBaseAoPapel($papel));

        $this->app->make(TenantProvisionerRegistry::class)->register(
            'faturacao',
            fn (int $empresaId) => PapeisFaturacao::provisionar($empresaId),
        );

        $this->commands([
            ValidarSafTCommand::class,
            VerificarChavesCommand::class,
            AuditarSnapshotsFiscaisCommand::class,
            VerificarCadeiaFiscalCommand::class,
            SolicitarSerieAgtCommand::class,
            ListarSeriesAgtCommand::class,
            SincronizarAgtCommand::class,
            CorrigirDocumentoAgtCommand::class,
            ReenviarAgtCommand::class,
        ]);

        $menu = $this->app->make(MenuRegistry::class);
        $podeAceder = fn () => PapeisFaturacao::podeAceder(auth()->user());
        $menu->adicionar('faturacao.painel', 'Visão geral', 10, null, $podeAceder);
        $menu->adicionar('faturacao.faturas.index', 'Faturas', 20, null, $podeAceder);
        $menu->adicionar('faturacao.orcamentos.index', 'Orçamentos', 22, null, $podeAceder);
        $menu->adicionar('faturacao.notas.index', 'Notas de crédito e débito', 25, null, fn () => $podeAceder() && (auth()->user()?->can(PapeisFaturacao::FISCAL_GERIR) ?? false));
        $menu->adicionar('faturacao.recibos.index', 'Recibos', 27, null, fn () => $podeAceder() && (auth()->user()?->can(PapeisFaturacao::DOCUMENTOS_VER) ?? false));
        $menu->adicionar('faturacao.clientes.index', 'Clientes', 30, null, $podeAceder);
        $menu->adicionar('faturacao.produtos.index', 'Produtos', 40, null, $podeAceder);
        $menu->adicionar('faturacao.stock.index', 'Gestão de stock', 45, null, fn () => $podeAceder() && (auth()->user()?->can(PapeisFaturacao::STOCK_MOVIMENTAR) ?? false));
        $menu->adicionar('faturacao.fornecedores.index', 'Fornecedores', 50, null, fn () => $podeAceder() && (auth()->user()?->can(PapeisFaturacao::COMPRAS_PREPARAR) ?? false));
        $menu->adicionar('faturacao.compras.index', 'Compras', 55, null, fn () => auth()->user()?->can(PapeisFaturacao::COMPRAS_PREPARAR) ?? false);
        $menu->adicionar('faturacao.saft.criar', 'SAF-T (AO)', 80, null, fn () => auth()->user()?->can(PapeisFaturacao::FISCAL_GERIR) ?? false);

        $this->publishes([
            __DIR__.'/../../config/config.php' => config_path('faturacao.php'),
        ], 'faturacao-config');
    }

    /** Operações fiscais sensíveis permanecem reservadas ao Administrador. */
    protected function registarCatalogoCapacidades(): void
    {
        $descricoes = [
            PapeisFaturacao::ACESSO => 'Aceder ao módulo de Faturação',
            PapeisFaturacao::COMPRAS_GERIR => 'Gerir fornecedores e operações de compra',
            PapeisFaturacao::STOCK_GERIR => 'Gerir a configuração de stock da Faturação',
            PapeisFaturacao::FISCAL_GERIR => 'Gerir operações fiscais, séries e SAF-T (AO)',
            PapeisFaturacao::DOCUMENTOS_VER => 'Consultar documentos de faturação',
            PapeisFaturacao::DOCUMENTOS_EMITIR => 'Emitir documentos de faturação',
            PapeisFaturacao::CATALOGO_GERIR => 'Gerir o catálogo de produtos e serviços',
            PapeisFaturacao::ORCAMENTOS_SUPERVISIONAR => 'Supervisionar orçamentos',
            PapeisFaturacao::COMPRAS_PREPARAR => 'Preparar operações de compra',
            PapeisFaturacao::STOCK_MOVIMENTAR => 'Registar movimentos de stock',
        ];
        $delegaveis = PapeisFaturacao::PERMISSOES_GESTOR;

        $capacidades = [];
        foreach ($descricoes as $id => $descricao) {
            $capacidades[$id] = [
                'descricao' => $descricao,
                'delegavel' => in_array($id, $delegaveis, true),
                'reservada' => $id === PapeisFaturacao::FISCAL_GERIR,
            ];
        }

        $this->app->make(CatalogoCapacidades::class)->registar('faturacao', $capacidades);
    }
}
