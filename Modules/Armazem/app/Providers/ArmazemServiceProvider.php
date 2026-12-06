<?php

namespace Modules\Armazem\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Armazem\Support\PapeisArmazem;
use Modules\Core\Services\CatalogoCapacidades;
use Modules\Core\Services\MenuRegistry;
use Modules\Core\Services\TenantProvisionerRegistry;
use Modules\Core\Support\Acesso;

class ArmazemServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        $this->registarCatalogoCapacidades();
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'armazem');
        $this->app->register(RouteServiceProvider::class);

        // O Armazém acompanha o serviço de Faturação e é provisionado
        // automaticamente no registo, ativação ou reparação do serviço.
        $this->app->make(TenantProvisionerRegistry::class)->register(
            'armazem',
            fn (int $empresaId) => PapeisArmazem::provisionar($empresaId),
            servico: 'faturacao',
        );

        $menu = $this->app->make(MenuRegistry::class);
        $podeConsultar = fn () => Acesso::podeAlguma(auth()->user(), PapeisArmazem::PERMISSOES);

        $menu->adicionar('armazem.index', 'Armazéns', 46, null, $podeConsultar);
        $menu->adicionar('armazem.transferencias.index', 'Transferências', 47, null, $podeConsultar);
        $menu->adicionar('armazem.inventarios.index', 'Inventários', 48, null, $podeConsultar);
        $menu->adicionar(
            'armazem.relatorios.stock',
            'Relatórios de stock',
            49,
            null,
            fn () => auth()->user()?->can('armazem.stock.relatorios.ver') ?? false,
        );
    }

    /** O módulo é proprietário das descrições e da classificação das suas capacidades. */
    protected function registarCatalogoCapacidades(): void
    {
        $delegaveis = PapeisArmazem::PERMISSOES_GESTOR;
        $descricoes = [
            'armazem.ver' => 'Consultar armazéns e respetivo stock',
            'armazem.gerir' => 'Gerir a configuração estrutural dos armazéns',
            'armazem.inventarios.ver' => 'Consultar inventários',
            'armazem.inventarios.criar' => 'Criar inventários',
            'armazem.inventarios.contar' => 'Registar contagens de inventário',
            'armazem.inventarios.concluir' => 'Concluir inventários',
            'armazem.inventarios.aprovar' => 'Aprovar inventários',
            'armazem.inventarios.rejeitar' => 'Rejeitar inventários',
            'armazem.inventarios.cancelar' => 'Cancelar inventários',
            'armazem.transferencias.ver' => 'Consultar transferências',
            'armazem.transferencias.criar' => 'Criar transferências',
            'armazem.transferencias.expedir' => 'Expedir transferências',
            'armazem.transferencias.receber' => 'Registar receção de transferências',
            'armazem.transferencias.cancelar' => 'Cancelar transferências',
            'armazem.stock.relatorios.ver' => 'Consultar relatórios de stock',
            'armazem.stock.minimos.gerir' => 'Gerir níveis mínimos de stock',
        ];

        $capacidades = [];
        foreach ($descricoes as $id => $descricao) {
            $capacidades[$id] = [
                'descricao' => $descricao,
                'delegavel' => in_array($id, $delegaveis, true),
                'reservada' => $id === 'armazem.gerir',
            ];
        }

        $this->app->make(CatalogoCapacidades::class)->registar('armazem', $capacidades);
    }
}
