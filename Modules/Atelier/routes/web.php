<?php

use Illuminate\Support\Facades\Route;
use Modules\Atelier\Http\Controllers\Admin\CampanhaController;
use Modules\Atelier\Http\Controllers\Admin\ClienteCrmController;
use Modules\Atelier\Http\Controllers\Admin\EquipaController;
use Modules\Atelier\Http\Controllers\Admin\FotoController;
use Modules\Atelier\Http\Controllers\Admin\MedidaController;
use Modules\Atelier\Http\Controllers\Admin\OrcamentoController;
use Modules\Atelier\Http\Controllers\Admin\PedidoController;
use Modules\Atelier\Http\Controllers\Admin\PerfilController;
use Modules\Atelier\Http\Controllers\Admin\PortfolioController;
use Modules\Atelier\Http\Controllers\Admin\ProvaController;
use Modules\Atelier\Http\Controllers\Publico\LandingController;
use Modules\Atelier\Http\Controllers\Publico\PortalController;
use Modules\Atelier\Http\Middleware\HeadersPortalPrivado;

/*
|--------------------------------------------------------------------------
| Área administrativa (autenticada)
|--------------------------------------------------------------------------
| Mesmo grupo de middleware que qualquer rota de negócio do projeto — ver
| Modules/Faturacao/routes/web.php para o precedente exato.
*/
Route::middleware(['auth', 'tenant', 'subscricao.ativa', 'servico:atelier'])
    ->prefix('atelier')
    ->name('atelier.')
    ->group(function () {
        Route::get('pedidos', [PedidoController::class, 'index'])->name('pedidos.index')->middleware('permission:atelier.pedidos.ver');
        Route::get('pedidos/criar', [PedidoController::class, 'criar'])->name('pedidos.criar')->middleware('permission:atelier.pedidos.gerir');
        Route::post('pedidos', [PedidoController::class, 'guardar'])->name('pedidos.guardar')->middleware('permission:atelier.pedidos.gerir');
        Route::post('pedidos/{pedido}/fotos', [PedidoController::class, 'adicionarFotos'])
            ->middleware('permission:atelier.pedidos.fotos.gerir')
            ->name('pedidos.fotos.adicionar');
        Route::get('pedidos/{pedido}', [PedidoController::class, 'mostrar'])->name('pedidos.mostrar')->middleware('permission:atelier.pedidos.ver');
        Route::put('pedidos/{pedido}', [PedidoController::class, 'atualizar'])->name('pedidos.atualizar')->middleware('permission:atelier.pedidos.gerir');
        Route::put('pedidos/{pedido}/materiais/{material}/produto', [PedidoController::class, 'atualizarProdutoMaterial'])->name('pedidos.materiais.produto')->middleware('permission:atelier.pedidos.financeiro');
        Route::post('pedidos/{pedido}/estado', [PedidoController::class, 'avancarEstado'])->name('pedidos.avancar-estado')->middleware('permission:atelier.pedidos.estado');
        Route::post('pedidos/{pedido}/sinal', [PedidoController::class, 'registarSinal'])->name('pedidos.registar-sinal')->middleware('permission:atelier.pedidos.financeiro');
        Route::post('pedidos/{pedido}/fatura-final', [PedidoController::class, 'gerarFaturaFinal'])->name('pedidos.gerar-fatura-final')->middleware('permission:atelier.pedidos.financeiro');
        Route::post('pedidos/{pedido}/pagamento-final', [PedidoController::class, 'registarPagamentoFinal'])->name('pedidos.registar-pagamento-final')->middleware('permission:atelier.pedidos.financeiro');

        // Fotos de pedidos: dados pessoais, servidas só a utilizadores autorizados.
        Route::get('pedidos/fotos/{foto}', [FotoController::class, 'mostrar'])->name('pedidos.foto')->middleware('permission:atelier.pedidos.fotos.ver');

        Route::post('pedidos/{pedido}/provas', [ProvaController::class, 'guardar'])->name('provas.guardar')->middleware('permission:atelier.provas.gerir');
        Route::put('provas/{prova}', [ProvaController::class, 'atualizarEstado'])->name('provas.atualizar-estado')->middleware('permission:atelier.provas.gerir');

        Route::get('clientes/{cliente}/medidas', [MedidaController::class, 'historico'])->name('medidas.historico')->middleware('permission:atelier.medidas.ver');
        Route::get('clientes/{cliente}/medidas/criar', [MedidaController::class, 'criar'])->name('medidas.criar')->middleware('permission:atelier.medidas.gerir');
        Route::post('medidas', [MedidaController::class, 'guardar'])->name('medidas.guardar')->middleware('permission:atelier.medidas.gerir');

        // Consentimento de marketing e data de nascimento do cliente.
        Route::get('clientes/{cliente}/crm', [ClienteCrmController::class, 'editar'])->name('crm.editar')->middleware('permission:atelier.crm.gerir');
        Route::put('clientes/{cliente}/crm', [ClienteCrmController::class, 'atualizar'])->name('crm.atualizar')->middleware('permission:atelier.crm.gerir');

        Route::get('equipa', [EquipaController::class, 'index'])->name('equipa.index')->middleware('permission:atelier.equipa.gerir');
        Route::post('equipa/atribuir', [EquipaController::class, 'atribuir'])->name('equipa.atribuir')->middleware('permission:atelier.equipa.gerir');
        Route::post('equipa/remover', [EquipaController::class, 'remover'])->name('equipa.remover')->middleware('permission:atelier.equipa.gerir');

        Route::get('perfil', [PerfilController::class, 'editar'])->name('perfil.editar')->middleware('permission:atelier.perfil.gerir');
        Route::put('perfil', [PerfilController::class, 'atualizar'])->name('perfil.atualizar')->middleware('permission:atelier.perfil.gerir');

        Route::get('portfolio', [PortfolioController::class, 'index'])->name('portfolio.index')->middleware('permission:atelier.portfolio.gerir');
        Route::post('portfolio', [PortfolioController::class, 'guardar'])->name('portfolio.guardar')->middleware('permission:atelier.portfolio.gerir');
        Route::delete('portfolio/{portfolioItem}', [PortfolioController::class, 'destruir'])->name('portfolio.destruir')->middleware('permission:atelier.portfolio.gerir');

        Route::get('campanhas', [CampanhaController::class, 'index'])->name('campanhas.index')->middleware('permission:atelier.campanhas.gerir');
        Route::get('campanhas/criar', [CampanhaController::class, 'criar'])->name('campanhas.criar')->middleware('permission:atelier.campanhas.gerir');
        Route::post('campanhas', [CampanhaController::class, 'guardar'])->name('campanhas.guardar')->middleware('permission:atelier.campanhas.gerir');
        Route::get('campanhas/{campanha}', [CampanhaController::class, 'mostrar'])->name('campanhas.mostrar')->middleware('permission:atelier.campanhas.gerir');
        Route::post('campanhas/{campanha}/enviar', [CampanhaController::class, 'enviarAgora'])->name('campanhas.enviar-agora')->middleware('permission:atelier.campanhas.gerir');

        Route::get('orcamentos', [OrcamentoController::class, 'index'])->name('orcamentos.index')->middleware('permission:atelier.orcamentos.gerir');
        Route::put('orcamentos/{pedidoOrcamento}', [OrcamentoController::class, 'atualizarEstado'])->name('orcamentos.atualizar-estado')->middleware('permission:atelier.orcamentos.gerir');
    });

/*
|--------------------------------------------------------------------------
| Portal do cliente (requisito E) — SEM 'auth'/'tenant'. O acesso é a
| assinatura da própria URL (middleware nativo 'signed'); ver
| PortalLinkService e o aviso no README sobre as limitações deste modelo.
| 'throttle' limita tentativas de adivinhar/abusar dos links.
|--------------------------------------------------------------------------
*/
Route::middleware(['throttle:30,1', 'signed', HeadersPortalPrivado::class])
    ->prefix('portal/atelier')
    ->name('atelier.portal.')
    ->group(function () {
        Route::get('{cliente}', [PortalController::class, 'mostrar'])->name('mostrar');
        Route::match(['get', 'post'], '{cliente}/provas/{prova}/reagendar', [PortalController::class, 'reagendar'])
            ->name('provas.reagendar');

        // "Deixar de receber marketing" — link sem expiração, só revoga o consentimento.
        Route::match(['get', 'post'], '{cliente}/marketing/cancelar', [PortalController::class, 'cancelarMarketing'])
            ->name('marketing.cancelar');
    });

/*
|--------------------------------------------------------------------------
| Landing page institucional + portfólio (requisito F) — pública, sem
| assinatura (é suposto ser indexável/partilhável livremente). O envio do
| formulário de orçamento é limitado por 'throttle' para reduzir spam.
|--------------------------------------------------------------------------
*/
Route::prefix('loja')
    ->middleware('servico.empresa:atelier')
    ->name('atelier.landing.')
    ->group(function () {
        Route::get('{empresa:slug}', [LandingController::class, 'mostrar'])->name('mostrar');
        Route::post('{empresa:slug}/orcamento', [LandingController::class, 'solicitarOrcamento'])
            ->middleware('throttle:10,1')
            ->name('solicitar-orcamento');
    });
